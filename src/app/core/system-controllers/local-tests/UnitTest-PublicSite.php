<?php

//El sitio público por marcas (ADR 0084) sobre un paquete sintético en un temporal; lo que prueba, en setDescription().
//Escribe entradas de prueba en logs/error.log.jsonl: las marcas mal puestas se anotan a propósito.
//@areas nucleo
//@lane alone planta o borra carpetas en src/app mientras otras la recorren

use App\Controller\ContactFormsController;
use App\Controller\PublicAreaController;
use PiecesPHP\Core\Utilities\Helpers\ExtraScripts;
use PiecesPHP\Core\Utilities\Helpers\MetaTags;
use PiecesPHP\PublicSite\CompiledView;
use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\FormActionRegistry;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\SystemStatus\SystemHealth;
use PiecesPHP\SystemStatus\SystemStatusRoutes;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/public-site', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSite] El sitio público por marcas: importar, compilar, pintar y exportar\e[39m");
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

    //Pintar páginas genera el apple-touch-icon del favicon, y un favicon de prueba que no está en disco deja su marca .failed,
    //los dos en las subidas reales: lo que la suite añada ahí se retira al final (z2).
    $appleFolder = basepath(SettingsController::SETTINGS_UPLOADS_FOLDER . '/brand');
    $appleBefore = glob("{$appleFolder}/apple-touch-icon-*") ?: [];
    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-public-site-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-site';
    $makeDirectory = function (string $directory): void {
        if (!is_dir($directory) && !mkdir($directory, 0775, true)) {
            throw new \RuntimeException("No se pudo crear {$directory}");
        }
    };
    $write = function (string $file, string $content) use ($makeDirectory): void {
        $makeDirectory(dirname($file));
        if (file_put_contents($file, $content) !== strlen($content)) {
            throw new \RuntimeException("No se pudo escribir {$file}");
        }
    };
    $remove = function (string $file): void {
        if (!unlink($file)) {
            throw new \RuntimeException("No se pudo borrar {$file}");
        }
    };
    $treeHashes = function (string $directory): array {
        $hashes = [];
        foreach (PublicSite::filesIn($directory) as $relative) {
            $hashes[$relative] = hash_file('sha256', "{$directory}/{$relative}");
        }
        return $hashes;
    };
    $logFile = basepath('app/logs/error.log.jsonl');
    $logSince = function () use ($logFile): int {
        clearstatcache(true, $logFile);
        return is_file($logFile) ? (int) filesize($logFile) : 0;
    };
    $logFrom = function (int $from) use ($logFile): string {
        clearstatcache(true, $logFile);
        return is_file($logFile) ? (string) file_get_contents($logFile, false, null, $from) : '';
    };
    $agentNames = ['AGENTS.md', 'CLAUDE.md', '.agents', '.claude', '.cursor', '.pcs'];
    $hasAgentFile = fn (array $paths): bool => array_filter($paths, fn (string $path): bool => array_intersect(explode('/', $path), $agentNames) !== []) !== [];
    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousMarks = MarkRegistry::swapForTesting(null);
    //Un clon registra su SiteContract y ni el paquete sintético ni el ejemplo del kit lo cumplen (H724): el de juguete hace
    //de proyecto, la suite corre sin él y al final tiene que volver (z3); después vuelve el de verdad.
    $realContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
    SiteContract::requireElement(SiteContract::ALL_PAGES, '[data-zz-juguete]', 1, null, 'Contrato de juguete de la suite.');
    SiteContract::requireFile('assets/js/zz-juguete.js', 'Contrato de juguete de la suite.', __FILE__);
    SiteContract::handleAttributes('data-zz-juguete-');
    $toyContract = [SiteContract::all(), ['project' => SiteContract::projectFiles(), 'starter' => SiteContract::starterFiles()], SiteContract::handledAttributes()];
    $previousContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
    //ex30 y ex30b lanzan la orden real sobre el árbol: con su guarda provocada, colocan zz-relativa de verdad (H716).
    $relativeSite = 'zz-relativa';
    $relativePaths = fn (): array => array_values(array_filter([
        basepath("app/view/{$relativeSite}"),
        basepath("statics/{$relativeSite}"),
        ...(glob(basepath("app/view/.pcs-staging-{$relativeSite}-*")) ?: []),
        ...(glob(basepath("statics/.pcs-staging-{$relativeSite}-*")) ?: []),
        ...(glob(basepath(SiteImporter::BACKUP_DIRECTORY . "/{$relativeSite}-*")) ?: []),
    ], fn (string $path): bool => is_dir($path)));
    $relativeBefore = $relativePaths();
    //El kit pide <pcs-form action="contact">, que solo existe con PUBLIC_AREA_CONTACT_FORMS: sin ella, una acción de
    //prueba como la de fábrica, con otra URL (c6), que se quita al terminar.
    $contactStandIn = !FormActionRegistry::has('contact');
    $contactUrl = $contactStandIn ? 'https://zz-contacto.invalid/zz-public-site' : (string) ContactFormsController::routeName('general');
    if ($contactStandIn) {
        FormActionRegistry::register('contact', fn (): array => ['url' => $contactUrl, 'attributes' => ['contact-form' => ''], 'js' => ['statics/js/contact-form.js'], 'css' => ['statics/css/contact-notices.css']]);
        echoTerminal("   \e[33mAVISO:\e[39m esta instalación no registra la acción contact (PUBLIC_AREA_CONTACT_FORMS apagado): la suite registra una de prueba mientras corre.");
    }
    if ($relativeBefore !== []) {
        echoTerminal("   \e[33mAVISO:\e[39m restos de {$relativeSite} de antes de esta corrida, que la suite no borra: " . implode(', ', $relativeBefore));
    }

    try {
        $check(SiteContract::all() === [] && SiteContract::projectFiles() === [] && SiteContract::handledAttributes() === [], 'a0 DISCRIMINANTE: el contrato que registró el proyecto (aquí, el de juguete) no se aplica dentro de la suite');
        $makeDirectory($root);
        ResourceRegistry::register(new ResourceContract('zz-items', [
            'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Título'],
            'url' => ['type' => ResourceContract::TYPE_URL, 'example' => '#'],
        ], fn (int $count): array => array_slice([
            ['title' => '<script>zz("x")</script>', 'url' => 'javascript:zz(1)'],
            ['title' => 'Segunda & "última"', 'url' => 'https://example.org/a?b=1&c=2'],
            ['title' => 'Tercera', 'url' => '/relativa'],
        ], 0, $count)));

        //─── El paquete del diseñador ────────────────────────────────────────────────────────────────────
        $package = "{$root}/package";
        $index = <<<'HTML'
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Inicio ZZ</title>
    <meta name="description" content="Descripción ZZ">
    <pcs-meta></pcs-meta>
    <link rel="stylesheet" href="assets/css/site.css">
    <script src=".pcs/pcs.js"></script>
</head>
<body>
    <pcs-part name="menu"></pcs-part>
    <h1><pcs-text key="zz-home-title">Bienvenida ZZ</pcs-text></h1>
    <img src="assets/img/a.png" alt="">
    <a href="about.html#team">Equipo</a>
    <ul><pcs-list resource="zz-items" count="2"><template><li><a href="{{url}}">{{title}}</a></li></template></pcs-list></ul>
    <pcs-form action="contact" class="zz-form"><input name="name"><pcs-text key="zz-send">Enviar</pcs-text></pcs-form>
    <pcs-part name="footer"></pcs-part>
    <script src="assets/js/app.js"></script>
</body>
</html>
HTML;
        $about = <<<'HTML'
<!DOCTYPE html>
<html lang="es">
<head><meta charset="utf-8"><title>Sobre ZZ</title><pcs-meta></pcs-meta></head>
<body><pcs-part name="menu"></pcs-part><p>ABOUT-ZZ</p><pcs-image brand="logo" class="zz-logo" alt="Logo"></pcs-image><pcs-part name="footer"></pcs-part></body>
</html>
HTML;
        $write("{$package}/site/index.html", $index);
        $write("{$package}/site/about.html", $about);
        $write("{$package}/site/parts/menu.html", '<nav class="zz-menu">MENU-ZZ <pcs-link page="index" class="zz-home"><pcs-text key="zz-menu-home">Inicio</pcs-text></pcs-link></nav>' . "\n");
        $write("{$package}/site/parts/footer.html", '<footer>FOOTER-ZZ</footer>' . "\n");
        $write("{$package}/site/assets/css/site.css", "body{background:url(../img/a.png)}\n");
        $write("{$package}/site/assets/js/app.js", "console.log('zz');\n");
        $write("{$package}/site/assets/img/a.png", base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==') ?: '');
        $write("{$package}/site/.pcs/pcs.js", "/* lector */\n");
        $write("{$package}/pcs.json", json_encode(['name' => $site, 'formatVersion' => 1, 'files' => new stdClass()]) ?: '');
        $write("{$package}/AGENTS.md", "Agente del diseñador.\n");
        $write("{$package}/.cursor/rules/designer.mdc", "regla\n");

        $viewRoot = "{$root}/view";
        $staticsRoot = "{$root}/statics";
        $backupRoot = "{$root}/backups";
        $makeDirectory($viewRoot);
        $makeDirectory($staticsRoot);

        //─── a · La importación rechaza sin tocar nada ───────────────────────────────────────────────────
        echoTerminal('[a] Lo que la importación rechaza');
        $broken = "{$root}/broken";
        $write("{$broken}/site/index.html", "<!DOCTYPE html><html><head><title>x</title></head><body>\n<pcs-bogus></pcs-bogus>\n<pcs-part name=\"nope\"></pcs-part><a href=\"missing.html\">x</a><p><?php echo 1; ?></p></body></html>");
        $write("{$broken}/site/assets/shell.php", '<?php echo 1;');
        $write("{$broken}/pcs.json", '{"name":"zz-site","formatVersion":1,"files":{}}');
        $result = (new SiteImporter($broken, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $messages = implode(' | ', array_map(fn (array $p): string => "{$p['file']}:{$p['line']} {$p['message']}", $result['problems']));
        $check(!$result['ok'] && !is_dir("{$viewRoot}/{$site}") && !is_dir("{$staticsRoot}/{$site}"), 'a1 con errores no coloca nada', $messages);
        $check(str_contains($messages, 'site/index.html:2 <pcs-bogus>') && str_contains($messages, 'parts/nope.html') && str_contains($messages, 'missing.html') && str_contains($messages, 'código de servidor') && str_contains($messages, 'shell.php'), 'a2 marca desconocida (con su línea), parte que falta, enlace roto, PHP del diseñador y un .php en assets', $messages);
        $check(array_filter($result['problems'], fn (array $p): bool => $p['fix'] === '') === [], 'a3 cada problema dice qué hacer');

        //─── b · La importación buena ────────────────────────────────────────────────────────────────────
        echoTerminal('[b] La importación');
        $result = (new SiteImporter($package, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $errors = array_filter($result['problems'], fn (array $p): bool => $p['level'] === 'error');
        $check($result['ok'] && $errors === [] && $result['backup'] === null, 'b1 se importa sin errores, sin respaldo la primera vez', (string) json_encode($result['problems'], JSON_UNESCAPED_UNICODE));
        $check(is_file("{$viewRoot}/{$site}/pages/index.html") && is_file("{$viewRoot}/{$site}/parts/menu.html") && is_file("{$viewRoot}/{$site}/parts/parts.js") && is_file("{$staticsRoot}/{$site}/css/site.css") && is_file("{$viewRoot}/{$site}/pcs.json"), 'b2 páginas, partes y parts.js en view/<sitio>/; assets/ en statics/<sitio>/');
        $check(!$hasAgentFile(array_merge(array_keys($treeHashes("{$viewRoot}/{$site}")), array_keys($treeHashes("{$staticsRoot}/{$site}")))), 'b3 ni el andamiaje del agente ni el lector entran en el proyecto');
        //Sin el manifiesto, b4 falla con su motivo en vez de leer un archivo que no está.
        $manifestFile = "{$viewRoot}/{$site}/pcs.json";
        $manifest = is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : null;
        $check(is_array($manifest) && isset($manifest['files']['site/index.html'], $manifest['files']['site/parts/parts.js'], $manifest['files']['site/assets/css/site.css'], $manifest['files']['site/data/zz-items.js']) && !isset($manifest['protected']), 'b4 pcs.json del proyecto: files con rutas site/…, parts.js y data/ generados; sin protected', is_file($manifestFile) ? (string) json_encode(array_keys($manifest['files'] ?? [])) : "no está {$manifestFile}");

        //─── c · Compilación y pintado ───────────────────────────────────────────────────────────────────
        echoTerminal('[c] Las siete marcas, pintadas');
        $cache = "{$root}/cache";
        $renderer = new SiteRenderer($site, "{$viewRoot}/{$site}", $cache);
        $before = SiteRenderer::compilations();
        $info = $renderer->pageInfo('index');
        $html = $renderer->renderPage('index');
        $check(is_array($info) && $info['title'] === 'Inicio ZZ' && $info['description'] === 'Descripción ZZ' && $info['usesForm'] === true, 'c1 título y descripción del diseñador, y la página lleva formulario', (string) json_encode($info));
        $check(is_array($info) && $info['css'] === ['statics/css/contact-notices.css', "statics/{$site}/css/site.css"] && in_array("statics/{$site}/js/app.js", $info['js'], true) && in_array('statics/js/contact-form.js', $info['js'], true), 'c2 sus estáticos van por set_custom_assets, con el JavaScript del formulario y la hoja de sus avisos antes que la del diseño', (string) json_encode($info));
        //Una acción con hojas repetidas y otra sin `css`, como las que ya registre un clon: solo en memoria.
        try {
            //Por reflexión: son definiciones mal formadas a propósito, que el tipo de register() no admite.
            $register = new \ReflectionMethod(FormActionRegistry::class, 'register');
            $register->invoke(null, 'zz-with-css', fn (): array => ['url' => 'https://zz.invalid/a', 'attributes' => [], 'js' => [], 'css' => ['zz/action.css', 5, null, 'zz/action.css', "statics/{$site}/css/site.css"]]);
            FormActionRegistry::register('zz-without-css', fn (): array => ['url' => 'https://zz.invalid/b', 'attributes' => [], 'js' => ['zz/b.js']]);
            $register->invoke(null, 'zz-bad-css', fn (): array => ['url' => 'https://zz.invalid/c', 'attributes' => [], 'js' => [], 'css' => 'zz/suelta.css']);
            $resolvedCss = array_map(fn (string $name): mixed => FormActionRegistry::resolve($name)['css'] ?? null, ['zz-with-css', 'zz-without-css', 'zz-bad-css']);
            $check($resolvedCss === [['zz/action.css', 'zz/action.css', "statics/{$site}/css/site.css"], [], []], 'c2b resolve() devuelve siempre `css`: solo cadenas, y vacía si falta o no es una lista', (string) json_encode($resolvedCss));
            $actionView = "{$root}/action-view/{$site}";
            $write("{$actionView}/pages/zz-actions.html", '<!DOCTYPE html><html><head><title>t</title><link rel="stylesheet" href="assets/css/site.css"><link rel="stylesheet" href="assets/css/page.css"></head><body><pcs-part name="zz-form"></pcs-part><pcs-form action="zz-without-css"></pcs-form></body></html>');
            $write("{$actionView}/parts/zz-form.html", '<pcs-form action="zz-with-css"></pcs-form>');
            $actionInfo = (new SiteRenderer($site, $actionView, "{$root}/action-cache"))->pageInfo('zz-actions');
            $check(($actionInfo['css'] ?? null) === ['zz/action.css', "statics/{$site}/css/site.css", "statics/{$site}/css/page.css"] && ($actionInfo['js'] ?? null) === ['zz/b.js'], 'c2c las hojas de una acción, también la de una parte, van primero y sin repetir; una acción sin `css` sigue igual', (string) json_encode($actionInfo));
        } finally {
            foreach (['zz-with-css', 'zz-without-css', 'zz-bad-css'] as $actionName) {
                //RETORNO-IGNORADO: si no llegó a registrarse, no hay nada que quitar.
                FormActionRegistry::remove($actionName);
            }
        }
        $check(str_contains($html, 'MENU-ZZ') && str_contains($html, 'FOOTER-ZZ') && str_contains($html, 'Bienvenida ZZ'), 'c3 pcs-part y pcs-text (el texto del diseñador si no hay traducción)');
        $check(str_contains($html, 'href="' . escape_html((string) PublicAreaController::routeName('index')) . '" class="zz-home"'), 'c4 pcs-link: la URL de la ruta de la página, con sus atributos');
        $check(substr_count($html, '<title>') === 1 && !str_contains($html, 'content="Descripción ZZ"') && str_contains($html, "rel='canonical'"), 'c5 pcs-meta pinta los metadatos del framework y quita los del diseñador');
        $check(str_contains($html, '<form method="POST" action="' . escape_html($contactUrl) . '" contact-form class="zz-form"><input type="hidden" name="from"'), 'c6 pcs-form: la acción real con su atributo y su campo «from»', substr((string) strstr($html, '<form'), 0, 200));
        $check(str_contains($html, baseurl("statics/{$site}/img/a.png")) && !str_contains($html, 'assets/img/a.png') && !str_contains($html, '.pcs/pcs.js') && !str_contains($html, 'assets/css/site.css'), 'c7 las URL de assets/ van a statics/<sitio>/ y el lector de la vista previa se quita');
        $check(!str_contains($html, 'about.html'), 'c8 el enlace a about.html se convierte en la URL de su página');
        $aboutHtml = $renderer->renderPage('about');
        $check(str_contains($aboutHtml, 'zz-logo') && str_contains($aboutHtml, '<img') && str_contains($aboutHtml, 'ABOUT-ZZ'), 'c9 pcs-image: brandImageTag() con su clase');
        $check(str_contains($html, '<html lang="' . escape_html((string) get_config('app_lang')) . '"') && str_contains($html, 'name="front-configurations"'), 'c10 el idioma actual en <html> y lo que lee el JavaScript del framework');

        //─── d · Escapado ────────────────────────────────────────────────────────────────────────────────
        echoTerminal('[d] {{campo}} siempre escapado');
        $check(str_contains($html, '&lt;script&gt;zz(&quot;x&quot;)&lt;/script&gt;') && !str_contains($html, '<script>zz("x")'), 'd1 el texto de un recurso sale escapado');
        $check(!str_contains($html, 'javascript:zz') && str_contains($html, 'Segunda &amp; &quot;última&quot;') && !str_contains($html, 'Tercera'), 'd2 una url que no es http(s) sale vacía, y count=2 corta la lista');

        //─── e · Caché ───────────────────────────────────────────────────────────────────────────────────
        echoTerminal('[e] La caché por huella');
        $afterFirst = SiteRenderer::compilations();
        $renderer->renderPage('index');
        $check($afterFirst > $before && SiteRenderer::compilations() === $afterFirst, 'e1 sin cambios no recompila', "{$before} → {$afterFirst} → " . SiteRenderer::compilations());
        $write("{$viewRoot}/{$site}/pages/index.html", str_replace('Bienvenida ZZ', 'Bienvenida cambiada ZZ', $index));
        $changed = (new SiteRenderer($site, "{$viewRoot}/{$site}", $cache))->renderPage('index');
        $cached = glob("{$cache}/{$site}/page-index-*") ?: [];
        $check(SiteRenderer::compilations() === $afterFirst + 1 && str_contains($changed, 'Bienvenida cambiada ZZ') && count($cached) === 1, 'e2 con cambios recompila y deja solo la vista nueva', (string) count($cached));
        $write("{$viewRoot}/{$site}/pages/index.html", $index);
        $engineRenderer = new SiteRenderer($site, "{$viewRoot}/{$site}", $cache);
        $engineRenderer->renderPage('index');
        $fingerprintFor = fn (string $engine): string => (string) (new \ReflectionMethod(SiteRenderer::class, 'fingerprint'))->invoke($engineRenderer, $engine, Compiler::KIND_PAGE, 'index', (string) file_get_contents("{$viewRoot}/{$site}/pages/index.html"), $engineRenderer->pages(), $engineRenderer->parts());
        $currentBase = "{$cache}/{$site}/page-index-" . $fingerprintFor(PublicSite::ENGINE_VERSION);
        //Otro motor cualquiera, fabricado: la prueba no supone que ENGINE_VERSION sea un número.
        $oldEngine = PublicSite::ENGINE_VERSION . '-zz-viejo';
        $oldBase = "{$cache}/{$site}/page-index-" . $fingerprintFor($oldEngine);
        $modelled = is_file("{$currentBase}.json") && count(glob("{$cache}/{$site}/page-index-*") ?: []) === 1;
        $write("{$oldBase}.json", CompiledView::write(['MOTOR-VIEJO-ZZ'], '', []));
        $write("{$oldBase}.php", "<?php defined('BASEPATH') or die(); /* Vista compilada por PiecesPHP\\PublicSite {$oldEngine}: no se edita. */ ?>\nMOTOR-VIEJO-ZZ");
        $remove("{$currentBase}.json");
        $beforeEngine = SiteRenderer::compilations();
        $engineHtml = (new SiteRenderer($site, "{$viewRoot}/{$site}", $cache))->renderPage('index');
        $check($modelled && SiteRenderer::compilations() === $beforeEngine + 1 && !str_contains($engineHtml, 'MOTOR-VIEJO-ZZ') && str_contains($engineHtml, 'Bienvenida ZZ') && is_file("{$currentBase}.json") && !file_exists("{$oldBase}.php") && !file_exists("{$oldBase}.json"), "e3 DISCRIMINANTE: una vista compilada con otro motor ({$oldEngine}) no se sirve: se recompila al servir y la vieja se borra", (string) json_encode(['modelada' => $modelled, 'compilaciones' => SiteRenderer::compilations() - $beforeEngine, 'vieja' => str_contains($engineHtml, 'MOTOR-VIEJO-ZZ')]));

        //─── f · Marca desconocida y PHP del diseñador ───────────────────────────────────────────────────
        echoTerminal('[f] Marca desconocida y PHP del diseñador');
        $from = $logSince();
        $write("{$viewRoot}/{$site}/pages/zz-evil.html", "<!DOCTYPE html><html><head><title>e</title></head><body><p>A-ZZ<pcs-bogus x=\"1\">DENTRO-ZZ</pcs-bogus>B-ZZ</p><p><?php echo 'PWNED-' . (40 + 2); ?></p><a href=\"<?= 'X' . 'Y' ?>\">l</a><script language=\"php\">echo 'SCRIPT-' . 'PHP';</script></body></html>");
        $evil = (new SiteRenderer($site, "{$viewRoot}/{$site}", $cache))->renderPage('zz-evil');
        $logged = $logFrom($from);
        $check(str_contains($evil, 'A-ZZB-ZZ') && !str_contains($evil, 'DENTRO-ZZ') && !str_contains($evil, 'pcs-bogus'), 'f1 la marca desconocida se pinta vacía y la página sigue', substr($evil, 0, 300));
        $check(str_contains($logged, 'pcs-bogus') && str_contains($logged, $site), 'f2 y queda en el registro de errores');
        $check(!str_contains($evil, 'PWNED-42') && !str_contains($evil, 'href="XY"') && !str_contains($evil, 'SCRIPT-PHP') && str_contains($evil, "<?= 'X' . 'Y' ?>"), 'f3 el PHP del diseñador no se ejecuta: sale como texto', substr($evil, 0, 400));
        $compiledEvil = glob("{$cache}/{$site}/page-zz-evil-*") ?: [];
        $evilPieces = count($compiledEvil) === 1 ? (CompiledView::read($compiledEvil[0])['pieces'] ?? []) : [];
        $evilText = implode('', array_filter($evilPieces, is_string(...)));
        $evilOperations = CompiledView::describe(array_values(array_filter($evilPieces, is_array(...))));
        $check(str_contains($evilText, "<?= 'X' . 'Y' ?>") && str_contains($evilText, 'PWNED') && $evilOperations !== '' && !str_contains($evilOperations, "'X' . 'Y'") && !str_contains($evilOperations, 'PWNED'), 'f4 en la vista compilada, lo del diseñador es texto y nunca una operación', substr($evilOperations, 0, 300));
        $remove("{$viewRoot}/{$site}/pages/zz-evil.html");

        //─── g · Reglas ──────────────────────────────────────────────────────────────────────────────────
        echoTerminal('[g] Las reglas compartidas');
        $brandRule = MarkRules::rules()['marks']['pcs-image']['attributes']['brand']['values'] ?? null;
        $check($brandRule === MarkRegistry::brandNames(), 'g1 los brand de rules.json son las imágenes de marca del framework', (string) json_encode([$brandRule, MarkRegistry::brandNames()]));
        $rulesScript = DesignerKit::KIT_DIRECTORY . '/pcs/rules.js';
        $check(!is_file($rulesScript) || file_get_contents($rulesScript) === DesignerKit::rulesScript(), 'g2 pcs/rules.js del kit es el que se genera de rules.json');
        $check(MarkRules::attributeProblems('pcs-link', ['page' => 'a', 'class' => 'x', 'data-zz' => '1']) === [] && count(MarkRules::attributeProblems('pcs-link', ['page' => 'a', 'onclick' => 'x'])) === 1, 'g3 los atributos comunes valen; uno desconocido, no');

        //─── h · Exportación, zip y rastro ───────────────────────────────────────────────────────────────
        echoTerminal('[h] La exportación');
        $kit = "{$root}/kit";
        foreach (PublicSite::filesIn(DesignerKit::KIT_DIRECTORY . '/pcs') as $relative) {
            SiteImporter::copyFile(DesignerKit::KIT_DIRECTORY . "/pcs/{$relative}", "{$kit}/pcs/{$relative}");
        }
        foreach (['CHECK.html', 'GUIDE.html'] as $page) {
            $write("{$kit}/{$page}", "<!DOCTYPE html><title>{$page}</title>\n");
        }
        $write("{$kit}/AGENTS.md", "Marcador de AGENTS.md del diseñador.\n");
        $write("{$kit}/CLAUDE.md", "Lee AGENTS.md.\n");
        $write("{$kit}/skills/designer/SKILL.md", "---\nname: designer\n---\nMarcador.\n");
        $write("{$kit}/skills/adapt-design/SKILL.md", "---\nname: adapt-design\n---\nMarcador.\n");
        foreach (['design-explorer', 'design-adapter', 'design-reviewer'] as $agent) {
            $write("{$kit}/subagents/{$agent}.md", "Marcador de {$agent}.\n");
        }
        foreach (['site-census.mjs', 'site-compare.mjs'] as $tool) {
            $write("{$kit}/tools/{$tool}", "//Marcador de {$tool}\n");
        }
        $write("{$kit}/cursor-rules/designer.mdc", "---\ndescription: Trabajo sobre el sitio\nglobs:\nalwaysApply: true\n---\nMarcador.\n");
        $write("{$kit}/cursor-rules/adapt-design.mdc", "---\ndescription: Adaptar un diseño al formato\nglobs:\nalwaysApply: false\n---\nMarcador.\n");
        $write("{$kit}/settings-zz.json", "{}\n");
        $write("{$kit}/" . SiteExporter::PACKAGE_MAP, json_encode(['files' => ['.claude/settings.json' => 'settings-zz.json']]) ?: '');
        $check(SiteExporter::cursorRuleProblem("---\ndescription: x\nalwaysApply: true\n---\n", true) === null && SiteExporter::cursorRuleProblem("---\nalwaysApply: false\n---\n", false) !== null && SiteExporter::cursorRuleProblem('sin cabecera', true) !== null && SiteExporter::cursorRuleProblem("---\nfoo: 1\nalwaysApply: true\n---\n", true) !== null, 'h1 la cabecera de una regla de Cursor se comprueba');

        //La raíz del proyecto de la prueba: su files/design/PROJECT.md, sin tocar el del framework.
        $repo = "{$root}/repo";
        $projectText = "# Reglas del proyecto ZZ\n\nNo se toca AGENTS.md.\n\n## Censo funcional\n\nNada.\n\n## Pendientes conocidos\n\nNinguno.\n";
        $write("{$repo}/files/design/PROJECT.md", $projectText);
        $makeDirectory("{$root}/out");
        $out = "{$root}/out/{$site}";
        $export = (new SiteExporter($site, $out, true, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check($export['ok'], 'h2 se exporta', (string) json_encode($export, JSON_UNESCAPED_UNICODE));
        $expected = array_merge(['site/index.html', 'site/about.html', 'site/parts/menu.html', 'site/parts/parts.js', 'site/assets/css/site.css', 'site/data/zz-items.js', 'site/.pcs/pcs.js', 'site/.pcs/rules.js', 'site/.pcs/rules.json', 'CHECK.html', 'GUIDE.html', 'pcs.json', '.claude/settings.json'], array_keys(SiteExporter::PACKAGE_FILES));
        $missingFiles = array_values(array_filter($expected, fn (string $f): bool => !is_file("{$out}/{$f}") || is_link("{$out}/{$f}")));
        $check($missingFiles === [] && !file_exists("{$out}/START.html") && !file_exists("{$out}/site/pages") && !file_exists("{$out}/.claude/hooks") && !file_exists("{$out}/.cursor/hooks.json"), 'h3 la estructura del paquete: site/ con su lector oculto y el andamiaje del diseñador (los tres subagentes), copias y no enlaces, sin hooks', (string) json_encode($missingFiles));
        $exportManifest = json_decode((string) file_get_contents("{$out}/pcs.json"), true);
        $check(is_array($exportManifest) && isset($exportManifest['files']['site/index.html'], $exportManifest['protected']['site/.pcs/pcs.js'], $exportManifest['protected']['.claude/settings.json'], $exportManifest['protected']['AGENTS.md']) && !isset($exportManifest['files']['site/.pcs/pcs.js']) && !isset($exportManifest['files']['AGENTS.md']), 'h4 pcs.json: files cubre site/ sin .pcs/; protected, el lector y el andamiaje', (string) json_encode($exportManifest));
        $zipNames = [];
        $zip = new ZipArchive();
        if (is_string($export['zip']) && $zip->open($export['zip']) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $zipNames[] = (string) $zip->getNameIndex($i);
            }
            $zip->close();
        }
        $check($export['zip'] === "{$root}/out/{$site}-" . date('Y-m-d') . '.zip' && in_array("{$site}/.claude/skills/designer/SKILL.md", $zipNames, true) && in_array("{$site}/site/.pcs/pcs.js", $zipNames, true) && count($zipNames) === count(PublicSite::filesIn($out)), 'h5 el .zip junto al destino, con la misma estructura', (string) count($zipNames));
        $check(str_contains($export['trace'], '0 rastro(s)'), 'h6 la comprobación de rastro corrió y no encontró nada', $export['trace']);

        $write("{$kit}/GUIDE.html", "<!DOCTYPE html><title>Guía</title><p>Mira AHORA.md</p>\n");
        $write("{$staticsRoot}/{$site}/guardia.py", "#\n");
        $outBad = "{$root}/out/bad";
        $bad = (new SiteExporter($site, $outBad, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check(!$bad['ok'] && !file_exists($outBad) && (glob("{$root}/out/.bad.*") ?: []) === [] && str_contains($bad['trace'], 'GUIDE.html') && str_contains($bad['trace'], 'guardia.py'), 'h7 con un rastro de la metodología (en el kit o en el sitio), falla y no deja nada', $bad['trace']);
        $write("{$kit}/GUIDE.html", "<!DOCTYPE html><title>GUIDE.html</title>\n");
        $remove("{$staticsRoot}/{$site}/guardia.py");
        foreach (['h8' => '.agents/rules/zz.md', 'h9' => '.claude/hooks/zz.sh', 'h10' => '.claude/agents/otro.md', 'h11' => '.cursor/hooks.json'] as $label => $outside) {
            $write("{$kit}/" . SiteExporter::PACKAGE_MAP, json_encode(['files' => [$outside => 'settings-zz.json']]) ?: '');
            $bad = (new SiteExporter($site, $outBad, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
            $check(!$bad['ok'] && !file_exists($outBad) && str_contains((string) json_encode($bad['problems'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $outside), "{$label} {$outside}, fuera de la lista blanca, hace fallar la exportación", (string) json_encode($bad['problems'], JSON_UNESCAPED_UNICODE));
        }
        $write("{$kit}/" . SiteExporter::PACKAGE_MAP, json_encode(['files' => ['.claude/settings.json' => 'settings-zz.json']]) ?: '');
        $remove("{$kit}/subagents/design-adapter.md");
        $bad = (new SiteExporter($site, $outBad, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check(!$bad['ok'] && !file_exists($outBad) && str_contains((string) json_encode($bad['problems'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'subagents/design-adapter.md'), 'h12 sin uno de los tres subagentes en el kit, falla y dice cuál', (string) json_encode($bad['problems'], JSON_UNESCAPED_UNICODE));
        $write("{$kit}/subagents/design-adapter.md", "Marcador de design-adapter.\n");

        //─── i · Ida y vuelta ────────────────────────────────────────────────────────────────────────────
        echoTerminal('[i] Exportar e importar sin cambios deja el proyecto igual');
        $viewBefore = $treeHashes("{$viewRoot}/{$site}");
        $staticsBefore = $treeHashes("{$staticsRoot}/{$site}");
        $again = (new SiteImporter($out, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $check($again['ok'] && $treeHashes("{$viewRoot}/{$site}") === $viewBefore && $treeHashes("{$staticsRoot}/{$site}") === $staticsBefore, 'i1 mismas huellas en view/<sitio>/ y statics/<sitio>/', (string) json_encode($again['problems'], JSON_UNESCAPED_UNICODE));
        $check(is_string($again['backup']) && is_file("{$again['backup']}/view/pcs.json") && is_dir("{$again['backup']}/statics"), 'i2 lo anterior queda respaldado para volver');
        $check(!$hasAgentFile(array_keys($treeHashes("{$viewRoot}/{$site}"))) && !$hasAgentFile(array_keys($treeHashes("{$staticsRoot}/{$site}"))), 'i3 el andamiaje del diseñador no entra en el proyecto');

        //─── ex · El origen, el destino, DESIGN.md y PROJECT.md (ADR 0086/0087) ──────────────────────────────
        echoTerminal('[ex] Exportar desde una carpeta o del ejemplo, a files/design/, y las notas del diseño y del proyecto');
        $designText = "# Notas del diseño ZZ\nNombra AGENTS.md y CLAUDE.md sin ser rastro.\n\x00binario\xff\n";
        $write("{$viewRoot}/{$site}/DESIGN.md", $designText);
        $outK = "{$root}/out/k-{$site}";
        $exportK = (new SiteExporter($site, $outK, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $kManifest = json_decode((string) @file_get_contents("{$outK}/pcs.json"), true);
        $check($exportK['ok'] && @file_get_contents("{$outK}/DESIGN.md") === $designText && @file_get_contents("{$outK}/PROJECT.md") === $projectText, 'ex1 DESIGN.md y PROJECT.md en la raíz del paquete, byte a byte; DESIGN.md con «AGENTS.md» no hace caer el rastro', (string) json_encode([$exportK['problems'], $exportK['trace']], JSON_UNESCAPED_UNICODE));
        $check(is_array($kManifest) && isset($kManifest['protected']['PROJECT.md']) && !isset($kManifest['protected']['DESIGN.md']) && !isset($kManifest['files']['DESIGN.md']), 'ex2 PROJECT.md va en protected; DESIGN.md no', (string) json_encode($kManifest['protected'] ?? null));
        $remove("{$viewRoot}/{$site}/DESIGN.md");
        $importK = (new SiteImporter($outK, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $check($importK['ok'] && @file_get_contents("{$viewRoot}/{$site}/DESIGN.md") === $designText && !file_exists("{$viewRoot}/{$site}/PROJECT.md") && !file_exists("{$staticsRoot}/{$site}/PROJECT.md"), 'ex3 importar copia DESIGN.md byte a byte a view/<sitio>/; con PROJECT.md no falla y no lo copia', (string) json_encode($importK['problems'], JSON_UNESCAPED_UNICODE));
        $noDesign = "{$root}/k-sin-diseno";
        foreach (PublicSite::filesIn($outK) as $relativeFile) {
            if ($relativeFile !== 'DESIGN.md') {
                SiteImporter::copyFile("{$outK}/{$relativeFile}", "{$noDesign}/{$relativeFile}");
            }
        }
        $importNoDesign = (new SiteImporter($noDesign, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $noDesignWarning = array_values(array_filter($importNoDesign['problems'], fn (array $p): bool => $p['level'] === 'aviso' && $p['file'] === 'DESIGN.md'));
        $check($importNoDesign['ok'] && !file_exists("{$viewRoot}/{$site}/DESIGN.md") && is_string($importNoDesign['backup']) && @file_get_contents("{$importNoDesign['backup']}/view/DESIGN.md") === $designText && count($noDesignWarning) === 1 && str_contains($noDesignWarning[0]['message'], 'se quitó el anterior'), 'ex3b reimportar sin DESIGN.md quita el anterior (queda en el respaldo) y avisa', (string) json_encode($importNoDesign['problems'], JSON_UNESCAPED_UNICODE));
        $reimport = (new SiteImporter($outK, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $check($reimport['ok'] && @file_get_contents("{$viewRoot}/{$site}/DESIGN.md") === $designText, 'ex3c y con DESIGN.md vuelve');
        $outK2 = "{$root}/out/k2-{$site}";
        $exportK2 = (new SiteExporter($site, $outK2, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check($exportK2['ok'] && @file_get_contents("{$outK2}/DESIGN.md") === $designText, 'ex4 ida y vuelta: exportar, importar y exportar deja DESIGN.md igual byte a byte');

        //─── so · El diseñador devuelve solo site/ (H549 e) ─────────────────────────────────────────────────
        echoTerminal('[so] Importar solo site/: el contrato del sitio instalado');
        $onlySite = "{$root}/solo-site";
        foreach (PublicSite::filesIn("{$outK}/site") as $relativeFile) {
            if (!str_starts_with($relativeFile, '.pcs/') && !str_starts_with($relativeFile, 'data/')) {
                SiteImporter::copyFile("{$outK}/site/{$relativeFile}", "{$onlySite}/site/{$relativeFile}");
            }
        }
        $installedView = $treeHashes("{$viewRoot}/{$site}");
        $installedStatics = $treeHashes("{$staticsRoot}/{$site}");
        $importOnly = (new SiteImporter($onlySite, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $onlyWarnings = implode(' | ', array_map(fn (array $p): string => "{$p['file']} {$p['message']}", array_filter($importOnly['problems'], fn (array $p): bool => $p['level'] === 'aviso')));
        $check($importOnly['ok'] && $treeHashes("{$viewRoot}/{$site}") === $installedView && $treeHashes("{$staticsRoot}/{$site}") === $installedStatics && str_contains($onlyWarnings, 'pcs.json El paquete no trae pcs.json: se toma el del sitio instalado') && str_contains($onlyWarnings, 'DESIGN.md El paquete no trae DESIGN.md: se conserva el del sitio instalado'), 'so1 DISCRIMINANTE: solo site/ (sin pcs.json, .pcs/, data/ ni DESIGN.md) sobre un sitio instalado se importa con su manifiesto y su DESIGN.md, y lo avisa', (string) json_encode($importOnly['problems'], JSON_UNESCAPED_UNICODE));
        $newDesign = "# Notas nuevas del diseñador ZZ\n";
        $write("{$onlySite}/DESIGN.md", $newDesign);
        $importOnlyDesign = (new SiteImporter($onlySite, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $check($importOnlyDesign['ok'] && @file_get_contents("{$viewRoot}/{$site}/DESIGN.md") === $newDesign, 'so2 el DESIGN.md que viene junto a site/ se recoge', (string) json_encode($importOnlyDesign['problems'], JSON_UNESCAPED_UNICODE));
        $restored = (new SiteImporter($outK, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $check($restored['ok'] && $treeHashes("{$viewRoot}/{$site}") === $installedView, 'so3 el paquete entero, con el mismo contrato que el instalado, se importa');
        foreach (['so4' => ['name' => 'zz-otro-sitio'], 'so5' => ['formatVersion' => 0], 'so6' => 'dañado'] as $label => $change) {
            $manifestBytes = $change === 'dañado' ? '{"name":' : (string) json_encode(array_merge((array) json_decode((string) file_get_contents("{$outK}/pcs.json"), true), $change));
            $write("{$onlySite}/pcs.json", $manifestBytes);
            $sha1Before = sha1(implode(',', $treeHashes("{$viewRoot}/{$site}")) . implode(',', $treeHashes("{$staticsRoot}/{$site}")));
            $mismatch = (new SiteImporter($onlySite, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
            $mismatchText = (string) json_encode($mismatch['problems'], JSON_UNESCAPED_UNICODE);
            $expectedText = $change === 'dañado' ? 'está dañado' : 'cambia ' . array_key_first($change) . '. Es un cambio de contrato';
            $check(!$mismatch['ok'] && str_contains($mismatchText, $expectedText) && sha1(implode(',', $treeHashes("{$viewRoot}/{$site}")) . implode(',', $treeHashes("{$staticsRoot}/{$site}"))) === $sha1Before, "{$label} DISCRIMINANTE: un pcs.json " . ($change === 'dañado' ? 'dañado falla (no se toma el del instalado)' : 'con otro ' . array_key_first($change) . ' que el instalado falla') . ', lo dice y deja el sitio intacto (sha1)', $mismatchText);
        }
        $remove("{$onlySite}/pcs.json");
        $notInstalled = (new SiteImporter($onlySite, 'zz-sin-instalar', $viewRoot, $staticsRoot, $backupRoot))->import();
        $check(!$notInstalled['ok'] && !is_dir("{$viewRoot}/zz-sin-instalar") && !is_dir("{$staticsRoot}/zz-sin-instalar") && str_contains((string) json_encode($notInstalled['problems'], JSON_UNESCAPED_UNICODE), 'Falta el manifiesto pcs.json'), 'so7 solo site/ sin un sitio instalado de ese nombre falla como siempre y no crea nada', (string) json_encode($notInstalled['problems'], JSON_UNESCAPED_UNICODE));
        $current = MarkRules::formatVersion();
        $check(SiteImporter::contractDifferences(['name' => 'a', 'formatVersion' => $current, 'protected' => ['x' => '1', 'y' => '2']], ['name' => 'a', 'formatVersion' => $current, 'protected' => ['y' => '2', 'x' => '1']]) === [] && SiteImporter::contractDifferences(['name' => 'a', 'formatVersion' => $current, 'protected' => ['x' => '1']], ['name' => 'a', 'formatVersion' => $current, 'protected' => ['x' => '9']]) === ['protected'] && SiteImporter::contractDifferences(['name' => 'a', 'formatVersion' => $current, 'protected' => ['x' => '1']], ['name' => 'a', 'formatVersion' => $current]) === [] && SiteImporter::contractDifferences(['name' => 'a', 'formatVersion' => $current], ['name' => 'a', 'formatVersion' => $current - 1]) === [] && SiteImporter::contractDifferences(['name' => 'a', 'formatVersion' => $current - 1], ['name' => 'a', 'formatVersion' => $current - 2]) === ['formatVersion'], 'so8 protected se compara sin orden y solo si el instalado lo guarda; el formato vigente vale sobre un instalado anterior');
        $installedManifest = (array) json_decode((string) file_get_contents("{$viewRoot}/{$site}/pcs.json"), true);
        $write("{$viewRoot}/{$site}/pcs.json", (string) json_encode(array_merge($installedManifest, ['formatVersion' => $current - 1])));
        $write("{$onlySite}/pcs.json", (string) json_encode(array_merge((array) json_decode((string) file_get_contents("{$outK}/pcs.json"), true), ['formatVersion' => $current + 1])));
        $sha1Later = sha1(implode(',', $treeHashes("{$viewRoot}/{$site}")) . implode(',', $treeHashes("{$staticsRoot}/{$site}")));
        $later = (new SiteImporter($onlySite, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $check(!$later['ok'] && str_contains((string) json_encode($later['problems'], JSON_UNESCAPED_UNICODE), 'que este proyecto no conoce') && sha1(implode(',', $treeHashes("{$viewRoot}/{$site}")) . implode(',', $treeHashes("{$staticsRoot}/{$site}"))) === $sha1Later, 'so9 un pcs.json con un formatVersion posterior al vigente (' . ($current + 1) . ') falla, lo dice y deja el sitio intacto (sha1)', (string) json_encode($later['problems'], JSON_UNESCAPED_UNICODE));
        $write("{$onlySite}/pcs.json", (string) json_encode(array_merge((array) json_decode((string) file_get_contents("{$outK}/pcs.json"), true), ['formatVersion' => $current])));
        $currentFormat = (new SiteImporter($onlySite, $site, $viewRoot, $staticsRoot, $backupRoot))->import();
        $afterFormat = json_decode((string) file_get_contents("{$viewRoot}/{$site}/pcs.json"), true);
        $check($currentFormat['ok'] && is_array($afterFormat) && ($afterFormat['formatVersion'] ?? null) === $current, 'so10 DISCRIMINANTE: un pcs.json con el formatVersion vigente (' . $current . ') sobre un instalado con uno anterior (' . ($current - 1) . ') se importa y el instalado queda con el vigente', (string) json_encode([$currentFormat['problems'], $afterFormat['formatVersion'] ?? null], JSON_UNESCAPED_UNICODE));
        $remove("{$onlySite}/pcs.json");

        $outNo = "{$root}/out/k-sin-proyecto";
        $remove("{$repo}/files/design/PROJECT.md");
        $noProject = (new SiteExporter($site, $outNo, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check(!$noProject['ok'] && !file_exists($outNo) && (glob("{$root}/out/.k-sin-proyecto*") ?: []) === [] && str_contains((string) json_encode($noProject['problems'], JSON_UNESCAPED_UNICODE), 'PROJECT.md'), 'ex5 sin PROJECT.md falla y no deja nada', (string) json_encode($noProject['problems'], JSON_UNESCAPED_UNICODE));
        $write("{$repo}/files/design/PROJECT.md", "# Reglas\n\n## Pendientes\n\nNinguno.\n");
        $noPending = (new SiteExporter($site, $outNo, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check(!$noPending['ok'] && !file_exists($outNo) && (glob("{$root}/out/.k-sin-proyecto*") ?: []) === [] && str_contains((string) json_encode($noPending['problems'], JSON_UNESCAPED_UNICODE), 'Pendientes conocidos'), 'ex6 DISCRIMINANTE: sin la línea «## Pendientes conocidos» falla y no deja nada', (string) json_encode($noPending['problems'], JSON_UNESCAPED_UNICODE));
        foreach (['ex6b' => ["## 5. Pendientes conocidos", true], 'ex6c' => ["## 12 Pendientes conocidos\r", true], 'ex6d' => ["### Pendientes conocidos", false], 'ex6e' => ["# Pendientes conocidos", false], 'ex6f' => ["## 5. Pendientes conocidos y otros", false], 'ex6g' => ["## a. Pendientes conocidos", false]] as $label => [$heading, $passes]) {
            $write("{$repo}/files/design/PROJECT.md", "# Reglas\n\n## 4. Censo\n\nNada.\n\n{$heading}\n\nNinguno.\n");
            $outHeading = "{$root}/out/k-encabezado-{$label}";
            $headingExport = (new SiteExporter($site, $outHeading, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
            $check($headingExport['ok'] === $passes && is_dir($outHeading) === $passes, "{$label} PROJECT.md con «" . rtrim($heading, "\r") . '» ' . ($passes ? 'se exporta' : 'falla y no deja nada'), (string) json_encode($headingExport['problems'], JSON_UNESCAPED_UNICODE));
        }
        $outside = "{$root}/fuera-del-repo.md";
        $write($outside, $projectText);
        $farProject = (new SiteExporter($site, $outNo, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", projectFile: $outside, repositoryRoot: $repo))->export();
        $check(!$farProject['ok'] && !file_exists($outNo), 'ex7 un project-file fuera del repositorio no vale');
        $write("{$repo}/files/design/PROJECT.md", $projectText);

        $fromSite = 'zz-desde-carpeta';
        $outFrom = "{$root}/out/k-from";
        $fromExport = (new SiteExporter($fromSite, $outFrom, false, $kit, "{$viewRoot}/{$fromSite}", "{$staticsRoot}/{$fromSite}", from: $package, repositoryRoot: $repo))->export();
        $fromManifest = json_decode((string) @file_get_contents("{$outFrom}/pcs.json"), true);
        $check($fromExport['ok'] && !is_dir("{$viewRoot}/{$fromSite}") && @file_get_contents("{$outFrom}/site/index.html") === file_get_contents("{$package}/site/index.html") && is_file("{$outFrom}/site/assets/img/a.png") && ($fromManifest['name'] ?? null) === $fromSite, 'ex8 exportar from=<carpeta> sin sitio importado: el sitio de la carpeta, con el nombre pedido', (string) json_encode($fromExport['problems'], JSON_UNESCAPED_UNICODE));
        $both = (new SiteExporter($site, "{$root}/out/k-ambos", false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", from: $outK, repositoryRoot: $repo))->export();
        $check($both['ok'] && @file_get_contents("{$root}/out/k-ambos/site/index.html") === file_get_contents("{$outK}/site/index.html"), 'ex9 from= con el sitio importado se exporta si su pcs.json es el de ese sitio', (string) json_encode($both['problems'], JSON_UNESCAPED_UNICODE));
        $otherName = "{$root}/k-otro-nombre";
        foreach (PublicSite::filesIn($outK) as $relativeFile) {
            SiteImporter::copyFile("{$outK}/{$relativeFile}", "{$otherName}/{$relativeFile}");
        }
        $write("{$otherName}/pcs.json", json_encode(['name' => 'zz-otro'] + (array) $kManifest) ?: '');
        $wrongName = (new SiteExporter($site, "{$root}/out/k-otro", false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", from: $otherName, repositoryRoot: $repo))->export();
        $check(!$wrongName['ok'] && !file_exists("{$root}/out/k-otro") && str_contains((string) json_encode($wrongName['problems'], JSON_UNESCAPED_UNICODE), 'zz-otro'), 'ex9b y con el de otro sitio falla y no deja nada', (string) json_encode($wrongName['problems'], JSON_UNESCAPED_UNICODE));

        foreach (PublicSite::filesIn(DesignerKit::KIT_DIRECTORY . '/example') as $relative) {
            SiteImporter::copyFile(DesignerKit::KIT_DIRECTORY . "/example/{$relative}", "{$kit}/example/{$relative}");
        }
        $newSite = 'zz-nuevo';
        $outNew = "{$root}/out/k-nuevo";
        $newExport = (new SiteExporter($newSite, $outNew, false, $kit, "{$viewRoot}/{$newSite}", "{$staticsRoot}/{$newSite}", repositoryRoot: $repo))->export();
        $newManifest = json_decode((string) @file_get_contents("{$outNew}/pcs.json"), true);
        $check($newExport['ok'] && @file_get_contents("{$outNew}/site/index.html") === file_get_contents(DesignerKit::KIT_DIRECTORY . '/example/site/index.html') && ($newManifest['name'] ?? null) === $newSite, 'ex10 un site= no importado y sin from sale del ejemplo del kit, con ese nombre', (string) json_encode($newExport['problems'], JSON_UNESCAPED_UNICODE));

        $designOut = "{$repo}/files/design/adaptado";
        $toDesign = (new SiteExporter($site, $designOut, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $designTop = array_values(array_unique(array_map(fn (string $f): string => explode('/', $f)[0], PublicSite::filesIn($designOut))));
        sort($designTop);
        $check($toDesign['ok'] && $designTop === ['DESIGN.md', 'pcs.json', 'site'] && is_file("{$designOut}/site/index.html") && is_file("{$designOut}/site/.pcs/pcs.js"), 'ex11 a files/design/: solo site/ (con .pcs/), pcs.json y DESIGN.md; sin andamiaje, CHECK, GUIDE ni PROJECT.md', (string) json_encode([$designTop, $toDesign['problems']], JSON_UNESCAPED_UNICODE));
        $makeDirectory("{$repo}/otra");
        $inside = (new SiteExporter($site, "{$repo}/otra/paquete", false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check(!$inside['ok'] && !file_exists("{$repo}/otra/paquete") && str_contains((string) json_encode($inside['problems'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'files/design'), 'ex12 dentro del proyecto fuera de files/design/ falla y no deja nada', (string) json_encode($inside['problems'], JSON_UNESCAPED_UNICODE));

        $check(str_contains((string) ($newExport['origin'] ?? ''), 'ejemplo del kit') && str_contains((string) ($fromExport['origin'] ?? ''), $package), 'ex14 el resultado dice de qué origen salió (el ejemplo, la carpeta)', (string) json_encode([$newExport['origin'] ?? null, $fromExport['origin'] ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        //Las carpetas de origen que no valen y las guardas de enlaces (LEY 24: cada una, su caso).
        $badFrom = "{$root}/k-carpetas";
        foreach (PublicSite::filesIn($package) as $relative) {
            SiteImporter::copyFile("{$package}/{$relative}", "{$badFrom}/rota/{$relative}");
            SiteImporter::copyFile("{$package}/{$relative}", "{$badFrom}/con-aviso/{$relative}");
        }
        $write("{$badFrom}/rota/site/assets/x.php", "<?php\n");
        $rota = (new SiteExporter('zz-rota', "{$root}/out/k-rota", false, $kit, "{$viewRoot}/zz-rota", "{$staticsRoot}/zz-rota", from: "{$badFrom}/rota", repositoryRoot: $repo))->export();
        $check(!$rota['ok'] && !file_exists("{$root}/out/k-rota") && str_contains((string) json_encode($rota['problems'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'x.php'), 'ex15 from= con una carpeta que no pasaría la importación falla, con sus problemas, y no deja nada', (string) json_encode($rota['problems'], JSON_UNESCAPED_UNICODE));
        $write("{$badFrom}/con-aviso/site/notas.txt", "nota\n");
        $conAviso = (new SiteExporter('zz-con-aviso', "{$root}/out/k-con-aviso", false, $kit, "{$viewRoot}/zz-con-aviso", "{$staticsRoot}/zz-con-aviso", from: "{$badFrom}/con-aviso", repositoryRoot: $repo))->export();
        $check($conAviso['ok'] && !file_exists("{$root}/out/k-con-aviso/site/notas.txt") && str_contains((string) json_encode($conAviso['problems'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'notas.txt'), 'ex16 from=: lo que no se importa tampoco viaja, y se dice con su aviso', (string) json_encode($conAviso['problems'], JSON_UNESCAPED_UNICODE));
        $makeDirectory("{$badFrom}/sin-manifiesto/site");
        $sinManifiesto = (new SiteExporter('zz-sin', "{$root}/out/k-sin", false, $kit, "{$viewRoot}/zz-sin", "{$staticsRoot}/zz-sin", from: "{$badFrom}/sin-manifiesto", repositoryRoot: $repo))->export();
        $check(!$sinManifiesto['ok'] && !file_exists("{$root}/out/k-sin"), 'ex17 from= con una carpeta sin pcs.json falla');
        $zipDesign = (new SiteExporter($site, "{$repo}/files/design/con-zip", true, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check(!$zipDesign['ok'] && !file_exists("{$repo}/files/design/con-zip") && (glob("{$repo}/files/design/*.zip") ?: []) === [], 'ex18 zip=yes dentro de files/design/ falla y no deja nada');
        $relative = substr("{$repo}/files/design/relativo", strlen("{$repo}/"));
        $toRelative = (new SiteExporter($site, $relative, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check($toRelative['ok'] && is_file("{$repo}/files/design/relativo/pcs.json"), 'ex19 un destino relativo se resuelve contra la raíz del repositorio (files/design/relativo)', (string) json_encode($toRelative['problems'], JSON_UNESCAPED_UNICODE));

        //Los enlaces: DESIGN.md (al exportar y al importar), PROJECT.md, el destino, site/ y files/design.
        $secret = "{$root}/secreto.md";
        $write($secret, "## Pendientes conocidos\nSECRETO-ZZ\n");
        $remove("{$viewRoot}/{$site}/DESIGN.md");
        $symlinksOk = symlink($secret, "{$viewRoot}/{$site}/DESIGN.md");
        $linkDesign = (new SiteExporter($site, "{$root}/out/k-enlace", false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check($symlinksOk && !$linkDesign['ok'] && !file_exists("{$root}/out/k-enlace"), 'ex20 un DESIGN.md enlazado en el sitio importado no se exporta');
        $remove("{$viewRoot}/{$site}/DESIGN.md");
        $write("{$viewRoot}/{$site}/DESIGN.md", $designText);
        $linkImport = "{$badFrom}/enlace-diseno";
        foreach (PublicSite::filesIn($package) as $relativeFile) {
            SiteImporter::copyFile("{$package}/{$relativeFile}", "{$linkImport}/{$relativeFile}");
        }
        $symlinksOk = symlink($secret, "{$linkImport}/DESIGN.md") && $symlinksOk;
        $check(str_contains((string) json_encode((new SiteImporter($linkImport, 'zz-enlace', $viewRoot, $staticsRoot, $backupRoot))->check(), JSON_UNESCAPED_UNICODE), 'DESIGN.md'), 'ex21 importar con un DESIGN.md enlazado es error');
        $remove("{$repo}/files/design/PROJECT.md");
        $symlinksOk = symlink("{$repo}/files/design/real-project.md", "{$repo}/files/design/PROJECT.md") && $symlinksOk;
        $write("{$repo}/files/design/real-project.md", $projectText);
        $linkProject = (new SiteExporter($site, "{$root}/out/k-enlace", false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check(!$linkProject['ok'] && !file_exists("{$root}/out/k-enlace"), 'ex22 un PROJECT.md enlazado no vale (aunque apunte dentro del repositorio)');
        $remove("{$repo}/files/design/PROJECT.md");
        $remove("{$repo}/files/design/real-project.md");
        $write("{$repo}/files/design/PROJECT.md", $projectText);
        $symlinksOk = symlink("{$root}/out/no-existe", "{$root}/out/k-destino-enlace") && $symlinksOk;
        $linkDestination = (new SiteExporter($site, "{$root}/out/k-destino-enlace", false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check(!$linkDestination['ok'] && !file_exists("{$root}/out/no-existe"), 'ex23 un destino que es un enlace (aunque cuelgue) no se usa');
        $linkSite = "{$badFrom}/enlace-site";
        $makeDirectory($linkSite);
        $symlinksOk = symlink("{$package}/site", "{$linkSite}/site") && $symlinksOk;
        SiteImporter::copyFile("{$package}/pcs.json", "{$linkSite}/pcs.json");
        $check(str_contains((string) json_encode((new SiteImporter($linkSite, 'zz-enlace-site', $viewRoot, $staticsRoot, $backupRoot))->check(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'site/'), 'ex24 un site/ enlazado es error: leería (y serviría) otra carpeta');
        $repoLink = "{$root}/repo-enlazado";
        $makeDirectory("{$repoLink}/files");
        $makeDirectory("{$repoLink}/otra");
        $write("{$repoLink}/otra/PROJECT.md", $projectText);
        $symlinksOk = symlink("{$repoLink}/otra", "{$repoLink}/files/design") && $symlinksOk;
        $linkedDesign = (new SiteExporter($site, "{$repoLink}/files/design/adaptado", false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repoLink))->export();
        $check($symlinksOk && !$linkedDesign['ok'] && !file_exists("{$repoLink}/otra/adaptado"), 'ex25 un files/design que es un enlace a otra carpeta no cuenta como files/design/', (string) json_encode($linkedDesign['problems'], JSON_UNESCAPED_UNICODE));

        //La importación avisa de las URL ajenas, de la ruta local disfrazada y de los bloques copiados (como CHECK).
        $lintFolder = "{$root}/k-lint";
        foreach (PublicSite::filesIn($package) as $relativeFile) {
            SiteImporter::copyFile("{$package}/{$relativeFile}", "{$lintFolder}/{$relativeFile}");
        }
        $lintHead = "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script></head>\n<body>\n";
        $write("{$lintFolder}/site/urls.html", $lintHead . "<script src=\"https://cdn.ajeno-zz.com/x.js\"></script>\n<img src=\"https://cdn.ajeno-zz.com/img/a.png\" alt=\"\">\n<link rel=\"stylesheet\" href=\"https://fonts.googleapis.com/css2?family=X\">\n</body>\n</html>\n");
        $lintBlock = '<section class="zz-bloque"><h2>Bloque</h2><p>' . str_repeat('Texto que se repite en las páginas sin ser una parte. ', 8) . '</p></section>';
        foreach (['b1', 'b2', 'b3'] as $lintPage) {
            $write("{$lintFolder}/site/{$lintPage}.html", $lintHead . $lintBlock . "\n</body>\n</html>\n");
        }
        $lintChecks = (new SiteImporter($lintFolder, 'zz-lint', $viewRoot, $staticsRoot, $backupRoot))->check();
        $lintFind = function (string $file, int $line, string $text) use ($lintChecks): bool {
            foreach ($lintChecks as $p) {
                if ($p['level'] === 'aviso' && $p['file'] === $file && $p['line'] === $line && str_contains($p['message'], $text)) {
                    return true;
                }
            }
            return false;
        };
        $lintErrors = array_values(array_filter($lintChecks, fn (array $p): bool => $p['level'] === 'error'));
        //La ruta local disfrazada exacta es error, como en CHECK (ADR 0099 §4): la única de este paquete.
        $disguised = array_values(array_filter($lintErrors, fn (array $p): bool => $p['file'] === 'site/urls.html' && $p['line'] === 6 && str_contains($p['message'], 'ruta local disfrazada')));
        $check(count($lintErrors) === 1 && count($disguised) === 1 && $lintFind('site/urls.html', 5, 'cdn.ajeno-zz.com') && !$lintFind('site/urls.html', 7, 'no conoce'), 'ex26 importar: una URL absoluta a un servicio fuera de knownHosts es aviso (no error); fonts.googleapis.com, nada; el único error, la ruta disfrazada', (string) json_encode($lintChecks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $check(count($disguised) === 1, 'ex27 importar: la ruta local disfrazada (a.png está en el paquete) es error, como en CHECK');
        $check($lintFind('site/b1.html', 5, 'parece una parte') && !$lintFind('site/b2.html', 5, 'parece una parte'), 'ex28 importar: un bloque largo idéntico en 3 páginas avisa una vez, en la primera');

        $exampleHashes = [];
        foreach (PublicSite::filesIn(DesignerKit::KIT_DIRECTORY . '/example/site') as $relative) {
            $exampleHashes[$relative] = (string) hash_file('sha256', DesignerKit::KIT_DIRECTORY . "/example/site/{$relative}");
        }
        $check(@file_get_contents(DesignerKit::KIT_DIRECTORY . '/example/pcs.json') === DesignerKit::manifest('example', $exampleHashes, []), 'ex13 el pcs.json del ejemplo del kit es el que escribe DesignerKit::manifest para su site/, con protected vacío: no lleva lector ni andamiaje (si cambia el ejemplo, se regenera)');

        //La importación lee folder= relativo desde la raíz, como la exportación; el aviso de estimados cambia de versión.
        $check(\Terminal\Tasks\PublicSiteImportTask::resolveFolder('files/design/adaptado', '/r') === '/r/files/design/adaptado' && \Terminal\Tasks\PublicSiteImportTask::resolveFolder('/abs/x', '/r') === '/abs/x', 'ex29 folder= relativo se resuelve contra la raíz del repositorio; absoluto, tal cual');
        if (!\Publications\PublicationsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m ex30: esta instalación tiene Publicaciones apagado (PublicationsRoutes::ENABLE); el ejemplo del kit pide el recurso publications.");
        } elseif ($contactStandIn) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m ex30: esta instalación tiene el contacto apagado (PUBLIC_AREA_CONTACT_FORMS) y la orden real, en su propio proceso, no ve la acción contact de prueba que pide el ejemplo del kit.");
        } else {
            $relativeRun = [];
            $relativeCode = 1;
            //El proceso aparte arranca con el contrato del proyecto, que el ejemplo del kit no cumple (H716): contract=no lo aísla.
            //RETORNO-IGNORADO: la salida llega por $relativeRun y lo que decide es $relativeCode.
            exec('cd ' . escapeshellarg(dirname(rtrim(basepath(), '/'))) . ' && bin/cli public-site-import folder=src/app/classes/PiecesPHP/PublicSite/kit/example site=zz-relativa check=yes contract=no 2>&1', $relativeRun, $relativeCode);
            $relativeText = implode("\n", $relativeRun);
            $check($relativeCode === 0 && !str_contains($relativeText, 'No encuentro la carpeta site/') && str_contains($relativeText, 'Comprobado SIN el contrato del proyecto (contract=no): sin errores.') && !is_dir(basepath('app/view/zz-relativa')), 'ex30 la orden real, con folder= relativo, check=yes y contract=no, encuentra el paquete, dice que comprobó sin el contrato y no escribe nada', mb_substr($relativeText, -400));
            $placeRun = [];
            $placeCode = 0;
            //RETORNO-IGNORADO: la salida llega por $placeRun y lo que decide es $placeCode.
            exec('cd ' . escapeshellarg(dirname(rtrim(basepath(), '/'))) . ' && bin/cli public-site-import folder=src/app/classes/PiecesPHP/PublicSite/kit/example site=zz-relativa contract=no 2>&1', $placeRun, $placeCode);
            $placeText = implode("\n", $placeRun);
            $check($placeCode === 1 && str_contains($placeText, 'contract=no solo vale con check=yes') && !is_dir(basepath('app/view/zz-relativa')) && !is_dir(basepath('statics/zz-relativa')), 'ex30b DISCRIMINANTE: contract=no sin check=yes se rechaza y no coloca nada (un sitio se coloca siempre con el contrato del proyecto)', mb_substr($placeText, -400));
        }
        $v1 = \PiecesPHP\SystemStatus\SystemStatusRoutes::estimatedNagVersion(['b', 'a']);
        $check($v1 === \PiecesPHP\SystemStatus\SystemStatusRoutes::estimatedNagVersion(['a', 'b']) && $v1 !== \PiecesPHP\SystemStatus\SystemStatusRoutes::estimatedNagVersion(['a']) && preg_match('/^[0-9a-f]{12}$/', $v1) === 1, 'ex31 la versión del aviso de datos estimados no depende del orden y cambia con un recurso nuevo');

        //─── j · Los hallazgos de la auditoría ───────────────────────────────────────────────────────────
        echoTerminal('[j] Lo que encontró la auditoría');
        $rejected = ["java\tscript:zz(1)", "java\nscript:zz(1)", "\x01javascript:zz(1)", 'JAVASCRIPT:zz(1)', 'data:text/html,zz', ' vbscript:zz'];
        $allowed = ['https://example.org/a', 'http://a', '/a', './a', '../a', '#a', '?a=1', 'pagina.html', 'a/b:c'];
        $badPass = array_values(array_filter($rejected, fn (string $u): bool => MarkRegistry::safeUrl($u) !== ''));
        $goodFail = array_values(array_filter($allowed, fn (string $u): bool => MarkRegistry::safeUrl($u) === ''));
        $check($badPass === [] && $goodFail === [], 'M1 el filtro de URL es una lista blanca: tab, salto o C0 inicial no cuelan un esquema', (string) json_encode([$badPass, $goodFail]));
        $mailTel = ['mailto:a@b.co' => 'mailto:a@b.co', 'tel:+573001234567' => 'tel:+573001234567', 'MAILTO:A@B.CO' => 'MAILTO:A@B.CO', "mail\tto:a@b.co" => 'mailto:a@b.co', "\x01tel:1" => 'tel:1', 'mailtox:a@b.co' => '', 'tele:1' => '', 'javascript:zz(1)' => ''];
        $mailTelGot = array_map(fn (string $u): string => MarkRegistry::safeUrl($u), array_combine(array_keys($mailTel), array_keys($mailTel)));
        $check($mailTelGot === $mailTel, 'M1b mailto: y tel: pasan, normalizados como el resto; un esquema parecido o javascript:, no', (string) json_encode($mailTelGot));

        $rulesFile = json_decode((string) file_get_contents(MarkRules::RULES_FILE), true);
        $declared = $rulesFile['marks']['pcs-list']['attributes']['count']['default'] ?? null;
        ResourceRegistry::register(new ResourceContract('zz-many', [
            'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'x'],
        ], fn (int $count): array => array_fill(0, 100, ['title' => 'fila-zz'])));
        $painted = substr_count(MarkRegistry::render('pcs-list', ['resource' => 'zz-many'], '<i>{{title}}</i>', new \PiecesPHP\PublicSite\MarkContext($site, 'index')), '<i>fila-zz</i>');
        $check(is_int($declared) && MarkRules::defaultListCount() === $declared && $painted === $declared, 'M1c sin count, pcs-list pinta el «default» de count de rules.json (el mismo que la vista previa)', "rules.json: {$declared}; pintadas: {$painted}");

        ResourceRegistry::register(new ResourceContract('zz-href', [
            'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'x'],
        ], fn (int $count): array => [['title' => "java\tscript:zz(3)"], ['title' => '/ok-zz']]));
        $compiler = new Compiler($site, ['index'], []);
        $unsafe = [];
        foreach (['onclick="f(\'{{title}}\')"' => 'on*', 'style="color:{{title}}"' => 'style'] as $attribute => $label) {
            $result = $compiler->compile("<!DOCTYPE html><html><head><title>t</title></head><body><pcs-list resource=\"zz-href\"><template><a {$attribute}>x</a></template></pcs-list></body></html>", Compiler::KIND_PAGE, 'index');
            $unsafe[$label] = $result['problems'] !== [] && !str_contains(CompiledView::describe($result['pieces']), 'zz-href');
        }
        $result = $compiler->compile('<!DOCTYPE html><html><head><title>t</title></head><body><pcs-list resource="zz-href"><template><script>var a = "{{title}}";</script></template></pcs-list></body></html>', Compiler::KIND_PAGE, 'index');
        $unsafe['script'] = $result['problems'] !== [] && !str_contains(CompiledView::describe($result['pieces']), 'zz-href');
        $check(!in_array(false, $unsafe, true), 'M2a {{campo}} en on*, style o <script>: error de comprobación y la marca no se pinta', (string) json_encode($unsafe));
        $write("{$viewRoot}/{$site}/pages/zz-href.html", '<!DOCTYPE html><html><head><title>h</title></head><body><pcs-list resource="zz-href"><template><a class="zz-h" href="{{title}}">{{title}}</a></template></pcs-list></body></html>');
        $hrefHtml = (new SiteRenderer($site, "{$viewRoot}/{$site}", $cache))->renderPage('zz-href');
        $check(str_contains($hrefHtml, '<a class="zz-h" href="">') && str_contains($hrefHtml, '<a class="zz-h" href="/ok-zz">') && !str_contains($hrefHtml, 'href="java'), 'M2b en href, un campo de texto pasa por el filtro de URL', substr((string) strstr($hrefHtml, '<a class="zz-h"'), 0, 200));
        $remove("{$viewRoot}/{$site}/pages/zz-href.html");

        //─── El <base> del framework y las anclas: una página interior carga sus estáticos ───────────────────
        $baseCompiled = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head>\n<meta charset=\"utf-8\"><title>t</title></head><body>x</body></html>", Compiler::KIND_PAGE, 'index');
        $partCompiled = (new Compiler($site, ['index'], []))->compile('<p>x</p>', Compiler::KIND_PART, 'zz-p');
        $check(str_contains(CompiledView::describe($baseCompiled['pieces']), '<head><base href="«base»">') && !str_contains(CompiledView::describe($partCompiled['pieces']), '<base'), 'N1 la página compilada lleva <base href="baseurl()"> como primer hijo de <head>; una parte, no');
        $write("{$viewRoot}/{$site}/parts/zz-anchor.html", '<p><a class="zz-up" href="#arriba">arriba</a></p>');
        $write("{$viewRoot}/{$site}/pages/contact.html", '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Interior ZZ</title><link rel="stylesheet" href="assets/css/site.css"></head><body><a class="zz-down" href="#abajo">abajo</a><a class="zz-same" href="#">misma</a><pcs-part name="zz-anchor"></pcs-part><pcs-form action="contact"><input name="name"></pcs-form><script src="assets/js/app.js"></script></body></html>');
        $interiorRenderer = new SiteRenderer($site, "{$viewRoot}/{$site}", $cache);
        $interiorInfo = $interiorRenderer->pageInfo('contact');
        $savedAssets = [get_config('global_assets'), get_config('custom_assets')];
        set_global_assets([], 'css');
        set_custom_assets($interiorInfo['css'] ?? [], 'css');
        set_custom_assets($interiorInfo['js'] ?? [], 'js');
        $interior = $interiorRenderer->renderPage('contact');
        set_config('global_assets', $savedAssets[0]);
        set_config('custom_assets', $savedAssets[1]);
        if ($contactStandIn) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m N2: esta instalación tiene el contacto apagado (PUBLIC_AREA_CONTACT_FORMS) y la página contact no tiene ruta.");
        } else {
            $pageUrl = escape_html(PublicSite::pageURL('contact'));
            $check($pageUrl !== '' && str_contains($interior, "class=\"zz-down\" href=\"{$pageUrl}#abajo\"") && str_contains($interior, "class=\"zz-same\" href=\"{$pageUrl}#\"") && str_contains($interior, "class=\"zz-up\" href=\"{$pageUrl}#arriba\""), 'N2 «#x» y «#», también en una parte, van a la URL de la página que se pinta', substr((string) strstr($interior, 'zz-down'), 0, 160));
        }
        //Cada estático se resuelve como el navegador, contra el <base> o, sin él, contra la URL de la página interior.
        $baseHref = preg_match('/<base href="([^"]*)"/', $interior, $match) === 1 ? html_entity_decode($match[1]) : PublicSite::pageURL('contact');
        //RETORNO-IGNORADO: sin coincidencias, N3 cae porque no encuentra los estáticos que espera.
        preg_match_all('/<link\b[^>]*\brel=["\']stylesheet["\'][^>]*\bhref=["\']([^"\']+)|<script\b[^>]*\bsrc=["\']([^"\']+)/', $interior, $assetMatches, PREG_SET_ORDER);
        $resolved = ['ok' => [], 'missing' => []];
        foreach ($assetMatches as $assetMatch) {
            $url = html_entity_decode(($assetMatch[2] ?? '') !== '' ? $assetMatch[2] : ($assetMatch[1] ?? ''));
            $url = (string) strtok($url, '?#');
            $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $baseHref);
            $absolute = preg_match('#^https?://#', $url) === 1 ? $url : (str_starts_with($url, '/') ? $origin . $url : (string) preg_replace('#[^/]*$#', '', $baseHref) . $url);
            $relative = str_starts_with($absolute, baseurl()) ? substr($absolute, strlen(baseurl())) : null;
            $file = $relative === null ? null : (str_starts_with($relative, "statics/{$site}/") ? "{$staticsRoot}/{$site}/" . substr($relative, strlen("statics/{$site}/")) : basepath($relative));
            $resolved[$file !== null && is_file($file) ? 'ok' : 'missing'][] = $absolute;
        }
        $wanted = ['statics/css/contact-notices.css', "statics/{$site}/css/site.css", "statics/{$site}/js/app.js", 'statics/js/contact-form.js'];
        $found = array_filter($wanted, fn (string $asset): bool => in_array(baseurl($asset), $resolved['ok'], true));
        $check($resolved['missing'] === [] && count($found) === count($wanted), 'N3 en una página interior, cada <link rel=stylesheet> y <script src> (del diseñador y del formulario) se resuelve contra el <base> a un archivo que existe', (string) json_encode($resolved, JSON_UNESCAPED_SLASHES));
        $remove("{$viewRoot}/{$site}/pages/contact.html");
        $remove("{$viewRoot}/{$site}/parts/zz-anchor.html");

        $long = "<!DOCTYPE html><html><head><title>t</title><pcs-meta" . str_repeat(' ', 300000) . "</head><body><p>LARGO-ZZ</p></body></html>";
        $started = microtime(true);
        $result = (new Compiler($site, ['index'], []))->compile($long, Compiler::KIND_PAGE, 'index');
        $elapsed = microtime(true) - $started;
        $check($elapsed < 3 && str_contains(CompiledView::describe($result['pieces']), 'LARGO-ZZ'), 'B1 «<pcs-meta» con 300.000 espacios no se atasca ni vacía la página', sprintf('%.2f s', $elapsed));

        $split = PublicSite::registrablePages(['about', 'zz-free', 'index', 'admin'], '/admin', PublicSite::takenPaths());
        $check($split['pages'] === ['zz-free'] && ($split['skipped']['about'] ?? null) === 'admin-about-framework', 'B2 una página cuya dirección ya es de otra ruta se salta (y se anota) en vez de tumbar el enrutador', (string) json_encode($split));

        $write("{$root}/secret-zz.txt", "secreto\n");
        $outMap = "{$root}/out/map";
        $mapCases = [
            'destino site/..' => ['site/../../escape-zz.txt' => 'settings-zz.json'],
            'origen fuera del kit' => ['.claude/settings.json' => '../secret-zz.txt'],
            'destino absoluto' => ['/tmp/escape-zz.txt' => 'settings-zz.json'],
            'barra invertida' => ['.claude\\settings.json' => 'settings-zz.json'],
        ];
        $mapResults = [];
        foreach ($mapCases as $label => $map) {
            $write("{$kit}/" . SiteExporter::PACKAGE_MAP, json_encode(['files' => $map]) ?: '');
            $mapExport = (new SiteExporter($site, $outMap, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
            $mapResults[$label] = !$mapExport['ok'] && !file_exists($outMap) && str_contains((string) json_encode($mapExport['problems'], JSON_UNESCAPED_UNICODE), 'rutas que no valen');
        }
        $write("{$kit}/" . SiteExporter::PACKAGE_MAP, json_encode(['files' => ['.claude/settings.json' => 'settings-zz.json']]) ?: '');
        $mapOk = (new SiteExporter($site, $outMap, false, $kit, "{$viewRoot}/{$site}", "{$staticsRoot}/{$site}", repositoryRoot: $repo))->export();
        $check($mapOk['ok'], 'B3b con el mapa sano, el mismo kit sí exporta (el rechazo de arriba es por las rutas)', (string) json_encode($mapOk['problems'], JSON_UNESCAPED_UNICODE));
        $check(!in_array(false, $mapResults, true) && !file_exists("{$root}/out/escape-zz.txt") && !file_exists("{$root}/escape-zz.txt"), 'B3 el mapa del kit no escribe fuera del paquete ni copia de fuera del kit', (string) json_encode($mapResults));

        $sneaky = "{$root}/sneaky";
        $write("{$sneaky}/site/index.html", '<!DOCTYPE html><html><head><title>s</title></head><body>s</body></html>');
        $write("{$sneaky}/site/assets/shell.php.jpg", 'x');
        $write("{$sneaky}/site/assets/page.shtml", 'x');
        $write("{$sneaky}/pcs.json", '{"name":"zz-sneaky","formatVersion":1,"files":{}}');
        $sneakyProblems = (string) json_encode((new SiteImporter($sneaky, 'zz-sneaky', $viewRoot, $staticsRoot, $backupRoot))->check(), JSON_UNESCAPED_SLASHES);
        $check(str_contains($sneakyProblems, 'shell.php.jpg') && str_contains($sneakyProblems, 'page.shtml'), 'B5 un .php en mitad del nombre (shell.php.jpg) o un .shtml no se importan', $sneakyProblems);

        $check(!PublicSite::isValidName("about\n") && PublicSite::isValidName('about') && MarkRules::attributeProblems('pcs-part', ['name' => "menu\n"]) !== [], 'B6 un salto de línea final no vale como nombre');

        $cycle = "{$root}/cycle";
        $write("{$cycle}/site/index.html", '<!DOCTYPE html><html><head><title>c</title></head><body><pcs-part name="a"></pcs-part></body></html>');
        $write("{$cycle}/site/parts/a.html", '<pcs-part name="b"></pcs-part>');
        $write("{$cycle}/site/parts/b.html", '<pcs-part name="a"></pcs-part>');
        $write("{$cycle}/pcs.json", '{"name":"zz-cycle","formatVersion":1,"files":{}}');
        $cycleProblems = (string) json_encode((new SiteImporter($cycle, 'zz-cycle', $viewRoot, $staticsRoot, $backupRoot))->check(), JSON_UNESCAPED_UNICODE);
        $check(str_contains($cycleProblems, 'a → b → a'), 'B7 las partes que se incluyen en círculo son un error de importación', $cycleProblems);

        $check(MarkRegistry::passThroughAttributes(['onclick' => 'x', 'OnLoad' => 'y', 'class' => 'c'], []) === ' class="c"', 'I3 los on* nunca pasan a lo que pinta una marca');
        $check(str_contains((string) json_encode((new SiteImporter($package, 'backups', $viewRoot, $staticsRoot, $backupRoot))->check(), JSON_UNESCAPED_UNICODE), 'no vale'), 'I8 «backups» no vale como nombre de sitio');
        echoTerminal(' ');

        //─── k · Anclas, página actual, atributos de imagen, sin datos estructurados, <base> y registros ────
        echoTerminal('[k] Lo que el diseñador necesita de un tema real');
        $marksSite = 'zz-marks';
        $marksPackage = "{$root}/marks";
        $write("{$marksPackage}/site/index.html", "<!DOCTYPE html><html><head><title>i</title><pcs-meta structured-data=\"off\"></pcs-meta></head><body><pcs-part name=\"nav\"></pcs-part><pcs-image brand=\"logo\" width=\"120\" height=\"40\" loading=\"lazy\" decoding=\"async\" sizes=\"(max-width: 600px) 100vw, 50vw\" alt=\"L\"></pcs-image></body></html>");
        $write("{$marksPackage}/site/contact.html", '<!DOCTYPE html><html><head><title>c</title><pcs-meta></pcs-meta></head><body><pcs-part name="nav"></pcs-part></body></html>');
        $write("{$marksPackage}/site/parts/nav.html", '<nav><pcs-link page="index" anchor="team" class="nav" current-class="w--current is-on">I</pcs-link><pcs-link page="contact" current-class="w--current">C</pcs-link></nav>');
        $write("{$marksPackage}/pcs.json", '{"name":"zz-marks","formatVersion":1,"files":{}}');
        $marksImport = (new SiteImporter($marksPackage, $marksSite, $viewRoot, $staticsRoot, $backupRoot))->import();
        $marksRenderer = new SiteRenderer($marksSite, "{$viewRoot}/{$marksSite}", "{$root}/cache-marks");
        $marksIndex = $marksRenderer->renderPage('index');
        $marksContact = $marksRenderer->renderPage('contact');
        $indexUrl = escape_html(PublicSite::pageURL('index'));
        $contactUrl = escape_html(PublicSite::pageURL('contact'));
        $check($marksImport['ok'] && str_contains($marksIndex, 'href="' . $indexUrl . '#team"'), 'k1 pcs-link anchor: la URL de la página y «#sección»', (string) json_encode($marksImport['problems'], JSON_UNESCAPED_UNICODE) . ' ' . substr((string) strstr($marksIndex, '<nav'), 0, 300));
        $check(str_contains($marksIndex, 'href="' . $indexUrl . '#team" class="nav w--current is-on" aria-current="page">I</a>') && str_contains($marksIndex, 'href="' . $contactUrl . '">C</a>'), 'k2 la página que se pinta, desde una parte: current-class se suma a su class con aria-current; las otras, sin nada', substr((string) strstr($marksIndex, '<nav'), 0, 300));
        $check(str_contains($marksContact, 'href="' . $contactUrl . '" class="w--current" aria-current="page">C</a>') && !str_contains($marksContact, 'is-on'), 'k3 en otra página, la actual es la otra', substr((string) strstr($marksContact, '<nav'), 0, 300));
        $check(preg_match('/<img width="120" height="40" loading="lazy" decoding="async" sizes="\(max-width: 600px\) 100vw, 50vw" class="[^"]*" src="[^"]+" alt="L">/', $marksIndex) === 1, 'k4 pcs-image pasa width, height, loading, decoding y sizes a la <img>', substr((string) strstr($marksIndex, '<img'), 0, 300));
        $check(!str_contains($marksIndex, 'application/ld+json') && str_contains($marksContact, 'application/ld+json'), 'k5 pcs-meta structured-data="off" no pinta los datos estructurados del framework; sin él, sí');
        $badValues = ['pcs-link' => ['page' => 'index', 'anchor' => '#team'], 'pcs-image' => ['brand' => 'logo', 'width' => '12px', 'loading' => 'later', 'sizes' => '100vw" onload="x'], 'pcs-meta' => ['structured-data' => 'on']];
        $badCounts = array_map(fn (string $mark): int => count(MarkRules::attributeProblems($mark, $badValues[$mark])), array_combine(array_keys($badValues), array_keys($badValues)));
        $badLink = MarkRules::attributeProblems('pcs-link', ['page' => 'index', 'current-class' => 'a "b']);
        $check($badCounts === ['pcs-link' => 1, 'pcs-image' => 3, 'pcs-meta' => 1] && count($badLink) === 1, 'k6 un anchor, una medida, un loading, un sizes, un current-class o un structured-data que no valen son error', (string) json_encode([$badCounts, $badLink], JSON_UNESCAPED_UNICODE));
        $brokenLinks = [];
        foreach (['raíz' => '<pcs-link page="zz-no">x</pcs-link>', 'atributo' => '<a data-pcs-link="zz-no" href="zz-no.html">x</a>', 'anidada' => '<pcs-link page="zz-tema/zz-no">x</pcs-link>'] as $how => $link) {
            $brokenLinks[$how] = implode(' ', array_column((new Compiler('zz-based', ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>{$link}</body></html>", Compiler::KIND_PAGE, 'index')['problems'], 'message'));
        }
        $check(array_filter($brokenLinks, fn (string $message): bool => !str_contains($message, 'l enlace va a la página «') || !str_contains($message, '», que no existe') || str_contains($message, 'pages/') || str_contains($message, '<pcs-link')) === [], 'k6b un enlace roto se dice como en CHECK.html: la página, sin una ruta que no es la del paquete', (string) json_encode($brokenLinks, JSON_UNESCAPED_UNICODE));
        $check(MarkRegistry::render('pcs-link', ['page' => 'index', 'anchor' => 'x" onclick="y'], 'z', new MarkContext($marksSite, 'contact')) === '<a href="' . $indexUrl . '">z</a>', 'k7 el pintor no confía en la vista compilada: un anchor que no vale no se pinta');
        $based = "{$root}/based";
        $write("{$based}/site/index.html", "<!DOCTYPE html><html><head>\n<base href=\"https://example.org/\">\n<title>b</title></head><body><pcs-list resource=\"zz-nope\"><template><p>{{title}}</p></template></pcs-list><pcs-form action=\"zz-nope\"><input name=\"a\"></pcs-form></body></html>");
        $write("{$based}/pcs.json", '{"name":"zz-based","formatVersion":1,"files":{}}');
        $basedProblems = (new SiteImporter($based, 'zz-based', $viewRoot, $staticsRoot, $backupRoot))->check();
        $basedText = (string) json_encode($basedProblems, JSON_UNESCAPED_UNICODE);
        $baseProblem = array_values(array_filter($basedProblems, fn (array $p): bool => $p['message'] === 'Tu página trae su propio <base>.'));
        $check(count($baseProblem) === 1 && $baseProblem[0]['level'] === 'error' && $baseProblem[0]['file'] === 'site/index.html' && $baseProblem[0]['line'] === 2 && $baseProblem[0]['fix'] === 'Quita tu <base>; el sitio pone el suyo.', 'k8 un <base> del diseñador es error de importación, con su archivo, su línea y qué hacer', $basedText);
        $registryFixes = array_values(array_filter($basedProblems, fn (array $p): bool => str_contains($p['message'], 'zz-nope')));
        $check(count($registryFixes) === 2 && str_contains($registryFixes[0]['fix'] . $registryFixes[1]['fix'], 'routes() de uno de sus módulos (ResourceRegistry)') && str_contains($registryFixes[0]['fix'] . $registryFixes[1]['fix'], 'routes() de uno de sus módulos (FormActionRegistry)') && !str_contains($basedText, 'Crea el archivo que falta'), 'k9 un recurso o una acción que no existen: se registran en el routes() de un módulo del proyecto, no «crea el archivo»', $basedText);
        $compiledBase = (new Compiler('zz-based', ['index'], []))->compile("<!DOCTYPE html><html><head><base href=\"https://example.org/\"><title>b</title></head><body></body></html>", Compiler::KIND_PAGE, 'index');
        $check(substr_count(CompiledView::describe($compiledBase['pieces']), '<base') === 1 && !str_contains(CompiledView::describe($compiledBase['pieces']), 'example.org'), 'k10 en lo compilado queda solo el <base> del framework');
        $templateBase = (new Compiler('zz-based', ['index'], []))->compile("<!DOCTYPE html><html><head><title>b</title></head><body>\n<pcs-list resource=\"zz-items\"><template>\n<li><base href=\"https://example.org/\">{{title}}</li></template></pcs-list>\n<template><template>\n\n<base href=\"https://example.net/\"></template></template></body></html>", Compiler::KIND_PAGE, 'index');
        $templateBaseLines = array_map(fn (array $p): int => $p['line'], array_values(array_filter($templateBase['problems'], fn (array $p): bool => str_contains($p['message'], 'su propio <base>'))));
        $check($templateBaseLines === [3, 6] && substr_count(CompiledView::describe($templateBase['pieces']), '<base') === 1 && !str_contains(CompiledView::describe($templateBase['pieces']), 'example.org') && !str_contains(CompiledView::describe($templateBase['pieces']), 'example.net'), 'k11 un <base> dentro de una <template> (la de pcs-list u otra, anidada) también es error con su línea, y se quita', (string) json_encode($templateBase['problems'], JSON_UNESCAPED_UNICODE));
        $hostile = "x\e]0;ZZ\x07\e[2K\u{9B}31m";
        $hostileTexts = (string) json_encode([MarkRules::attributeProblems('pcs-link', ['page' => 'index', 'anchor' => $hostile, "zz\e[2K" => '1']), (new Compiler('zz-based', ['index'], []))->compile('<!DOCTYPE html><html><head><title>t</title></head><body><pcs-link page="index" anchor="' . $hostile . '">a</pcs-link><a href="no' . "\e[2K" . '.html">b</a></body></html>', Compiler::KIND_PAGE, 'index')['problems']]);
        $check(str_contains($hostileTexts, 'x]0;ZZ[2K31m') && !str_contains($hostileTexts, '\u001b') && !str_contains($hostileTexts, '\u0007') && !str_contains($hostileTexts, '\u009b') && str_contains($hostileTexts, 'zz[2K') && str_contains($hostileTexts, 'no[2K.html'), 'k12 un valor o un nombre del diseñador con órdenes de terminal (C0, DEL, C1) llega a los mensajes sin ellas', $hostileTexts);
        $embedPage = fn (string $inner): array => (new Compiler($site, ['index'], []))->compile('<!DOCTYPE html><html><head><title>t</title></head><body><pcs-list resource="zz-items"><template>' . $inner . '</template></pcs-list></body></html>', Compiler::KIND_PAGE, 'index');
        $embedRefused = array_map(fn (string $inner): bool => !str_contains(CompiledView::describe($embedPage($inner)['pieces']), '«mark \'pcs-list\'') && count($embedPage($inner)['problems']) === 1 && str_contains($embedPage($inner)['problems'][0]['message'], 'no se admite'), ['srcdoc' => '<iframe srcdoc="{{title}}"></iframe>', 'object' => '<object data="{{url}}"></object>', 'div' => '<div data="{{title}}">x</div>', 'iframe-src' => '<iframe src="https://www.youtube.com/embed/{{title}}"></iframe>']);
        $check($embedRefused === ['srcdoc' => true, 'object' => true, 'div' => false, 'iframe-src' => false], 'k13 un {{campo}} en srcdoc o en el data de <object> no se admite: la lista se pinta vacía y queda un solo problema (el data de otro elemento y el src del iframe con su dominio, sí)', (string) json_encode($embedRefused));
        $imageWithGlobals = MarkRegistry::render('pcs-image', ['brand' => 'logo', 'id' => 'zz-id', 'style' => 'zz:1', 'data-zz' => '1', 'title' => 'zz-title', 'width' => '5'], '', new MarkContext($site, 'index'));
        $check(MarkRegistry::imageAttributes() === ['width', 'height', 'loading', 'decoding', 'sizes'] && str_contains($imageWithGlobals, 'width="5"') && !str_contains($imageWithGlobals, 'zz-id') && !str_contains($imageWithGlobals, 'zz:1') && !str_contains($imageWithGlobals, 'data-zz') && !str_contains($imageWithGlobals, 'zz-title'), 'k14 pcs-image pinta solo lo que declara rules.json (sin brand): id, style, data-* o title no llegan', $imageWithGlobals);
        $f1Cases = [
            'math-href' => ['<math><mi href="{{url}}">x</mi></math>', true], 'math-xlink' => ['<math><mrow><mi xlink:href="{{url}}">x</mi></mrow></math>', true], 'math-self' => ['<math href="{{url}}"><mi>x</mi></math>', true],
            'meta-refresh' => ['<meta http-equiv="Refresh" content="0;url={{url}}">', true], 'svg-set' => ['<svg><a><set attributeName="href" to="{{url}}"></set></a></svg>', true], 'svg-animate-values' => ['<svg><animate attributeName="href" values="{{url}}"></animate></svg>', true],
            'svg-animate-from' => ['<svg><animate attributeName="x" from="{{title}}"></animate></svg>', true], 'svg-transform' => ['<svg><animateTransform attributeName="transform" to="{{title}}"></animateTransform></svg>', true], 'svg-motion' => ['<svg><animateMotion values="{{title}}"></animateMotion></svg>', true], 'svg-by' => ['<svg><animate attributeName="x" by="{{title}}"></animate></svg>', true],
            'meta-name' => ['<meta name="description" content="{{title}}">', true], 'a-href' => ['<a href="{{url}}">x</a>', false], 'svg-rect' => ['<svg><rect width="{{title}}"></rect></svg>', false],
        ];
        $f1Got = array_map(fn (array $case): bool => !str_contains(CompiledView::describe($embedPage($case[0])['pieces']), '«mark \'pcs-list\''), $f1Cases);
        $check($f1Got === array_map(fn (array $case): bool => $case[1], $f1Cases), 'k15 un {{campo}} en el href de MathML, el content de <meta http-equiv=refresh> o to/from/values/by de set/animate/animateTransform/animateMotion no se admite, ni en otro <meta>; el href de un <a> o el width de un <rect>, sí', (string) json_encode($f1Got));
        $write("{$viewRoot}/{$site}/pages/zz-template.html", "<!DOCTYPE html><html><head><title>t</title></head><body>\n<img class=\"zz-out\" src=\"assets/img/a.png\"><a class=\"zz-out\" href=\"index.html\">o</a>\n<template id=\"zz-tpl\">\n<img class=\"zz-in\" src=\"assets/img/a.png\"><a class=\"zz-in\" href=\"index.html\">i</a><template><img class=\"zz-deep\" src=\"assets/img/a.png\"></template></template></body></html>");
        $templateHtml = (new SiteRenderer($site, "{$viewRoot}/{$site}", $cache))->renderPage('zz-template');
        $remove("{$viewRoot}/{$site}/pages/zz-template.html");
        $assetUrl = escape_html(baseurl("statics/{$site}/img/a.png"));
        $indexUrl = escape_html(PublicSite::pageURL('index'));
        $templateGot = ['out' => str_contains($templateHtml, "<img class=\"zz-out\" src=\"{$assetUrl}\">") && str_contains($templateHtml, "<a class=\"zz-out\" href=\"{$indexUrl}\">"), 'in' => str_contains($templateHtml, "<img class=\"zz-in\" src=\"{$assetUrl}\">") && str_contains($templateHtml, "<a class=\"zz-in\" href=\"{$indexUrl}\">"), 'deep' => str_contains($templateHtml, "<img class=\"zz-deep\" src=\"{$assetUrl}\">"), 'raw' => str_contains($templateHtml, 'src="assets/') || str_contains($templateHtml, 'href="index.html"')];
        $check($templateGot === ['out' => true, 'in' => true, 'deep' => true, 'raw' => false], 'k16 servida, una <template> del diseñador (y otra dentro) lleva sus URL de assets/ y sus enlaces a páginas reescritos, como lo de fuera', (string) json_encode([$templateGot, substr((string) strstr($templateHtml, '<template'), 0, 400)], JSON_UNESCAPED_SLASHES));
        $markedTemplate = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<template>\n<p>a</p><a href=\"zz-no.html\">n</a>\n<pcs-link page=\"index\">x</pcs-link><template>\n<pcs-image brand=\"logo\"></template></template></body></html>", Compiler::KIND_PAGE, 'index');
        $markedLines = array_map(fn (array $p): int => $p['line'], array_values(array_filter($markedTemplate['problems'], fn (array $p): bool => str_contains($p['message'], 'Dentro de una <template> no van marcas'))));
        $missingLines = array_map(fn (array $p): int => $p['line'], array_values(array_filter($markedTemplate['problems'], fn (array $p): bool => str_contains($p['message'], 'zz-no.html'))));
        $check($markedLines === [4, 5] && $missingLines === [3] && !str_contains(CompiledView::describe($markedTemplate['pieces']), 'pcs-link') && !str_contains(CompiledView::describe($markedTemplate['pieces']), 'data-pcs-mark') && preg_match('/«(?:mark|close|list|record|filter-options) /', CompiledView::describe($markedTemplate['pieces'])) === 0 && str_contains(CompiledView::describe($markedTemplate['pieces']), '<p>a</p>'), 'k17 una marca <pcs-…> dentro de una <template> que no es la de pcs-list es error con su línea, y se quita; un enlace a una página que no existe, también con su línea', (string) json_encode($markedTemplate['problems'], JSON_UNESCAPED_UNICODE));
        $rowTemplate = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<table><tbody></tbody></table><template id=\"row\">\n<tr>\n<td><a href=\"index.html\">a</a></td>\n</tr>\n</template><template><td>c</td></template></body></html>", Compiler::KIND_PAGE, 'index');
        $check($rowTemplate['problems'] === [] && str_contains(CompiledView::describe($rowTemplate['pieces']), "<template id=\"row\">\n<tr>\n<td><a href=\"«page 'index', ''»\">") && !str_contains(CompiledView::describe($rowTemplate['pieces']), 'href="index.html"') && str_contains(CompiledView::describe($rowTemplate['pieces']), "</a></td>\n</tr>\n</template><template><td>c</td></template>"), 'k18 una <template> de fila (o de celda) conserva <tr> y <td> y reescribe su enlace', substr((string) strstr(CompiledView::describe($rowTemplate['pieces']), '<template'), 0, 400));
        $mixedTemplate = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<p>x</p>\n<template><td>a</td><div><a href=\"index.html\">b</a></div></template>\n<template>fila: <tr><td><a href=\"index.html\">c</a></td></tr></template></body></html>", Compiler::KIND_PAGE, 'index');
        $mixedLines = array_map(fn (array $p): int => $p['line'], array_values(array_filter($mixedTemplate['problems'], fn (array $p): bool => str_contains($p['message'], 'no se puede releer'))));
        $check($mixedLines === [3, 4] && str_contains(CompiledView::describe($mixedTemplate['pieces']), '<template><td>a</td><div><a href="index.html">b</a></div></template>') && str_contains(CompiledView::describe($mixedTemplate['pieces']), '<template>fila: <tr><td><a href="index.html">c</a></td></tr></template>'), 'k19 una <template> que el analizador cambiaría al releerla (celda y <div> mezclados, texto antes de una fila) se deja intacta y queda el problema con su línea', (string) json_encode([$mixedTemplate['problems'], substr((string) strstr(CompiledView::describe($mixedTemplate['pieces']), '<template'), 0, 200)], JSON_UNESCAPED_UNICODE));
        $nestedTemplates = fn (int $levels): array => (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<p>x</p>\n" . str_repeat('<template>', $levels) . '<a href="index.html">d</a>' . str_repeat('</template>', $levels) . '</body></html>', Compiler::KIND_PAGE, 'index');
        $atLimit = $nestedTemplates(Compiler::TEMPLATE_DEPTH_LIMIT);
        $overLimit = $nestedTemplates(Compiler::TEMPLATE_DEPTH_LIMIT + 1);
        $depthLines = array_map(fn (array $p): int => $p['line'], array_values(array_filter($overLimit['problems'], fn (array $p): bool => str_contains($p['message'], 'anidadas'))));
        $check($atLimit['problems'] === [] && !str_contains(CompiledView::describe($atLimit['pieces']), 'href="index.html"') && $depthLines === [3] && count($overLimit['problems']) === 1, 'k20 ' . Compiler::TEMPLATE_DEPTH_LIMIT . ' <template> anidadas se compilan y reescriben hasta el fondo; una más es error con su línea', (string) json_encode([$atLimit['problems'], $overLimit['problems']], JSON_UNESCAPED_UNICODE));
        $listRow = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<table><tbody></tbody></table><pcs-list resource=\"zz-items\"><template><tr class=\"zz-row\"><td><a href=\"index.html\">{{title}}</a></td><td><img src=\"assets/img/a.png\"></td></tr></template></pcs-list></body></html>", Compiler::KIND_PAGE, 'index');
        $check($listRow['problems'] === [] && str_contains(CompiledView::describe($listRow['pieces']), '<tr class="zz-row"><td><a href="') && str_contains(CompiledView::describe($listRow['pieces']), '</a></td><td><img src="') && !str_contains(CompiledView::describe($listRow['pieces']), 'href="index.html"') && !str_contains(CompiledView::describe($listRow['pieces']), 'src="assets/'), 'k21 DISCRIMINANTE: la <template> de pcs-list con filas de tabla conserva <tr> y <td> y reescribe sus URL', (string) json_encode([$listRow['problems'], substr((string) strstr(CompiledView::describe($listRow['pieces']), 'pcs-list'), 0, 400)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $commentRow = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<template><!-- fila --> <tr><td><a href=\"index.html\">a</a></td></tr></template>\n<pcs-list resource=\"zz-items\"><template><!-- fila --><tr class=\"zz-c\"><td>{{title}}</td></tr></template></pcs-list></body></html>", Compiler::KIND_PAGE, 'index');
        $check($commentRow['problems'] === [] && str_contains(CompiledView::describe($commentRow['pieces']), '<template><!-- fila --> <tr><td><a href="') && !str_contains(CompiledView::describe($commentRow['pieces']), 'href="index.html"') && str_contains(CompiledView::describe($commentRow['pieces']), '<!-- fila --><tr class="zz-c"><td>'), 'k22 DISCRIMINANTE: un comentario o un espacio al principio de una <template> no le quitan el contexto de tabla: quedan el comentario, <tr> y <td>, en una <template> suelta y en la de pcs-list', (string) json_encode([$commentRow['problems'], substr((string) strstr(CompiledView::describe($commentRow['pieces']), '<template'), 0, 500)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $markedList = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<ul><pcs-list resource=\"zz-items\"><template>\n<li><pcs-link page=\"index\">x</pcs-link>{{title}}\n<pcs-image brand=\"logo\"><pcs-part name=\"zz-nada\"><pcs-meta></pcs-meta></li></template></pcs-list></ul></body></html>", Compiler::KIND_PAGE, 'index');
        $markedListGot = array_map(fn (array $p): string => $p['line'] . ' ' . $p['message'], $markedList['problems']);
        $markedListWant = array_map(fn (array $p): string => "{$p[0]} Dentro de una <template> no van marcas: <{$p[1]}> no se resolvería en el sitio real; se quita", [[3, 'pcs-link'], [4, 'pcs-image'], [4, 'pcs-part'], [4, 'pcs-meta']]);
        $check($markedListGot === $markedListWant && !str_contains(CompiledView::describe($markedList['pieces']), 'data-pcs-mark') && !str_contains(CompiledView::describe($markedList['pieces']), 'pcs-link') && str_contains(CompiledView::describe($markedList['pieces']), "«mark 'pcs-list'"), 'k23 DISCRIMINANTE: en la <template> de pcs-list, una marca (también pcs-image, pcs-part o pcs-meta) es error con su línea y el mensaje de CHECK, y se quita; la lista se pinta', (string) json_encode([$markedListGot, substr((string) strstr(CompiledView::describe($markedList['pieces']), 'pcs-list'), 0, 300)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $moldCompile = fn (string $mold): array => (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<pcs-list resource=\"zz-items\"><template>{$mold}</template></pcs-list></body></html>", Compiler::KIND_PAGE, 'index')['problems'];
        $moldLost = array_map(fn (string $mold): array => array_map(fn (array $p): string => $p['line'] . ' ' . $p['message'], $moldCompile($mold)), ['<tr><td>a</td></tr>texto', '<tr><td>a</td></tr><p>x</p>', '<tr><td>a</td></tr>{{title}}<tr><td>b</td></tr>']);
        $moldKept = array_map($moldCompile, ["<li><img src='assets/img/a.png' /><br/>{{title}}</li>", '<tr><td>A&amp;B {{title}}</td></tr>', '<TR><TD>{{title}}</TD></TR>']);
        $moldWant = ['2 la <template> de pcs-list no se puede releer sin cambiarla: perdería texto o etiquetas fuera de su sitio'];
        $check($moldLost === [$moldWant, $moldWant, $moldWant] && $moldKept === [[], [], []], 'k24 DISCRIMINANTE: el molde de pcs-list que pierde contenido al releerse (texto tras la fila, <p> tras <tr>, {{campo}} suelto entre filas) es error con su línea; lo que solo cambia de forma (<br/>, comillas simples, &amp;, mayúsculas) no', (string) json_encode([$moldLost, $moldKept], JSON_UNESCAPED_UNICODE));
        $nestedUnsafe = ['onclick' => '<li><template><b onclick="{{title}}">x</b></template></li>', 'style' => '<li><template><b style="{{title}}">x</b></template></li>', 'srcdoc' => '<li><template><iframe srcdoc="{{title}}"></iframe></template></li>', 'style-tag' => '<li><template><style>{{title}}</style></template></li>', 'script-tag' => '<li><template><script>{{title}}</script></template></li>', 'deeper' => '<li><template><template><i onmouseover="{{title}}">x</i></template></template></li>'];
        $nestedUnsafeGot = array_map(function (string $mold) use ($embedPage): string {
            $compiled = $embedPage($mold);
            return (str_contains(CompiledView::describe($compiled['pieces']), '«mark \'pcs-list\'') ? 'pinta' : 'vacía') . ' ' . count($compiled['problems']);
        }, $nestedUnsafe);
        $check($nestedUnsafeGot === array_fill_keys(array_keys($nestedUnsafe), 'vacía 1'), 'k25 DISCRIMINANTE: un {{campo}} en on*, style, srcdoc, <style> o <script> de una <template> dentro del molde de pcs-list (o más adentro) no se admite: la lista no se pinta y queda un solo problema', (string) json_encode($nestedUnsafeGot));
        $nestedMarks = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<ul><pcs-list resource=\"zz-items\"><template>\n<li><template>\n<pcs-link page=\"index\">x</pcs-link>\n<pcs-image brand=\"logo\"><a href=\"index.html\">i</a><img src=\"assets/img/a.png\"><a href=\"{{url}}\">u</a></template>{{title}}</li></template></pcs-list></ul></body></html>", Compiler::KIND_PAGE, 'index');
        $nestedMarksGot = array_map(fn (array $p): string => $p['line'] . ' ' . $p['message'], $nestedMarks['problems']);
        $nestedMarksWant = array_map(fn (array $p): string => "{$p[0]} Dentro de una <template> no van marcas: <{$p[1]}> no se resolvería en el sitio real; se quita", [[4, 'pcs-link'], [5, 'pcs-image']]);
        $check($nestedMarksGot === $nestedMarksWant && !str_contains(CompiledView::describe($nestedMarks['pieces']), 'pcs-link') && !str_contains(CompiledView::describe($nestedMarks['pieces']), 'data-pcs-mark') && !str_contains(CompiledView::describe($nestedMarks['pieces']), 'href="index.html"') && !str_contains(CompiledView::describe($nestedMarks['pieces']), 'src="assets/') && str_contains(CompiledView::describe($nestedMarks['pieces']), '{{@url}}') && str_contains(CompiledView::describe($nestedMarks['pieces']), "«mark 'pcs-list'"), 'k26 DISCRIMINANTE: en una <template> dentro del molde de pcs-list, una marca (también la vacía convertida) es error con su línea y se quita; sus URL se reescriben y un {{campo}} de URL pasa por el filtro; la lista se pinta', (string) json_encode([$nestedMarksGot, substr((string) strstr(CompiledView::describe($nestedMarks['pieces']), 'pcs-list'), 0, 500)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $nestedDepth = fn (int $levels): array => (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<pcs-list resource=\"zz-items\"><template><li>{{title}}\n" . str_repeat('<template>', $levels) . '<a href="index.html">d</a>' . str_repeat('</template>', $levels) . '</li></template></pcs-list></body></html>', Compiler::KIND_PAGE, 'index');
        $nestedAtLimit = $nestedDepth(Compiler::TEMPLATE_DEPTH_LIMIT - 1);
        $nestedOverLimit = $nestedDepth(Compiler::TEMPLATE_DEPTH_LIMIT);
        $nestedDepthGot = [$nestedAtLimit['problems'], !str_contains(CompiledView::describe($nestedAtLimit['pieces']), 'href="index.html"') && str_contains(CompiledView::describe($nestedAtLimit['pieces']), "«mark 'pcs-list'"), array_map(fn (array $p): string => $p['line'] . ' ' . $p['message'], $nestedOverLimit['problems']), str_contains(CompiledView::describe($nestedOverLimit['pieces']), "«mark 'pcs-list'")];
        $check($nestedDepthGot === [[], true, ['3 hay más de ' . Compiler::TEMPLATE_DEPTH_LIMIT . ' <template> anidadas en pcs-list: lo de dentro no se revisa y la lista no se pinta'], false], 'k27 el molde de pcs-list y ' . (Compiler::TEMPLATE_DEPTH_LIMIT - 1) . ' <template> dentro se revisan y reescriben hasta el fondo; una más es error con su línea y la lista no se pinta', (string) json_encode([$nestedDepthGot, $nestedOverLimit['problems']], JSON_UNESCAPED_UNICODE));
        $preMold = $embedPage("<li><pre>\n\ncode</pre><textarea>\n\nt</textarea><listing>\n\nl</listing>{{title}}</li>");
        $preLoose = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<template><li><pre>\n\ncode</pre><textarea>\n\nt</textarea><listing>\n\nl</listing><a href=\"index.html\">x</a></li></template></body></html>", Compiler::KIND_PAGE, 'index');
        $preLost = $moldCompile("<tr><td><pre>\n\nx</pre></td></tr>texto");
        $preGot = [$preMold['problems'], str_contains(CompiledView::describe($preMold['pieces']), "<li><pre>\n\ncode</pre><textarea>\n\nt</textarea><listing>\n\nl</listing>{{title}}</li>"), $preLoose['problems'], str_contains(CompiledView::describe($preLoose['pieces']), "<template><li><pre>\n\ncode</pre><textarea>\n\nt</textarea><listing>\n\nl</listing><a href=\""), str_contains(CompiledView::describe($preLoose['pieces']), 'href="index.html"'), array_map(fn (array $p): string => $p['line'] . ' ' . $p['message'], $preLost)];
        $check($preGot === [[], true, [], true, false, $moldWant], 'k28 DISCRIMINANTE: el salto de línea que el analizador quita tras <pre>, <textarea> o <listing> no es contenido perdido (en el molde de pcs-list y en una <template> suelta): lo servido conserva la línea en blanco, como la vista previa; otra pérdida junto a un <pre> sigue siendo error', (string) json_encode([$preGot, substr((string) strstr(CompiledView::describe($preMold['pieces']), 'pcs-list'), 0, 300), substr((string) strstr(CompiledView::describe($preLoose['pieces']), '<template'), 0, 300)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $assetField = ['mold-style-attr' => '<li style="background-image:url(assets/img/{{title}}.jpg)">x</li>', 'nested-style-attr' => '<li>{{title}}<template><b style="background-image:url(assets/img/{{title}}.jpg)">x</b></template></li>', 'mold-style-tag' => '<li>{{title}}<style>.a{background:url(assets/{{title}})}</style></li>', 'nested-style-tag' => '<li>{{title}}<template><style>.a{background:url(assets/{{title}})}</style></template></li>'];
        $assetFieldGot = array_map(function (string $mold) use ($embedPage): string {
            $compiled = $embedPage($mold);
            $refusals = count(array_filter($compiled['problems'], fn (array $p): bool => str_contains($p['message'], 'no se admite')));
            return (str_contains(CompiledView::describe($compiled['pieces']), '«mark \'pcs-list\'') ? 'pinta' : 'vacía') . " {$refusals}";
        }, $assetField);
        $check($assetFieldGot === array_fill_keys(array_keys($assetField), 'vacía 1'), 'k32 DISCRIMINANTE: un {{campo}} dentro de un url(assets/…) en style o en <style>, en el molde de pcs-list o en una <template> de dentro, no se admite: lo inseguro se decide antes de reescribir las URL', (string) json_encode($assetFieldGot));
        $nestedLost = $embedPage('<li>{{title}}<template>x<tr><td>a</td></tr></template></li>');
        $nestedLostGot = [array_map(fn (array $p): string => $p['message'], $nestedLost['problems']), str_contains(CompiledView::describe($nestedLost['pieces']), "«mark 'pcs-list'")];
        $check($nestedLostGot === [['una <template> dentro de la de pcs-list no se puede releer sin cambiarla: perdería texto o etiquetas fuera de su sitio; la lista no se pinta'], false] && !str_contains(CompiledView::describe($nestedLost['pieces']), 'xa'), 'k30 DISCRIMINANTE: una <template> dentro del molde de pcs-list que releída perdería contenido (texto antes de una fila) es error y la lista no se pinta: nunca se escribe lo perdido', (string) json_encode([$nestedLostGot, substr((string) strstr(CompiledView::describe($nestedLost['pieces']), '<body>'), 0, 300)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $nestedCss = $embedPage('<li>{{title}}<template><style>.zz{background:url(assets/img/a.png)}</style></template></li>');
        $check($nestedCss['problems'] === [] && !str_contains(CompiledView::describe($nestedCss['pieces']), 'url(assets/') && str_contains(CompiledView::describe($nestedCss['pieces']), 'statics/') && str_contains(CompiledView::describe($nestedCss['pieces']), "«mark 'pcs-list'"), 'k31 los url() de un <style> en una <template> dentro del molde de pcs-list se reescriben, como en una <template> suelta', (string) json_encode([$nestedCss['problems'], substr((string) strstr(CompiledView::describe($nestedCss['pieces']), 'pcs-list'), 0, 400)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $voidLines = array_map(function (string $image) use ($site): array {
            $compiled = (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n{$image}\n<p>x</p>\n<pcs-link page=\"zz-nope\">x</pcs-link></body></html>", Compiler::KIND_PAGE, 'index');
            return array_map(fn (array $p): int => $p['line'], array_values(array_filter($compiled['problems'], fn (array $p): bool => str_contains($p['message'], 'zz-nope'))));
        }, ['one' => '<pcs-image brand="logo">', 'two' => "<pcs-image\n brand=\"logo\">", 'closed' => "<pcs-image brand=\"logo\">\n</pcs-image>"]);
        $voidNewLines = substr_count((string) Compiler::voidMarks("<pcs-image\n brand=\"logo\"\n>"), "\n");
        $check($voidLines === ['one' => [4], 'two' => [5], 'closed' => [5]] && $voidNewLines === 2, 'k29 una marca vacía escrita en varias líneas no mueve las líneas de lo que viene detrás', (string) json_encode([$voidLines, $voidNewLines]));
        echoTerminal(' ');

        //─── l · El contrato estimado y su aviso (ADR 0087 §5, precisiones 6 y 11) ───────────────────────
        echoTerminal('[l] El contrato estimado, su aviso y los ejemplos que no fingen');
        $estimatedExamples = [['title' => 'Uno', 'url' => 'index.html'], ['title' => 'Dos', 'url' => 'index.html']];
        $estimated = ResourceContract::estimated('zz-estimated', ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'T'], 'url' => ['type' => ResourceContract::TYPE_URL, 'example' => 'index.html']], $estimatedExamples);
        ResourceRegistry::register($estimated);
        $estimatedPainted = MarkRegistry::render('pcs-list', ['resource' => 'zz-estimated', 'count' => '2'], '<i>{{title}}</i>', new MarkContext($site, 'index'));
        $check($estimated->isEstimated() && (ResourceRegistry::get('zz-items')?->isEstimated() ?? true) === false && $estimated->rows(5, new MarkContext($site, 'index')) === [] && $estimatedPainted === '' && $estimated->exampleRows() === $estimatedExamples, 'l1 ResourceContract::estimated(): isEstimated, servido sin filas (la lista se pinta vacía) y con sus ejemplos; un contrato con lector no es estimado', $estimatedPainted);
        $withoutEstimated = array_filter(ResourceRegistry::all(), fn (ResourceContract $c): bool => !$c->isEstimated());
        $check(SystemStatusRoutes::estimatedResourcesInUse('zz-site', ResourceRegistry::all()) === ['zz-estimated'] && SystemStatusRoutes::estimatedResourcesInUse(null, ResourceRegistry::all()) === [] && SystemStatusRoutes::estimatedResourcesInUse('zz-site', $withoutEstimated) === [], 'l2 los estimados que importan: solo con sitio activo, y solo los estimados');
        $estimatedAlert = SystemAlertRegistry::get('public-site-estimated-resources');
        $estimatedSite = 'zz-estimated-' . getmypid();
        $estimatedView = PublicSite::viewDirectory($estimatedSite);
        $savedPublicSite = get_config(PublicSite::CONFIG_KEY);
        $alertStates = [];
        $alertMessage = '';
        try {
            $write("{$estimatedView}/" . PublicSite::MANIFEST, '{"name":"' . $estimatedSite . '","formatVersion":1,"files":{}}');
            set_config(PublicSite::CONFIG_KEY, $estimatedSite);
            $alertStates['on'] = $estimatedAlert !== null && SystemAlertRegistry::isActive($estimatedAlert);
            $alertMessage = $estimatedAlert?->message() ?? '';
            ResourceRegistry::remove('zz-estimated');
            $alertStates['noEstimated'] = $estimatedAlert !== null && SystemAlertRegistry::isActive($estimatedAlert);
            ResourceRegistry::register($estimated);
            set_config(PublicSite::CONFIG_KEY, '');
            $alertStates['noSite'] = $estimatedAlert !== null && SystemAlertRegistry::isActive($estimatedAlert);
        } finally {
            set_config(PublicSite::CONFIG_KEY, $savedPublicSite);
            ResourceRegistry::remove('zz-estimated');
            if (is_file("{$estimatedView}/" . PublicSite::MANIFEST)) {
                $remove("{$estimatedView}/" . PublicSite::MANIFEST);
            }
            if (is_dir($estimatedView) && !rmdir($estimatedView)) {
                throw new \RuntimeException("No se pudo borrar {$estimatedView}");
            }
        }
        $check($alertStates === ['on' => true, 'noEstimated' => false, 'noSite' => false] && str_contains($alertMessage, 'zz-estimated') && $estimatedAlert?->isDismissible() === true && $estimatedAlert->audience() === [\PiecesPHP\UserSystem\ORM\UsersModel::TYPE_USER_ROOT, \PiecesPHP\UserSystem\ORM\UsersModel::TYPE_USER_ADMIN_GRAL], 'l3 el aviso de datos estimados: encendido con sitio activo y un estimado (y los nombra); apagado sin estimados y sin sitio; descartable, para root y administración general', (string) json_encode([$alertStates, $alertMessage], JSON_UNESCAPED_UNICODE));
        $check(get_config(PublicSite::CONFIG_KEY) === $savedPublicSite && !file_exists($estimatedView), 'l4 la configuración y la carpeta de vista de la prueba quedan como estaban');
        if (!\Publications\PublicationsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m l5: esta instalación tiene Publicaciones apagado (PublicationsRoutes::ENABLE); el recurso publications no existe.");
        } else {
            $publications = ResourceRegistry::get('publications');
            $publicationsValues = $publications === null ? [] : array_merge(array_column($publications->fields, 'example'), ...array_map('array_values', $publications->exampleRows()));
            $fakeValues = array_filter($publicationsValues, fn (mixed $v): bool => $v === '#' || str_contains((string) $v, 'placehold.co'));
            $check($publications !== null && $publicationsValues !== [] && $fakeValues === [] && ($publications->fields['image']['example'] ?? '') === '.pcs/example.svg' && is_file(DesignerKit::KIT_DIRECTORY . '/pcs/example.svg'), 'l5 los ejemplos de publications no fingen: ni «#» ni placehold.co; la imagen es .pcs/example.svg, que el kit trae', (string) json_encode($fakeValues, JSON_UNESCAPED_UNICODE));
            $exampleRows = $publications === null ? [] : $publications->exampleRows();
            $exampleTitles = array_unique(array_column($exampleRows, 'title'));
            $exampleImages = array_unique(array_merge(array_column($exampleRows, 'image'), array_column($exampleRows, 'mainImage')));
            $untravelled = array_filter($exampleImages, fn (mixed $image): bool => preg_match('#^\.pcs/[a-z-]+\.svg$#D', (string) $image) !== 1 || !is_file(DesignerKit::KIT_DIRECTORY . '/pcs/' . basename((string) $image)) || !is_file("{$out}/site/{$image}") || !isset($exportManifest['protected']["site/{$image}"]));
            $check(count($exampleTitles) >= 8 && count($exampleTitles) === count($exampleRows) && count($exampleImages) >= 3 && $untravelled === [], 'l5b publications trae al menos ocho ejemplos de títulos distintos, y cada imagen suya viaja en site/.pcs/ del paquete exportado y pcs.json la protege', (string) json_encode([$exampleTitles, array_values($untravelled)], JSON_UNESCAPED_UNICODE));
        }
        $check(is_file("{$out}/site/.pcs/example.svg") && isset($exportManifest['protected']['site/.pcs/example.svg']), 'l6 la exportación copia example.svg con el lector a site/.pcs/, y pcs.json lo protege');
        echoTerminal(' ');

        //─── m · Lo global del framework llega por defecto y se excluye por nombre (H488) ────────────────
        echoTerminal('[m] Lo global del framework: por defecto, sus exclusiones y lo compartido');
        $globalsSite = 'zz-globals';
        $globalsView = "{$root}/globals-view/{$globalsSite}";
        $globalsCache = "{$root}/cache-globals";
        $write("{$globalsView}/pages/plain.html", '<!DOCTYPE html><html data-theme="light" data-loader-logo="zz-designer.png"><head><title>Plano ZZ</title><meta name="description" content="Desc plano ZZ"><meta name="keywords" content="kw-zz"><meta property="og:title" content="og-zz"><meta name="twitter:card" content="tw-zz"><link rel="canonical" href="https://example.org/canon-zz"><link rel="icon" href="assets/img/fav-zz.png"><link rel="shortcut icon" href="fav-zz.ico"><script type="application/ld+json">{"zz":"designer-ld"}</script></head><body><p>PLANO-ZZ</p></body></html>');
        $write("{$globalsView}/pages/meta.html", '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=500"><title>Meta ZZ</title><meta name="description" content="Desc meta ZZ"><link rel="canonical" href="https://example.org/canon-zz"><script type="application/ld+json">{"zz":"designer-ld"}</script><pcs-meta></pcs-meta></head><body><p>META-ZZ</p></body></html>');
        $write("{$globalsView}/pages/meta-off.html", '<!DOCTYPE html><html><head><title>Off ZZ</title><pcs-meta structured-data="off"></pcs-meta><script type="application/ld+json">{"zz":"designer-ld"}</script></head><body><p>OFF-ZZ</p></body></html>');
        $write("{$globalsView}/pages/form.html", '<!DOCTYPE html><html><head><title>Form ZZ</title></head><body><pcs-form action="contact"><input name="name"></pcs-form></body></html>');
        $globalsConfig = ['favicon', 'title_app', 'title', 'global_assets', ExtraScripts::CONFIG_NAME];
        $savedGlobalsConfig = array_combine($globalsConfig, array_map(fn (string $name): mixed => get_config($name), $globalsConfig));
        $metaTagsProperties = array_filter((new \ReflectionClass(MetaTags::class))->getProperties(\ReflectionProperty::IS_STATIC), fn (\ReflectionProperty $p): bool => $p->getDeclaringClass()->getName() === MetaTags::class);
        $savedMetaTags = array_map(fn (\ReflectionProperty $p): mixed => $p->getValue(), $metaTagsProperties);
        $globalsRenderer = new SiteRenderer($globalsSite, $globalsView, $globalsCache);
        $htmlTagOf = fn (string $html): string => preg_match('/<html\b[^>]*>/', $html, $match) === 1 ? $match[0] : '';
        $renderGlobals = function (string $page, string ...$excluded) use ($globalsRenderer): string {
            PublicSite::resetGlobals();
            if ($excluded !== []) {
                PublicSite::excludeGlobals(...$excluded);
            }
            return $globalsRenderer->renderPage($page);
        };
        try {
            set_config('favicon', 'statics/zz-fav.ico');
            $globalAssets = get_config('global_assets');
            set_config('global_assets', ['js' => [], 'css' => [], 'font' => ['statics/zz-font.css']] + (is_array($globalAssets) ? $globalAssets : []));
            set_config(ExtraScripts::CONFIG_NAME, json_encode([
                ['label' => 'zz', 'zone' => 'public', 'position' => 'head', 'active' => true, 'code' => '<!--ZZ-HEAD-SCRIPT-->'],
                ['label' => 'zz', 'zone' => 'public', 'position' => 'body_start', 'active' => true, 'code' => '<!--ZZ-START-SCRIPT-->'],
                ['label' => 'zz', 'zone' => 'public', 'position' => 'body_end', 'active' => true, 'code' => '<!--ZZ-END-SCRIPT-->'],
            ]));
            $plain = $renderGlobals('plain');
            $plainHead = (string) strstr($plain, '</head>', true);
            $plainBody = (string) strstr($plain, '<body>');
            $htmlTag = $htmlTagOf($plain);
            $check(substr_count($plain, '<meta charset="utf-8">') === 1 && substr_count($plain, 'name="viewport"') === 1 && str_contains($plain, '<head><meta charset="utf-8"><base href='), 'm1 sin charset ni viewport del diseñador, la página los recibe una vez, el charset delante del <base>', substr($plainHead, 0, 300));
            $metaPage = $renderGlobals('meta');
            $check(substr_count($metaPage, 'charset=') === 1 && substr_count($metaPage, 'name="viewport"') === 1 && str_contains($metaPage, 'content="width=500"'), 'm2 con los suyos, ni charset ni viewport se repiten');
            $check(str_contains($htmlTag, ' dlang="' . escape_html((string) get_config('default_lang')) . '"') && str_contains($htmlTag, ' data-theme="' . SettingsController::accessibilityThemeMode() . '"') && str_contains($htmlTag, SettingsController::loaderHtmlAttributes()) && !str_contains($htmlTag, 'light') && !str_contains($htmlTag, 'zz-designer'), 'm3 el <html> lleva dlang, el modo de color del sitio y los data-loader-*; los del diseñador, no', $htmlTag);
            $check(str_contains($plainHead, 'html[data-theme="auto"] .brand-image-dark{display:revert}') && str_contains($plainHead, '@media (prefers-color-scheme:dark)'), 'm4 la regla de las imágenes de marca cubre el modo auto con prefers-color-scheme');
            $check(substr_count($plain, '<title>') === 1 && !str_contains($plain, 'Plano ZZ</title>') && !str_contains($plain, 'Desc plano ZZ') && !str_contains($plain, 'kw-zz') && !str_contains($plain, 'og-zz') && !str_contains($plain, 'tw-zz') && !str_contains($plain, 'canon-zz') && !str_contains($plain, 'designer-ld') && substr_count($plain, "rel='canonical'") === 1 && substr_count($plain, 'application/ld+json') === 1 && str_contains($plain, "property='og:title'") && str_contains($plain, "name='twitter:card'"), 'm5 sin pcs-meta, el SEO entero del framework llega por defecto y quita los equivalentes del diseñador', substr($plainHead, 0, 600));
            $check(substr_count($plain, 'rel="icon"') === 1 && str_contains($plain, 'zz-fav.ico') && !str_contains($plain, 'fav-zz'), 'm6 el favicon de Configuración sustituye el icon y el shortcut icon del diseñador');
            $check(str_contains($plainHead, '<!--ZZ-HEAD-SCRIPT-->') && str_contains($plainBody, '<!--ZZ-END-SCRIPT-->') && strpos($plainBody, '<!--ZZ-START-SCRIPT-->') < strpos($plainBody, 'PLANO-ZZ') && str_contains($plainHead, 'zz-font.css'), 'm7 los scripts extra (cabecera, principio y final del <body>) y las fuentes de load_font() llegan', substr($plainBody, 0, 200));
            $check(str_contains($plainHead, 'statics/core/css/pcsphp-loader.css') && str_contains($plainBody, 'statics/core/js/pcsphp-loader.js'), 'm8 sin configurations.min.js, el cargador llega entero: la hoja en el <head> y el JavaScript al final del <body>');
            $check(substr_count($metaPage, '<title>') === 1 && substr_count($metaPage, "rel='canonical'") === 1 && substr_count($metaPage, "name='description'") === 1 && !str_contains($metaPage, 'Desc meta ZZ') && substr_count($metaPage, 'application/ld+json') === 1 && !str_contains($metaPage, 'designer-ld') && !str_contains($metaPage, 'canon-zz'), 'm9 con pcs-meta, sin duplicados: un título, una canónica, una descripción y un JSON-LD');
            $metaOff = $renderGlobals('meta-off');
            $check(substr_count($metaOff, 'application/ld+json') === 1 && str_contains($metaOff, 'designer-ld') && substr_count($metaOff, '<title>') === 1, 'm10 con pcs-meta structured-data="off", el JSON-LD es el del diseñador, y solo uno');
            $metaSeoExcluded = $renderGlobals('meta', 'seo');
            $check(substr_count($metaSeoExcluded, "rel='canonical'") === 1 && !str_contains($metaSeoExcluded, 'Meta ZZ</title>'), 'm11 con pcs-meta, excluir seo no cambia nada: la marca lo pide');

            $exclusions = [
                'seo' => fn (string $h): bool => str_contains($h, 'Plano ZZ</title>') && substr_count($h, '<title>') === 1 && str_contains($h, 'Desc plano ZZ') && str_contains($h, 'kw-zz') && str_contains($h, 'og-zz') && str_contains($h, 'tw-zz') && str_contains($h, 'canon-zz') && str_contains($h, 'designer-ld') && !str_contains($h, "rel='canonical'") && substr_count($h, 'application/ld+json') === 1,
                'favicon' => fn (string $h): bool => str_contains($h, 'fav-zz.png') && str_contains($h, 'fav-zz.ico') && !str_contains($h, 'zz-fav.ico'),
                'theme' => fn (string $h): bool => str_contains($htmlTagOf($h), 'data-theme="light"') && substr_count($htmlTagOf($h), 'data-theme=') === 1,
                'loader' => fn (string $h): bool => !str_contains($h, 'pcsphp-loader') && str_contains($htmlTagOf($h), 'data-loader-logo="zz-designer.png"') && !str_contains($htmlTagOf($h), 'data-loader-animation'),
                'scripts' => fn (string $h): bool => !str_contains($h, 'ZZ-HEAD-SCRIPT') && !str_contains($h, 'ZZ-START-SCRIPT') && !str_contains($h, 'ZZ-END-SCRIPT'),
                'fonts' => fn (string $h): bool => !str_contains($h, 'zz-font.css'),
            ];
            $exclusionResults = array_map(fn (string $name): bool => $exclusions[$name]($renderGlobals('plain', $name)), array_combine(PublicSite::GLOBALS, PublicSite::GLOBALS));
            $check($exclusionResults === array_fill_keys(PublicSite::GLOBALS, true), 'm12 cada nombre de excludeGlobals() quita lo suyo y devuelve lo del diseñador', (string) json_encode($exclusionResults));

            $thrown = [];
            foreach (['excludeGlobals' => fn () => PublicSite::excludeGlobals('seo', 'zz-nope'), 'useShared' => fn () => PublicSite::useShared('zz-nope')] as $method => $call) {
                PublicSite::resetGlobals();
                try {
                    $call();
                    $thrown[$method] = 'sin excepción';
                } catch (\InvalidArgumentException $e) {
                    $thrown[$method] = str_contains($e->getMessage(), 'zz-nope') && str_contains($e->getMessage(), implode(', ', $method === 'useShared' ? PublicSite::SHARED : PublicSite::GLOBALS)) ? 'ok' : $e->getMessage();
                }
            }
            $check($thrown === ['excludeGlobals' => 'ok', 'useShared' => 'ok'] && !PublicSite::isGlobalExcluded('seo'), 'm13 un nombre desconocido lanza InvalidArgumentException con la lista válida, y no aplica ninguno', (string) json_encode($thrown, JSON_UNESCAPED_UNICODE));

            PublicSite::resetGlobals();
            $sharedBefore = [PublicSite::keepsFrameworkJs(false), PublicSite::keepsFrameworkJs(true)];
            PublicSite::useShared('framework-js');
            $check($sharedBefore === [false, true] && PublicSite::keepsFrameworkJs(false) && PublicSite::isShared('framework-js'), 'm14 useShared(\'framework-js\') conserva el JavaScript del framework como pcs-form');

            set_config('global_assets', ['js' => ['statics/plugins/jquery/jquery.min.js', 'statics/core/js/configurations.min.js']] + (array) get_config('global_assets'));
            $form = $renderGlobals('form');
            $check(str_contains($form, 'pcsphp-loader.css') && !str_contains($form, 'pcsphp-loader.js') && substr_count($form, 'configurations.min.js') === 1, 'm15 con configurations.min.js (pcs-form o framework-js), solo la hoja del cargador: su JavaScript no se duplica', (string) strstr($form, '<body>'));

            foreach ($metaTagsProperties as $property) {
                $property->setValue(null, is_bool($property->getValue()) ? false : null);
            }
            set_config('title_app', 'ZZ "app" <script>zz-xss()</script>');
            set_config('title', false);
            set_config('favicon', 'zz-fav.ico" onerror="zz-xss()');
            $hostilePage = $renderGlobals('plain');
            $check(!str_contains($hostilePage, '<script>zz-xss') && !str_contains($hostilePage, '" onerror="zz-xss') && str_contains($hostilePage, '&lt;script&gt;zz-xss()&lt;/script&gt;') && str_contains($hostilePage, 'zz-fav.ico&quot; onerror=&quot;zz-xss()'), 'm16 los valores de Configuración (title_app, favicon) salen escapados', substr((string) strstr($hostilePage, '</head>', true), 0, 800));
        } finally {
            PublicSite::resetGlobals();
            foreach ($savedGlobalsConfig as $name => $value) {
                set_config($name, $value);
            }
            foreach ($metaTagsProperties as $index => $property) {
                $property->setValue(null, $savedMetaTags[$index]);
            }
        }
        //─── n · La poda de los respaldos (H550, H557) ───────────────────────────────────────────────────
        echoTerminal('[n] Tras una importación buena quedan los ' . SiteImporter::BACKUPS_KEPT . ' respaldos más recientes de cada sitio, y solo se toca lo suyo');
        $pruneSite = 'zz-poda';
        //El paquete con su propio nombre: sobre un sitio instalado, otro name en pcs.json es un cambio de contrato (H549 e).
        $prunePackage = "{$root}/package-poda";
        foreach (PublicSite::filesIn($package) as $relativeFile) {
            SiteImporter::copyFile("{$package}/{$relativeFile}", "{$prunePackage}/{$relativeFile}");
        }
        $write("{$prunePackage}/pcs.json", (string) json_encode(['name' => $pruneSite, 'formatVersion' => MarkRules::formatVersion(), 'files' => new stdClass()]));
        //Fechas relativas a ahora: ni un reloj atrasado ni una corrida a otra hora cambian el orden.
        $stamp = fn (int $seconds): string => date('YmdHis', time() + $seconds);
        $day = 86400;
        $fakeBackup = function (string $root, string $name) use ($write): string {
            $write("{$root}/{$name}/view/pages/index.html", 'zz');
            return "{$root}/{$name}";
        };
        $listBackups = function (string $root): array {
            $names = array_values(array_diff(scandir($root) ?: [], ['.', '..']));
            sort($names, \SORT_STRING);
            return $names;
        };
        //La carpeta de antes, también propia: la de la instalación no se lee.
        $importInto = fn (string $backups, string $folder): array => (new SiteImporter($folder, $pruneSite, $viewRoot, $staticsRoot, $backups, "{$root}/sin-carpeta-vieja"))->import();
        $notesWith = fn (array $result, string $text): array => array_values(array_filter($result['problems'], fn (array $p): bool => $p['level'] === 'aviso' && str_contains($p['message'], $text)));

        //n1 y n2: cinco del sitio, de otros sitios de nombre parecido y carpetas que no casan.
        $pruneRoot = "{$root}/backups-poda";
        $ownBackups = [];
        foreach ([10, 9, 8, 7, 6] as $daysAgo) {
            $ownBackups[] = basename($fakeBackup($pruneRoot, "{$pruneSite}-" . $stamp(-$daysAgo * $day) . '-' . sprintf('%06x', $daysAgo)));
        }
        $notOwn = [
            basename($fakeBackup($pruneRoot, "{$pruneSite}-b-" . $stamp(-9 * $day) . '-00000a')),
            basename($fakeBackup($pruneRoot, "otro-{$pruneSite}-" . $stamp(-9 * $day) . '-00000c')),
            basename($fakeBackup($pruneRoot, "{$pruneSite}-copia-a-mano")),
            basename($fakeBackup($pruneRoot, "{$pruneSite}-" . $stamp(-1 * $day) . '-00000f-copia')),
        ];
        $failedImport = $importInto($pruneRoot, $broken);
        $check(!$failedImport['ok'] && $failedImport['pruned'] === [] && array_values(array_intersect($listBackups($pruneRoot), $ownBackups)) === $ownBackups, 'n1 una importación que falla no borra ningún respaldo', (string) json_encode($listBackups($pruneRoot)));
        $prunedImport = $importInto($pruneRoot, $prunePackage);
        $expected = array_merge(array_slice($ownBackups, 2), $notOwn);
        sort($expected, \SORT_STRING);
        $expectedPruned = ["{$pruneRoot}/{$ownBackups[0]}", "{$pruneRoot}/{$ownBackups[1]}"];
        $prunedReported = $prunedImport['pruned'];
        sort($prunedReported, \SORT_STRING);
        $check($prunedImport['ok'] && $listBackups($pruneRoot) === $expected, 'n2 con 5 respaldos del sitio quedan los 3 más recientes; los de otros sitios de nombre parecido y las carpetas que no casan siguen', (string) json_encode([$listBackups($pruneRoot), $prunedImport['problems']], JSON_UNESCAPED_UNICODE));
        $check($prunedReported === $expectedPruned, 'n2b el resultado lista lo borrado, una ruta por respaldo', (string) json_encode($prunedImport['pruned']));

        //n3: un respaldo antiguo que no se deja borrar. Se renombra a .pcs-borrando- y queda ahí, avisado.
        $locked = "{$pruneRoot}/{$ownBackups[2]}";
        $lockedDeleting = "{$pruneRoot}/" . SiteImporter::BACKUP_DELETING_PREFIX . $ownBackups[2];
        if (!chmod("{$locked}/view/pages", 0555)) {
            throw new \RuntimeException("No se pudo cerrar {$locked}/view/pages");
        }
        $lockedImport = $importInto($pruneRoot, $prunePackage);
        foreach ([$locked, $lockedDeleting] as $reopen) {
            if (is_dir("{$reopen}/view/pages") && !chmod("{$reopen}/view/pages", 0775)) {
                throw new \RuntimeException("No se pudo reabrir {$reopen}/view/pages");
            }
        }
        $check($lockedImport['ok'] && is_string($lockedImport['backup']) && is_dir($lockedImport['backup']) && is_dir($lockedDeleting) && count($notesWith($lockedImport, basename($lockedDeleting))) === 1 && $lockedImport['pruned'] === [], 'n3 un respaldo que no se deja borrar queda renombrado a ' . SiteImporter::BACKUP_DELETING_PREFIX . ', con su aviso; la importación sale bien y no lo lista como borrado', (string) json_encode([$listBackups($pruneRoot), $lockedImport['problems']], JSON_UNESCAPED_UNICODE));

        //n4: el respaldo en curso no se borra aunque haya tres «más recientes» (de las próximas horas).
        $currentRoot = "{$root}/backups-en-curso";
        foreach ([1, 2, 3] as $hours) {
            $fakeBackup($currentRoot, "{$pruneSite}-" . $stamp($hours * 3600) . "-0000a{$hours}");
        }
        $olderThanCurrent = basename($fakeBackup($currentRoot, "{$pruneSite}-" . $stamp(-$day) . '-0000b1'));
        $currentImport = $importInto($currentRoot, $prunePackage);
        $check($currentImport['ok'] && is_string($currentImport['backup']) && is_dir($currentImport['backup']) && !is_dir("{$currentRoot}/{$olderThanCurrent}"), 'n4 el respaldo en curso no se borra aunque tres falsos lo dejen cuarto; el más antiguo, sí', (string) json_encode([$listBackups($currentRoot), $currentImport['backup']], JSON_UNESCAPED_UNICODE));

        //n5: una fecha de más de un día en el futuro no cuenta para el orden ni se borra.
        $futureRoot = "{$root}/backups-futuro";
        $pastFuture = [];
        foreach ([4, 3, 2, 1] as $daysAgo) {
            $pastFuture[$daysAgo] = basename($fakeBackup($futureRoot, "{$pruneSite}-" . $stamp(-$daysAgo * $day) . "-0000c{$daysAgo}"));
        }
        $future = basename($fakeBackup($futureRoot, "{$pruneSite}-" . $stamp(3 * $day) . '-0000d1'));
        $futureImport = $importInto($futureRoot, $prunePackage);
        $futureLeft = $listBackups($futureRoot);
        $check($futureImport['ok'] && in_array($future, $futureLeft, true) && in_array($pastFuture[2], $futureLeft, true) && in_array($pastFuture[1], $futureLeft, true) && !in_array($pastFuture[3], $futureLeft, true) && !in_array($pastFuture[4], $futureLeft, true) && count($notesWith($futureImport, 'fecha futura')) === 1, 'n5 el de fecha futura queda, con su aviso, y no cuenta: quedan el en curso y los 2 más recientes de los demás', (string) json_encode([$futureLeft, $futureImport['problems']], JSON_UNESCAPED_UNICODE));

        //n6: lo de otro dueño no se toca. Sin root no se puede crear un archivo de otro usuario: se simula el dueño
        //con el que compara la poda, y así todo lo que hay en la carpeta es «de otro».
        $foreignRoot = "{$root}/backups-otro-dueno";
        $foreign = [];
        foreach ([5, 4, 3, 2, 1] as $daysAgo) {
            $foreign[] = basename($fakeBackup($foreignRoot, "{$pruneSite}-" . $stamp(-$daysAgo * $day) . "-0000e{$daysAgo}"));
        }
        SiteImporter::ownerForTesting((function_exists('posix_geteuid') ? posix_geteuid() : 0) + 1);
        try {
            $foreignImport = $importInto($foreignRoot, $prunePackage);
        } finally {
            SiteImporter::ownerForTesting(null);
        }
        $check($foreignImport['ok'] && $foreignImport['pruned'] === [] && array_values(array_intersect($listBackups($foreignRoot), $foreign)) === $foreign && count($notesWith($foreignImport, 'es de otro usuario')) >= 5, 'n6 los respaldos de otro dueño no se tocan y cada uno deja su aviso (dueño simulado: sin root no se puede crear uno real)', (string) json_encode([$listBackups($foreignRoot), $foreignImport['problems']], JSON_UNESCAPED_UNICODE));

        //n7: un enlace con nombre de respaldo no se sigue ni se toca.
        $linkRoot = "{$root}/backups-enlace";
        $linkTarget = "{$root}/fuera-de-los-respaldos";
        $write("{$linkTarget}/zz-no-borrar.txt", 'zz');
        foreach ([3, 2, 1] as $daysAgo) {
            $fakeBackup($linkRoot, "{$pruneSite}-" . $stamp(-$daysAgo * $day) . "-0000f{$daysAgo}");
        }
        $linkName = "{$pruneSite}-" . $stamp(-9 * $day) . '-0000f9';
        if (!symlink($linkTarget, "{$linkRoot}/{$linkName}")) {
            throw new \RuntimeException('No se pudo crear el enlace');
        }
        $linkImport = $importInto($linkRoot, $prunePackage);
        $check($linkImport['ok'] && is_link("{$linkRoot}/{$linkName}") && is_file("{$linkTarget}/zz-no-borrar.txt"), 'n7 un enlace con nombre de respaldo sigue en su sitio, y lo que apunta, intacto', (string) json_encode([$listBackups($linkRoot), $linkImport['pruned']], JSON_UNESCAPED_UNICODE));
        //n8: un enlace DENTRO de un respaldo podado no se sigue: el respaldo se va y lo enlazado queda.
        $innerRoot = "{$root}/backups-enlace-dentro";
        $innerTarget = "{$root}/fuera-dentro";
        $write("{$innerTarget}/zz-no-borrar.txt", 'zz');
        foreach ([3, 2, 1] as $daysAgo) {
            $fakeBackup($innerRoot, "{$pruneSite}-" . $stamp(-$daysAgo * $day) . "-0001a{$daysAgo}");
        }
        $withInnerLink = basename($fakeBackup($innerRoot, "{$pruneSite}-" . $stamp(-9 * $day) . '-0001a9'));
        if (!symlink($innerTarget, "{$innerRoot}/{$withInnerLink}/view/enlace")) {
            throw new \RuntimeException('No se pudo crear el enlace interior');
        }
        $innerImport = $importInto($innerRoot, $prunePackage);
        $check($innerImport['ok'] && in_array("{$innerRoot}/{$withInnerLink}", $innerImport['pruned'], true) && !file_exists("{$innerRoot}/{$withInnerLink}") && is_file("{$innerTarget}/zz-no-borrar.txt"), 'n8 un respaldo podado con un enlace dentro se borra entero y lo enlazado queda intacto', (string) json_encode([$listBackups($innerRoot), $innerImport['problems']], JSON_UNESCAPED_UNICODE));

        //n9: sin poder lanzar rm (sin proc_open), no se poda, se avisa y la importación sale bien.
        $noCommandRoot = "{$root}/backups-sin-rm";
        foreach ([4, 3, 2, 1] as $daysAgo) {
            $fakeBackup($noCommandRoot, "{$pruneSite}-" . $stamp(-$daysAgo * $day) . "-0002a{$daysAgo}");
        }
        SiteImporter::commandDeletionForTesting(false);
        try {
            $noCommandImport = $importInto($noCommandRoot, $prunePackage);
        } finally {
            SiteImporter::commandDeletionForTesting(null);
        }
        $leftDeleting = array_values(array_filter($listBackups($noCommandRoot), fn (string $name): bool => str_starts_with($name, SiteImporter::BACKUP_DELETING_PREFIX)));
        $check($noCommandImport['ok'] && $noCommandImport['pruned'] === [] && count($notesWith($noCommandImport, 'No se pudo lanzar rm')) === 2 && count($leftDeleting) === 2, 'n9 sin poder lanzar rm no se borra nada: cada respaldo de sobra queda renombrado y avisado, y la importación sale bien', (string) json_encode([$listBackups($noCommandRoot), $noCommandImport['problems']], JSON_UNESCAPED_UNICODE));
        //─── o · Los respaldos, fuera de lo que escribe la web (ADR 0094) ────────────────────────────────
        echoTerminal('[o] Los respaldos van en su propia carpeta, solo del dueño, y de los de antes solo se avisa');
        $privateRoot = "{$root}/zz-app/backups/public-site";
        $legacyRoot = "{$root}/zz-cache-de-antes";
        $legacyKept = basename($fakeBackup($legacyRoot, "{$pruneSite}-" . $stamp(-30 * $day) . '-0003a1'));
        $privateImport = (new SiteImporter($prunePackage, $pruneSite, $viewRoot, $staticsRoot, $privateRoot, $legacyRoot))->import();
        clearstatcache();
        $modes = [is_dir($privateRoot) ? decoct(fileperms($privateRoot) & 0777) : null, is_string($privateImport['backup']) && is_dir($privateImport['backup']) ? decoct(fileperms($privateImport['backup']) & 0777) : null, decoct(fileperms(dirname($privateRoot)) & 0777)];
        $check($privateImport['ok'] && $modes === ['700', '700', '700'], 'o1 la carpeta de respaldos, su carpeta de arriba y el respaldo nuevo, con modo 0700', (string) json_encode([$modes, $privateImport['backup']]));
        $legacyNotes = $notesWith($privateImport, 'Quedan respaldos de importaciones anteriores');
        $check(count($legacyNotes) === 1 && str_contains($legacyNotes[0]['message'], $legacyRoot) && is_dir("{$legacyRoot}/{$legacyKept}"), 'o2 de los respaldos de la carpeta de antes se avisa una vez, y siguen ahí: no se mueven ni se borran', (string) json_encode($legacyNotes, JSON_UNESCAPED_UNICODE));
        $noLegacyImport = (new SiteImporter($prunePackage, $pruneSite, $viewRoot, $staticsRoot, $privateRoot, "{$root}/no-existe"))->import();
        $check($noLegacyImport['ok'] && $notesWith($noLegacyImport, 'Quedan respaldos de importaciones anteriores') === [], 'o3 sin la carpeta de antes, ningún aviso');
        $check(SiteImporter::BACKUP_DIRECTORY === 'app/backups/public-site' && !in_array('app/backups', SystemHealth::writableDirs(), true) && !in_array(SiteImporter::BACKUP_DIRECTORY, SystemHealth::writableDirs(), true), 'o4 la ruta de la instalación, app/backups/public-site, no está en writable-dirs.txt');
        (new SiteRenderer($pruneSite))->clearCache();
        echoTerminal(' ');

        //─── p · Los datos del molde, en su sitio ──────────────────────────────────────────────────────────
        echoTerminal('[p] Los datos del molde: solo en un texto o en el valor de un atributo, y una dirección que empieza fija');
        $moldPage = fn (string $mold): array => (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<pcs-list resource=\"zz-items\"><template>{$mold}</template></pcs-list></body></html>", Compiler::KIND_PAGE, 'index');
        $painted = fn (array $result): bool => str_contains(CompiledView::describe($result['pieces']), "«mark 'pcs-list'");
        $inName = [
            'input' => '<input {{title}}>', 'nombre' => '<a {{title}}="1">x</a>', 'espacios' => '<a {{ title }}>x</a>', 'etiqueta' => '<b{{title}}>x</b{{title}}>',
            'cierre' => '<b{{title}}>x</b>', 'anidada' => '<div><template><input {{title}}></template></div>', 'anidada-etiqueta' => '<div><template><i{{title}}>x</i{{title}}></template></div>',
        ];
        $inNameGot = array_map(fn (string $mold): bool => !$painted($moldPage($mold)), $inName);
        $check(!in_array(false, $inNameGot, true), 'p1 un dato en el nombre de un atributo o de una etiqueta, también en una <template> de dentro: la lista no se pinta', (string) json_encode($inNameGot));
        $inNameMessage = array_map(fn (string $mold): bool => in_array(Compiler::FIELD_IN_NAME_PROBLEM, array_column($moldPage($mold)['problems'], 'message'), true), $inName);
        $check(!in_array(false, $inNameMessage, true), 'p2 y el problema dice que un dato no va en un nombre y cómo ponerlo en el valor', (string) json_encode($inNameMessage));
        $legit = $moldPage("<a class=\"zz-{{title}}\" title=\"{{ title }}\">{{title}}</a><!-- sin datos --><iframe src=\"https://www.youtube.com/embed/{{title}}\" title=\"{{title}}\" width=\"{{title}}\" aria-label=\"{{title}}\"></iframe><textarea>{{title}}</textarea><div><template><p data-x=\"{{title}}\">{{title}}</p></template></div>");
        $check($painted($legit) && $legit['problems'] === [], 'p3 un dato en el valor de un atributo, en el texto, en un iframe con su dominio o en una <template> de dentro: se pinta, sin problemas', (string) json_encode($legit['problems'], JSON_UNESCAPED_UNICODE));
        //El invariante, por sí solo: no depende de que la comprobación de nombres lo haya visto antes.
        $lands = fn (string $html): bool => (bool) (new \ReflectionMethod(Compiler::class, 'fieldsLandInValues'))->invoke(null, $html);
        $landsCases = [
            'texto' => ['<p>{{title}}</p>', true], 'valor' => ['<a href="{{@url}}" title="{{ title }}">x</a>', true], 'comentario' => ['<p>x</p><!-- {{title}} -->', false], 'noscript' => ['<noscript><p>{{title}}</p></noscript>', false], 'xmp' => ['<xmp>{{title}}</xmp>', false], 'noscript-sin-dato' => ['<noscript>x</noscript><p>{{title}}</p>', false], 'fila' => ['<tr><td>{{title}}</td></tr>', true],
            'anidada' => ['<template><p>{{title}}</p></template>', true], 'nombre' => ['<input {{title}}="">', false], 'etiqueta' => ['<b{{title}}>x</b{{title}}>', false], 'script' => ['<script>{{title}}</script>', false],
            'anidada-nombre' => ['<template><template><input {{title}}=""></template></template>', false], 'svg' => ['<svg><a{{title}}></a{{title}}></svg>', false], 'fuera' => ['<col>{{title}}', false],
        ];
        $landsGot = array_map(fn (array $case): bool => $lands($case[0]), $landsCases);
        $check($landsGot === array_map(fn (array $case): bool => $case[1], $landsCases), 'p4 DISCRIMINANTE: la red del compilador, sola, rechaza un dato que acaba en un nombre o en un <script>, también anidado, en un comentario, en noscript o xmp, o que se pierde al releer, y acepta texto, valor y fila', (string) json_encode($landsGot));
        //Un dato no puede decidir el esquema de una dirección: lo fija el texto del diseñador, o los campos filtrados.
        $urlStartCases = [
            '<a href="javascript:{{title}}">x</a>' => false, '<a href="{{title}}://{{url}}">x</a>' => false, '<a href="{{title}}:foo">x</a>' => false,
            '<iframe src="data:{{title}}"></iframe>' => false, '<form><button formaction="x:{{title}}">b</button></form>' => false, '<svg><a xlink:href="x:{{title}}"><text>t</text></a></svg>' => false,
            '<a href="java{{title}}:zz(1)">x</a>' => false, '<a href="foto{{title}}:x">x</a>' => false, "<a href=\" \tjava\nscript:{{title}}\">x</a>" => false,
            '<a href="{{url}}">x</a>' => true, '<a href="{{ url }}">x</a>' => true, '<a href="https://x.org/{{title}}">x</a>' => true, '<a href="/noticias/{{title}}">x</a>' => true,
            '<a href="./{{title}}">x</a>' => true, '<a href="#{{title}}">x</a>' => true, '<a href="?q={{title}}">x</a>' => true, '<img src="assets/{{title}}.jpg">' => true,
            '<a href="mailto:{{title}}">x</a>' => true, '<a href="MAILTO:{{title}}">x</a>' => true, '<img srcset="{{url}} 1x" src="assets/img/a.png">' => true, '<a href="foto-{{title}}.jpg">x</a>' => true, '<a href="{{title}}{{url}}">x</a>' => true, '<a href="{{url}}?ref=1">x</a>' => true,
            '<a href="{{title}}.html">x</a>' => true, '<img src="{{url}}?w=300">' => true, '<a href="{{url}}#c">x</a>' => true,
        ];
        $urlStartGot = array_map(fn (string $mold): bool => $painted($moldPage($mold)), array_combine(array_keys($urlStartCases), array_keys($urlStartCases)));
        $pageLinkProblems = $moldPage('<a href="{{title}}.html">x</a><a href="./{{title}}.html#a">y</a>')['problems'];
        $check($pageLinkProblems === [], 'p5b un enlace con {{campo}} a «.html» no se da por página que no existe', (string) json_encode($pageLinkProblems, JSON_UNESCAPED_UNICODE));
        $check($urlStartGot === $urlStartCases, 'p5 DISCRIMINANTE: en un atributo de dirección, un dato que puede decidir el esquema (esquema delante, «:» fijo tras un campo) no se pinta; un campo solo, un comienzo fijo, un campo delante de un texto sin dos puntos, mailto: o un srcset, sí', (string) json_encode(array_filter(array_combine(array_keys($urlStartCases), array_map(fn (bool $got, bool $want): string => $got === $want ? '' : ($want ? 'rechazado' : 'aceptado'), $urlStartGot, $urlStartCases)), fn (string $v): bool => $v !== ''), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $urlStartMessage = in_array('en «href», ' . Compiler::URL_START_PROBLEM, array_column($moldPage('<a href="javascript:{{title}}">x</a>')['problems'], 'message'), true);
        $check($urlStartMessage, 'p6 y el problema dice en qué atributo y cómo arreglarlo');
        $fixedHref = MarkRegistry::render('pcs-list', ['resource' => 'zz-items'], '<a class="zz-f" href="/n/{{@url}}">{{title}}</a>', new MarkContext($site, 'index'));
        //Un sitio importado con el motor anterior, cuyo molde ahora se rechaza: al servir se recompila y la lista deja de pintarse.
        $motorPage = "<!DOCTYPE html><html><head><title>m</title></head><body><ul><pcs-list resource=\"zz-items\"><template><li {{title}}>{{title}}</li></template></pcs-list></ul><p>MOTOR-ZZ</p></body></html>";
        $write("{$viewRoot}/{$site}/pages/zz-motor.html", $motorPage);
        $motorRenderer = new SiteRenderer($site, "{$viewRoot}/{$site}", $cache);
        $motorRenderer->renderPage('zz-motor');
        $motorFingerprint = fn (string $engine): string => (string) (new \ReflectionMethod(SiteRenderer::class, 'fingerprint'))->invoke($motorRenderer, $engine, Compiler::KIND_PAGE, 'zz-motor', $motorPage, $motorRenderer->pages(), $motorRenderer->parts());
        $motorCurrent = "{$cache}/{$site}/page-zz-motor-" . $motorFingerprint(PublicSite::ENGINE_VERSION);
        $motorOldEngine = PublicSite::ENGINE_VERSION . '-zz-anterior';
        $motorOld = "{$cache}/{$site}/page-zz-motor-" . $motorFingerprint($motorOldEngine);
        $motorModelled = is_file("{$motorCurrent}.json");
        //Lo que el motor anterior dejaba pasar: la lista pintada, con el dato en el nombre.
        $write("{$motorOld}.json", CompiledView::write(['<ul><li zz-lista-vieja>x</li></ul><p>MOTOR-ZZ</p>'], '', []));
        $write("{$motorOld}.php", "<?php defined('BASEPATH') or die(); /* Vista compilada por PiecesPHP\\PublicSite {$motorOldEngine}: no se edita. */ ?>\n<ul><li zz-lista-vieja>x</li></ul><p>MOTOR-ZZ</p>");
        $remove("{$motorCurrent}.json");
        $beforeMotor = SiteRenderer::compilations();
        $motorHtml = (new SiteRenderer($site, "{$viewRoot}/{$site}", $cache))->renderPage('zz-motor');
        $motorProblems = array_column((new Compiler($site, ['index', 'zz-motor'], []))->compile($motorPage, Compiler::KIND_PAGE, 'zz-motor')['problems'], 'message');
        $remove("{$viewRoot}/{$site}/pages/zz-motor.html");
        $check($motorModelled && SiteRenderer::compilations() === $beforeMotor + 1 && !str_contains($motorHtml, 'zz-lista-vieja') && str_contains($motorHtml, '<ul></ul><p>MOTOR-ZZ</p>') && str_contains($motorHtml, 'MOTOR-ZZ') && !file_exists("{$motorOld}.php") && !file_exists("{$motorOld}.json") && in_array(Compiler::FIELD_IN_NAME_PROBLEM, $motorProblems, true), 'p7 DISCRIMINANTE: una vista del motor anterior con un dato en un nombre se recompila al servir con el motor ' . PublicSite::ENGINE_VERSION . ', la lista deja de pintarse y el problema queda dicho', (string) json_encode(['modelada' => $motorModelled, 'compilaciones' => SiteRenderer::compilations() - $beforeMotor, 'html' => substr((string) strstr($motorHtml, '<ul'), 0, 120), 'problemas' => $motorProblems], JSON_UNESCAPED_UNICODE));
        $check(str_contains($fixedHref, 'href="/n/"') && str_contains($fixedHref, 'href="/n/https://example.org/a?b=1&amp;c=2"') && !str_contains($fixedHref, 'javascript'), 'p8 con el comienzo fijo, cada campo sigue pasando por el filtro de dirección', substr($fixedHref, 0, 300));
        //Lo que carga, redirige o incrusta: un dato no elige qué se carga ni de dónde.
        $loadingCases = [
            'script-src' => ['<script src="{{url}}"></script>', false], 'link' => ['<link rel="stylesheet" href="{{url}}">', false], 'link-rel' => ['<link rel="{{title}}" href="/a.css">', false],
            'base' => ['<base href="{{url}}">', true], 'meta-equiv' => ['<meta http-equiv="{{title}}" content="0">', false], 'object' => ['<object data-x="{{title}}"></object>', false],
            'svg-script' => ['<svg><script href="/a/{{title}}"></script></svg>', false], 'iframe-campo' => ['<iframe src="{{url}}"></iframe>', false], 'iframe-raiz' => ['<iframe src="/{{title}}"></iframe>', false],
            'iframe-doble' => ['<iframe src="//e.example/{{title}}"></iframe>', false], 'iframe-barra' => ['<iframe src="/\\e.example/{{title}}"></iframe>', false], 'iframe-host' => ['<iframe src="https://e.example{{title}}"></iframe>', false],
            'iframe-name' => ['<iframe src="/v/x" name="{{title}}"></iframe>', false], 'embed-campo' => ['<embed src="{{url}}">', false], 'embed-type' => ['<embed src="/v/x" type="{{title}}">', false],
            'iframe-youtube' => ['<iframe src="https://www.youtube.com/embed/{{title}}" title="{{title}}" class="{{title}}" id="v-{{title}}" height="{{title}}" aria-label="{{title}}"></iframe>', true],
            'iframe-ruta' => ['<iframe src="/videos/{{title}}"></iframe>', true], 'iframe-relativa' => ['<iframe src="./{{title}}"></iframe>', true], 'embed-subir' => ['<embed src="../{{title}}">', true],
        ];
        $loadingGot = array_map(fn (array $case): bool => $painted($moldPage($case[0])), $loadingCases);
        $check($loadingGot === array_map(fn (array $case): bool => $case[1], $loadingCases), 'p9 DISCRIMINANTE: un dato en <script>, <link>, <meta> u <object> no se pinta (un <base> se quita antes con su error, k11); en un <iframe> o un <embed>, solo en su src con el origen escrito (dominio entero o ruta del sitio) o en title, class, id, width, height y aria-*', (string) json_encode($loadingGot));
        $loadingMessages = implode(' ', array_column(array_merge($moldPage('<script src="{{url}}"></script>')['problems'], $moldPage('<iframe src="/{{title}}"></iframe>')['problems']), 'message'));
        $check(str_contains($loadingMessages, 'lo que carga o redirige la página lo escribe el diseñador') && str_contains($loadingMessages, 'escribe el dominio'), 'p9b y el problema dice que eso lo escribe el diseñador, o que escriba el dominio', $loadingMessages);
        //Donde el navegador lee distinto que la importación: texto crudo, <noscript>, y una lista dentro de <svg> o <math>.
        $contextCases = [
            'noscript' => '<noscript><p>{{title}}</p></noscript>', 'noscript-atributo' => '<noscript><p title="{{title}}">x</p></noscript>', 'xmp' => '<xmp>{{title}}</xmp>',
            'iframe-contenido' => '<iframe src="/v/x">{{title}}</iframe>', 'noembed' => '<noembed>{{title}}</noembed>', 'noframes' => '<noframes>{{title}}</noframes>',
        ];
        $contextGot = array_map(fn (string $mold): bool => !$painted($moldPage($mold)) && str_contains(implode(' ', array_column($moldPage($mold)['problems'], 'message')), 'el navegador lo lee distinto'), $contextCases);
        $check(!in_array(false, $contextGot, true), 'p10 DISCRIMINANTE: un dato dentro de <noscript> (también en un atributo de dentro), <xmp>, el contenido de un <iframe>, <noembed> o <noframes> no se pinta, y el problema lo dice', (string) json_encode($contextGot));
        $foreign = array_map(fn (string $wrapper): array => (new Compiler($site, ['index'], []))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n<{$wrapper}><pcs-list resource=\"zz-items\"><template><text>{{title}}</text></template></pcs-list></{$wrapper}></body></html>", Compiler::KIND_PAGE, 'index'), ['svg' => 'svg', 'math' => 'math', 'foreignObject' => 'svg><foreignObject', 'mi' => 'math><mi']);
        $foreignGot = array_map(fn (array $result): bool => !$painted($result) && str_contains(implode(' ', array_column($result['problems'], 'message')), 'no puede ir dentro de <svg> ni de <math>'), $foreign);
        $check($foreignGot === ['svg' => true, 'math' => true, 'foreignObject' => true, 'mi' => true] && $painted($moldPage('<svg><text>{{title}}</text></svg>')), 'p10b una lista dentro de <svg> o de <math>, también en su foreignObject o el texto de MathML, no se pinta y el problema lo dice; un <svg> dentro del molde, sí', (string) json_encode($foreignGot));
        //Un comentario del molde: con lo que el diseñador escriba detrás, un dato puede cerrarlo.
        $commentCases = ['suelto' => ['<p>x</p><!-- {{title}} -->', false], 'anidado' => ['<div><template><!-- {{title}} --><p>y</p></template></div>', false], 'sin-dato' => ['<!-- nota --><p>{{title}}</p>', true]];
        $commentGot = array_map(fn (array $case): bool => $painted($moldPage($case[0])), $commentCases);
        $commentMessage = str_contains(implode(' ', array_column($moldPage('<p>x</p><!-- {{title}} -->')['problems'], 'message')), 'un dato no puede ir en un comentario del molde');
        $check($commentGot === array_map(fn (array $case): bool => $case[1], $commentCases) && $commentMessage, 'p11 DISCRIMINANTE: un dato en un comentario del molde (también en una <template> de dentro) no se pinta y el problema lo dice; un comentario sin datos, sí', (string) json_encode([$commentGot, $commentMessage]));
        //H679: lo que el navegador lee distinto que la importación, fuera y dentro del molde.
        $pageWith = fn (string $body): array => (new Compiler($site, ['index'], ['zz-p']))->compile("<!DOCTYPE html><html><head><title>t</title></head><body>\n{$body}</body></html>", Compiler::KIND_PAGE, 'index');
        $messages = fn (array $result): string => implode(' ', array_column($result['problems'], 'message'));
        $outerCases = [
            'lista-noscript' => ['<noscript><pcs-list resource="zz-items"><template><p>{{title}}</p></template></pcs-list></noscript>', 'no puede ir dentro de <noscript>'],
            'parte-noscript' => ['<noscript><pcs-part name="zz-p"></pcs-part></noscript>', 'no puede ir dentro de <noscript>'],
            'parte-math' => ['<math><mi><pcs-part name="zz-p"></pcs-part></mi></math>', 'no puede ir dentro de <svg> ni de <math>'],
            'parte-svg' => ['<svg><pcs-part name="zz-p"></pcs-part></svg>', 'no puede ir dentro de <svg> ni de <math>'],
            'parte-svg-g' => ['<svg><g><pcs-part name="zz-p"></pcs-part></g></svg>', 'no puede ir dentro de <svg> ni de <math>'],
            'parte-math-directa' => ['<math><pcs-part name="zz-p"></pcs-part></math>', 'no puede ir dentro de <svg> ni de <math>'],
        ];
        $outerGot = array_map(fn (array $case): bool => str_contains($messages($pageWith($case[0])), $case[1]) && !str_contains(CompiledView::describe($pageWith($case[0])['pieces']), "«mark 'pcs-list'") && !str_contains(CompiledView::describe($pageWith($case[0])['pieces']), "«mark 'pcs-part'"), $outerCases);
        $loosePart = $pageWith('<svg><g></g></svg><!-- <svg> --><pcs-part name="zz-p"></pcs-part>');
        $check(!in_array(false, $outerGot, true) && $messages($loosePart) === '' && str_contains(CompiledView::describe($loosePart['pieces']), "«mark 'pcs-part'"), 'p12 DISCRIMINANTE: una lista o una parte dentro de un <noscript> de la página, o una parte dentro de un <svg> o un <math> (también directa, aunque al convertirla el analizador la sacaría), es error y no se pinta; una parte suelta o detrás de un <svg> cerrado, sí', (string) json_encode($outerGot));
        $noscriptMold = $moldPage('<noscript>sin datos</noscript><p>{{title}}</p>');
        $check(!$painted($noscriptMold) && str_contains($messages($noscriptMold), 'un <noscript> no puede ir en el molde de una lista'), 'p13 DISCRIMINANTE: un <noscript> en el molde, aunque no lleve datos, es error y la lista no se pinta', $messages($noscriptMold));
        $annotation = $moldPage('<math><annotation-xml encoding="{{title}}"><mi>x</mi></annotation-xml></math><p>{{title}}</p>');
        $check(!$painted($annotation) && str_contains($messages($annotation), 'no se admite') && $painted($moldPage('<math><annotation-xml encoding="text/plain"><mi>{{title}}</mi></annotation-xml></math>')), 'p14 DISCRIMINANTE: un dato en un atributo de <annotation-xml> no se pinta; el encoding fijo, sí', $messages($annotation));
        //Un <noscript> que lleva «</noscript» dentro: el navegador lo cierra ahí y lee lo demás distinto.
        $noscriptPage = fn (string $head, string $body, string $kind = Compiler::KIND_PAGE): array => (new Compiler($site, ['index'], []))->compile($kind === Compiler::KIND_PAGE ? "<!DOCTYPE html><html><head><title>t</title>{$head}</head><body>\n{$body}</body></html>" : $body, $kind, 'index');
        $noscriptCases = [
            'gtm' => ['', '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-X" height="0" width="0" style="display:none"></iframe></noscript>', false],
            'style' => ['', '<noscript><style>.zz{display:none}</style></noscript>', false], 'img' => ['', '<noscript><img src="assets/img/a.png" alt="a"></noscript>', false],
            'texto' => ['', '<noscript><p>Usa &lt;/noscript&gt; si quieres</p></noscript>', false], 'link' => ['<noscript><link rel="stylesheet" href="assets/css/site.css"></noscript>', '', false],
            'atributo' => ['', '<noscript><p title="</noscript><img src=x title="></p></noscript>', true], 'comentario' => ['', '<noscript><!--</noscript><img src=x title="--></noscript>', true],
            'sombra' => ['', '<div><template shadowrootmode="open"><noscript><p title="</noscript><img src=x title="></p></noscript></template></div>', true],
            'plantilla' => ['', '<template><template><noscript><!--</noscript><img src=x title="--></noscript></template></template>', true],
            'sombra-normal' => ['', '<div><template shadowrootmode="open"><noscript><img src="assets/img/a.png" alt="a"></noscript><p>x</p></template></div>', false],
        ];
        $noscriptGot = array_map(function (array $case) use ($noscriptPage): bool {
            $result = $noscriptPage($case[0], $case[1]);
            return str_contains(implode(' ', array_column($result['problems'], 'message')), 'lleva «</noscript» dentro') && !str_contains(CompiledView::describe($result['pieces']), 'title="</noscript>');
        }, $noscriptCases);
        $noscriptPart = $noscriptPage('', '<noscript><p title="</NOSCRIPT><img src=x>"></p></noscript><p>x</p>', Compiler::KIND_PART);
        $check($noscriptGot === array_map(fn (array $case): bool => $case[2], $noscriptCases) && str_contains(implode(' ', array_column($noscriptPart['problems'], 'message')), 'lleva «</noscript» dentro'), 'p15 DISCRIMINANTE: un <noscript> con «</noscript» dentro (en un atributo o un comentario, también en una parte, en mayúsculas y dentro de una <template>, con shadowrootmode o anidada) es error y se quita; los de GTM, <style>, <img>, texto escapado y <link>, no', (string) json_encode($noscriptGot));
        echoTerminal(' ');

        //─── q · Los prefijos que sirve el proyecto (served, H750) ───────────────────────────────────────
        echoTerminal('[q] Los prefijos que sirve el proyecto (served en pcs.json)');
        $lang = (string) (\PiecesPHP\Core\Config::get_allowed_langs()[0] ?? 'es');
        $badPrefixes = ['', '/', 'documentos', '/documentos/', 'Documentos/', 'docs/../x/', 'docs/./x/', 'docs//', 'admin/', 'statics/', 'statics/uploads/', 'app/', 'vendor/', 'tmp/', 'dumps/', 'backups/', "{$lang}/", 'sobre/', 7];
        $rejected = array_filter($badPrefixes, fn ($prefix): bool => count(PublicSite::servedPrefixProblems([$prefix], ['sobre'])) === 1);
        $check(PublicSite::servedPrefixProblems(['documentos/', 'docs/pdf-2026/'], ['sobre']) === [] && count($rejected) === count($badPrefixes) && PublicSite::servedPrefixProblems(['a' => 'documentos/'], []) !== [] && PublicSite::servedPrefixProblems('documentos/', []) !== [] && PublicSite::servedPrefixProblems(null, []) === [], 'q1 served: valen «documentos/» y «docs/pdf-2026/»; se rechazan la forma (vacío, «/», sin barra final, con barra inicial, mayúsculas, «..», «.», tramo vacío), lo reservado (admin, statics, también statics/uploads, app, vendor, tmp, dumps, backups), un idioma, una página del sitio, y lo que no es una lista', (string) json_encode(array_values(array_diff_key($badPrefixes, $rejected))));
        $servedCases = [
            'documentos/x.pdf' => 'documentos/x.pdf', '/documentos/x.pdf?v=1#p' => 'documentos/x.pdf?v=1#p', 'documentos/a%20b.pdf' => 'documentos/a%20b.pdf',
            'documentos/%2e%2e/app/x' => null, 'documentos/%2E%2E/app/x' => null, 'documentos%2f..%2fapp/x' => null, 'documentos/../app/x' => null, 'documentos\\..\\app\\x' => null, 'documentos/%5c..%5capp' => null,
            './documentos/x.pdf' => null, 'Documentos/x.pdf' => null, 'documentos/' => null, 'documentosx/a.pdf' => null, 'https://zz.invalid/documentos/a.pdf' => null, '//zz.invalid/documentos/a' => null, 'documentos/{{file}}' => null, '#documentos/a' => null,
        ];
        $phpServed = [];
        foreach (array_keys($servedCases) as $value) {
            $phpServed[$value] = PublicSite::servedPath((string) $value, ['documentos/']);
        }
        $checkJsQ = (string) file_get_contents(DesignerKit::KIT_DIRECTORY . '/pcs/check.js');
        $jsServed = json_decode((string) shell_exec('node -e ' . escapeshellarg('const a=JSON.parse(process.argv[1]),m={exports:{}};new Function("module",require("fs").readFileSync(a.check,"utf8"))(m);const o={};a.values.forEach(v=>{o[v]=m.exports.servedPath(v,["documentos/"])});process.stdout.write(JSON.stringify(o))') . ' ' . escapeshellarg((string) json_encode(['check' => DesignerKit::KIT_DIRECTORY . '/pcs/check.js', 'values' => array_map('strval', array_keys($servedCases))], JSON_UNESCAPED_UNICODE)) . ' 2>&1'), true);
        $check($phpServed === $servedCases, 'q2 servedPath() compara decodificado: «%2e%2e», «%2f..%2f», «\\..\\», «./», las mayúsculas y el prefijo solo no casan; «/documentos/…» va sin la barra y con su consulta', (string) json_encode(array_diff_assoc(array_map('strval', $phpServed), array_map('strval', $servedCases)), JSON_UNESCAPED_SLASHES));
        $check(is_array($jsServed) && $jsServed === array_combine(array_map('strval', array_keys($phpServed)), $phpServed), 'q3 servedPath() de check.js dice lo mismo en cada caso', (string) json_encode($jsServed, JSON_UNESCAPED_SLASHES));

        $siteQ = 'zz-served';
        $packageQ = "{$root}/served";
        $pageQ = "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script></head>\n<body>\n<a class=\"zz-a\" href=\"documentos/informe.pdf\">PDF</a>\n<a class=\"zz-b\" href=\"/documentos/sub/b.pdf?v=1\">B</a>\n</body>\n</html>\n";
        $write("{$packageQ}/site/index.html", $pageQ);
        $manifestQ = ['name' => $siteQ, 'formatVersion' => MarkRules::formatVersion(), 'files' => new stdClass(), 'served' => ['documentos/']];
        $write("{$packageQ}/pcs.json", (string) json_encode($manifestQ));
        $importQ = (new SiteImporter($packageQ, $siteQ, $viewRoot, $staticsRoot, $backupRoot))->import();
        $installedQ = json_decode((string) @file_get_contents("{$viewRoot}/{$siteQ}/pcs.json"), true);
        $check($importQ['ok'] && ($installedQ['served'] ?? null) === ['documentos/'], 'q4 un paquete con served se importa sin «no existe» y el instalado guarda served', (string) json_encode($importQ['problems'], JSON_UNESCAPED_UNICODE));
        $htmlQ = (new SiteRenderer($siteQ, "{$viewRoot}/{$siteQ}", "{$root}/cache-q"))->renderPage('index');
        $check(str_contains($htmlQ, 'class="zz-a" href="' . escape_html(baseurl('documentos/informe.pdf')) . '"') && str_contains($htmlQ, 'class="zz-b" href="' . escape_html(baseurl('documentos/sub/b.pdf?v=1')) . '"'), 'q5 el sitio reescribe lo servido a su raíz (baseurl), también «/documentos/…»', substr($htmlQ, (int) strpos($htmlQ, 'zz-a') - 20, 300));
        //La huella: sin served en el instalado, la vista se rehace y el enlace ya no se reescribe.
        $write("{$viewRoot}/{$siteQ}/pcs.json", (string) json_encode(array_diff_key((array) $installedQ, ['served' => true])));
        $htmlQ2 = (new SiteRenderer($siteQ, "{$viewRoot}/{$siteQ}", "{$root}/cache-q"))->renderPage('index');
        $check(str_contains($htmlQ2, 'class="zz-a" href="documentos/informe.pdf"'), 'q6 served entra en la huella de la vista compilada: al quitarlo, la página se rehace', substr($htmlQ2, (int) strpos($htmlQ2, 'zz-a') - 20, 200));
        $write("{$viewRoot}/{$siteQ}/pcs.json", (string) json_encode($installedQ));

        $write("{$packageQ}/pcs.json", (string) json_encode(array_diff_key($manifestQ, ['served' => true])));
        $withoutServed = (new SiteImporter($packageQ, 'zz-served-sin', $viewRoot, $staticsRoot, $backupRoot))->import();
        $check(!$withoutServed['ok'] && str_contains((string) json_encode($withoutServed['problems'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'documentos/informe.pdf» no existe'), 'q7 DISCRIMINANTE: sin served, el mismo paquete falla con «no existe»');
        $lostServed = (new SiteImporter($packageQ, $siteQ, $viewRoot, $staticsRoot, $backupRoot))->import();
        $check(!$lostServed['ok'] && str_contains((string) json_encode($lostServed['problems'], JSON_UNESCAPED_UNICODE), 'cambia served'), 'q8 un paquete que pierde el served del instalado es un cambio de contrato', (string) json_encode($lostServed['problems'], JSON_UNESCAPED_UNICODE));
        $write("{$packageQ}/pcs.json", (string) json_encode(array_merge($manifestQ, ['served' => ['admin/']])));
        $badQ = (new SiteImporter($packageQ, 'zz-served-mal', $viewRoot, $staticsRoot, $backupRoot))->import();
        $check(!$badQ['ok'] && !is_dir("{$viewRoot}/zz-served-mal") && str_contains((string) json_encode($badQ['problems'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'El prefijo servido «admin/» empieza por «admin»'), 'q9 un prefijo inválido hace fallar la importación diciendo cuál y por qué, sin colocar nada', (string) json_encode($badQ['problems'], JSON_UNESCAPED_UNICODE));

        $outQ = "{$root}/out/{$siteQ}";
        $exportQ = (new SiteExporter($siteQ, $outQ, false, $kit, "{$viewRoot}/{$siteQ}", "{$staticsRoot}/{$siteQ}", repositoryRoot: $repo))->export();
        $exportedQ = json_decode((string) @file_get_contents("{$outQ}/pcs.json"), true);
        $check($exportQ['ok'] && ($exportedQ['served'] ?? null) === ['documentos/'], 'q10 la exportación conserva served', (string) json_encode([$exportQ['problems'] ?? null, $exportedQ['served'] ?? null], JSON_UNESCAPED_UNICODE));
        $filesQ = ['pcs.json' => ['text' => (string) @file_get_contents("{$outQ}/pcs.json")]];
        foreach (PublicSite::filesIn("{$outQ}/site") as $relative) {
            $filesQ["site/{$relative}"] = ['text' => (string) file_get_contents("{$outQ}/site/{$relative}")];
        }
        $write("{$root}/served-check.json", (string) json_encode(['check' => $checkJsQ, 'files' => $filesQ, 'rules' => MarkRules::rules()], JSON_UNESCAPED_UNICODE));
        $updated = json_decode((string) shell_exec('node -e ' . escapeshellarg('const a=JSON.parse(require("fs").readFileSync(process.argv[1],"utf8")),m={exports:{}};new Function("module",a.check)(m);const r=m.exports.run(a.files,a.rules);process.stdout.write(JSON.stringify({manifest:r.generated["pcs.json"],problems:r.problems}))') . ' ' . escapeshellarg("{$root}/served-check.json") . ' 2>&1'), true);
        $updatedManifest = is_array($updated) ? json_decode((string) $updated['manifest'], true) : null;
        $notice = is_array($updated) ? array_filter($updated['problems'], fn (array $p): bool => $p['level'] === 'aviso' && $p['file'] === 'pcs.json' && str_contains($p['message'], 'lo sirve el proyecto')) : [];
        $docErrors = is_array($updated) ? array_filter($updated['problems'], fn (array $p): bool => $p['level'] === 'error' && str_contains($p['message'], 'documentos/')) : [];
        $check(($updatedManifest['served'] ?? null) === ['documentos/'] && count($notice) === 1 && count($docErrors) === 0, 'q11 «Actualizar el paquete» (check.js) conserva served, CHECK.html avisa de que la vista previa no lo abre y no da «no existe»', (string) json_encode([$updatedManifest['served'] ?? null, $updated['problems'] ?? $updated], JSON_UNESCAPED_UNICODE));
        $reimportQ = (new SiteImporter($outQ, $siteQ, $viewRoot, $staticsRoot, $backupRoot))->import();
        $check($reimportQ['ok'], 'q12 lo exportado vuelve a importarse: mismo contrato', (string) json_encode($reimportQ['problems'], JSON_UNESCAPED_UNICODE));
        echoTerminal(' ');

    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        if ($contactStandIn) {
            FormActionRegistry::remove('contact');
        }
        ResourceRegistry::swapForTesting($previousResources);
        MarkRegistry::swapForTesting($previousMarks);
        SiteContract::swapForTesting($previousContract[0]);
        SiteContract::swapFilesForTesting($previousContract[1]);
        SiteContract::swapHandledForTesting($previousContract[2]);
        $restoredContract = [SiteContract::all(), ['project' => SiteContract::projectFiles(), 'starter' => SiteContract::starterFiles()], SiteContract::handledAttributes()];
        $check($restoredContract === $toyContract && $toyContract[0] !== [], 'z3 al terminar, el contrato registrado vuelve a ser el del proyecto (el de juguete)', (string) json_encode($restoredContract, JSON_UNESCAPED_UNICODE));
        SiteContract::swapForTesting($realContract[0]);
        SiteContract::swapFilesForTesting($realContract[1]);
        SiteContract::swapHandledForTesting($realContract[2]);
        $left = SiteImporter::removeTree($root);
        (new SiteRenderer($site))->clearCache();
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
        foreach (array_diff(glob("{$appleFolder}/apple-touch-icon-*") ?: [], $appleBefore) as $appleLeft) {
            //RETORNO-IGNORADO: si no se borra, z2 lo dice.
            @unlink($appleLeft);
        }
        $appleNew = array_values(array_diff(glob("{$appleFolder}/apple-touch-icon-*") ?: [], $appleBefore));
        $check($appleNew === [], 'z2 lo que la suite añadió del apple-touch-icon a las subidas reales se retiró', (string) json_encode($appleNew));
        $relativeNew = array_values(array_diff($relativePaths(), $relativeBefore));
        foreach ($relativeNew as $relativeDirectory) {
            //RETORNO-IGNORADO: si no se borra, z4 lo dice.
            SiteImporter::removeTree($relativeDirectory);
        }
        if ($relativeNew !== []) {
            (new SiteRenderer($relativeSite))->clearCache();
        }
        $relativeLeft = array_values(array_diff($relativePaths(), $relativeBefore));
        $check($relativeLeft === [], "z4 lo que la orden real dejó de {$relativeSite} en el árbol (sitio, preparación o respaldo) se retiró", (string) json_encode(['dejado' => $relativeNew, 'queda' => $relativeLeft], \JSON_UNESCAPED_SLASHES));
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El sitio público por marcas (ADR 0084) sobre un paquete sintético: la importación y su rechazo sin tocar nada, las siete marcas pintadas, el escapado de {{campo}}, la caché por huella, la marca desconocida (vacía y anotada), el PHP del diseñador neutralizado, la exportación con el andamiaje del diseñador, el .zip, la comprobación de rastro, la ida y vuelta idéntica, el contrato estimado con su aviso, los ejemplos de publications sin fingir y lo global del framework por defecto, con sus exclusiones (H488), devolver solo site/ sobre el sitio instalado con su contrato (H549 e) y el encabezado de pendientes numerado (H551).')->setEffects([CliActions::EFFECT_FILES])->register();
