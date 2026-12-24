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

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
    try {
        echoTerminal('[1/4] El sitio instalado, con dos páginas');
        $full = $makePackage('entero', ['index', 'zz-sola']);
        $first = $importer($full)->import();
        $check($first['ok'] && is_file("{$viewRoot}/{$site}/pages/zz-sola.html") && is_file("{$viewRoot}/{$site}/pages/index.html") && $lostWarnings($first['problems']) === [], 'a1 la primera importación (sin sitio instalado) coloca las dos páginas y no avisa de nada perdido', $dump($first['problems']));
        echoTerminal(' ');

        echoTerminal('[2/4] Un paquete sin una de ellas: aviso en check() y parada en import()');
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

        echoTerminal('[3/4] Solo site/ (sin pcs.json): toma el contrato del instalado y también avisa y para');
        $onlySite = $makePackage('solo-site', ['index'], false);
        $onlyChecked = $importer($onlySite)->check();
        $check(count($lostWarnings($onlyChecked)) === 1 && str_contains($dump($onlyChecked), 'El paquete no trae pcs.json') && $errors($onlyChecked) === [], 'c1 sin pcs.json, check() también avisa de site/zz-sola.html', $dump($onlyChecked));
        $before = $footprint();
        $onlyStopped = $importer($onlySite)->import();
        $check(!$onlyStopped['ok'] && str_contains($dump($onlyStopped['problems']), 'La importación se ha parado') && $footprint() === $before, 'c2 y la importación se para sin tocar nada', $dump($onlyStopped['problems']));
        echoTerminal(' ');

        echoTerminal('[4/4] Con remove-pages=yes procede; con todas las páginas no hay aviso ni parada');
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
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract[0]);
        SiteContract::swapFilesForTesting($previousContract[1]);
        SiteContract::swapHandledForTesting($previousContract[2]);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Las páginas del sitio instalado que el paquete no trae: aviso en check() y parada en la importación salvo con remove-pages=yes.')->setEffects([CliActions::EFFECT_NONE])->register();
