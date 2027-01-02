<?php

//Con un sitio por marcas, el listado de fábrica no se sirve ni se anuncia, y el contacto sin destinatarios avisa (H788). No
//escribe en la base; el sitio de prueba vive en app/view/zz-… y se borra al final.
//@areas nucleo
//@areas src/app/classes/Publications/
//@areas src/app/classes/PiecesPHP/Settings/
//@lane alone planta o borra carpetas en src/app mientras otras la recorren

use App\Controller\ContactFormsController;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException;
use PiecesPHP\Core\Sitemap\SitemapItem;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\Settings\Controllers\SiteFilesController;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Publications\Controllers\PublicationsPublicController;
use Publications\PublicationsRoutes;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:public-site/factory-listing', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteFactoryListing] El listado de fábrica con un sitio por marcas, y el contacto sin destinatarios\e[39m");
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
    $dump = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $page = fn (string $body, string $head = ''): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title>{$head}<script src=\".pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n";
    $list = fn (string $resource): string => "<ul class=\"zz-lista\" data-pcs-list=\"{$resource}\"><template><li>{{title}}</li></template></ul>";

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-listing-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-h788-' . getmypid();
    $view = PublicSite::viewDirectory($site);
    $cache = PublicSite::cacheDirectory() . '/' . $site;
    $savedConfig = array_combine(['public_site', 'contact_form_recipients'], array_map(fn (string $name): mixed => get_config($name), [PublicSite::CONFIG_KEY, 'contact_form_recipients']));
    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = SiteContract::swapForTesting(null);
    try {
        $fields = ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Título ZZ']];
        ResourceRegistry::register(new ResourceContract('zz-pub', $fields, fn (int $count): array => []));

        //─── 1 · La importación escribe lists.json ────────────────────────────────────────────────────────
        echoTerminal('[1/4] La importación deja lists.json: qué páginas listan cada recurso en su propio HTML');
        $folder = "{$root}/paquete";
        SiteImporter::write("{$folder}/site/index.html", $page('<p>ZZ portada</p><pcs-part name="pie"></pcs-part>'));
        SiteImporter::write("{$folder}/site/noticias.html", $page($list('zz-pub')));
        SiteImporter::write("{$folder}/site/ficha.html", $page('<article data-pcs-record="zz-pub"><template><h1>{{title}}</h1></template></article>' . $list('zz-pub'), '<meta name="pcs-record" content="zz-pub">'));
        SiteImporter::write("{$folder}/site/parts/pie.html", $list('zz-pub') . "\n");
        SiteImporter::write("{$folder}/pcs.json", '{"name":"zz-listing","formatVersion":3,"files":{}}');
        foreach (DesignerKit::dataScripts() as $relative => $content) {
            SiteImporter::write("{$folder}/site/{$relative}", $content);
        }
        $import = (new SiteImporter($folder, 'zz-listing', "{$root}/view", "{$root}/statics", "{$root}/backups"))->import();
        $errors = array_values(array_filter($import['problems'], fn (array $p): bool => $p['level'] === 'error'));
        $listsFile = "{$root}/view/zz-listing/" . PublicSite::LISTS_FILE;
        $check($import['ok'] && $errors === [], 'i0 PRE: el paquete se importa sin errores', $dump($errors));
        $check(is_file($listsFile) && file_get_contents($listsFile) === "{\n    \"zz-pub\": [\n        \"ficha\",\n        \"noticias\"\n    ]\n}\n", 'i1 DISCRIMINANTE: lists.json lleva {"recurso": [páginas]}; la lista de una parte (pie) no cuenta', $dump(@file_get_contents($listsFile)));
        $check(PublicSite::listPagesIn("{$root}/view/zz-listing") === ['zz-pub' => ['ficha', 'noticias']], 'i2 listPagesIn() lo lee tal cual');
        echoTerminal(' ');

        //─── 2 · La página que lista un recurso, con el sitio activo ──────────────────────────────────────
        echoTerminal('[2/4] listingPage(): la única página servible que lista el recurso');
        SiteImporter::write("{$view}/" . PublicSite::MANIFEST, '{"name":"' . $site . '","formatVersion":3,"files":{}}');
        SiteImporter::write("{$view}/pages/index.html", $page($list('publications')));
        SiteImporter::write("{$view}/pages/otra.html", $page($list('publications')));
        SiteImporter::write("{$view}/pages/noticias.html", $page($list('publications')));
        SiteImporter::write("{$view}/pages/ficha.html", $page('<article data-pcs-record="publications"><template><h1>{{title}}</h1></template></article>', '<meta name="pcs-record" content="publications">'));
        SiteImporter::write("{$view}/" . PublicSite::RECORDS_FILE, '{"publications":"ficha"}');
        $writeLists = fn (string $json) => SiteImporter::write("{$view}/" . PublicSite::LISTS_FILE, $json);

        set_config(PublicSite::CONFIG_KEY, '');
        $writeLists('{"publications":["index"]}');
        $check(PublicSite::listingPage('publications') === null, 'l1 sin sitio activo, ninguna');
        set_config(PublicSite::CONFIG_KEY, $site);
        $check(PublicSite::activeSite() === $site, 'l0 PRE: el sitio de prueba es el activo');
        $check(PublicSite::listingPage('publications') === 'index', 'l2 una sola página la lista: esa');
        $writeLists('{"publications":["index","otra"]}');
        $check(PublicSite::listingPage('publications') === 'otra', 'l3 DISCRIMINANTE: la portada y otra la listan: la otra (la portada no cuenta si hay más)');
        $writeLists('{"publications":["noticias","otra"]}');
        $check(PublicSite::listingPage('publications') === null, 'l3b dos que no son la portada: ninguna');
        $writeLists('{"publications":["index","noticias","otra"]}');
        $check(PublicSite::listingPage('publications') === null, 'l3c la portada y dos más: ninguna');
        $writeLists('{"publications":["ficha","index"]}');
        $check(PublicSite::listingPage('publications') === 'index', 'l4 la ficha no cuenta: no se sirve suelta');
        $writeLists('{}');
        $check(PublicSite::listingPage('publications') === null, 'l5 ninguna página la lista: ninguna');
        $writeLists('{"publications":');
        $check(PublicSite::listingPage('publications') === null && PublicSite::listPagesIn($view) === [], 'l6 lists.json roto: ninguna');
        @unlink("{$view}/" . PublicSite::LISTS_FILE); //RETORNO-IGNORADO: lo comprueba la línea siguiente
        $check(!is_file("{$view}/" . PublicSite::LISTS_FILE) && PublicSite::listPagesIn($view) === ['publications' => ['index', 'noticias', 'otra']], 'l7 sin lists.json (un sitio importado antes), se leen las páginas', $dump(PublicSite::listPagesIn($view)));
        echoTerminal(' ');

        //─── 3 · El listado de fábrica, el sitemap y llms.txt ─────────────────────────────────────────────
        echoTerminal('[3/4] /publications/list con el sitio activo, el sitemap y llms.txt');
        if (!PublicationsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m [3/4]: Publicaciones está apagado (PublicationsRoutes::ENABLE).");
        } else {
            $request = (new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/zz-publications-list'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withAttribute('route', null);
            $listView = function () use ($request): string {
                ob_start();
                try {
                    $response = (new PublicationsPublicController())->listView($request, new ResponseRoute());
                    return $response->getStatusCode() . ' ' . $response->getHeaderLine('Location');
                } catch (NotFoundException $e) {
                    return '404';
                } finally {
                    ob_end_clean();
                }
            };
            $indexURL = PublicSite::pageURL('index');
            $writeLists('{"publications":["index"]}');
            $check($indexURL !== '', 'p0 PRE: la portada tiene ruta en este proceso', $indexURL);
            $check($listView() === "302 {$indexURL}", 'p1 DISCRIMINANTE: con una sola página que lista publicaciones, el listado de fábrica redirige (302) a ella', $listView());
            $writeLists('{"publications":["noticias","otra"]}');
            $check($listView() === '404', 'p2 DISCRIMINANTE: con dos que no son la portada, 404', $listView());
            $writeLists('{}');
            $check($listView() === '404', 'p3 DISCRIMINANTE: con ninguna, 404', $listView());

            $listURL = (string) PublicationsPublicController::routeName('list', [], true);
            $locations = fn (): array => array_map(fn (SitemapItem $item): string => (string) $item->getLocation(), PublicationsPublicController::sitemapItems());
            $listingInSitemap = fn (array $urls): bool => count(array_filter($urls, fn (string $url): bool => str_contains($url, '/publications/list'))) > 0;
            set_config(PublicSite::CONFIG_KEY, '');
            $check($listingInSitemap($locations()), 's0 PRE: sin sitio, el sitemap anuncia el listado de fábrica');
            set_config(PublicSite::CONFIG_KEY, $site);
            $check(!$listingInSitemap($locations()), 's1 DISCRIMINANTE: con el sitio activo, ni el listado ni sus categorías de fábrica', $dump(array_values(array_filter($locations(), fn (string $url): bool => str_contains($url, '/publications/list')))));
            $check(!SiteFilesController::isSitemapPage(['controller' => 'App\\Controller\\PublicAreaController:publicSiteListsScript']) && SiteFilesController::isSitemapPage(['controller' => 'App\\Controller\\PublicAreaController:publicSiteView']), 's2 DISCRIMINANTE: el JavaScript de las listas del sitio no entra en el sitemap; una página del sitio, sí');

            $writeLists('{"publications":["index"]}');
            $llms = SiteFilesController::llmsBase();
            $check(str_contains($llms, "]({$indexURL})") && !str_contains($llms, $listURL), 'm1 DISCRIMINANTE: llms.txt enlaza Publicaciones a la página del sitio que las lista, no al listado de fábrica', $llms);
            $writeLists('{"publications":["index","otra"]}');
            $llms = SiteFilesController::llmsBase();
            $check(!str_contains($llms, $listURL) && !str_contains($llms, '/publications'), 'm2 sin una sola página, llms.txt no enlaza Publicaciones', $llms);
            set_config(PublicSite::CONFIG_KEY, '');
            $check(str_contains(SiteFilesController::llmsBase(), $listURL), 'm3 sin sitio, el listado de fábrica como antes');
            set_config(PublicSite::CONFIG_KEY, $site);
        }
        echoTerminal(' ');

        //─── 4 · El contacto sin destinatarios ────────────────────────────────────────────────────────────
        echoTerminal('[4/4] El formulario de contacto encendido y sin destinatarios avisa a root');
        if (!PUBLIC_AREA_CONTACT_FORMS) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m [4/4]: PUBLIC_AREA_CONTACT_FORMS está apagado.");
        } else {
            $alert = SystemAlertRegistry::get(ContactFormsController::ALERT_WITHOUT_RECIPIENTS);
            $check($alert !== null && $alert->audience() === [UsersModel::TYPE_USER_ROOT], 'k1 DISCRIMINANTE: con el formulario encendido, el aviso está registrado y solo para root');
            //Solo avisa: encendido, la página y su envío siguen registrados aunque no haya destinatarios (decisión B).
            $registered = ['public-contact' => get_route_info('public-contact') !== null, 'contact-forms-general' => get_route_info('contact-forms-general') !== null];
            $check($registered === ['public-contact' => true, 'contact-forms-general' => true], 'k6 encendido, la página de contacto y su envío siguen registrados, con destinatarios o sin ellos', (string) json_encode($registered));
            set_config('contact_form_recipients', []);
            $check($alert !== null && SystemAlertRegistry::isActive($alert) && ContactFormsController::recipients() === [], 'k2 DISCRIMINANTE: con la lista vacía, el aviso está activo');
            $check($alert !== null && str_contains($alert->message(), "\$config['contact_form_recipients']") && str_contains($alert->message(), 'config.php'), 'k2b el aviso dice dónde se arregla, como sus vecinos', $alert !== null ? $alert->message() : 'sin aviso');
            set_config('contact_form_recipients', ['no-es-un-correo']);
            $check($alert !== null && SystemAlertRegistry::isActive($alert), 'k3 con una dirección que no vale (recipients() falla cerrado), también');
            set_config('contact_form_recipients', ['zz-prueba-contacto@example.com']);
            $check($alert !== null && !SystemAlertRegistry::isActive($alert), 'k4 con un destinatario válido, no');
            $twice = null;
            try {
                ContactFormsController::registerAlert();
            } catch (\Throwable $e) {
                $twice = $e->getMessage();
            }
            $check($twice === null, 'k5 registrarlo otra vez no lanza: se registra una sola vez', (string) $twice);
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        foreach ($savedConfig as $name => $value) {
            set_config($name, $value);
        }
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract);
        $left = SiteImporter::removeTree($view) + SiteImporter::removeTree($cache) + SiteImporter::removeTree($root);
        $check($left === 0 && !file_exists($view) && !file_exists($cache) && !file_exists($root) && get_config(PublicSite::CONFIG_KEY) === $savedConfig['public_site'], 'z1 la vista, la caché, el temporal y la configuración de la prueba quedan como estaban', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Con un sitio por marcas activo, el listado de fábrica de Publicaciones redirige a la página del sitio que lo lista o da 404, y el sitemap y llms.txt no lo anuncian (H788); el formulario de contacto sin destinatarios avisa a root.')->setEffects([CliActions::EFFECT_NONE])->register();
