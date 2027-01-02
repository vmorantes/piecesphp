<?php

//Publicar el diseño del sitio desde la carpeta vigilada (SitePublisher y public-site-inbox, ADR 0110): lo que se recoge, lo que se
//rechaza sin tocar nada, los cortes, el historial y volver a una versión. Todo en un temporal, con su propia configuración.
//@areas nucleo

use PiecesPHP\Core\Config;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\Panel\SiteDesignLang;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\PublishFailure;
use PiecesPHP\PublicSite\PublishInbox;
use PiecesPHP\PublicSite\PublishNotice;
use PiecesPHP\PublicSite\PublishSettings;
use PiecesPHP\PublicSite\PublishState;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\ServerPaths;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SitePublisher;
use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\PublicSiteInboxTask;

CliActions::make('unit-tests:core/public-site-publish', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSitePublish] Publicar el diseño desde la carpeta vigilada\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $dump = fn (mixed $value): string => (string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
    $check = function (bool $condition, string $name, mixed $detail = '') use (&$passed, &$failed, $dump): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name} — " . mb_substr(is_string($detail) ? $detail : $dump($detail), 0, 2000));
        }
    };
    $must = function (bool $condition, string $what = 'la preparación de la prueba'): void {
        if (!$condition) {
            throw new \RuntimeException("falló {$what}, línea " . (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line'] ?? 0));
        }
    };

    $root = rtrim((string) realpath(sys_get_temp_dir()), '/') . '/zz-site-publish-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-publicado';
    $view = "{$root}/view";
    $statics = "{$root}/statics";
    $backups = "{$root}/respaldos";
    $inbox = "{$root}/buzon";
    $state = "{$root}/estado";
    $panel = "{$root}/panel";
    $config = ['enabled' => true, 'inbox' => $panel, 'state' => $state];
    $notices = [];

    $list = fn (string $directory): array => is_dir($directory) ? array_values(array_diff(scandir($directory) ?: [], ['.', '..'])) : [];
    $footprint = function (string ...$directories): string {
        $entries = [];
        foreach ($directories as $directory) {
            foreach (is_dir($directory) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) : [] as $item) {
                if ($item instanceof \SplFileInfo) {
                    $entries[] = $item->getPathname() . ($item->isLink() ? ' -> ' . readlink($item->getPathname()) : ($item->isDir() ? '/' : ' ' . hash_file('sha256', $item->getPathname())));
                }
            }
        }
        sort($entries, \SORT_STRING);
        return hash('sha256', implode("\n", $entries));
    };
    $installed = fn (): string => $footprint("{$view}/{$site}", "{$statics}/{$site}");
    $page = fn (string $body): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><link rel=\"stylesheet\" href=\"assets/css/zz.css\"></head>\n<body>\n<pcs-part name=\"menu\"></pcs-part>\n{$body}\n</body>\n</html>\n";
    $manifest = '{"name":"' . $site . '","formatVersion":' . MarkRules::formatVersion() . ',"files":{}}';
    $base = [
        'pcs.json' => $manifest,
        'DESIGN.md' => "# ZZ notas\n",
        'site/index.html' => $page('<p>ZZ inicio</p>'),
        'site/about.html' => $page('<p>ZZ sobre</p>'),
        'site/pages/servicios/web.html' => str_replace('assets/css', '../../assets/css', $page('<p>ZZ web</p>')),
        'site/parts/menu.html' => "<nav><b>ZZ</b></nav>\n",
        'site/assets/css/zz.css' => "p{color:red}\n",
    ];
    //Las entradas de un paquete: el de partida con estos cambios; null quita el archivo.
    $with = fn (array $changes): array => array_filter(array_merge($base, $changes), fn (mixed $content): bool => $content !== null);
    $zip = function (string $file, array $entries, ?callable $before = null) use ($must): string {
        SiteImporter::ensureDirectory(dirname($file));
        $archive = new \ZipArchive();
        $must($archive->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        foreach ($entries as $entry => $content) {
            $must($archive->addFromString((string) $entry, $content));
        }
        if ($before !== null) {
            $before($archive);
        }
        $must($archive->close());
        return $file;
    };
    $publisher = fn (): SitePublisher => new SitePublisher($site, $view, $statics, $backups, "{$root}/cache");
    $run = fn (bool $onlyCheck = false): array => $publisher()->processInbox($onlyCheck);
    $drop = fn (string $name, array $changes = [], ?callable $before = null): string => $zip("{$inbox}/{$name}", $with($changes), $before);
    $results = fn (array $pass): array => array_column($pass['items'], 'result');
    $empty = function () use ($inbox, $panel): void {
        SiteImporter::removeTree($panel); //RETORNO-IGNORADO: si queda algo, lo nota la prueba
        SiteImporter::removeTree($inbox); //RETORNO-IGNORADO: si queda algo, lo nota la prueba
        SiteImporter::ensureDirectory($inbox);
    };
    $mirror = function (array $changes = []) use ($inbox, $with): void {
        foreach ($with(['pcs.json' => null, 'DESIGN.md' => null] + $changes) as $file => $content) {
            SiteImporter::write("{$inbox}/" . substr((string) $file, 5), $content);
        }
    };
    //Una pasada en otro proceso, que muere en ese paso.
    $cut = function (string $step, ?callable $how = null) use ($run, $must): int {
        $child = pcntl_fork();
        if ($child === 0) {
            SitePublisher::stepForTesting(function (string $given) use ($step, $how): void {
                if ($given === $step) {
                    $how !== null ? $how() : posix_kill(posix_getpid(), \SIGKILL);
                }
            });
            try {
                $run(); //RETORNO-IGNORADO: el proceso muere dentro
            } finally {
                posix_kill(posix_getpid(), \SIGTERM); //RETORNO-IGNORADO: no llegó al paso; el padre lo ve por la señal
            }
        }
        $status = 0;
        $must($child > 0 && pcntl_waitpid($child, $status) === $child, 'lanzar la pasada que muere');
        return pcntl_wifsignaled($status) ? (int) pcntl_wtermsig($status) : -1;
    };

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
    PublishSettings::configForTesting($config);
    PublishSettings::noticeForTesting(function (string $message) use (&$notices): void {
        $notices[] = $message;
    });
    SitePublisher::runnerForTesting(['owner' => posix_geteuid()]);
    PublishInbox::nowForTesting(time() + 120);
    try {
        foreach ([$view, $statics] as $directory) {
            SiteImporter::ensureDirectory($directory);
        }
        foreach ($base as $file => $content) {
            SiteImporter::write("{$root}/partida/{$file}", $content);
        }
        $start = (new SiteImporter("{$root}/partida", $site, $view, $statics, $backups, null, "{$root}/cache"))->import();
        $must($start['ok'], 'colocar el sitio de partida: ' . $dump($start['problems']));
        $first = $installed();

        echoTerminal('[1/9] Apagado, mal configurado o con quien no debe: no se toca nada');
        PublishSettings::configForTesting(['enabled' => false] + $config);
        $off = $run();
        $upload = $zip("{$root}/subidas/a.zip", $base);
        $check($off['status'] === SitePublisher::STATUS_DISABLED && $off['ok'] && !is_dir($panel) && !is_dir($state) && !SitePublisher::isEnabled() && PublicSiteInboxTask::launch([], $publisher()) === 0, 'a1 apagado: lo dice, sale con 0 y no crea ninguna carpeta', $off);
        $check(!$publisher()->enqueue($upload, 1, 'zz')['ok'] && !is_dir($panel) && $publisher()->pending() === [] && $publisher()->history() === [], 'a2 apagado, tampoco se deja nada en cola');
        $notices = [];
        PublishSettings::configForTesting(['enabled' => 1, 'max_files' => '5000', 'max_bytes' => 0, 'pending' => -1, 'inbox' => '../fuera', 'state' => 5]);
        $check(!SitePublisher::isEnabled() && SitePublisher::limits() === PublishSettings::DEFAULT_LIMITS && PublishSettings::inboxDirectory() === rtrim(basepath(''), '/') . '/' . PublishSettings::DEFAULT_INBOX && PublishSettings::stateDirectory() === rtrim(basepath(''), '/') . '/' . PublishSettings::DEFAULT_STATE && count($notices) === 6, 'a3 un valor que no vale: el de fábrica, y un aviso por cada uno', $notices);
        $wrong = [];
        SiteImporter::ensureDirectory("{$root}/real");
        $must(symlink("{$root}/real", "{$root}/otra-ruta"));
        foreach (['la misma' => [$panel, $panel], 'una dentro' => [$panel, "{$panel}/estado"], 'la otra dentro' => ["{$state}/buzon", $state], 'la misma por un enlace' => ["{$root}/real/x", "{$root}/otra-ruta/x"], 'en statics' => [basepath('statics') . '/zz-buzon', $state], 'statics' => ['statics', $state], 'app/view' => [$panel, 'app/view'], 'dentro de app/view' => [$panel, 'app/view/zz'], 'la que contiene el sitio' => [$panel, 'app']] as $name => [$one, $other]) {
            PublishSettings::configForTesting(['inbox' => $one, 'state' => $other] + $config);
            $pass = $run();
            if ($pass['status'] !== SitePublisher::STATUS_REFUSED || $pass['ok'] || $publisher()->inboxProblem() === null || $publisher()->enqueue($upload, 1, 'zz')['ok']) {
                $wrong[$name] = $pass;
            }
        }
        PublishSettings::configForTesting($config);
        $check($wrong === [] && !is_dir($panel) && !is_dir($state), 'a4 dos carpetas que se pisan, o donde está el sitio: no se publica ni se encola nada', $wrong);
        $wrong = [];
        foreach (['por HTTP' => ['sapi' => 'fpm-fcgi'], 'como root' => ['user' => 0, 'owner' => 0], 'con otro dueño' => ['owner' => posix_geteuid() + 1], 'sin posix' => ['posix' => false]] as $name => $runner) {
            SitePublisher::runnerForTesting($runner + ['owner' => posix_geteuid()]);
            $pass = $run();
            if ($pass['status'] !== SitePublisher::STATUS_REFUSED || PublicSiteInboxTask::launch([], $publisher()) !== 1 || SitePublisher::runnerProblem() === null) {
                $wrong[$name] = $pass;
            }
        }
        SitePublisher::runnerForTesting(['owner' => posix_geteuid()]);
        $check($wrong === [] && !is_dir($state), 'a5 por HTTP, como root, con otro dueño o sin posix, se niega el propio método', $wrong);
        $check(PublicSiteInboxTask::launch(['check' => 'si'], $publisher()) === 1 && PublicSiteInboxTask::launch(['cheq' => 'yes'], $publisher()) === 1 && !is_dir($state), 'a6 un argumento mal escrito no publica');
        $none = (new SitePublisher('zz-no-esta', $view, $statics, $backups))->processInbox();
        $check($none['status'] === SitePublisher::STATUS_NO_SITE && !$none['ok'] && (new SitePublisher('', $view, $statics, $backups))->processInbox()['status'] === SitePublisher::STATUS_NO_SITE, 'a7 encendido y sin sitio activo: lo dice', $none);
        $check((fileperms($state) & 07777) === 02750 && (fileperms("{$state}/work") & 0777) === 0700 && $run()['ok'] && PublicSiteInboxTask::launch([], $publisher()) === 0, 'a8 la carpeta de estado nace cerrada a los demás, y sin nada en cola sale con 0', decoct((int) fileperms($state)));
        echoTerminal(' ');

        //La del diseñador ya existe: la crea quien lleva el servidor.
        SiteImporter::ensureDirectory($inbox);
        $config['sftp'] = $inbox;
        PublishSettings::configForTesting($config);
        echoTerminal('[2/9] Un zip: del panel y por la carpeta');
        $queued = $publisher()->enqueue($upload, 7, "zz\u{7}ana", false, 'Mi <b>diseño</b>.zip');
        $waiting = $publisher()->pending();
        $check($queued['ok'] && is_file($upload) && count($waiting) === 1 && $waiting[0]['id'] === $queued['id'] && $waiting[0]['origin'] === 'panel' && $waiting[0]['readyIn'] === 0 && $waiting[0]['who'] === ['id' => 7, 'username' => 'zzana'] && $waiting[0]['name'] === 'Mi <b>diseño</b>.zip' && !$waiting[0]['running'], 'b1 el panel lo deja en cola, listo, con quién y con su nombre', [$queued, $waiting]);
        PublishInbox::nowForTesting(time());
        $check(!$publisher()->isStale(), 'b2 con una pasada reciente, la tarea corre');
        PublishInbox::nowForTesting(time() + 120 + 302);
        $check($publisher()->isStale(), 'b2b GUARDA: a los cinco minutos sin ninguna pasada, sí, haya o no algo en cola');
        PublishInbox::nowForTesting(time() + 120);
        $same = $run();
        $check($results($same) === ['unchanged'] && $same['ok'] && $installed() === $first && $list("{$state}/published") === [] && $list("{$state}/initial") === [] && $list($inbox) === [] && $list($backups) === [] && $publisher()->history()[0]['id'] === $queued['id'], 'b3 el mismo diseño: «sin cambios», sin gastar respaldo ni versión', $same);
        $drop('Diseño nuevo.ZIP', ['site/about.html' => $page('<p>ZZ sobre 2</p>'), 'site/nueva.html' => $page('<p>ZZ nueva</p>'), 'site/assets/js/zz.js' => "let zz = 1;\n"]);
        PublishInbox::nowForTesting(time() + 49);
        $quiet = $run();
        $early = $publisher()->pending();
        $check($quiet['items'] === [] && $installed() === $first && ($early[0]['readyIn'] ?? 0) >= 10, 'b4 uno por SFTP a los 49 s no se recoge', $early);
        PublishInbox::nowForTesting(time() + 120);
        $published = $run();
        $second = $installed();
        $history = $publisher()->history();
        $check($results($published) === ['published'] && $published['ok'] && str_contains((string) file_get_contents("{$view}/{$site}/pages/about.html"), 'ZZ sobre 2') && $published['items'][0]['changes'] === ['first' => false, 'added' => ['site/assets/js/zz.js', 'site/nueva.html'], 'changed' => ['site/about.html'], 'removed' => [], 'counts' => ['added' => 2, 'changed' => 1, 'removed' => 0]], 'b5 al minuto se publica, y dice qué cambió', $published);
        $check($early[0]['id'] === $history[0]['id'] && count($history) === 3 && $history[0]['restorable'] && $history[0]['downloadable'] && !$history[1]['restorable'] && $history[2]['origin'] === SitePublisher::ORIGIN_INITIAL && $history[2]['restorable'] && is_file((string) $publisher()->packageOf($history[0]['id'])), 'b6 en el historial, con el id de la cola; y el sitio de antes, al final', $history);
        $text = (string) file_get_contents("{$inbox}/_Diseño nuevo.RESULTADO.txt");
        $check($list($inbox) === ['_Diseño nuevo.RESULTADO.txt'] && str_starts_with($text, "PUBLICADO\r\n") && str_contains($text, 'Nuevos (2):') && $list("{$state}/work") === [] && !is_file("{$state}/current.json"), 'b7 su resultado queda junto a donde lo dejó, y el .zip ya no está', $text);
        $big = $zip("{$root}/subidas/grande.zip", $base);
        SiteImporter::write("{$root}/subidas/no.zip", 'no soy un zip');
        PublishSettings::configForTesting(['max_upload' => (int) filesize($big) - 1] + $config);
        $drop('gordo.zip');
        $heavy = $run();
        $check(!$publisher()->enqueue($big, 1, 'zz')['ok'] && !$publisher()->enqueue("{$root}/subidas/no.zip", 1, 'zz')['ok'] && !$publisher()->enqueue("{$root}/subidas/no-esta.zip", 1, 'zz')['ok'] && $results($heavy) === ['rejected'] && str_contains($dump($heavy), 'pesa más de') && $installed() === $second, 'b8 uno que pesa más del tope, o que no es un zip, ni entra ni se abre', $heavy);
        PublishSettings::configForTesting(['pending' => 1] + $config);
        $fits = $publisher()->enqueue($upload, 1, 'zz');
        $extra = $publisher()->enqueue($upload, 2, 'zz');
        $check($fits['ok'] && !$extra['ok'] && $publisher()->inboxDirectory() === $panel, 'b9 la cola tiene tope');
        PublishSettings::configForTesting($config);
        $empty();
        echoTerminal(' ');

        echoTerminal('[3/9] Lo que no vale: se rechaza y el sitio queda igual, byte a byte');
        //De aquí en adelante, el sitio de partida.
        $must($publisher()->enqueue($upload, 1, 'zz', true)['ok'] && $results($run()) === ['published'] && $installed() === $first, 'volver al sitio de partida');
        $html = $base['site/index.html'];
        $lying = $drop('miente.zip', ['site/assets/a.css' => str_repeat('a', 50000)]);
        SiteImporter::write($lying, str_replace(pack('V', 50000), pack('V', 10), (string) file_get_contents($lying)));
        $drop('sube.zip', ['../fuera.txt' => 'x']);
        $drop('absoluta.zip', ['/zz-fuera.txt' => 'x']);
        $drop('codigo.zip', ['site/assets/zz.php' => '<?php echo 1;']);
        $drop('enlace.zip', ['site/assets/zz' => '../../fuera'], fn (\ZipArchive $archive): bool => $archive->setExternalAttributesName('site/assets/zz', \ZipArchive::OPSYS_UNIX, 0120777 << 16));
        $drop('html.zip', ['site/<img src=x onerror=zz(1)>.html' => $html]);
        $drop('nombre-de-otro.zip', ['pcs.json' => str_replace($site, 'zz-otro', $manifest)]);
        SiteImporter::write("{$inbox}/roto.zip", 'PK roto');
        $secret = "{$root}/secreto.zip";
        $zip($secret, $with(['site/about.html' => $page('<p>SECRETO</p>')]));
        $must(symlink($secret, "{$inbox}/simbolico.zip") && link($secret, "{$inbox}/duro.zip") && posix_mkfifo("{$inbox}/tuberia.zip", 0600));
        $before = [$installed(), $footprint($backups)];
        $names = fn (): array => array_values(array_filter($list($inbox), fn (string $name): bool => str_ends_with($name, '.zip')));
        $dry = $run(true);
        $check(count($dry['items']) === 11 && array_unique($results($dry)) === ['rejected'] && count($names()) === 11 && count($list($inbox)) === 11, 'c0 check=yes dice que los rechazaría y no toca ninguno', $dry);
        $bad = $run();
        $check(count($bad['items']) === 11 && array_unique($results($bad)) === ['rejected'] && !$bad['ok'] && [$installed(), $footprint($backups)] === $before, 'c1 once zips que no valen: once rechazos', $bad);
        $check(!file_exists("{$root}/fuera.txt") && !file_exists("{$inbox}/fuera.txt") && !file_exists("{$state}/fuera.txt") && is_file($secret) && $list("{$state}/work") === [] && $names() === [], 'c2 nada se escribe fuera, y del enlace se quita el enlace, no el archivo');
        $byName = array_column($bad['items'], null, 'name');
        $check(str_contains($dump($byName['simbolico.zip'] ?? ''), 'enlace simbólico') && str_contains($dump($byName['duro.zip'] ?? ''), 'enlace duro') && str_contains($dump($byName['miente.zip'] ?? ''), 'tamaño que dice') && str_contains($dump($byName['codigo.zip'] ?? ''), 'zz.php') && str_contains($dump($byName['html.zip'] ?? ''), '<img src=x onerror=zz(1)>') && ($byName['roto.zip']['problems'][0]['file'] ?? '') === 'roto.zip' && (array_column($dry['items'], null, 'name')['roto.zip']['problems'][0]['file'] ?? '') === 'roto.zip', 'c3 cada uno con su motivo; el HTML de un nombre llega tal cual, sin escapar', $byName);
        $check(!str_contains($dump($publisher()->history()) . implode('', array_map(fn (string $name): string => (string) file_get_contents("{$inbox}/{$name}"), $list($inbox))), $root), 'c4 ni el historial ni los resultados llevan una ruta del servidor');
        $check(count($list("{$state}/rejected")) === PublishState::PACKAGES_KEPT && count($list($inbox)) === PublishInbox::RESULTS_KEPT, 'c5 se guardan los cinco últimos rechazados y los diez últimos resultados', [$list("{$state}/rejected"), $list($inbox)]);
        $foreign = $byName['nombre-de-otro.zip']['problems'] ?? [];
        $check(count($foreign) === 1 && $foreign[0]['message'] === 'Este paquete es de otro sitio, «zz-otro».' && $foreign[0]['fix'] === 'Si es el diseño de este, que el diseñador devuelva solo site/ (y DESIGN.md).' && (array_column($dry['items'], null, 'name')['nombre-de-otro.zip']['problems'] ?? []) === $foreign, 'c3b GUARDA: el paquete de otro sitio lo dice, y es lo único que dice; check=yes, igual', $foreign);
        $empty();
        $drop('enorme.zip', ['pcs.json' => (string) json_encode(['name' => 'zz-otro', 'files' => ['x' => str_repeat('a', SiteImporter::MANIFEST_MAX_BYTES)]])]);
        $huge = $run();
        $check($results($huge) === ['rejected'] && str_contains($dump($huge), 'pcs.json pasa de') && !str_contains($dump($huge), 'otro sitio'), 'c3c GUARDA: un pcs.json enorme se rechaza por su tamaño, sin abrirlo para ver de quién es', $huge);
        $lastRejected = array_values(array_filter($publisher()->history(), fn (array $e): bool => $e['result'] === 'rejected' && $e['downloadable']))[0];
        $check(!$lastRejected['restorable'] && !$publisher()->enqueueRestore($lastRejected['id'], 1, 'zz')['ok'], 'c6 un rechazado se puede descargar, y no publicar');
        $empty();
        $drop('sin-una.zip', ['site/about.html' => null]);
        $before = $installed();
        $lost = $run();
        $check($results($lost) === ['rejected'] && $installed() === $before && str_contains($dump($lost), 'site/about.html') && str_contains($dump($lost), 'casilla de quitarlas') && !str_contains($dump($lost), 'remove-pages'), 'd1 si falta una página que estaba, se rechaza, la nombra y dice qué hacer', $lost);
        $zip("{$root}/subidas/sin-una.zip", $with(['site/about.html' => null]));
        $must($publisher()->enqueue("{$root}/subidas/sin-una.zip", 1, 'zz', true)['ok']);
        $removed = $run();
        $saved = array_filter($list($backups), fn (string $name): bool => is_file("{$backups}/{$name}/view/pages/about.html"));
        $check($results($removed) === ['published'] && !is_file("{$view}/{$site}/pages/about.html") && $saved !== [] && ($removed['items'][0]['changes']['removed'] ?? []) === ['site/about.html'] && !str_contains($dump($removed), 'remove-pages'), 'd2 con la casilla del panel, se quita y queda en el respaldo', $removed);
        $drop('cambia.zip', ['site/about.html' => $page('<p>COPIADO</p>')]);
        $placed = '';
        $isRewritten = false;
        SitePublisher::stepForTesting(function (string $step) use ($drop, $page, $inbox, $view, $site, &$placed, &$isRewritten): void {
            if ($step === 'copied' && !$isRewritten) {
                $isRewritten = true;
                //PHP ve las fechas por segundos, y el sistema reutiliza el inodo: lo de verdad lleva un minuto quieto.
                sleep(1); //RETORNO-IGNORADO: una señal lo acorta, y la prueba lo nota
                unlink("{$inbox}/cambia.zip"); //RETORNO-IGNORADO: si no se va, se reescribe encima
                $drop('cambia.zip', ['site/about.html' => $page('<p>REESCRITO</p>')]);
            }
            $placed .= $step === 'placed' ? (string) file_get_contents("{$view}/{$site}/pages/about.html") : '';
        });
        $copied = $run();
        SitePublisher::stepForTesting(function (string $step) use ($view, $site, &$placed): void {
            $placed .= $step === 'placed' ? (string) file_get_contents("{$view}/{$site}/pages/about.html") : '';
        });
        $later = is_file("{$inbox}/cambia.zip") ? $results($run()) : [];
        SitePublisher::stepForTesting(null);
        $check(array_merge($results($copied), $later) === ['published', 'published'] && strpos($placed, 'COPIADO') < strpos($placed, 'REESCRITO') && str_contains($placed, 'COPIADO'), 'd3 reescrito después de copiarlo: se publica lo copiado, y el nuevo es otro elemento', [$copied, $later, $placed]);
        $drop('pasada.zip');
        PublishInbox::beforeOpenForTesting(function (string $path) use ($secret): void {
            unlink($path); //RETORNO-IGNORADO: si no se va, falla el enlace, y la prueba
            symlink($secret, $path); //RETORNO-IGNORADO: ídem
            PublishInbox::beforeOpenForTesting(null);
        });
        $raced = $run();
        $check($raced['items'] === [] && $results($run()) === ['rejected'] && !str_contains((string) file_get_contents("{$view}/{$site}/pages/about.html"), 'SECRETO') && is_file($secret), 'd4 cambiado por un enlace entre mirarlo y abrirlo, no se lee', $raced);
        $empty();
        $private = "{$root}/privada";
        $zip("{$private}/mismo-nombre.zip", $with(['site/about.html' => $page('<p>PRIVADO</p>')]));
        $must(chmod("{$private}/mismo-nombre.zip", 0600));
        $drop('mismo-nombre.zip', ['site/about.html' => $page('<p>del diseñador</p>')]);
        $where = getcwd();
        $passes = [];
        foreach (['seen', 'copy'] as $moment) {
            $isSwapped = false;
            SitePublisher::stepForTesting(function (string $step) use ($moment, $inbox, $private, $root, $must, &$isSwapped): void {
                if ($step === $moment && !$isSwapped) {
                    $isSwapped = true;
                    $must(rename($inbox, "{$root}/apartada") && symlink($private, $inbox), 'cambiar la carpeta por un enlace');
                }
            });
            $passes[$moment] = $results($run());
            $must($isSwapped && unlink($inbox) && rename("{$root}/apartada", $inbox));
        }
        SitePublisher::stepForTesting(null);
        $check($passes === ['seen' => [], 'copy' => ['published']] && $list($private) === ['mismo-nombre.zip'] && str_contains((string) file_get_contents("{$view}/{$site}/pages/about.html"), 'del diseñador') && !is_file("{$inbox}/mismo-nombre.zip") && getcwd() === $where, 'd5 GUARDA: cambiada la carpeta por un enlace a mitad de pasada, ni se lee ni se borra nada de la otra', [$passes, $list($private)]);
        PublishSettings::configForTesting(['max_files' => 5] + $config);
        for ($i = 0; $i < 24; $i++) {
            SiteImporter::write("{$inbox}/.oculto-{$i}", 'x');
            SiteImporter::write("{$panel}/.oculto-{$i}", 'x');
        }
        $pass = $run();
        $crowded = $publisher()->inboxProblem();
        PublishSettings::configForTesting($config);
        $shared = $publisher()->sftpProblem();
        $must(SiteImporter::removeTree($panel) === 0);
        $check(!$pass['ok'] && str_contains($dump($pass['notes']), 'no se ven todos') && str_contains((string) $shared, 'no se ven todos') && str_contains((string) $crowded, 'no se ven todos') && $publisher()->inboxProblem() === null, 'd6 con demasiados nombres en la carpeta, lo dicen la tarea y el panel', [$pass, $crowded]);
        $empty();
        $drop('verboso.zip', ['site/index.html' => $page(implode("\n", array_map(fn (int $i): string => "<a href=\"no-esta-{$i}-" . str_repeat('x', 5000) . '.html">x</a>', range(1, 90))))]);
        $must($results($run()) === ['rejected']);
        $entry = $publisher()->history()[0];
        $check(strlen($dump($entry)) < 40000 && count($entry['problems']) > 0 && $entry['moreProblems'] > 0, 'd7 lo que se guarda de un rechazo tiene tope de tamaño, y dice cuántos faltan', strlen($dump($entry)));
        $empty();
        echoTerminal(' ');

        echoTerminal('[4/9] El espejo: el site/ del diseñador, suelto en la carpeta');
        $mirror(['site/about.html' => $page('<p>ZZ espejo</p>')]);
        SiteImporter::write("{$inbox}/.DS_Store", 'x');
        SiteImporter::write("{$inbox}/_notas/a.txt", 'x');
        PublishInbox::nowForTesting(time() + 49);
        $check($run()['items'] === [] && ($publisher()->pending()[0]['kind'] ?? '') === 'mirror', 'e1 a los 49 s sin cambios no se recoge');
        PublishInbox::nowForTesting(time() + 120);
        $mirrored = $run();
        $check($results($mirrored) === ['published'] && str_contains((string) file_get_contents("{$view}/{$site}/pages/about.html"), 'ZZ espejo') && is_file("{$inbox}/about.html") && is_file("{$inbox}/pages/servicios/web.html") && str_starts_with((string) file_get_contents("{$inbox}/_RESULTADO.txt"), 'PUBLICADO') && is_file((string) $publisher()->packageOf($mirrored['items'][0]['id'])) && $mirrored['items'][0]['problems'] === [], 'e2 se publica, se guarda como zip y la copia del diseñador se queda', $mirrored);
        $count = count($publisher()->history());
        $must(touch("{$inbox}/about.html"));
        $check($run()['items'] === [] && $publisher()->pending() === [] && count($publisher()->history()) === $count, 'e3 igual que lo último: no se hace nada, ni al tocar un archivo sin cambiarlo');
        $must(unlink("{$inbox}/about.html"));
        $before = $installed();
        $check($results($run()) === ['rejected'] && $run()['items'] === [] && $run()['items'] === [] && $installed() === $before && str_contains((string) file_get_contents("{$inbox}/_RESULTADO.txt"), 'site/about.html'), 'e4 a medio subir se rechaza una vez, no una por minuto');
        $wrong = [];
        foreach (['un enlace' => fn (): bool => symlink($secret, "{$inbox}/assets/zz.txt"), 'una carpeta enlazada' => fn (): bool => symlink($root, "{$inbox}/assets/zz.txt"), 'un enlace duro' => fn (): bool => link($secret, "{$inbox}/assets/zz.txt"), 'una tubería' => fn (): bool => posix_mkfifo("{$inbox}/assets/zz.txt", 0600), 'una carpeta que no se lee' => fn (): bool => mkdir("{$inbox}/assets/zz.txt", 0000), 'un nombre raro' => fn (): bool => touch("{$inbox}/assets/zz\u{202E}a.txt")] as $name => $make) {
            $empty();
            $mirror(['site/about.html' => $page("<p>{$name}</p>")]);
            $must($make());
            $pass = $run();
            if ($results($pass) !== ['rejected'] || $installed() !== $before || !str_contains($dump($pass), 'assets/zz')) {
                $wrong[$name] = $pass;
            }
            if (is_dir("{$inbox}/assets/zz.txt") && !is_link("{$inbox}/assets/zz.txt")) {
                $must(chmod("{$inbox}/assets/zz.txt", 0700));
            }
        }
        $check($wrong === [] && is_file($secret), 'e5 un enlace, simbólico o duro, una tubería, una carpeta que no se lee o un nombre raro: rechazado', $wrong);
        $empty();
        $mirror(['site/about.html' => $page('<p>con código</p>')]);
        SiteImporter::write("{$inbox}/assets/js/zz.php", '<?php echo 1;');
        SiteImporter::write("{$inbox}/assets/js/zz-dos.php", '<?php echo 1;');
        $inWork = [];
        $look = function () use ($state, &$inWork): void {
            foreach (is_dir("{$state}/work") ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$state}/work", \FilesystemIterator::SKIP_DOTS)) : [] as $item) {
                $inWork[] = $item instanceof \SplFileInfo ? $item->getFilename() : '';
            }
        };
        //Se mira cada archivo justo antes de copiarlo, y en cada paso.
        SitePublisher::stepForTesting(fn (string $step) => $look());
        PublishInbox::beforeOpenForTesting(fn (string $path) => $look());
        $coded = $run();
        SitePublisher::stepForTesting(null);
        PublishInbox::beforeOpenForTesting(null);
        $must(touch("{$inbox}/about.html", time() - 5));
        $signal = $cut('copied');
        $look();
        $check($results($coded) === ['rejected'] && str_contains($dump($coded), 'assets/js/zz.php') && str_contains($dump($coded), 'assets/js/zz-dos.php') && $signal !== \SIGKILL && !in_array('zz.php', $inWork, true) && $installed() === $before, 'e5b GUARDA: un espejo con un archivo que el servidor ejecutaría se rechaza antes de copiar nada: nunca está en la carpeta de trabajo', [$coded, $signal, array_unique($inWork)]);
        $run(); //RETORNO-IGNORADO: recoge lo que dejara la pasada cortada
        $empty();
        $mirror(['site/about.html' => $page('<p>carpeta con punto</p>')]);
        SiteImporter::write("{$inbox}/assets/fonts/Inter.var/licencia.txt", 'ZZ');
        $check($results($run()) === ['published'] && is_file("{$statics}/{$site}/fonts/Inter.var/licencia.txt"), 'e5c una carpeta que acaba como un archivo no admitido se publica, como al importar');
        $before = $installed();
        $empty();
        $mirror(['site/about.html' => $page('<p>uno</p>')]);
        PublishSettings::configForTesting(['max_files' => 3] + $config);
        $few = $run();
        PublishSettings::configForTesting(['max_bytes' => 100] + $config);
        $light = $run();
        PublishSettings::configForTesting($config);
        $check($results($few) === ['rejected'] && str_contains($dump($few), 'más de 3 archivos') && $results($light) === ['rejected'] && str_contains($dump($light), 'pesa más de') && $installed() === $before, 'e6 con más archivos o más peso que los topes, rechazado', [$few, $light]);
        $empty();
        $mirror(['site/about.html' => $page('<p>inquieto</p>')]);
        $restless = [];
        for ($i = 1; $i <= 4; $i++) {
            PublishInbox::beforeOpenForTesting(function (string $path) use ($inbox, $i, $page): void {
                file_put_contents("{$inbox}/index.html", $page('<p>' . str_repeat('vuelta ', $i) . '</p>')); //RETORNO-IGNORADO: sin el cambio, la prueba falla
                PublishInbox::beforeOpenForTesting(null);
            });
            $restless[] = [$run()['items'], is_file("{$inbox}/_RESULTADO.txt")];
        }
        PublishInbox::beforeOpenForTesting(null);
        $check(array_column($restless, 0) === [[], [], [], []] && array_column($restless, 1) === [false, false, true, true] && $installed() === $before && str_contains((string) file_get_contents("{$inbox}/_RESULTADO.txt"), 'TODAVÍA NO'), 'e7 si cambia mientras se copia, se deja para la siguiente; a la tercera, un aviso', $restless);
        $check($results($run()) === ['published'], 'e8 y al quedarse quieto se publica');
        $published = $page('<p>' . str_repeat('vuelta ', 4) . '</p>');
        for ($i = 1; $i <= 3; $i++) {
            PublishInbox::beforeOpenForTesting(function (string $path) use ($inbox, $i, $page): void {
                file_put_contents("{$inbox}/index.html", $page('<p>otra ' . str_repeat('vez ', $i) . '</p>')); //RETORNO-IGNORADO: sin el cambio, la prueba falla
                PublishInbox::beforeOpenForTesting(null);
            });
            touch("{$inbox}/about.html", time() - $i); //RETORNO-IGNORADO: sin el cambio, la prueba falla
            $must($run()['items'] === []);
        }
        PublishInbox::beforeOpenForTesting(null);
        $must(str_starts_with((string) file_get_contents("{$inbox}/_RESULTADO.txt"), 'TODAVÍA NO') && file_put_contents("{$inbox}/index.html", $published) !== false);
        $check($run()['items'] === [] && str_starts_with((string) file_get_contents("{$inbox}/_RESULTADO.txt"), 'SIN CAMBIOS'), 'e8b si al final queda como lo publicado, el aviso de que cambiaba se quita', (string) file_get_contents("{$inbox}/_RESULTADO.txt"));
        $empty();
        $mirror(['site/about.html' => $page('<p>fallo del servidor</p>')]);
        $must(chmod($statics, 0500));
        $failed1 = $run();
        $must(chmod($statics, 0755));
        $quiet = $run()['items'];
        $empty();
        sleep(1); //RETORNO-IGNORADO: PHP ve las fechas por segundos, y el sistema reutiliza el inodo
        $mirror(['site/about.html' => $page('<p>fallo del servidor</p>')]);
        $again = $run();
        $check($results($failed1) === ['rejected'] && $quiet === [] && $results($again) === ['published'], 'e8c GUARDA: rechazado por un fallo del servidor, subir lo mismo otra vez lo publica', [$failed1, $quiet, $again]);
        $drop('a-la-vez.zip', ['site/about.html' => $page('<p>zip</p>')]);
        $must(file_put_contents("{$inbox}/index.html", $page('<p>con el zip</p>')) !== false);
        $both = $run();
        $check(count($both['items']) === 2 && array_unique($results($both)) === ['published'], 'e9 un zip y un espejo a la vez son dos elementos', $both);
        $empty();
        echoTerminal(' ');

        echoTerminal('[5/9] Dos pasadas a la vez, y una que muere en cada paso');
        $drop('candado.zip', ['site/about.html' => $page('<p>candado</p>')]);
        $holder = fopen("{$state}/.lock", 'c');
        if ($holder === false) {
            throw new \RuntimeException('no se pudo tomar el candado');
        }
        $must(flock($holder, \LOCK_EX | \LOCK_NB));
        $before = $installed();
        $busy = $run();
        $check($busy['status'] === SitePublisher::STATUS_BUSY && $busy['ok'] && $installed() === $before && is_file("{$inbox}/candado.zip"), 'f1 con otra pasada en marcha no se hace nada, y sale con 0', $busy);
        $must(fclose($holder));
        $must($results($run()) === ['published']);
        $empty();
        foreach (['copied' => 'published', 'discarded' => 'published', 'checking' => 'rejected', 'opened' => 'rejected', 'checked' => 'rejected', 'placing' => 'rejected', 'placed' => 'published', 'stored' => 'published', 'archived' => 'published'] as $step => $expected) {
            $drop("corte-{$step}.zip", ['site/about.html' => $page("<p>corte {$step}</p>")]);
            $signal = $cut($step);
            $running = array_values(array_filter($publisher()->pending(), fn (array $item): bool => $item['running']));
            $id = $running[0]['id'] ?? '';
            $wasKnown = in_array($id, array_column($publisher()->history(), 'id'), true);
            //La cola sigue detrás.
            $drop("detras-{$step}.zip", ['site/about.html' => $page("<p>detrás {$step}</p>")]);
            $next = $run();
            $entries = array_values(array_filter($publisher()->history(), fn (array $e): bool => $e['id'] === $id));
            $isHeavy = !in_array($step, ['checking', 'opened', 'checked'], true) || str_contains($dump($entries), SitePublisher::TOO_HEAVY_MESSAGE);
            $check($signal === \SIGKILL && count($running) === 1 && $wasKnown === ($step === 'archived') && count($entries) === 1 && $entries[0]['result'] === $expected && $isHeavy && str_contains((string) file_get_contents("{$view}/{$site}/pages/about.html"), "detrás {$step}") && is_file("{$inbox}/_corte-{$step}.RESULTADO.txt") && $names() === [] && $list("{$state}/work") === [] && !is_file("{$state}/current.json") && $run()['items'] === [], "f2 cortada en «{$step}»: la siguiente dice «{$expected}» y sigue con la cola", [$signal, $running, $wasKnown, $next, $entries]);
            $empty();
        }
        $drop('disco-lleno.zip', ['site/about.html' => $page('<p>disco lleno</p>')]);
        $before = $installed();
        SitePublisher::stepForTesting(fn (string $step) => $step === 'discarded' ? $must(chmod($state, 0550)) : null);
        $full = $run();
        SitePublisher::stepForTesting(null);
        $must(chmod($state, 02750));
        $told = $run();
        $check(!$full['ok'] && $results($told) === ['rejected'] && $installed() === $before && $publisher()->history()[0]['result'] === 'rejected' && $publisher()->history()[0]['downloadable'] && is_file("{$inbox}/_disco-lleno.RESULTADO.txt") && $run()['items'] === [], 'f2b GUARDA: si no se pudo escribir nada más tras recogerlo, la siguiente lo cuenta: no se pierde', [$full, $told]);
        $empty();
        $drop('no-se-quita.zip', ['site/about.html' => $page('<p>no se quita</p>')]);
        SitePublisher::stepForTesting(fn (string $step) => $step === 'copied' ? $must(chmod($inbox, 0555)) : null);
        $stuck = $run();
        SitePublisher::stepForTesting(null);
        $must(chmod($inbox, 0755));
        $told = $publisher()->notes();
        $check(count($told) === 1 && str_contains($told[0], 'Sigue en la cola') && !str_contains($told[0], $root) && !$stuck['ok'] && $stuck['items'] === [] && str_contains($dump($stuck['notes']), 'Sigue en la cola') && $installed() === $before && $results($run()) === ['published'] && $run()['items'] === [] && $publisher()->notes() === [], 'f2c GUARDA: lo que no se puede quitar de su carpeta no se publica, o se publicaría cada minuto; el panel lo sabe hasta que se arregla', $stuck);
        $limits = [];
        $previousLimit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '1500M'); //RETORNO-IGNORADO: si no se deja, lo dice el caso
        SitePublisher::stepForTesting(function (string $step) use (&$limits): void {
            $limits[$step][] = (string) ini_get('memory_limit');
        });
        $drop('tope-uno.zip', ['site/about.html' => $page('<p>tope uno</p>')]);
        $drop('tope-dos.zip', ['site/about.html' => $page('<p>tope dos</p>')]);
        $must($results($run()) === ['published', 'published']);
        SitePublisher::stepForTesting(null);
        $after = (string) ini_get('memory_limit');
        ini_set('memory_limit', $previousLimit); //RETORNO-IGNORADO: repone el que había
        $check([$limits['opened'] ?? [], $limits['checked'] ?? [], $limits['placing'] ?? [], $limits['placed'] ?? [], $after] === [['1024M', '1024M'], ['1024M', '1024M'], ['1500M', '1500M'], ['1500M', '1500M'], '1500M'], 'f2d GUARDA: el tope de memoria está puesto al comprobar cada uno, y levantado al colocar', $limits);
        $empty();
        $before = $installed();
        $drop('memoria.zip', ['site/about.html' => $page(str_repeat('<p>memoria</p>', 60000))]);
        $signal = $cut('checked', function (): void {
            //El tope de verdad, con una reserva que no cabe: el proceso muere como moriría con un paquete enorme.
            ini_set('display_errors', '0'); //RETORNO-IGNORADO: solo ahorra ruido
            ini_set('memory_limit', (string) (memory_get_usage(true) + 4194304)); //RETORNO-IGNORADO: sin el tope no muere, y lo nota el padre
            echo strlen(str_repeat('x', 16777216));
        });
        $dead = $run();
        $check($signal === -1 && $results($dead) === ['rejected'] && str_contains($dump($dead), SitePublisher::TOO_HEAVY_MESSAGE) && $installed() === $before && $run()['items'] === [], 'f3 sin memoria al comprobar, PHP muere; la siguiente lo rechaza y no lo reintenta', [$signal, $dead]);
        $empty();
        $mirror(['site/about.html' => $page('<p>espejo cortado</p>')]);
        $signal = $cut('opened');
        $check($signal === \SIGKILL && $results($run()) === ['rejected'] && $run()['items'] === [] && is_file("{$inbox}/about.html"), 'f4 un espejo que tumba la pasada tampoco se reintenta hasta que cambie');
        $empty();
        $drop('a-mitad.zip', ['site/about.html' => $page('<p>a mitad</p>')]);
        $signal = $cut('placing', function (): void {
            SiteImporter::midwayForTesting(function (): void {
                posix_kill(posix_getpid(), \SIGKILL); //RETORNO-IGNORADO: si no muere, lo nota el padre
            });
        });
        $drop('espera.zip', ['site/about.html' => $page('<p>espera</p>')]);
        $before = $footprint($view, $statics, $backups);
        $halfway = $run();
        $check($signal === \SIGKILL && $halfway['status'] === SitePublisher::STATUS_NO_SITE && $results($halfway) === ['rejected'] && str_contains($dump($halfway['items']), 'una importación se cortó a mitad') && !str_contains($dump($halfway['items']), $root) && is_file("{$inbox}/espera.zip") && $footprint($view, $statics, $backups) === $before, 'f5 muerta entre los dos cambios de nombre: dice que el sitio falta y cómo devolverlo, y la cola espera', $halfway);
        $order = array_values(array_filter(explode("\n", $halfway['message']), fn (string $line): bool => str_starts_with($line, 'test ! -e ')))[0] ?? 'false';
        $output = [];
        $status = 1;
        exec('cd / && ' . $order . ' 2>&1', $output, $status); //RETORNO-IGNORADO: deciden el código de salida y lo que queda
        $check($status === 0 && $results($run()) === ['published'], 'f6 con la orden que da la terminal, tal cual, el sitio vuelve y la cola sigue', [$order, $output]);
        $empty();
        echoTerminal(' ');

        echoTerminal('[6/9] Volver a una versión');
        $versions = [];
        foreach (['uno' => ['pcs.json' => null, 'DESIGN.md' => null], 'dos' => ['DESIGN.md' => "# ZZ otras notas\n"]] as $name => $changes) {
            //La primera no trae DESIGN.md: toma el que haya en ese momento.
            $zip("{$root}/subidas/{$name}.zip", $with(['site/about.html' => $page("<p>versión {$name}</p>"), "site/{$name}.html" => $page('<p>zz</p>')] + $changes));
            $must($publisher()->enqueue("{$root}/subidas/{$name}.zip", 1, 'zz', true)['ok']);
            $pass = $run();
            $must($results($pass) === ['published'], "publicar la versión {$name}: " . $dump($pass));
            $versions[$name] = [$pass['items'][0]['id'], $installed()];
        }
        $asked = $publisher()->enqueueRestore($versions['uno'][0], 3, 'zz');
        $waiting = $publisher()->pending();
        $restored = $run();
        $entry = $publisher()->history()[0];
        $check($asked['ok'] && ($waiting[0]['restores'] ?? '') === $versions['uno'][0] && $results($restored) === ['published'] && $installed() === $versions['uno'][1] && $entry['id'] === $asked['id'] && $entry['origin'] === 'restore' && $entry['restores'] === $versions['uno'][0] && $entry['who'] === ['id' => 3, 'username' => 'zz'] && $entry['restorable'], 'g1 deja el sitio como estaba, byte a byte: también lo que su paquete no traía y tomó del sitio de entonces', [$restored, $entry]);
        $initial = array_values(array_filter($publisher()->history(), fn (array $e): bool => $e['origin'] === SitePublisher::ORIGIN_INITIAL))[0];
        $must($publisher()->enqueueRestore($initial['id'], 3, 'zz')['ok']);
        $check($results($run()) === ['published'] && $installed() === $first, 'g2 y se puede volver al de antes de la primera publicación, igual byte a byte');
        $before = $installed();
        $wrong = [];
        foreach (['../../../secreto', '20200101000000-abcdef', '', "{$versions['uno'][0]}/../x", "{$versions['uno'][0]}\n"] as $id) {
            if ($publisher()->enqueueRestore($id, 1, 'zz')['ok'] || $publisher()->packageOf($id) !== null) {
                $wrong[] = $id;
            }
            //Lo que imitaría quien escriba en la vigilada.
            SiteImporter::write("{$panel}/_" . PublishInbox::newId() . '.restore.json', (string) json_encode(['restores' => $id, 'who' => null]));
        }
        $orphan = "{$state}/published/20200101000000-abcdef.zip";
        $must(copy($secret, $orphan));
        $forged = $run();
        $check($wrong === [] && count($forged['items']) === 5 && array_unique($results($forged)) === ['rejected'] && $installed() === $before && $publisher()->packageOf('20200101000000-abcdef') === null, 'g3 un id con otra forma, o que no está en el historial, se rechaza, aunque haya un zip con su nombre', [$wrong, $forged]);
        $must(unlink($orphan));
        for ($i = 0; $i < 7; $i++) {
            $drop("poda-{$i}.zip", ['site/about.html' => $page("<p>poda {$i}</p>")]);
            $must($results($run()) === ['published']);
        }
        $kept = array_values(array_filter($publisher()->history(), fn (array $e): bool => $e['restorable']));
        $check(count($list("{$state}/published")) === PublishState::PACKAGES_KEPT && count($kept) === PublishState::PACKAGES_KEPT + 1 && $kept[0]['id'] === $publisher()->history()[0]['id'] && $kept[count($kept) - 1]['origin'] === SitePublisher::ORIGIN_INITIAL && count($list("{$state}/initial")) === 1, 'g4 quedan las cinco últimas y la de antes, que no se poda', $kept);
        $exported = (new SiteExporter($site, "{$root}/exportado", false, null, "{$view}/{$site}", "{$statics}/{$site}", null, null, "{$root}/sin-repositorio"))->export();
        $design = fn (): string => $footprint("{$view}/{$site}/pages", "{$view}/{$site}/parts", "{$statics}/{$site}/css") . hash_file('sha256', "{$view}/{$site}/DESIGN.md");
        $contract = fn (): array => (array) json_decode((string) file_get_contents("{$view}/{$site}/pcs.json"), true);
        $publishAs = function (string $name, array $changes) use ($zip, $root, $with, $page, $publisher, $run, $results, $must, $dump): string {
            $zip("{$root}/subidas/{$name}.zip", $with(['site/about.html' => $page("<p>{$name}</p>")] + $changes));
            $must($publisher()->enqueue("{$root}/subidas/{$name}.zip", 1, 'zz', true)['ok']);
            $pass = $run();
            $must($results($pass) === ['published'], "publicar {$name}: " . $dump($pass));
            return $pass['items'][0]['id'];
        };
        $rewrite = function (string $file, int $format, ?string $name = null) use ($must): void {
            $archive = new \ZipArchive();
            $must($archive->open($file) === true);
            $manifest = (array) json_decode((string) $archive->getFromName('pcs.json'), true);
            $must($archive->addFromString('pcs.json', (string) json_encode(['formatVersion' => $format] + ($name !== null ? ['name' => $name] : []) + $manifest)) && $archive->close());
        };
        $back = function (string $id) use ($publisher, $run, $must): array {
            $must($publisher()->enqueueRestore($id, 3, 'zz')['ok']);
            return $run();
        };
        $old = $publishAs('antigua', []);
        $oldDesign = $design();
        $stored = (string) $publisher()->packageOf($old);
        $rewrite($stored, 1);
        $must(copy($stored, "{$root}/subidas/vieja.zip"));
        $storedHash = hash_file('sha256', $stored);
        $publishAs('con-servidas', ['pcs.json' => (string) json_encode(['served' => ['zz-noticias/']] + (array) json_decode($manifest, true))]);
        $must(($contract()['served'] ?? null) === ['zz-noticias/']);
        $source = "{$root}/proyecto/zz-proyecto.js";
        SiteImporter::write($source, "let zz = 'hoy';\n");
        SiteContract::requireFile('assets/js/zz-proyecto.js', '', $source);
        $placedSource = fn (): bool => (string) @file_get_contents("{$statics}/{$site}/js/zz-proyecto.js") === file_get_contents($source);
        $wrong = [];
        foreach (['por el panel' => fn (): bool => $publisher()->enqueue("{$root}/subidas/vieja.zip", 1, 'zz', true)['ok'], 'por la carpeta' => fn (): bool => copy("{$root}/subidas/vieja.zip", "{$inbox}/vieja.zip")] as $how => $send) {
            $before = $installed();
            $must($send());
            $pass = $run();
            if ($results($pass) !== ['rejected'] || !str_contains($dump($pass), 'cambia formatVersion, served') || $installed() !== $before) {
                $wrong[$how] = $pass;
            }
        }
        $check($wrong === [], 'g6 GUARDA: un paquete de antes, entregado, se rechaza como siempre: solo se pone al día lo que se restaura', $wrong);
        $pass = $back($old);
        $check($results($pass) === ['published'] && $design() === $oldDesign && ($contract()['served'] ?? null) === ['zz-noticias/'] && ($contract()['formatVersion'] ?? null) === MarkRules::formatVersion() && $placedSource(), 'g7 se vuelve a una versión de otro formato, sin lo que sirve el proyecto y sin un archivo suyo posterior: el diseño, byte a byte; lo del proyecto, lo de hoy', $pass);
        $kept = (string) file_get_contents($stored);
        $rewrite($stored, 1, 'zz-antes-se-llamaba');
        $pass = $back($old);
        $must(file_put_contents($stored, $kept) !== false);
        $check(!str_contains($dump($pass), 'otro sitio') && $results($pass) === ['unchanged'], 'g7b GUARDA: una versión guardada con otro nombre de sitio no se toma por la de otro: se pone al día', $pass);
        $check(hash_file('sha256', $stored) === $storedHash, 'g8 GUARDA: el zip guardado no se toca');
        $withFile = $publishAs('con-archivo', ['pcs.json' => (string) json_encode(['served' => ['zz-noticias/']] + (array) json_decode($manifest, true)), 'site/assets/js/zz-proyecto.js' => (string) file_get_contents($source)]);
        SiteImporter::write($source, "let zz = 'mañana';\n");
        $dry = $publisher()->enqueueRestore($withFile, 3, 'zz')['ok'] ? $run(true) : [];
        $pass = $run();
        $check($results($dry) === ['published'] && $results($pass) === ['published'] && $placedSource(), 'g9 y si el proyecto cambió su archivo después, vale el suyo; check=yes dice lo mismo', [$dry, $pass]);
        $before = $installed();
        SiteContract::requireFile('assets/zz-nuevo.css', 'ZZ falta la hoja nueva.');
        $pass = $back($old);
        $check($results($pass) === ['rejected'] && $installed() === $before && str_contains($dump($pass), 'ZZ falta la hoja nueva') && str_contains($dump($pass), SitePublisher::RESTORE_FIX) && !str_contains($dump($pass), 'diseñador'), 'g10 GUARDA: una versión que no cumple lo que el proyecto pide hoy se rechaza, y dice qué hacer con ella', $pass);
        SiteContract::swapForTesting(null); //RETORNO-IGNORADO: quita lo que pidió esta prueba
        SiteContract::swapFilesForTesting(null); //RETORNO-IGNORADO: ídem
        $rewrite($stored, MarkRules::formatVersion() + 1);
        $pass = $back($old);
        $check($results($pass) === ['rejected'] && $installed() === $before && str_contains($dump($pass), 'no conoce'), 'g11 GUARDA: y una de un formato mayor que el vigente, también', $pass);
        $groups = array_values(array_diff(posix_getgroups() ?: [], [posix_getegid()]));
        if ($groups === [] || !@chgrp("{$state}/published", $groups[0])) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m g12: este usuario no tiene un segundo grupo al que pueda cambiar una carpeta suya.");
        } else {
            $must(chmod("{$state}/published", 02750));
            $pass = $publishAs('de-otro-grupo', ['pcs.json' => (string) json_encode(['served' => ['zz-noticias/']] + (array) json_decode($manifest, true))]);
            $file = (string) $publisher()->packageOf($pass);
            $check(filegroup($file) === $groups[0] && (fileperms($file) & 0777) === 0640 && $list("{$state}/published") === array_values(array_filter($list("{$state}/published"), fn (string $name): bool => !str_starts_with($name, '.'))), 'g12 GUARDA: el zip guardado nace con el grupo de su carpeta, y la web lo puede dar a descargar', [filegroup($file), $groups]);
        }
        //Lo que sigue entrega paquetes sin `served`.
        SiteImporter::write("{$view}/{$site}/pcs.json", (string) json_encode(array_diff_key($contract(), ['served' => 0])));
        $check(!$exported['ok'] && str_contains($dump($exported['problems']), 'PROJECT.md'), 'g5 la exportación de siempre no sirve en un servidor (sin repositorio ni files/design/): por eso la copia es propia', $exported);
        $empty();
        echoTerminal(' ');

        echoTerminal('[7/9] La constancia: rota, sin permisos o sin poder guardar la de antes');
        $notices = [];
        foreach (['{"version":1,"entries":', '{"entries":[{"id":"../x"}]}', '[]'] as $broken) {
            SiteImporter::write("{$state}/history.json", $broken);
            $drop('historial.zip', ['site/about.html' => $page('<p>historial ' . strlen($broken) . '</p>')]);
            $unread = count($publisher()->history());
            $must($unread === 1 && $results($run()) === ['published']);
            $restarted = count($publisher()->history());
            $must($restarted === 2);
        }
        $asides = array_filter($list($state), fn (string $name): bool => str_starts_with($name, 'history.broken-'));
        $check(count($asides) === 3 && count($notices) === 3, 'h1 un historial roto se aparta, se avisa y se empieza otro; la cola sigue', [$asides, $notices]);
        $entries = json_decode((string) file_get_contents("{$state}/history.json"), true);
        $entries['entries'] = array_fill(0, 60, $entries['entries'][0]);
        SiteImporter::write("{$state}/history.json", (string) json_encode($entries));
        $drop('uno-mas.zip');
        $must($results($run()) === ['published']);
        $check(count($publisher()->history()) === PublishState::ENTRIES_KEPT + 1, 'h2 quedan las 50 últimas, y la de antes');
        $drop('sin-permiso.zip', ['site/about.html' => $page('<p>sin permiso</p>')]);
        $before = $installed();
        $must(chmod($state, 0550));
        $closed = $run();
        $must(chmod($state, 02770));
        $open = $run();
        $must(chmod($state, 02750));
        $must(chmod($root, 0777));
        $shared = $run();
        $must(chmod($root, 0755));
        $check($shared['status'] === SitePublisher::STATUS_REFUSED && is_file("{$inbox}/sin-permiso.zip"), 'h3b GUARDA: ni si la carpeta que la contiene la puede escribir cualquiera', $shared);
        $check($closed['status'] === SitePublisher::STATUS_REFUSED && !$closed['ok'] && $open['status'] === SitePublisher::STATUS_REFUSED && $installed() === $before && is_file("{$inbox}/sin-permiso.zip"), 'h3 si no se puede escribir en la de estado, o la puede escribir alguien más, no se publica nada', [$closed, $open]);
        SiteImporter::removeTree("{$state}/initial"); //RETORNO-IGNORADO: si queda, lo dice el caso
        $must(mkdir("{$state}/initial", 0550));
        $unsaved = $run();
        $must(chmod("{$state}/initial", 0750));
        $check($results($unsaved) === ['rejected'] && str_contains($dump($unsaved), 'No se pudo guardar el sitio de ahora') && $installed() === $before, 'h4 si no se puede guardar el de antes de la primera, no se publica', $unsaved);
        SiteImporter::ensureDirectory($panel);
        $must(chmod($panel, 0550));
        $locked = [$publisher()->inboxProblem(), $publisher()->enqueue($upload, 1, 'zz')['ok'], $run()['status']];
        $must(chmod($panel, 0755));
        $check($locked[0] !== null && !$locked[1] && $locked[2] === SitePublisher::STATUS_REFUSED, 'h5 con la vigilada cerrada, el panel lo dice y la tarea no publica lo que no podría quitar', $locked);
        SiteImporter::write("{$root}/ajeno.txt", 'AJENO');
        $drop('enlazado.zip', ['site/about.html' => $page('<p>enlazado</p>')]);
        $must(symlink("{$root}/ajeno.txt", "{$inbox}/_enlazado.RESULTADO.txt"));
        $must($results($run()) === ['published']);
        $check(file_get_contents("{$root}/ajeno.txt") === 'AJENO' && !is_link("{$inbox}/_enlazado.RESULTADO.txt"), 'h6 un enlace puesto donde va el resultado no hace escribir en otro archivo');
        $moved = "{$root}/panel-de-verdad";
        $must($publisher()->enqueue($upload, 1, 'zz')['ok'] && rename($panel, $moved) && symlink($moved, $panel));
        $check($run()['status'] === SitePublisher::STATUS_REFUSED && count($list($moved)) === 2, 'h7 si la vigilada pasa a ser un enlace, no se sigue');
        $must(unlink($panel) && SiteImporter::removeTree($moved) === 0);
        echoTerminal(' ');

        echoTerminal('[7b/9] La carpeta del diseñador y la del panel no se mezclan');
        $empty();
        $wrong = [];
        SiteImporter::ensureDirectory("{$root}/public_html/zz");
        SiteImporter::ensureDirectory("{$root}/html/zz");
        SiteImporter::ensureDirectory("{$root}/fuera");
        $must(symlink(basepath('app/lang'), "{$root}/fuera/enlace") && symlink("{$root}/public_html/zz", "{$root}/fuera/servida"));
        $source = rtrim(basepath(''), '/');
        foreach (['dentro de la aplicación' => "{$source}/app/lang", 'por un enlace' => "{$root}/fuera/enlace", 'la contiene' => dirname($source), 'la raíz' => '/', 'relativa' => 'tmp', 'no existe' => "{$root}/no-esta", 'la del panel' => $panel, 'dentro de la de estado' => "{$state}/published", 'contiene a las dos' => $root, 'con nombre de servida' => "{$root}/public_html/zz", 'la raíz de Debian' => "{$root}/html/zz", 'servida, por un enlace' => "{$root}/fuera/servida"] as $name => $directory) {
            PublishSettings::configForTesting(['sftp' => $directory] + $config);
            $must($publisher()->enqueue($upload, 1, 'zz', true)['ok']);
            $listed = is_dir($directory) ? $list($directory) : null;
            $pass = $run();
            if (count($pass['items']) !== 1 || $pass['items'][0]['origin'] !== 'panel' || $pass['ok'] || !str_contains($dump($pass['notes']), 'sftp') || $publisher()->sftpDirectory() !== null || $publisher()->sftpProblem() === null || ($directory !== $panel && !str_starts_with($directory, $state) && (is_dir($directory) ? $list($directory) : null) !== $listed)) {
                $wrong[$name] = $pass;
            }
        }
        $other = "{$root}/otra/entrega";
        $zip("{$other}/ajeno.zip", $with(['site/about.html' => $page('<p>AJENO</p>')]));
        SiteImporter::write("{$other}/index.html", $page('<p>AJENO</p>'));
        SiteImporter::ensureDirectory("{$root}/cambia/entrega");
        $must(symlink($other, "{$root}/fuera/final") && symlink("{$root}/otra", "{$root}/fuera/tramo"));
        $kept = $footprint($other);
        $before = $installed();
        $followed = [];
        foreach (['el último tramo' => "{$root}/fuera/final", 'uno de en medio' => "{$root}/fuera/tramo/entrega", 'cambiada tras mirarla' => "{$root}/cambia/entrega"] as $name => $directory) {
            PublishSettings::configForTesting(['sftp' => $directory] + $config);
            $isSwapped = false;
            SitePublisher::stepForTesting(function (string $step) use ($name, $root, $must, &$isSwapped): void {
                if ($name === 'cambiada tras mirarla' && $step === 'folder' && !$isSwapped) {
                    $isSwapped = true;
                    $must(rename("{$root}/cambia", "{$root}/cambia-antes") && symlink("{$root}/otra", "{$root}/cambia"));
                }
            });
            $pass = $run();
            SitePublisher::stepForTesting(null);
            if ($pass['items'] !== [] || $footprint($other) !== $kept || $installed() !== $before || ($name === 'cambiada tras mirarla') !== $isSwapped || $pass['ok'] || !str_contains($dump($pass['notes']), $isSwapped ? 'la cambiaron por otra' : 'enlace simbólico') || $publisher()->sftpProblem() === null) {
                $followed[$name] = $pass;
            }
        }
        $check($followed === [], 'l1b GUARDA: si la carpeta del diseñador es un enlace, o lo es una de las que la contienen, no se sigue: lo de la otra queda igual', $followed);
        PublishSettings::configForTesting(['sftp' => $other] + $config);
        $must(chmod($other, 0600));
        $shut = [$run(true), $run()];
        $must(chmod($other, 0755));
        $check($publisher()->notes() === [], 'l1b2 GUARDA: el problema de la carpeta va en su sitio del panel, y no se repite en los avisos', $publisher()->notes());
        $check(!$shut[0]['ok'] && !$shut[1]['ok'] && $shut[1]['items'] === [] && str_contains($dump($shut[1]['notes']), 'carpeta del diseñador') && str_contains($dump($shut[0]['notes']), 'carpeta del diseñador') && $publisher()->sftpProblem() !== null, 'l1c GUARDA: una en la que no se puede entrar no es una cola vacía: se dice', $shut);
        PublishSettings::configForTesting(['sftp' => str_replace('/otra/', '//otra//', $other) . '//'] + $config);
        $check(PublishSettings::sftpDirectory() === $other && PublishSettings::sftpProblem() === null, 'l1d con barras de más, es la misma');
        PublishSettings::configForTesting(['sftp' => ''] + $config);
        $pass = $run();
        $check($wrong === [] && $pass['ok'] && $pass['notes'] === [] && $publisher()->sftpProblem() === null, 'l1 GUARDA: una carpeta del diseñador que no vale no se usa ni se toca, se dice por qué, y lo del panel sigue', $wrong);
        //Quién más puede escribir: [modo de la carpeta, modo de la que la contiene, código que sale o null]. Con el grupo de este proceso.
        $box = "{$root}/permisos/entrega";
        SiteImporter::ensureDirectory($box);
        $problemOf = function (bool $isDesigner, int $own, int $parent, ?int $group = null, ?int $ownGroup = null) use ($box, $must): ?string {
            $must(chgrp($box, $ownGroup ?? $group ?? posix_getegid()) && chgrp(dirname($box), $group ?? posix_getegid()) && chmod($box, $own) && chmod(dirname($box), $parent));
            $problem = (new PublishInbox($box, $isDesigner))->openProblem()?->code;
            $must(chmod(dirname($box), 0755) && chmod($box, 0755));
            return $problem;
        };
        $seen = [];
        foreach (['folder' => true, 'inbox' => false] as $name => $isDesigner) {
            $seen[$name] = array_map(fn (array $modes): ?string => $problemOf($isDesigner, ...$modes), [[0755, 0755], [0770, 0755], [02770, 02770], [0777, 0755], [01777, 0755], [0755, 0777], [0755, 01777]]);
        }
        $expected = fn (string $name): array => [null, null, null, "{$name}-open", "{$name}-open", "{$name}-parent-open", "{$name}-parent-open"];
        $check($seen === ['folder' => $expected('folder'), 'inbox' => $expected('inbox')], 'l1e GUARDA: la carpeta del diseñador y la del panel no valen si cualquiera puede escribir en ellas o en la que las contiene, tampoco con la marca de /tmp', $seen);
        if ($groups === [] || !@chgrp($box, $groups[0])) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m l1f: este usuario no tiene un segundo grupo al que pueda cambiar una carpeta suya.");
        } else {
            //Lo de fábrica: `tmp` es 2770 y del grupo de la web, que no es el de la tarea.
            $missing = new PublishInbox(dirname($box) . '/sin-crear', false);
            $must(chgrp(dirname($box), $groups[0]) && chmod(dirname($box), 02770));
            $factory = [$missing->openProblem()?->code];
            $must(chmod(dirname($box), 02777));
            $factory[] = $missing->openProblem()?->code;
            array_push($factory, $problemOf(false, 02770, 02770, $groups[0]), $problemOf(false, 0755, 02770, $groups[0]), $problemOf(false, 02770, 02770, $groups[0], posix_getegid()), $problemOf(false, 02770, 02777, $groups[0]), $problemOf(false, 02777, 02770, $groups[0]));
            $check($factory === [null, 'inbox-parent-open', null, 'inbox-parent-group', 'inbox-parent-group', 'inbox-parent-open', 'inbox-open'], 'l1f GUARDA: la del panel vale en la `tmp` de fábrica, creada o sin crear; con otro grupo que solo escribe en la que la contiene, no', $factory);
            $designer = [$problemOf(true, 02770, 0755, $groups[0]), $problemOf(true, 02770, 02770, $groups[0])];
            $check($designer === [null, 'folder-parent-group'], 'l1g GUARDA: en la del diseñador se admite el grupo de quien sube, y ninguno en la que la contiene', $designer);
        }
        //De punta a punta: no se recoge nada y lo publicado no se toca.
        $zip("{$box}/zz.zip", $with(['site/about.html' => $page('<p>DE CUALQUIERA</p>')]));
        PublishSettings::configForTesting(['sftp' => $box] + $config);
        $must(chmod($box, 0777));
        $before = $installed();
        $opened = [$run(true), $run()];
        $check(!$opened[0]['ok'] && !$opened[1]['ok'] && $opened[1]['items'] === [] && str_contains($dump($opened[0]['notes']), 'puede escribir en ella cualquier usuario') && str_contains($dump($opened[1]['notes']), 'modo 2770') && is_file("{$box}/zz.zip") && $installed() === $before && str_contains((string) $publisher()->sftpProblem(), $box), 'l1h GUARDA: de una carpeta que puede escribir cualquiera no se recoge nada; lo dicen check=yes, la tarea y el panel', $opened);
        $must(chmod($box, 0755) && unlink("{$box}/zz.zip"));
        PublishSettings::configForTesting(['sftp' => ''] + $config);
        $run(); //RETORNO-IGNORADO: quita del panel el aviso de la carpeta de esta prueba
        $must($publisher()->enqueue($upload, 1, 'zz')['ok'] && chmod($panel, 0777));
        $beforeCheck = $footprint($state);
        $checked = $run(true);
        $isQuiet = $footprint($state) === $beforeCheck && $publisher()->notes() === [];
        $lock = fopen("{$state}/" . PublishState::LOCK_FILE, 'c') ?: throw new \RuntimeException('no se pudo abrir el candado de la prueba');
        $must(flock($lock, \LOCK_EX | \LOCK_NB));
        $busy = $run();
        $isQuiet = $isQuiet && $busy['status'] === SitePublisher::STATUS_BUSY && $publisher()->notes() === [];
        $must(flock($lock, \LOCK_UN) && fclose($lock));
        $refused = $run();
        $told = $publisher()->notes();
        $fromWeb = $publisher()->inboxProblem();
        $must(chmod($panel, 0755));
        $check(!$checked['ok'] && str_contains($dump($checked['notes']), 'cualquier usuario') && $checked['items'] === [] && $isQuiet, 'l1j GUARDA: check=yes lo dice sin escribir nada ni prometer que se publicaría, y con otra pasada en marcha tampoco se escribe', [$checked, $busy]);
        $check($told === [$refused['message']] && str_contains($refused['message'], 'quita lo que no reconozcas') && $fromWeb === null, 'l1k el panel enseña lo que dejó la tarea, y no lo calcula él', [$told, $fromWeb]);
        $check($refused['status'] === SitePublisher::STATUS_REFUSED && str_contains($refused['message'], 'cualquier usuario') && $installed() === $before && count(glob("{$panel}/*.zip") ?: []) === 1, 'l1i GUARDA: ni de la del panel', $refused);
        $good = $run();
        $check($good['ok'] && count($good['items']) === 1 && $publisher()->notes() === [], 'l1l la primera pasada buena quita el aviso, y procesa lo que siga dentro', [$good, $publisher()->notes()]);
        PublishSettings::configForTesting(['sftp' => $box] + $config);
        $must($run()['ok'] && $publisher()->sftpProblem() === null && chmod($panel, 0777) && chmod($box, 0777));
        $both = $run();
        $must(chmod($panel, 0755) && chmod($box, 0755));
        $check(str_contains((string) $publisher()->sftpProblem(), $box) && str_contains($dump($both['notes']), $box), 'l1m con las dos abiertas, también se dice lo de la del diseñador', $both);
        PublishSettings::configForTesting(['sftp' => ''] + $config);
        $run(); //RETORNO-IGNORADO: quita del panel los avisos de esta prueba
        $empty();
        PublishSettings::configForTesting($config);
        $id = PublishInbox::newId();
        $restorable = array_values(array_filter($publisher()->history(), fn (array $e): bool => $e['restorable']));
        $must($restorable !== []);
        $drop("{$id}.zip", ['site/about.html' => null, 'site/pages/servicios/web.html' => null]);
        SiteImporter::write("{$inbox}/_{$id}.json", (string) json_encode(['name' => 'zz', 'who' => ['id' => 1, 'username' => 'root'], 'removePages' => true]));
        SiteImporter::write("{$inbox}/_" . PublishInbox::newId() . '.restore.json', (string) json_encode(['restores' => $restorable[0]['id'], 'who' => null]));
        $before = $installed();
        $pass = $run();
        $check($results($pass) === ['rejected'] && $pass['items'][0]['origin'] === 'folder' && $publisher()->history()[0]['who'] === null && $installed() === $before && $publisher()->pending() === [], 'l2 GUARDA: el diseñador no puede imitar una ficha ni una petición del panel', $pass);
        $empty();
        $zip("{$panel}/suelto.zip", $with(['site/about.html' => $page('<p>suelto</p>')]));
        SiteImporter::write("{$panel}/index.html", $page('<p>suelto</p>'));
        $looked = $run(true);
        $pass = $run();
        $check(str_contains($dump($looked['notes']), '2 cosa(s) que no dejó el panel') && $pass['items'] === [] && $pass['ok'] && str_contains($dump($pass['notes']), '2 cosa(s) que no dejó el panel') && is_file("{$panel}/suelto.zip") && is_file("{$panel}/index.html") && $publisher()->pending() === [], 'l3 GUARDA: en la carpeta del panel, lo que no dejó el panel ni se recoge ni se borra, y check=yes también lo dice', $pass);
        $must(unlink("{$panel}/suelto.zip") && unlink("{$panel}/index.html"));
        $drop('espera.zip');
        PublishInbox::nowForTesting(time());
        $must($run()['items'] === []);
        $must(chmod($inbox, 0000));
        $seen = [$publisher()->pending(), $publisher()->sftpDirectory(), $publisher()->sftpProblem(), $publisher()->inboxProblem(), $publisher()->isStale()];
        $must(chmod($inbox, 0755));
        PublishInbox::nowForTesting(time() + 120);
        $check(count($seen[0]) === 1 && $seen[0][0]['name'] === 'espera.zip' && $seen[0][0]['readyIn'] > 0 && array_slice($seen, 1) === [$inbox, null, null, false], 'l4 GUARDA: el panel enseña lo que espera en la del diseñador sin llegar a ella', $seen);
        $written = (string) file_get_contents("{$state}/folder.json");
        $must(touch("{$state}/folder.json", 1000));
        $empty();
        $must($run()['items'] === []);
        clearstatcache();
        $must(file_get_contents("{$state}/folder.json") !== $written && touch("{$state}/folder.json", 1000));
        $must($run()['items'] === []);
        clearstatcache();
        $check(filemtime("{$state}/folder.json") === 1000, 'l5 y la tarea solo lo reescribe si cambió');
        $must(unlink("{$state}/pass.json"));
        $stale = [$publisher()->isStale()];
        $run(true); //RETORNO-IGNORADO: interesa que no deje su hora
        $stale[] = $publisher()->isStale();
        $must($run()['ok']);
        $stale[] = $publisher()->isStale();
        $check($stale === [true, true, false], 'l6 sin ninguna pasada, la tarea no corre; check=yes no cuenta como una');
        echoTerminal(' ');

        echoTerminal('[7c/9] Lo que el diseñador sube y no se recoge');
        $empty();
        $must($run()['ok']);
        $result = "{$inbox}/_RESULTADO.txt";
        $notice = "{$inbox}/_AVISO.txt";
        $note = fn (): string => (string) @file_get_contents($notice);
        SiteImporter::write("{$inbox}/fotos/a.jpg", 'x');
        SiteImporter::write("{$inbox}/leeme.txt", 'x');
        PublishInbox::nowForTesting(time() + 49);
        $early = [$run()['notes'], is_file($notice)];
        PublishInbox::nowForTesting(time() + 120);
        $dry = [$run(true)['notes'], is_file($notice)];
        $pass = $run();
        $text = $note();
        $check($early === [[], false] && str_contains($dump($dry[0]), 'fotos/, leeme.txt') && !$dry[1] && $pass['ok'] && $pass['items'] === [] && str_starts_with($text, "ESTO NO SE HA RECOGIDO\r\n") && str_contains($text, "Qué hay: fotos/, leeme.txt\r\n") && !is_file($result) && $publisher()->notes() === $pass['notes'] && count($pass['notes']) === 1, 'm1 lo que no es ni un .zip ni páginas: al minuto quieto se le dice al diseñador y al panel; check=yes no escribe', [$early, $dry, $pass, $text]);
        $stamp = lstat($notice);
        PublishInbox::nowForTesting(time());
        $again = $run()['notes'];
        PublishInbox::nowForTesting(time() + 120);
        clearstatcache();
        $check($again === $pass['notes'] && lstat($notice) === $stamp, 'm2 GUARDA: el archivo se escribe una vez por cambio; en el panel sigue mientras siga ahí', $again);
        $must(rename("{$inbox}/leeme.txt", "{$inbox}/otra.txt"));
        $changed = $run()['notes'];
        $check(count($changed) === 1 && str_contains($note(), 'otra.txt'), 'm3 y otra vez si cambia lo que hay', $changed);
        $drop('despues.zip', ['site/about.html' => $page('<p>después</p>')]);
        $delivered = $run();
        $after = $run();
        $check($results($delivered) === ['published'] && $delivered['notes'] === [] && $after['notes'] === [] && !is_file($notice) && is_file("{$inbox}/_despues.RESULTADO.txt") && $publisher()->notes() === [] && $run(true)['notes'] === [], 'm3b GUARDA: recogido un .zip, el aviso se quita, y lo que queda al lado ya no se dice', [$delivered, $after]);
        $must(rename("{$inbox}/otra.txt", "{$inbox}/otra-mas.txt"));
        $check(count($run()['notes']) === 1 && str_contains($note(), 'otra-mas.txt'), 'm3c y si eso cambia después, se vuelve a decir');
        $empty();
        $must($run()['ok']);
        //a, b, c y d: lo que se vio con un aviso junto a una entrega.
        $silent = [];
        foreach (['originales y un texto' => ['originales/a.psd' => 'x', 'leeme.txt' => 'x'], 'además, site/' => $with(['pcs.json' => null, 'DESIGN.md' => null])] as $name => $files) {
            $drop('bueno.zip', ['site/about.html' => $page("<p>{$name}</p>")]);
            foreach ($files as $file => $content) {
                SiteImporter::write("{$inbox}/{$file}", $content);
            }
            $kept = array_values(array_unique(['_bueno.RESULTADO.txt', ...array_map(fn (string $file): string => explode('/', $file)[0], array_keys($files))]));
            sort($kept, \SORT_STRING); //RETORNO-IGNORADO: siempre true
            $first = $run();
            $silent[$name] = [$results($first), $first['notes'], $run()['notes'], $list($inbox) === $kept, $publisher()->notes()];
            $empty();
            $must($run()['ok']);
        }
        $check(array_values(array_unique(array_map($dump, $silent))) === [$dump([['published'], [], [], true, []])], 'm3d GUARDA: un .zip bueno con otras cosas al lado, o con site/ además, no lleva ningún aviso', $silent);
        $drop('x.zip', ['site/about.html' => $page('<p>a trozos</p>')]);
        $must(rename("{$inbox}/x.zip", "{$inbox}/x.zip.filepart"));
        $partial = [$run()['notes'], is_file($notice)];
        $must(rename("{$inbox}/x.zip.filepart", "{$inbox}/x.zip"));
        PublishInbox::nowForTesting(time() + 30);
        $waiting = [$run()['items'], is_file($notice), $publisher()->notes()];
        PublishInbox::nowForTesting(time() + 120);
        $done = $run();
        $check(count($partial[0]) === 1 && $partial[1] && $waiting === [[], false, []] && $results($done) === ['published'] && $done['notes'] === [] && $list($inbox) === ['_x.RESULTADO.txt'], 'm3e GUARDA: una subida parada a medias se avisa, y el aviso se quita en cuanto el .zip está', [$partial, $waiting, $done]);
        $empty();
        $mirror(['site/about.html' => $page('<p>x</p><a href="no-esta.html">x</a>')]);
        $must($results($run()) === ['rejected']);
        $rejection = (string) file_get_contents($result);
        foreach (['index.html', 'about.html', 'pages/servicios/web.html'] as $file) {
            $must(unlink("{$inbox}/{$file}"));
        }
        $pass = $run();
        $check(str_contains($rejection, 'no-esta.html') && file_get_contents($result) === $rejection && count($pass['notes']) === 1 && $note() !== '', 'm3f GUARDA: el aviso no pisa el resultado de un rechazo', $pass);
        $mirror(['site/about.html' => $page('<p>arreglado</p>')]);
        $check($results($run()) === ['published'] && !is_file($notice) && str_starts_with((string) file_get_contents($result), 'PUBLICADO'), 'm3g y con las páginas otra vez arriba, se va');
        $empty();
        foreach ($with(['pcs.json' => null, 'DESIGN.md' => null]) as $file => $content) {
            SiteImporter::write("{$inbox}/{$file}", $content);
        }
        $before = $installed();
        $pass = $run();
        $check($pass['items'] === [] && $installed() === $before && str_contains($note(), 'Cómo se arregla: Sube el contenido de site/, no la carpeta.') && str_contains($dump($publisher()->notes()), 'Sube el contenido de site/, no la carpeta.'), 'm4 la carpeta site/ subida entera se reconoce, y se dice cómo arreglarlo', $pass);
        $must(unlink($notice) && file_put_contents($notice, 'DE OTRO') !== false);
        $drop('otro.zip', ['site/about.html' => $page('<p>otro</p>')]);
        $check($results($run()) === ['published'] && $note() === 'DE OTRO', 'm4b GUARDA: un _AVISO.txt que puso otro no se borra');
        $empty();
        SiteImporter::write("{$inbox}/.oculto", 'x');
        SiteImporter::write("{$inbox}/_notas/a.txt", 'x');
        $hidden = $run();
        $empty();
        $mirror();
        SiteImporter::write("{$inbox}/leeme.pdf", 'x');
        $withPages = $run()['notes'];
        $check($hidden['notes'] === [] && $withPages === [] && !is_file($notice) && $publisher()->notes() === [], 'm5 lo que empieza por «.» o «_», o con páginas en la raíz, no se avisa', [$hidden, $withPages]);
        $empty();
        $outside = "{$root}/ajeno-dos.txt";
        SiteImporter::write($outside, 'AJENO');
        SiteImporter::write("{$inbox}/suelto.txt", 'x');
        $must(symlink($outside, $notice) && $run()['ok']);
        $check(file_get_contents($outside) === 'AJENO' && !is_link($notice), 'm6 GUARDA: un enlace puesto donde va el aviso no hace escribir en otro archivo');
        $must(rename("{$inbox}/suelto.txt", "{$inbox}/suelto-dos.txt") && unlink($notice));
        //Se cierra ya abierta: cerrada antes, la carpeta entera no valdría.
        SitePublisher::stepForTesting(fn (string $step) => $step === 'folder' ? $must(chmod($inbox, 0555)) : null);
        $closed = [$run()['notes'], is_file($notice)];
        SitePublisher::stepForTesting(null);
        $must(chmod($inbox, 0755));
        $later = [$run()['notes'], is_file($notice)];
        $check(count($closed[0]) === 2 && !$closed[1] && count($later[0]) === 1 && $later[1], 'm7 si no se le pudo decir, se avisa y se vuelve a intentar', [$closed, $later]);
        $folder = (array) json_decode((string) file_get_contents("{$state}/folder.json"), true);
        SiteImporter::write("{$state}/folder.json", (string) json_encode(['directory' => "{$root}/otra-entrega"] + $folder));
        $drop('de-otra.zip', ['site/about.html' => $page('<p>de otra</p>')]);
        $check($results($run()) === ['published'] && is_file($notice), 'm8 GUARDA: lo que se recuerda de otra carpeta no borra nada en esta');
        $empty();
        $long = array_map(fn (int $i): string => sprintf('%02d-', $i) . str_repeat('ñ', 90) . '.txt', range(1, 12));
        foreach ($long as $file) {
            SiteImporter::write("{$inbox}/{$file}", 'x');
        }
        $pass = $run();
        $expected = "{$long[0]}, {$long[1]} y 10 más";
        $check(str_contains($pass['notes'][0] ?? '', $expected) && $publisher()->notes() === $pass['notes'] && str_contains($note(), "Qué hay: {$expected}\r\n"), 'm9 GUARDA: con nombres largos se dicen los que caben, enteros, y cuántos faltan; en el panel y en el archivo', [$pass['notes'], $publisher()->notes()]);
        $empty();
        echoTerminal(' ');

        echoTerminal('[7d/9] Los avisos: un código y sus datos');
        $wrong = [];
        $english = require basepath('app/classes/PiecesPHP/PublicSite/Panel/lang/en.php');
        $codes = [[], []];
        $must(preg_match_all("/^ {12}(?:self::UNKNOWN|'([a-z-]+)') => self::say\\(/m", (string) file_get_contents(basepath('app/classes/PiecesPHP/PublicSite/PublishNotice.php')), $codes) > 40, 'leer los códigos de los avisos');
        foreach ($codes[1] as $code) {
            $code = $code !== '' ? $code : PublishNotice::UNKNOWN;
            $text = (string) (new \ReflectionMethod(PublishNotice::class, 'text'))->invoke(null, $code, true);
            $translation = $english[$text] ?? '';
            if ($translation === '' || $translation === $text || substr_count($translation, '%') !== substr_count($text, '%s') || substr_count($translation, '%s') !== substr_count($text, '%s') || lang(SiteDesignLang::LANG_GROUP, $text, 'en') !== $translation) {
                $wrong[$code] = $translation;
            }
        }
        $check($wrong === [], 'n1 todos tienen su traducción, con los mismos datos', $wrong);
        SiteImporter::write("{$inbox}/suelto.txt", 'x');
        $must($run()['ok']);
        $stored = json_decode((string) file_get_contents("{$state}/pass.json"), true);
        $check(($stored['notes'] ?? null) === [['code' => 'ignored', 'data' => ['suelto.txt']]], 'n2 en disco queda el código y sus datos, no la frase', $stored);
        $nested = PublishNotice::make('pass-stopped', (new PublishFailure('write-failed', 'zz.json'))->notice);
        $check(PublishNotice::fromStored(json_decode((string) json_encode($nested->toArray()), true))->spanish() === 'La pasada se paró: no se pudo escribir zz.json en la carpeta de estado.', 'n3 un motivo dentro de otro aviso, de ida y vuelta', $nested->spanish());
        $generic = PublishNotice::fromStored(null)->spanish();
        $wrong = [];
        foreach (['una frase' => 'La pasada se paró: algo.', 'un código de otra versión' => ['code' => 'zz-no', 'data' => []], 'sin datos' => ['code' => 'strays'], 'con uno de menos' => ['code' => 'strays', 'data' => []], 'con uno de más' => ['code' => 'crowded', 'data' => ['x']], 'un dato que no es texto' => ['code' => 'strays', 'data' => [5]], 'un aviso dentro de otro dentro de otro' => ['code' => 'pass-stopped', 'data' => [['code' => 'pass-stopped', 'data' => [['code' => 'crowded', 'data' => []]]]]], 'nada' => null] as $name => $value) {
            SiteImporter::write("{$state}/pass.json", (string) json_encode(['at' => time(), 'notes' => [$value]]));
            SiteImporter::write("{$state}/folder.json", (string) json_encode(['directory' => $inbox, 'problem' => $value ?? '', 'waiting' => []]));
            $notes = $publisher()->notes();
            $problem = (string) $publisher()->sftpProblem();
            $goesOn = $run()['ok'];
            $left = $publisher()->sftpProblem();
            if (count($notes) !== 1 || !str_contains($notes[0], 'public-site-inbox check=yes') || !str_contains($problem, 'public-site-inbox check=yes') || !$goesOn || $left !== null) {
                $wrong[$name] = [$notes, $problem, $left];
            }
        }
        $check($wrong === [], 'n4 GUARDA: lo guardado con la forma de antes, o que no se entiende, sale como el genérico, nunca en blanco, y la pasada sigue', [$generic, $wrong]);
        $empty();
        //El motivo de un fallo, en el idioma de quien mira: cada uno, provocado en la pasada.
        $inEnglish = function () use ($publisher): array {
            [$lang, $appLang] = [Config::get_lang(), get_config('app_lang')];
            try {
                Config::set_lang('en');
                set_config('app_lang', 'en');
                return $publisher()->notes();
            } finally {
                Config::set_lang($lang);
                set_config('app_lang', $appLang);
            }
        };
        $work = "{$state}/work";
        $mirror(['site/about.html' => $page('<p>espejo sin carpeta</p>')]);
        SitePublisher::stepForTesting(fn (string $step) => $step === 'seen' ? $must(chmod($work, 0500)) : null);
        $pass = $run();
        SitePublisher::stepForTesting(null);
        $must(chmod($work, 0700));
        $mirrored = $inEnglish();
        $check(!$pass['ok'] && count($mirrored) === 1 && str_ends_with($mirrored[0], ' could not be picked up: the work folder, inside the state folder, could not be prepared; check its permissions and the free space of the server. It is still in the queue.') && str_contains($pass['notes'][0] ?? '', 'no se pudo preparar la carpeta de trabajo'), 'n5 sin poder crear la carpeta de trabajo, el aviso y su motivo salen en inglés, y en la terminal en español', [$mirrored, $pass['notes']]);
        $empty();
        $must(rename($work, "{$work}-aparte") && symlink("{$work}-aparte", $work));
        $pass = $run();
        $must(unlink($work) && rename("{$work}-aparte", $work));
        $stopped = $inEnglish();
        $check(!$pass['ok'] && $stopped === ['The run stopped: the work folder, inside the state folder, could not be prepared; check its permissions and the free space of the server.'], 'n6 y el de la pasada entera que se para', [$stopped, $pass]);
        $must($run()['ok']);
        $drop('otra-pieza.zip', ['site/about.html' => $page('<p>otra pieza</p>')]);
        SitePublisher::stepForTesting(fn (string $step) => $step === 'copy' ? throw new \LogicException("falló otra pieza en {$view}/{$site}.") : null);
        $pass = $run();
        SitePublisher::stepForTesting(null);
        $foreign = $inEnglish();
        $check(!$pass['ok'] && count($foreign) === 1 && str_starts_with($foreign[0], '“otra-pieza.zip” could not be picked up: an unexpected failure, in the words of the server: “falló otra pieza en ') && str_ends_with($foreign[0], '”. It is still in the queue.') && !str_contains($foreign[0], $root), 'n7 GUARDA: el de otra pieza, que no se traduce, va citado y sin rutas del servidor', [$foreign, $pass['notes']]);
        //Sin lo de n7, que puede ir antes en la cola.
        $empty();
        $mirror();
        $mirrorKey = array_column((new PublishInbox($inbox, true))->items(100, null), 'key')[0] ?? '';
        $must(chmod($work, 0500));
        $thrown = null;
        try {
            (new PublishInbox($inbox, true))->copyMirror("{$work}/zz/site", $mirrorKey, 100, 1 << 20); //RETORNO-IGNORADO: interesa lo que lanza
        } catch (PublishFailure $e) {
            $thrown = $e->notice->code;
        } finally {
            $must(chmod($work, 0700));
        }
        $check($thrown === 'not-copied', 'n8 y el de no poder copiar la carpeta del diseñador es de los que se traducen', (string) $thrown);
        $empty();
        echoTerminal(' ');

        echoTerminal('[7e/9] Cuál es la publicada ahora');
        $now = fn (): ?string => $publisher()->installedID($publisher()->history());
        $made = [];
        $marked = [];
        foreach (['a', 'b'] as $name) {
            $zip("{$root}/subidas/ahora-{$name}.zip", $with(['site/about.html' => $page("<p>ahora {$name}</p>"), 'site/assets/zz.bin' => str_repeat($name, 50)]));
            $must($publisher()->enqueue("{$root}/subidas/ahora-{$name}.zip", 1, 'zz', true)['ok']);
            $pass = $run();
            $must($results($pass) === ['published'], 'publicar ahora: ' . $dump($pass));
            $made[$name] = $pass['items'][0]['id'];
            $marked[$name] = $now();
        }
        $check($marked === $made, 'p1 tras publicar, la que se acaba de publicar', [$marked, $made]);
        $must(copy("{$root}/subidas/no.zip", "{$inbox}/malo.zip") && $results($run()) === ['rejected']);
        $rejected = $now();
        $asked = $publisher()->enqueueRestore($made['a'], 3, 'zz');
        $must($results($run()) === ['published']);
        $check($rejected === $made['b'] && $now() === $asked['id'], 'p2 un rechazo no la cambia; tras volver atrás, la vuelta, y no la versión a la que se volvió', [$rejected, $now(), $asked]);
        foreach (["{$view}/{$site}", "{$statics}/{$site}"] as $directory) {
            foreach (PublicSite::filesIn($directory) as $relative) {
                $must(touch("{$directory}/{$relative}", 1000));
            }
        }
        clearstatcache();
        $check($now() === $asked['id'], 'p3 un despliegue del mismo diseño, con otras fechas, no la quita');
        $wrong = [];
        foreach (['una página' => "{$view}/{$site}/pages/about.html", 'una parte' => "{$view}/{$site}/parts/menu.html", 'una hoja, con el mismo tamaño' => "{$statics}/{$site}/css/zz.css", 'DESIGN.md' => "{$view}/{$site}/DESIGN.md", 'otro archivo' => "{$statics}/{$site}/zz.bin"] as $name => $file) {
            $content = (string) file_get_contents($file);
            $must(file_put_contents($file, $name === 'otro archivo' ? "{$content}z" : str_replace(['ZZ', 'red', 'ahora'], ['XX', 'tan', 'antes'], $content)) !== false && file_get_contents($file) !== $content);
            clearstatcache();
            if ($now() !== null) {
                $wrong[] = $name;
            }
            $must(file_put_contents($file, $content) !== false);
        }
        clearstatcache();
        $unread = [];
        foreach (["{$view}/{$site}/pcs.json" => 0644, "{$view}/{$site}/pages" => 0755, "{$statics}/{$site}/css" => 0755, "{$view}/{$site}/pages/about.html" => 0644] as $path => $mode) {
            $must(chmod($path, 0));
            clearstatcache();
            try {
                $unread[] = $now();
            } catch (\Throwable $e) {
                $unread[] = "{$path}: {$e->getMessage()}";
            } finally {
                $must(chmod($path, $mode));
            }
        }
        clearstatcache();
        $check($unread === [null, null, null, null], 'p3b GUARDA: si algo del sitio no se puede leer, no se señala ninguna y la pantalla sigue', $unread);
        $check($wrong === [] && $now() === $asked['id'], 'p4 GUARDA: si cambia cualquier pieza del sitio por otra vía, ninguna lo lleva', $wrong);
        SiteImporter::write("{$root}/a-mano/site/about.html", $page('<p>a mano</p>'));
        foreach (array_diff_key($base, ['site/about.html' => 0]) as $file => $content) {
            SiteImporter::write("{$root}/a-mano/{$file}", $content);
        }
        $import = fn (string $folder): bool => (new SiteImporter("{$root}/{$folder}", $site, $view, $statics, $backups, null, "{$root}/cache"))->import()['ok'];
        $must($import('a-mano'));
        $byHand = $now();
        $must($publisher()->enqueue("{$root}/subidas/ahora-b.zip", 1, 'zz', true)['ok'] && $results($run()) === ['published']);
        $last = $publisher()->history()[0]['id'];
        $must($import('a-mano') && $now() === null);
        $check($byHand === null && $last !== $made['b'], 'p5 GUARDA: tras una importación a mano, ninguna', $byHand);
        $entries = (array) json_decode((string) file_get_contents("{$state}/history.json"), true);
        $entries['entries'] = array_map(fn (array $entry): array => array_diff_key($entry, ['signature' => 0]), $entries['entries']);
        SiteImporter::write("{$state}/history.json", (string) json_encode($entries));
        $check(count($publisher()->history()) > 3 && $now() === null, 'p6 un historial de antes, sin la huella, se lee igual y no señala ninguna');
        $empty();
        echoTerminal(' ');

        echoTerminal('[8/9] check=yes no toca nada');
        SiteImporter::removeTree($state); //RETORNO-IGNORADO: si queda, lo dice el caso
        $empty();
        $drop('bueno.zip', ['site/about.html' => $page('<p>comprobado</p>')]);
        $drop('malo.zip', ['site/about.html' => null]);
        $before = $footprint($view, $statics, $backups, $inbox);
        $temporaries = fn (): array => array_filter($list(sys_get_temp_dir()), fn (string $name): bool => str_starts_with($name, 'pcs-package-'));
        $earlier = $temporaries();
        $dry = $run(true);
        $check(in_array('published', $results($dry), true) && in_array('rejected', $results($dry), true) && count($dry['items']) === 2 && !$dry['ok'] && $footprint($view, $statics, $backups, $inbox) === $before && !is_dir($state) && array_diff($temporaries(), $earlier) === [], 'i1 dice lo de cada uno; ni la cola, ni el sitio, ni la carpeta de estado', $dry);
        $check(PublicSiteInboxTask::launch(['check' => 'yes'], $publisher()) === 1 && !is_dir($state), 'i2 y sale con 1 si rechazaría algo');
        $must(unlink("{$inbox}/malo.zip"));
        $check(PublicSiteInboxTask::launch(['check' => 'yes'], $publisher()) === 0 && PublicSiteInboxTask::launch([], $publisher()) === 0 && count($publisher()->history()) === 2, 'i3 sin el malo sale con 0, y la orden de verdad lo publica; borrada la de estado, empieza otra vez con el sitio de ahora');
        echoTerminal(' ');

        SiteImporter::removeTree($state); //RETORNO-IGNORADO: si queda, lo dice el caso
        $empty();
        $drop('falla.zip', ['site/about.html' => $page('<p>falla</p>')]);
        $must(chmod($statics, 0500));
        $failed1 = $run();
        $must(chmod($statics, 0755));
        $saved = $publisher()->history();
        SiteImporter::write("{$view}/{$site}/pages/about.html", $page('<p>desplegado después</p>'));
        $drop('primera.zip', ['site/about.html' => $page('<p>primera de verdad</p>'), 'pcs.json' => null]);
        $pass = $run();
        $history = $publisher()->history();
        $initial = $history[count($history) - 1];
        $archive = new \ZipArchive();
        $must($archive->open((string) $publisher()->packageOf($initial['id'])) === true);
        $content = (string) $archive->getFromName('site/about.html');
        $must($archive->close());
        $check($results($failed1) === ['rejected'] && end($saved)['origin'] === SitePublisher::ORIGIN_INITIAL && $results($pass) === ['published'] && $initial['origin'] === SitePublisher::ORIGIN_INITIAL && str_contains($content, 'desplegado después') && count($list("{$state}/initial")) === 1, 'i4 GUARDA: el sitio «de antes» es el que había justo antes de la primera que se publicó de verdad', [$failed1, $pass, $initial]);
        echoTerminal(' ');

        echoTerminal('[9/9] Los textos, sin rutas del servidor');
        $real = "{$root}/instalacion/src";
        SiteImporter::ensureDirectory("{$real}/app");
        $must(symlink("{$root}/instalacion", "{$root}/www"));
        $linked = new ServerPaths(["{$root}/www/src" => 'la aplicación', "{$root}/www/estado" => 'el estado']);
        $source = rtrim(basepath(''), '/');
        $cases = [
            "no se pudo mover {$real}/app/backups/public-site/zz-20261231000000-abcdef a {$root}/www/src/app/view/zz" => 'no se pudo mover app/backups/public-site/zz-20261231000000-abcdef a app/view/zz',
            "Está en {$source}/app/backups/x." => 'Está en app/backups/x.',
            "cd '{$source}' && ls" => "cd 'la carpeta de la aplicación' && ls",
            "no se pudo copiar {$root}/www/estado/work/pcs-package-" . str_repeat('a', 24) . '/content/site/a.css' => 'no se pudo copiar site/a.css',
            "no se pudo copiar {$root}/www/estado/work/20261231000000-abcdef/site/a.css" => 'no se pudo copiar site/a.css',
            'site/home/tmp/x.html y /servicios/web no son del servidor' => 'site/home/tmp/x.html y /servicios/web no son del servidor',
        ];
        $wrong = [];
        foreach ($cases as $text => $expected) {
            if ($linked->clean($text) !== $expected) {
                $wrong[$text] = $linked->clean($text);
            }
        }
        $check($wrong === [], 'j1 también detrás de un enlace simbólico, y sin tocar lo que no es del servidor', $wrong);
        $neighbour = $linked->clean('no se pudo leer ' . dirname($source, 2) . "/otro-proyecto/clave.txt; mira {$source}2/x");
        $check(!str_contains($neighbour, 'otro-proyecto') && !str_contains($neighbour, dirname($source)), 'j2 ni las de una carpeta vecina', $neighbour);
        //Para la documentación: un historial y un resultado de verdad.
        if (getenv('PCSPHP_PUBLISH_SAMPLE') !== false) {
            $drop('ejemplo-bueno.zip', ['site/about.html' => $page('<p>ejemplo</p>')]);
            $must($results($run()) === ['published']);
            $drop('ejemplo.zip', ['site/about.html' => null, 'site/index.html' => $page('<p>ZZ</p><a href="no-esta.html">x</a>')]);
            $must($results($run()) === ['rejected']);
            echo file_get_contents("{$state}/history.json"), "\n----\n", file_get_contents("{$inbox}/_ejemplo.RESULTADO.txt"), "\n----\n", file_get_contents("{$inbox}/_ejemplo-bueno.RESULTADO.txt");
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        SitePublisher::stepForTesting(null);
        SitePublisher::runnerForTesting([]);
        PublishInbox::nowForTesting(null);
        PublishInbox::beforeOpenForTesting(null);
        PublishSettings::configForTesting(null);
        PublishSettings::noticeForTesting(null);
        SiteImporter::midwayForTesting(null);
        ResourceRegistry::swapForTesting($previousResources); //RETORNO-IGNORADO: devuelve lo de la prueba, que no se guarda
        SiteContract::swapForTesting($previousContract[0]); //RETORNO-IGNORADO: ídem
        SiteContract::swapFilesForTesting($previousContract[1]); //RETORNO-IGNORADO: ídem
        SiteContract::swapHandledForTesting($previousContract[2]); //RETORNO-IGNORADO: ídem
        foreach ([$state, "{$state}/initial", $inbox, "{$inbox}/assets/zz.txt"] as $directory) {
            if (is_dir($directory)) {
                chmod($directory, 0700); //RETORNO-IGNORADO: una prueba cortada pudo dejarla cerrada
            }
        }
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 no queda nada de la prueba en el temporal', $root);
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Publicar el diseño del sitio desde la carpeta vigilada (ADR 0110): quién puede, qué se recoge y cuándo, lo que se rechaza sin tocar el sitio, los cortes en cada paso, el historial y volver a una versión. En un temporal y con su propia configuración.')->setEffects([CliActions::EFFECT_NONE])->register();
