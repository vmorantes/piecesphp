<?php

//Las páginas del sitio instalado que un paquete nuevo no trae (H792): check() las avisa aunque nadie las enlace, y la
//importación se para sin tocar nada salvo con remove-pages=yes. Todo en un temporal.
//@areas nucleo

use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/lost-pages', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteLostPages] Importar un paquete sin una página del sitio instalado\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
        return $condition;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-lost-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-perdidas';
    $viewRoot = "{$root}/view";
    $staticsRoot = "{$root}/statics";
    $backupRoot = "{$root}/backups";
    $page = fn (string $body): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n";
    //Un paquete con estas páginas (ninguna enlaza a otra), una parte, un estático y, con $withManifest, su pcs.json con el
    //formato vigente: el que la importación deja en el instalado (con otro, el segundo paquete sería un cambio de contrato).
    $makePackage = function (string $name, array $pages, bool $withManifest = true) use ($root, $site, $page): string {
        $folder = "{$root}/{$name}";
        foreach ($pages as $file) {
            SiteImporter::write("{$folder}/site/{$file}.html", $page("<p>ZZ {$file}</p>"));
        }
        SiteImporter::write("{$folder}/site/parts/vacia.html", "<p>ZZ</p>\n");
        SiteImporter::write("{$folder}/site/assets/css/zz.css", "p{color:red}\n");
        if ($withManifest) {
            SiteImporter::write("{$folder}/pcs.json", '{"name":"' . $site . '","formatVersion":' . MarkRules::formatVersion() . ',"files":{}}');
        }
        foreach (DesignerKit::dataScripts() as $relative => $content) {
            SiteImporter::write("{$folder}/site/{$relative}", $content);
        }
        return $folder;
    };
    $importer = fn (string $folder): SiteImporter => new SiteImporter($folder, $site, $viewRoot, $staticsRoot, $backupRoot);
    //La huella de todo lo que la importación puede tocar: la vista, los estáticos y los respaldos (también las carpetas).
    $footprint = function () use ($viewRoot, $staticsRoot, $backupRoot): string {
        $entries = [];
        foreach ([$viewRoot, $staticsRoot, $backupRoot] as $directory) {
            if (!is_dir($directory)) {
                $entries[] = "{$directory}: no está";
                continue;
            }
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($items as $item) {
                if ($item instanceof \SplFileInfo) {
                    $entries[] = $item->getPathname() . ($item->isDir() ? '/' : ' ' . hash_file('sha256', $item->getPathname()));
                }
            }
        }
        sort($entries, \SORT_STRING);
        return hash('sha256', implode("\n", $entries));
    };
    $lostWarnings = fn (array $problems): array => array_values(array_filter($problems, fn (array $p): bool => $p['level'] === 'aviso' && str_contains($p['message'], 'se perdería site/')));
    $errors = fn (array $problems): array => array_values(array_filter($problems, fn (array $p): bool => $p['level'] === 'error'));
    $dump = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $umask = umask();
    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
    try {
        echoTerminal('[1/5] El sitio instalado, con dos páginas');
        $full = $makePackage('entero', ['index', 'zz-sola']);
        $first = $importer($full)->import();
        $check($first['ok'] && is_file("{$viewRoot}/{$site}/pages/zz-sola.html") && is_file("{$viewRoot}/{$site}/pages/index.html") && $lostWarnings($first['problems']) === [], 'a1 la primera importación (sin sitio instalado) coloca las dos páginas y no avisa de nada perdido', $dump($first['problems']));
        echoTerminal(' ');

        $wrong = [];
        //Con otra umask en el proceso: manda la carpeta, no quien lanza la orden.
        umask(0077); //RETORNO-IGNORADO: la repone el finally
        foreach (['distintos' => [0750, 0755, 0750, 0640, 0755, 0644], 'de grupo' => [02775, 02775, 02775, 0664, 02775, 0664], 'de servidor' => [0755, 0755, 0755, 0644, 0755, 0644]] as $name => [$viewMode, $staticsMode, $viewFolder, $viewFile, $staticsFolder, $staticsFile]) {
            chmod($viewRoot, $viewMode); //RETORNO-IGNORADO: si no se deja, lo dice el caso
            chmod($staticsRoot, $staticsMode); //RETORNO-IGNORADO: ídem
            $placed = $importer($full)->import();
            clearstatcache();
            $modes = array_map(fn (string $path): int => (int) fileperms($path) & 07777, ["{$viewRoot}/{$site}", "{$viewRoot}/{$site}/pages", "{$viewRoot}/{$site}/pages/index.html", "{$viewRoot}/{$site}/parts/vacia.html", "{$viewRoot}/{$site}/pcs.json", "{$staticsRoot}/{$site}", "{$staticsRoot}/{$site}/css", "{$staticsRoot}/{$site}/css/zz.css"]);
            $expected = [$viewFolder, $viewFolder, $viewFile, $viewFile, $viewFile, $staticsFolder, $staticsFolder, $staticsFile];
            if (!$placed['ok'] || $modes !== $expected || ((int) fileperms((string) $placed['backup']) & 0777) !== 0700 || umask() !== 0077) {
                $wrong[$name] = array_map(decoct(...), $modes);
            }
        }
        umask($umask); //RETORNO-IGNORADO: ídem
        $check($wrong === [], 'a2 GUARDA: las páginas nacen con los permisos de la carpeta de las vistas, y los estáticos con los de la suya; los respaldos, cerrados', $dump($wrong));

        echoTerminal('[2/5] Un paquete sin una de ellas: aviso en check() y parada en import()');
        $missing = $makePackage('sin-una', ['index']);
        $checked = $importer($missing)->check();
        $warnings = $lostWarnings($checked);
        $check(count($warnings) === 1 && $warnings[0]['file'] === 'site/zz-sola.html' && str_contains($warnings[0]['message'], 'se perdería site/zz-sola.html') && str_contains($warnings[0]['fix'], 'remove-pages=yes') && $errors($checked) === [], 'b1 check() lista la página que se perdería como AVISO (nadie la enlaza, así que no hay error) y dice qué hacer', $dump($checked));
        $before = $footprint();
        $stopped = $importer($missing)->import();
        $stopText = $dump($stopped['problems']);
        $check(!$stopped['ok'] && $stopped['backup'] === null && str_contains($stopText, 'La importación se ha parado') && str_contains($stopText, 'site/zz-sola.html') && str_contains($stopText, 'remove-pages=yes'), 'b2 import() sin remove-pages se para, lo dice y nombra la página', $stopText);
        $check($footprint() === $before && is_file("{$viewRoot}/{$site}/pages/zz-sola.html"), 'b3 y no mueve nada: misma huella de la vista, los estáticos y los respaldos (sin respaldo nuevo)');
        echoTerminal(' ');

        echoTerminal('[3/5] Solo site/ (sin pcs.json): toma el contrato del instalado y también avisa y para');
        $onlySite = $makePackage('solo-site', ['index'], false);
        $onlyChecked = $importer($onlySite)->check();
        $check(count($lostWarnings($onlyChecked)) === 1 && str_contains($dump($onlyChecked), 'El paquete no trae pcs.json') && $errors($onlyChecked) === [], 'c1 sin pcs.json, check() también avisa de site/zz-sola.html', $dump($onlyChecked));
        $before = $footprint();
        $onlyStopped = $importer($onlySite)->import();
        $check(!$onlyStopped['ok'] && str_contains($dump($onlyStopped['problems']), 'La importación se ha parado') && $footprint() === $before, 'c2 y la importación se para sin tocar nada', $dump($onlyStopped['problems']));
        echoTerminal(' ');

        echoTerminal('[4/5] Con remove-pages=yes procede; con todas las páginas no hay aviso ni parada');
        $same = $importer($full)->check();
        $check($lostWarnings($same) === [] && $errors($same) === [], 'd1 DISCRIMINANTE: el mismo paquete con todas las páginas no da el aviso', $dump($same));
        $sameImport = $importer($full)->import();
        $check($sameImport['ok'] && is_string($sameImport['backup']) && is_file("{$viewRoot}/{$site}/pages/zz-sola.html"), 'd2 DISCRIMINANTE: y se importa sin remove-pages, como siempre', $dump($sameImport['problems']));
        $removed = $importer($missing)->import(true);
        $removedNotes = array_values(array_filter($removed['problems'], fn (array $p): bool => $p['level'] === 'aviso' && str_contains($p['message'], 'Se quitó la página site/zz-sola.html')));
        $check($removed['ok'] && !is_file("{$viewRoot}/{$site}/pages/zz-sola.html") && is_file("{$viewRoot}/{$site}/pages/index.html"), 'd3 con remove-pages=yes se importa y la página ya no está', $dump($removed['problems']));
        $check(is_string($removed['backup']) && is_file("{$removed['backup']}/view/pages/zz-sola.html") && count($removedNotes) === 1 && str_contains($removedNotes[0]['message'], (string) $removed['backup']) && $lostWarnings($removed['problems']) === [], 'd4 la página queda en el respaldo y el aviso dice dónde (ya no «se perdería»)', $dump($removed['problems']));
        $after = $importer($missing)->check();
        $check($lostWarnings($after) === [], 'd5 tras quitarla, el mismo paquete ya no avisa', $dump($after));
        echoTerminal(' ');

        echoTerminal('[5/5] El sitio falta de su sitio y un respaldo suyo lo tiene');
        $must = fn (bool $did): bool => $did ?: throw new \RuntimeException('no se pudo preparar la prueba');
        $empty = function () use ($viewRoot, $staticsRoot, $backupRoot): void {
            foreach ([$viewRoot, $staticsRoot, $backupRoot] as $directory) {
                SiteImporter::removeTree($directory); //RETORNO-IGNORADO: si queda algo, lo dicen los casos
            }
        };
        //El sitio instalado una vez y, en el respaldo de esa fecha, lo que una importación cortada habría apartado.
        $cut = function (int $time, bool $withStatics) use ($importer, $full, $empty, $must, $viewRoot, $staticsRoot, $backupRoot, $site): string {
            $empty();
            $must($importer($full)->import()['ok']);
            $backup = "{$backupRoot}/{$site}-" . date('YmdHis', $time) . '-abcdef';
            SiteImporter::ensurePrivateDirectory($backup);
            $must(rename("{$viewRoot}/{$site}", "{$backup}/view") && (!$withStatics || rename("{$staticsRoot}/{$site}", "{$backup}/statics")));
            return $backup;
        };
        $missingOf = fn (array $problems): array => array_values(array_filter($problems, fn (array $p): bool => $p['level'] === 'error' && str_contains($p['message'], 'Falta el sitio instalado')));
        $follow = function (array $problems) use ($missingOf): int {
            $output = [];
            $status = -1;
            $lines = explode("\n", $missingOf($problems)[0]['fix'] ?? 'false');
            exec("cd / && {$lines[count($lines) - 1]} 2>&1", $output, $status); //RETORNO-IGNORADO: decide el código de salida
            return $status;
        };

        $empty();
        $must($importer($full)->import()['ok']);
        $whole = $footprint();
        $backup = $cut(time() - 60, false);
        $before = $footprint();
        $half = $importer($full)->import();
        $check(!$half['ok'] && count($errors($half['problems'])) === 1 && str_contains($dump($missingOf($half['problems'])), $backup) && !str_contains($dump($half['problems']), 'Elige otro nombre') && $footprint() === $before, 'e1 la vista falta y los estáticos están: nombra el respaldo en vez de pedir otro nombre, y no toca nada', $dump($half['problems']));
        $check(str_contains($dump($missingOf($half['problems'])), 'están sus estáticos, pero no sus páginas') && str_contains($dump($missingOf($half['problems'])), 'El sitio no está en git. El respaldo es lo que había ANTES de la última importación'), 'e1b fuera de git no propone git, y dice qué es el respaldo', $dump($half['problems']));
        $first = $follow($half['problems']);
        $restored = $footprint();
        $check($first === 0 && $follow($half['problems']) !== 0 && $footprint() === $restored, 'e2 la orden que da, pegada otra vez, no hace nada: no mete una carpeta dentro de otra');
        $check(SiteImporter::removeTree($backup) === 0 && $footprint() === $whole, 'e2b y devuelve el sitio');

        $aside = fn (array $problems): array => array_values(array_filter($problems, fn (array $p): bool => $p['level'] === 'aviso' && str_contains($p['message'], "El sitio «{$site}» no estaba instalado: se coloca como si fuera la primera vez.")));
        $backup = $cut(time() - 60, true);
        $gone = $importer($full)->check();
        $check($errors($gone) === [] && count($aside($gone)) === 1 && str_contains($aside($gone)[0]['message'], $backup) && str_contains($aside($gone)[0]['message'], date('Y-m-d')) && !str_contains($aside($gone)[0]['fix'], 'cp -a'), 'e3 faltan los dos, sin montaje a medias: un aviso con su respaldo, sin orden, y no para', $dump($gone));
        $placed = $importer($full)->import();
        $check($placed['ok'] && count($aside($placed['problems'])) === 1 && is_file("{$viewRoot}/{$site}/pages/zz-sola.html") && is_file("{$backup}/view/pcs.json"), 'e4 y se coloca, con el respaldo en su sitio', $dump($placed['problems']));

        $backup = $cut(time() - 60, true);
        SiteImporter::write("{$staticsRoot}/{$site}/otra.css", "a{}\n");
        $both = $importer($full)->check();
        $check($follow($both) === 0 && is_file("{$staticsRoot}/{$site}/css/zz.css") && !is_file("{$staticsRoot}/{$site}/otra.css") && is_file("{$backup}/statics-apartada/otra.css"), 'e5 si hay estáticos en los dos lados, los de ahora se apartan y no se pierden', $dump($both));

        $backup = $cut(time() - SiteImporter::RECENT_BACKUP - 60, true);
        $old = $importer($full)->check();
        $check($missingOf($old) === [] && $aside($old) === [], 'e6 un respaldo viejo de un sitio que ya no está ni se nombra', $dump($old));
        SiteImporter::ensureDirectory("{$viewRoot}/.pcs-staging-" . basename($backup));
        $check(count($missingOf($importer($full)->check())) === 1, 'e7 salvo si el montaje de esa importación sigue ahí: se cortó, sea de cuando sea');
        $must(rename("{$backup}/view/pcs.json", "{$backup}/view/otro.json"));
        $check($missingOf($importer($full)->check()) === [], 'e8 un respaldo sin la vista de un sitio no cuenta');

        $odd = [];
        foreach (['control' => "{$root}/ra\x07ro", 'no es UTF-8' => "{$root}/ra\xFFro", 'espacio y comilla' => "{$root}/mi 'casa"] as $name => $place) {
            $there = fn (): SiteImporter => new SiteImporter($full, $site, "{$place}/view", "{$place}/statics", "{$place}/backups");
            $must($there()->import()['ok']);
            SiteImporter::ensurePrivateDirectory("{$place}/backups/{$site}-" . date('YmdHis') . '-abcdef');
            $must(rename("{$place}/view/{$site}", "{$place}/backups/" . (scandir("{$place}/backups") ?: [])[2] . '/view'));
            $stopped = $there()->check();
            $fix = $missingOf($stopped)[0]['fix'] ?? '';
            $odd[$name] = [str_contains($fix, 'cp -a'), str_contains($fix, "Copia a mano la carpeta view/ de ese respaldo como app/view/{$site}/"), str_contains($fix, 'cp -a') && $follow($stopped) === 0 && is_file("{$place}/view/{$site}/pcs.json")];
        }
        $check($odd === ['control' => [false, true, false], 'no es UTF-8' => [false, true, false], 'espacio y comilla' => [true, false, true]], 'e8b con una ruta que no se enseña entera no hay orden, sino qué copiar y dónde; con espacios y comillas, la orden vale', $dump($odd));

        $empty();
        SiteImporter::write("{$viewRoot}/{$site}/ajeno.php", 'zz');
        SiteImporter::write("{$backupRoot}/{$site}-" . date('YmdHis') . '-abcdef/view/pcs.json', '{}');
        $foreign = $importer($full)->check();
        $empty();
        SiteImporter::write("{$staticsRoot}/{$site}/ajeno.css", 'zz');
        $foreignStatics = $importer($full)->check();
        $check($missingOf($foreign) === [] && str_contains($dump($foreign), 'Esa carpeta ya existe y no es de un sitio importado') && $missingOf($foreignStatics) === [] && str_contains($dump($foreignStatics), 'Esa carpeta de estáticos ya existe'), 'e9 DISCRIMINANTE: una carpeta que no es de un sitio importado sigue con su mensaje', $dump([$foreign, $foreignStatics]));
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract[0]);
        SiteContract::swapFilesForTesting($previousContract[1]);
        SiteContract::swapHandledForTesting($previousContract[2]);
        umask($umask); //RETORNO-IGNORADO: una prueba cortada pudo dejar la suya
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Las páginas del sitio instalado que el paquete no trae: aviso en check() y parada en la importación salvo con remove-pages=yes.')->setEffects([CliActions::EFFECT_NONE])->register();
