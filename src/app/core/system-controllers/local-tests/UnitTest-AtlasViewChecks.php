<?php

//El mapa del código, R6a (ADR 0091): los cotejos de las vistas de la 74 contra lo vivo, sus canarios y su trinquete,
//cada uno con un caso que falla. Escribe solo en su temporal, que borra.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasChecks;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\TextIndex;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Core\Atlas\ViewIndex;
use PiecesPHP\Core\BaseController;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-view-checks', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasViewChecks] La 74 de las vistas: cotejos contra lo vivo, canarios y trinquete\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
    };
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 900);

    $publications = 'Publications\\Controllers\\PublicationsController';
    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-view-checks-' . bin2hex(random_bytes(4));
    $remove = function (string $path) use (&$remove): void {
        if (is_link($path)) {
            //RETORNO-IGNORADO: la limpieza; un enlace se quita sin seguirlo, y el último check comprueba el temporal.
            @unlink($path);
        } elseif (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path . '/' . $entry);
                }
            }
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @rmdir($path);
        } elseif (is_file($path)) {
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @unlink($path);
        }
    };

    try {
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $real = ViewIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get());
        $withSites = function (array $sites) use ($real): array {
            $views = $real;
            $views['sites'] = $sites;
            return $views;
        };

        echoTerminal("\e[36m[a] La carpeta global contra BaseController::getViewDir()\e[39m");
        $live = (string) BaseController::getViewDir();
        $check(AtlasChecks::viewDir($real, $live, $src) === [], 'a1 la del índice (' . (string) ($real['globalDir']['value'] ?? '?') . ') es la viva', $show(AtlasChecks::viewDir($real, $live, $src)));
        $other = AtlasChecks::viewDir($real, $src . '/app/classes/', $src);
        $check(count($other) === 1 && str_contains($other[0], 'getViewDir'), 'a2 DISCRIMINANTE: otra carpeta viva falla', $show($other));
        $blind = $real;
        $blind['globalDir'] = ['value' => null, 'at' => null];
        $check(count(AtlasChecks::viewDir($blind, $live, $src)) === 1, 'a3 DISCRIMINANTE: un índice que no lee la carpeta global falla');

        echoTerminal("\e[36m[b] La clase que declara cada cargador, por reflexión\e[39m");
        $declarers = AtlasChecks::viewDeclarers($real, $src);
        $check($declarers['mismatches'] === [] && $declarers['compared'] > 50, "b1 el árbol: {$declarers['compared']} cargadores cotejados y todos cuadran", $show($declarers));
        $base = ['id' => 'zz#1', 'file' => 'app/zz.php', 'line' => 1, 'symbol' => 'zz', 'family' => ViewIndex::FAMILY_RENDER, 'resolved' => null, 'exists' => false, 'precision' => ViewIndex::DYNAMIC, 'prefix' => ['value' => '', 'at' => null]];
        $direct = AtlasChecks::viewDeclarers($withSites([$base + ['receiverClass' => $publications]]), $src);
        $check(count($direct['mismatches']) === 1 && str_contains($direct['mismatches'][0], $publications . '::render') && str_contains($direct['mismatches'][0], 'la reflexión dice ' . $publications), 'b2 DISCRIMINANTE: una llamada directa a render() sobre una clase que lo sobrescribe (el índice cree BaseController) falla', $show($direct));
        $template = AtlasChecks::viewDeclarers($withSites([$base + ['receiverClass' => $publications, 'via' => [ViewIndex::BASE_CONTROLLER . '::render']]]), $src);
        $check(count($template['mismatches']) === 1 && $template['compared'] === 2, 'b3 DISCRIMINANTE: una plantilla que el índice cree de BaseController y el receptor, que hereda, la declara en otra clase: falla', $show($template));
        $foreign = AtlasChecks::viewDeclarers($withSites([$base + ['receiverClass' => 'ArrayObject']]), $src);
        $check($foreign['mismatches'] === [] && $foreign['compared'] === 0 && $foreign['skipped'] === 1, 'b4 una clase de fuera de src/app no se refleja: se cuenta aparte', $show($foreign));

        echoTerminal("\e[36m[c] Las constantes de los prefijos, con su valor vivo\e[39m");
        $prefixes = AtlasChecks::viewPrefixConstants($real, $src);
        $check($prefixes['mismatches'] === [] && $prefixes['compared'] > 0, "c1 el árbol: {$prefixes['compared']} constantes de prefijo y todas cuadran", $show($prefixes));
        $listSites = array_values(array_filter($real['sites'], fn(array $site): bool => $site['symbol'] === $publications . '::listView' && ($site['prefix']['value'] ?? '') !== ''));
        $wrong = $listSites[0] ?? $base;
        $wrong['prefix']['value'] = 'zz-otro/';
        $changed = AtlasChecks::viewPrefixConstants($withSites([$wrong]), $src);
        $check($listSites !== [] && count($changed['mismatches']) === 1 && str_contains($changed['mismatches'][0], 'BASE_VIEW_DIR'), 'c2 DISCRIMINANTE: un prefijo que no contiene el valor vivo de su constante falla', $show($changed));
        //Un corpus: una constante con nombre de secreto cuyo valor, si se evaluara, haría fallar (una clase que no existe), y
        //una sin nombre de secreto con valor de forma de credencial.
        $secretFile = 'app/Zz/ZzSecretPrefix.php';
        $secretCode = "<?php\nnamespace Zz\\AtlasViewChecks;\n\nclass ZzSecretPrefix\n{\n    const VIEW_TOKEN = ZzNoExiste::VALOR;\n    const VIEW_DIR = 'ghp_zz1234567890abcdef';\n\n    public function render(string \$name)\n    {\n        return self::VIEW_TOKEN . '/' . trim(\$name, '/');\n    }\n\n    public function other(string \$name)\n    {\n        return self::VIEW_DIR . '/' . trim(\$name, '/');\n    }\n}\n";
        if (!mkdir($root . '/app/Zz', 0777, true) || file_put_contents($root . '/' . $secretFile, $secretCode) === false) {
            throw new \RuntimeException("no se pudo escribir el corpus en {$root}");
        }
        require_once $root . '/' . $secretFile;
        $secretSite = ['via' => ['Zz\\AtlasViewChecks\\ZzSecretPrefix::render'], 'prefix' => ['value' => 'zz-otro/', 'at' => $secretFile . ':11']] + $base;
        $secret = AtlasChecks::viewPrefixConstants($withSites([$secretSite]), $root);
        $check($secret['mismatches'] === [] && $secret['compared'] === 0 && $secret['skipped'] === 1, 'c3 DISCRIMINANTE: una constante con nombre de secreto ni se evalúa (su valor haría fallar): se cuenta sin cotejar', $show($secret));
        $credentialSite = ['via' => ['Zz\\AtlasViewChecks\\ZzSecretPrefix::other'], 'prefix' => ['value' => 'zz-otro/', 'at' => $secretFile . ':16']] + $base;
        $credential = AtlasChecks::viewPrefixConstants($withSites([$credentialSite]), $root);
        $check(count($credential['mismatches']) === 1 && str_contains($credential['mismatches'][0], '«…»') && !str_contains($credential['mismatches'][0], 'ghp_zz'), 'c4 DISCRIMINANTE: un valor vivo con forma de credencial en un prefijo que no cuadra: falla sin enseñarlo', $show($credential));
        $credentialSite['prefix']['value'] = 'ghp_zz1234567890abcdef/';
        $check(AtlasChecks::viewPrefixConstants($withSites([$credentialSite]), $root)['mismatches'] === [], 'c4b la misma, con el prefijo bueno: cuadra');
        $outside = AtlasChecks::viewPrefixConstants($withSites([$credentialSite]), $src);
        $check($outside['compared'] === 0 && $outside['skipped'] === 1, 'c5 DISCRIMINANTE: la misma clase, fuera de la src/app que se mira: no se refleja', $show($outside));
        //findFile() dice dónde está una clase de vendor sin cargarla.
        $loader = array_values(\Composer\Autoload\ClassLoader::getRegisteredLoaders())[0] ?? null;
        $vendorClass = null;
        foreach (['Mpdf\\Mpdf', 'PhpOffice\\PhpSpreadsheet\\Spreadsheet', 'Complex\\Complex', 'Matrix\\Matrix', 'DeepCopy\\DeepCopy'] as $candidate) {
            if ($vendorClass === null && !class_exists($candidate, false) && $loader !== null && $loader->findFile($candidate) !== false) {
                $vendorClass = $candidate;
            }
        }
        $vendorDeclarers = $vendorClass !== null ? AtlasChecks::viewDeclarers($withSites([$base + ['receiverClass' => $vendorClass]]), $src) : null;
        $check($vendorClass !== null && ($vendorDeclarers['skipped'] ?? null) === 1 && !class_exists($vendorClass, false), "c6 DISCRIMINANTE: una clase de vendor ({$vendorClass}, autocargable y sin cargar) no se refleja ni se carga", $show($vendorDeclarers));

        echoTerminal("\e[36m[d] Todo sitio resuelto llega a un archivo\e[39m");
        $check(AtlasChecks::viewTargets($real, $src) === [], 'd1 el árbol: todos los sitios resueltos existen (' . count(array_filter($real['sites'], fn(array $site): bool => $site['resolved'] !== null)) . ')');
        $missing = AtlasChecks::viewTargets($withSites([['resolved' => 'app/view/zz-no-existe.php'] + $base]), $src);
        $check(count($missing) === 1 && str_contains($missing[0], 'zz-no-existe'), 'd2 DISCRIMINANTE: un sitio resuelto a un archivo que no existe falla', $show($missing));

        echoTerminal("\e[36m[e] Los canarios\e[39m");
        $canaries = AtlasChecks::viewCanaries($real, $src);
        $tablesInTree = array_filter($real['sites'], fn(array $site): bool => $site['family'] === ViewIndex::FAMILY_TABLE);
        $check($canaries['failures'] === [], 'e1 los canarios de vistas del árbol', $show($canaries));
        $check($tablesInTree !== [] || array_filter($canaries['notApplicable'], fn(string $item): bool => str_contains($item, 'tabla')) !== [], 'e2 la familia tabla: ' . count($tablesInTree) . ' sitio(s) en el árbol; sin ninguno, NO APLICA y se dice');
        $withoutList = $withSites(array_values(array_filter($real['sites'], fn(array $site): bool => $site['symbol'] !== AtlasChecks::CANARY_VIEW_SITES['controlador']['symbol'])));
        $lost = AtlasChecks::viewCanaries($withoutList, $src);
        $check(count($lost['failures']) === 1 && str_contains($lost['failures'][0], 'controlador'), 'e3 DISCRIMINANTE: sin el sitio de PublicationsController::listView cae su canario', $show($lost['failures']));
        $otherGroup = $real;
        foreach ($otherGroup['bound'][AtlasChecks::CANARY_VIEW_LANG_GROUP['view']]['$langGroup'] ?? [] as $k => $entry) {
            $otherGroup['bound'][AtlasChecks::CANARY_VIEW_LANG_GROUP['view']]['$langGroup'][$k]['value'] = 'zz-otro-grupo';
        }
        $group = AtlasChecks::viewCanaries($otherGroup, $src);
        $check(count($group['failures']) === 1 && str_contains($group['failures'][0], 'langGroup'), 'e4 DISCRIMINANTE: un langGroup que no es el valor vivo de PublicationsController::LANG_GROUP cae', $show($group['failures']));
        $table = ['family' => ViewIndex::FAMILY_TABLE, 'resolved' => 'app/view/zz-tabla.php', 'exists' => false] + $base;
        $brokenTable = AtlasChecks::viewCanaries($withSites([...$real['sites'], $table]), $src);
        $check(count($brokenTable['failures']) === 1 && str_contains($brokenTable['failures'][0], 'tabla') && array_filter($brokenTable['notApplicable'], fn(string $item): bool => str_contains($item, 'tabla')) === [], 'e5 DISCRIMINANTE: con un sitio de tabla que no llega a un archivo, el canario de tabla aplica y cae', $show($brokenTable));
        $goodTable = ['resolved' => 'app/view/panel/built-in/content/page-header.php', 'exists' => true] + $table;
        $check(AtlasChecks::viewCanaries($withSites([...$real['sites'], $goodTable]), $src)['failures'] === [], 'e6 con un sitio de tabla que llega a un archivo, pasa');
        $sources = Atlas::textSources();
        $noJs = ['status' => 'zz-no-aplica', 'reason' => 'la suite no mira el JS'];
        $withViews = TextIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get(), $real);
        $textCanaries = AtlasChecks::textCanaries($withViews, $sources['dictionaries'], $noJs, $src);
        $check($textCanaries['failures'] === [], 'e7 los canarios de texto con las vistas: «por vista» (list-usuarios.php › usersModule › Activos, pintada por UsersController) y el nuevo de grupo dinámico (ScanMissingLangTask::main)', $show($textCanaries['failures']));
        $withoutViews = TextIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get());
        $blindCanaries = AtlasChecks::textCanaries($withoutViews, $sources['dictionaries'], $noJs, $src);
        $check(count($blindCanaries['failures']) === 1 && str_contains($blindCanaries['failures'][0], TextIndex::VIEW), 'e8 DISCRIMINANTE: sin las vistas, solo cae el canario «por vista»', $show($blindCanaries['failures']));
        $annotated = AtlasChecks::CANARY_TEXT_REQUESTS[TextIndex::ANNOTATED];
        $resolvedNow = $withViews;
        foreach ($resolvedNow['requests'] as $k => $request) {
            if ($request['symbol'] === $annotated['symbol'] && $request['key'] === $annotated['key']) {
                $resolvedNow['requests'][$k]['precision'] = TextIndex::VIEW;
            }
        }
        $stale = AtlasChecks::textCanaries($resolvedNow, $sources['dictionaries'], $noJs, $src);
        $check(count($stale['failures']) === 1 && str_contains($stale['failures'][0], 'el índice ya la resuelve: retira la marca y elige otra petición dinámica'), 'e9 DISCRIMINANTE: si la petición del canario «anotada» sale resuelta, su fallo dice que se retire la marca y se elija otra', $show($stale['failures']));

        echoTerminal("\e[36m[f] Las cifras y el trinquete\e[39m");
        $textCoverage = AtlasChecks::textCoverage(['universe' => 4, 'coverage' => [TextIndex::EXACT => 1, TextIndex::VIEW => 1, TextIndex::DYNAMIC_GROUP => 2]]);
        $check($textCoverage['resolved'] === 2 && $textCoverage['textsResolvedPercent'] === 50.0 && $textCoverage['textsDynamicUnannotated'] === 2, 'f1 DISCRIMINANTE: «por vista» cuenta como resuelta en textCoverage()', $show($textCoverage));
        $coverage = AtlasChecks::viewCoverage($real, $withViews);
        $unresolved = count(array_filter($real['sites'], fn(array $site): bool => $site['resolved'] === null));
        $check($coverage['viewSitesUnresolved'] === $unresolved && $coverage['viewsUnrendered'] === $real['coverage']['views']['universe'] - $real['coverage']['views']['rendered'] && $coverage['textsAmbiguous'] === count($withViews['ambiguous']), "f2 las cifras: {$coverage['viewSitesUnresolved']} sitios sin resolver, {$coverage['viewsUnrendered']} vistas sin pintar, {$coverage['textsAmbiguous']} textos ambiguos; {$coverage['unboundVariables']} variables sin atar (INFO)", $show($coverage));
        $baseline = ['viewSitesUnresolved' => 10, 'viewsUnrendered' => 20, 'textsAmbiguous' => 30];
        $notice = null;
        $check(AtlasChecks::viewRatchet($baseline, $baseline, 'b.json', $notice) === [] && $notice === null, 'f3 igual a la línea base: nada');
        $worse = ['viewSitesUnresolved' => 11, 'viewsUnrendered' => 21, 'textsAmbiguous' => 31];
        $check(count(AtlasChecks::viewRatchet($worse, $baseline, 'b.json')) === 3, 'f4 DISCRIMINANTE: suben las tres: tres fallos');
        $notice = null;
        $better = ['viewSitesUnresolved' => 10, 'viewsUnrendered' => 19, 'textsAmbiguous' => 30];
        $check(AtlasChecks::viewRatchet($better, $baseline, 'b.json', $notice) === [] && is_string($notice) && str_contains($notice, '--guardar'), 'f5 DISCRIMINANTE: baja una sin guardar: sin fallo y con el aviso de guardar (bin/censo-atlas lo hace fallar)', (string) $notice);
        $check(count(AtlasChecks::viewRatchet($baseline, ['viewSitesUnresolved' => 10], 'b.json')) === 1, 'f6 DISCRIMINANTE: sin las tres cifras en la línea base: falla');

        echoTerminal("\e[36m[g] La parte de R6a de la 74, entera\e[39m");
        $whole = AtlasChecks::viewChecks($real, $withViews, $live, $src, true, $coverage, 'b.json');
        $check($whole['failures'] === [], 'g1 el árbol, con su propia medida de línea base: sin fallos', $show($whole));
        foreach ($whole['info'] as $line) {
            echoTerminal('   ' . $line);
        }
        $noBaseline = AtlasChecks::viewChecks($real, $withViews, $live, $src, true, null, 'b.json');
        $check(count($noBaseline['failures']) === 1 && str_contains($noBaseline['failures'][0], 'b.json'), 'g2 DISCRIMINANTE: con trinquete y sin línea base que leer, falla', $show($noBaseline['failures']));
        $clone = AtlasChecks::viewChecks($real, $withViews, $live, $src, false, null, 'b.json');
        $check($clone['failures'] === [], 'g3 sin trinquete (un clon): sin línea base no falla');
        $empty = AtlasChecks::viewChecks($withSites([]), $withViews, $live, $src, false, null, 'b.json');
        $check(array_filter($empty['failures'], fn(string $item): bool => str_contains($item, 'no miró nada')) !== [], 'g4 DISCRIMINANTE: un índice sin sitios no pasa en verde: el cotejo de los cargadores no miró nada', $show($empty['failures']));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $remove($root);
    }
    $check(!file_exists($root), 'z1 el temporal ya no existe', $root);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R6a (ADR 0091): lo que la comprobación 74 coteja de las vistas contra lo vivo (carpeta global, clase que declara cada cargador, constantes de los prefijos, archivos que existen), sus canarios y su trinquete, cada cotejo con su caso que falla.')->setEffects([CliActions::EFFECT_FILES])->register();
