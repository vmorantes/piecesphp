<?php

//Las páginas anidadas del sitio por marcas (site/pages/<tema>/<página>.html): nombre, ruta, choques con otras rutas, rutas
//relativas, sección, caché, comprobaciones y vista previa. Con rutas de mentira y en un temporal; el recorrido de git, en uno de juguete.
//@areas nucleo

use App\Controller\PublicAreaController;
use FastRoute\DataGenerator\GroupCountBased;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\Routing\RouteGroupAdapter;
use PiecesPHP\Core\Utilities\Helpers\MetaTags;
use PiecesPHP\PublicSite\CompiledView;
use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\PublicSite\SiteUpdater;
use PiecesPHP\Settings\Controllers\SiteFilesController;
use PiecesPHP\Terminal\CliActions;
use Terminal\TestRun;

CliActions::make('unit-tests:core/public-site-nested-pages', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteNestedPages] Las páginas anidadas del sitio por marcas\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, mixed $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            $text = is_string($detail) ? $detail : (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($text !== '' ? ' — ' . mb_substr($text, 0, 1800) : ''));
        }
    };
    $node = function (string $script, array $input): mixed {
        $process = proc_open(['node', '-e', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fwrite($pipes[0], (string) json_encode($input, JSON_UNESCAPED_UNICODE));
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        proc_close($process);
        return json_decode($output, true);
    };

    $root = rtrim((string) realpath(sys_get_temp_dir()), '/') . '/zz-site-nested-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-nested';
    $up = fn (string $page): string => str_repeat('../', substr_count(PublicSite::pagePath($page), '/'));
    $html = fn (string $name, string $body = '', string $head = ''): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ {$name}</title>{$head}<link rel=\"stylesheet\" href=\"{$up($name)}assets/zz.css\"><script src=\"{$up($name)}.pcs/pcs.js\"></script></head>\n<body>\n<pcs-part name=\"menu\"></pcs-part>\n<p>ZZ {$name}</p>\n{$body}\n</body>\n</html>\n";
    $nestedBody = '<img src="../../assets/img/a.svg" alt="" srcset="../../assets/img/a.svg 1x, ../../assets/img/b.svg 2x"><div style="background:url(\'../../assets/img/b.svg\')"></div>'
        . '<a class="zz-by-attribute" href="../../index.html" data-pcs-link="index">I</a><a class="zz-plain" href="../../servicios.html#x">S</a><a class="zz-sibling" href="poda.html">P</a>'
        . '<pcs-link page="servicios/poda" class="zz-mark">P2</pcs-link><a class="zz-anchor" href="#zz">A</a>';
    $base = [
        'site/index.html' => $html('index', '<a href="pages/servicios/riego.html" data-pcs-link="servicios/riego">R</a>'),
        'site/servicios.html' => $html('servicios'),
        'site/pages/servicios/riego.html' => $html('servicios/riego', $nestedBody),
        'site/pages/servicios/poda.html' => $html('servicios/poda'),
        'site/parts/menu.html' => "<nav><img src=\"assets/img/a.svg\" alt=\"\"><pcs-link page=\"index\" current-class=\"zz-on\">I</pcs-link><pcs-link page=\"servicios\" current-class=\"zz-on\">S</pcs-link></nav>\n",
        'site/assets/zz.css' => "p{color:red}\n",
        'site/assets/img/a.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"/>\n",
        'site/assets/img/b.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"><g/></svg>\n",
        'pcs.json' => '{"name":"' . $site . '","formatVersion":' . MarkRules::formatVersion() . ',"files":{}}',
    ];
    //El paquete de partida con esos cambios (null quita el archivo).
    $package = function (string $name, array $changes = []) use ($root, $base): string {
        foreach (array_filter(array_merge($base, $changes), is_string(...)) as $relative => $content) {
            SiteImporter::write("{$root}/paquetes/{$name}/{$relative}", $content);
        }
        return "{$root}/paquetes/{$name}";
    };
    $importer = fn (string $folder, string $where = 'suelto'): SiteImporter => new SiteImporter($folder, $site, "{$root}/{$where}/view", "{$root}/{$where}/statics", "{$root}/{$where}/backups", "{$root}/{$where}/legacy", "{$root}/{$where}/cache");
    $brief = fn (array $problems, string $level = 'error'): array => array_values(array_map(fn (array $p): array => [$p['file'], $p['message'], $p['fix']], array_filter($problems, fn (array $p): bool => $p['level'] === $level)));
    //Lo que dice CHECK.html de una carpeta: check.js con sus archivos, como los lee el navegador.
    $browser = function (string $folder) use ($node): array {
        $files = [];
        foreach (PublicSite::filesIn($folder) as $relative) {
            $files[$relative] = base64_encode((string) file_get_contents("{$folder}/{$relative}"));
        }
        $found = $node('let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};for(const f in a.files){const b=new Uint8Array(Buffer.from(a.files[f],"base64"));a.files[f]={bytes:b,text:new TextDecoder("utf-8").decode(b)}}new Function("module",a.check)(m);process.stdout.write(JSON.stringify(m.exports.run(a.files,a.rules).problems))})', ['check' => (string) file_get_contents(DesignerKit::KIT_DIRECTORY . '/pcs/check.js'), 'files' => $files, 'rules' => MarkRules::rules()]);
        return is_array($found) ? $found : [['level' => 'error', 'file' => '', 'message' => 'check.js no contestó', 'fix' => '']];
    };
    //takenPaths() con estos grupos y ninguno más: [prefijo, patrones, método, nombre, controlador]. «propio» es el de la zona
    //pública, con lo de antes y lo de después de las páginas; «detrás», los que se registran por primera vez tras él.
    $takenWith = function (array $before, array $own = [], array $ownLate = [], array $behind = []) use (&$groups, &$position, &$previousPosition): array {
        $make = function (array $one): Route {
            return new Route($one[0], $one[3] ?? 'Zz:vista', $one[2] ?? 'zz-otra', $one[1] ?? 'GET');
        };
        $saved = $groups->getValue();
        $groups->setValue(null, []);
        $public = new RouteGroup('');
        foreach ($before as $one) {
            (new RouteGroup(''))->register([$make($one)]);
        }
        $public->register(array_map($make, $own));
        PublicSite::markPagesPosition($public);
        $public->register(array_map($make, $ownLate));
        foreach ($behind as $one) {
            (new RouteGroup(''))->register([$make($one)]);
        }
        $taken = PublicSite::takenPaths();
        $groups->setValue(null, $saved);
        $position->setValue(null, $previousPosition);
        return $taken;
    };
    //Lo que hace Slim al despachar: null si FastRoute acepta esas rutas en ese orden; si no, su excepción.
    $dispatches = function (array $patterns): ?string {
        $collector = new RouteCollector(new Std(), new GroupCountBased());
        try {
            foreach ($patterns as [$method, $pattern]) {
                $collector->addRoute($method, $pattern, $pattern);
            }
        } catch (\Throwable $e) {
            return get_class($e);
        }
        return null;
    };

    $groups = new \ReflectionProperty(RouteGroupAdapter::class, 'groups');
    $previousGroups = $groups->getValue();
    $position = new \ReflectionProperty(PublicSite::class, 'pagesPosition');
    $previousPosition = $position->getValue();
    $previousSite = get_config(PublicSite::CONFIG_KEY);
    $previousRoutes = get_config('_routes_');
    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
    try {
        $rows = array_map(fn (int $i): array => ['title' => "ZZ {$i}", 'url' => "/zz/{$i}", 'photo' => 'assets/img/a.svg'], range(0, 4));
        ResourceRegistry::register(new ResourceContract('zz-items', ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'T'], 'url' => ['type' => ResourceContract::TYPE_URL, 'example' => 'index.html'], 'photo' => ['type' => ResourceContract::TYPE_IMAGE, 'example' => 'assets/img/a.svg']], fn (int $count): array => array_slice($rows, 0, $count)));

        echoTerminal('[1/8] El nombre, su archivo y su ruta');
        $good = ['about', 'a/b', 'a/b/c/d', 'servicios-2/riego-3'];
        $bad = ['', '/', '/a', 'a/', 'a//b', 'a/b/c/d/e', '..', '../a', 'a/..', 'a/../b', './a', 'a/./b', 'a/%2e%2e/b', 'a/%2E', 'a\\b', 'A/b', 'a/B', 'a b/c', 'a/b.html', 'a--b/c', 'a/-b', "a/b\n", "a\0/b", 'pages/../../x'];
        $check(array_filter($good, fn (string $n): bool => !PublicSite::isValidPageName($n)) === [] && array_filter($bad, PublicSite::isValidPageName(...)) === [], 'a1 de uno a cuatro tramos con forma de nombre; ' . count($bad) . ' que no valen («..», «%2e», «\», mayúsculas, doble barra, tramo vacío…)', array_values(array_filter($bad, PublicSite::isValidPageName(...))));
        $check(PublicSite::pagePath('about') === 'about.html' && PublicSite::pagePath('a/b') === 'pages/a/b.html' && PublicSite::pageDirectory('about') === '' && PublicSite::pageDirectory('a/b/c') === 'pages/a/b/', 'a2 la de un tramo vive en la raíz de site/; las demás, en pages/');
        $suffixes = array_map(PublicSite::routeSuffix(...), ['index', 'about', 'a/b', 'a-b/c', 'a/b-c', 'a/b/c']);
        $check($suffixes === ['index', 'site-about', 'site-a--b', 'site-a-b--c', 'site-a--b-c', 'site-a--b--c'] && array_map(PublicSite::pageFromRouteSuffix(...), $suffixes) === ['index', 'about', 'a/b', 'a-b/c', 'a/b-c', 'a/b/c'] && !PublicSite::isValidName('a--b'), 'a3 el sufijo de la ruta cambia «/» por «--» y se deshace; ningún nombre lleva dos guiones seguidos, así que no hay dos iguales', $suffixes);
        $serialized = array_map(fn (string $n): array => [$n, MarkRules::attributeProblems('pcs-link', ['page' => $n]) === []], ['a/b', ...array_filter($bad, fn (string $n): bool => trim($n) !== '')]);
        $check($serialized[0][1] && array_filter(array_slice($serialized, 1), fn (array $one): bool => $one[1]) === [] && MarkRules::attributeProblems('pcs-part', ['name' => 'a/b']) !== [] && !PublicSite::isValidName('a/b'), 'a4 page= admite la carpeta y rechaza lo mismo; una parte, no', $serialized);
        echoTerminal(' ');

        echoTerminal('[2/8] Las direcciones ocupadas');
        $split = PublicSite::registrablePages(['tema', 'tema/pagina', 'otro/pagina'], '', $takenWith([['/tema/{slug}[/]']]));
        $asRoutes = fn (array $pages): array => array_map(fn (string $page): array => ['GET', "/{$page}[/]"], $pages);
        $check($split['pages'] === ['tema', 'otro/pagina'] && $split['skipped'] === ['tema/pagina' => 'zz-otra'], 'b1 la página bajo una ruta variable de otro módulo se salta y dice de cuál es', $split);
        $check($dispatches([['GET', '/tema/{slug}[/]'], ...$asRoutes($split['pages'])]) === null && $dispatches([['GET', '/tema/{slug}[/]'], ...$asRoutes(['tema/pagina'])]) === \FastRoute\BadRouteException::class, 'b2 CONTRAPRUEBA: con esa página registrada FastRoute lanza, y sin ella no');
        $optional = PublicSite::registrablePages(['zz-x'], '', $takenWith([['/zz-x[/{id}]']]));
        $check($optional['skipped'] === ['zz-x' => 'zz-otra'] && $dispatches([['GET', '/zz-x[/{id}]'], ...$asRoutes(['zz-x'])]) === \FastRoute\BadRouteException::class, 'b3 una página de la RAÍZ y una ruta con tramo opcional (/zz-x[/{id}]), que tumbaba la aplicación, también se salta', $optional);
        $post = PublicSite::registrablePages(['tema/pagina'], '', $takenWith([['/tema/{slug}[/]', 'POST']]));
        $both = PublicSite::registrablePages(['tema/pagina'], '', $takenWith([['/tema/{slug}[/]', 'POST|GET']]));
        $check($post['pages'] === ['tema/pagina'] && $dispatches([['POST', '/tema/{slug}[/]'], ...$asRoutes(['tema/pagina'])]) === null, 'b4 una variable que no admite GET no choca', $post);
        $check($both['skipped'] === ['tema/pagina' => 'zz-otra'], 'b4b y una que admite GET entre otros métodos, sí', $both);
        $cases = ['/tema/{slug}' => true, '/tema/{id:[0-9]+}[/]' => false, '/{a}/{b}[/]' => true, '/{todo:.*}' => true, '/tema/pagina/{x}' => false, '/tema[/{x}[/{y}]]' => true, '/tema/pagina' => true, '/tema/pagina[/{x}]' => true, '/temas/{slug}' => false];
        //Dónde va la ruta: delante, en el grupo público antes o después de las páginas, o en un grupo de detrás.
        $wrong = [];
        foreach ($cases as $pattern => $collides) {
            foreach (['delante' => [[[$pattern]]], 'propio' => [[], [[$pattern]]], 'propio, después' => [[], [], [[$pattern]]], 'detrás' => [[], [], [], [[$pattern]]]] as $where => $arguments) {
                $isFirst = in_array($where, ['delante', 'propio'], true);
                $page = $asRoutes(['tema/pagina']);
                $throws = $dispatches($isFirst ? [['GET', $pattern], ...$page] : [...$page, ['GET', $pattern]]) !== null;
                $isTaken = PublicSite::routeTaking('/tema/pagina', $takenWith(...$arguments)) !== null;
                if ($isTaken !== $throws || ($isFirst && $throws !== $collides)) {
                    $wrong["{$pattern} · {$where}"] = [$isTaken, $throws];
                }
            }
        }
        $check($wrong === [], 'b5 ' . count($cases) . ' patrones en 4 sitios: la dirección se da por ocupada justo cuando FastRoute lanzaría, y una variable que va detrás convive con la página', $wrong);
        $check(PublicSite::routeTaking('/tema/pagina', ['variable' => [['path' => '/tema/{roto', 'name' => 'zz-otra', 'head' => '/tema/', 'isBehind' => false]]]) === null, 'b5b un patrón que no se puede analizar no se registra, y no ocupa nada');
        $prefixed = PublicSite::registrablePages(['tema/pagina'], '/en', $takenWith([['/en/tema/{slug}'], ['/tema/{slug}']]));
        $check($prefixed['pages'] === [] && PublicSite::registrablePages(['tema/pagina'], '/en', $takenWith([['/tema/{slug}']]))['pages'] === ['tema/pagina'], 'b6 con el prefijo de un idioma se compara con las rutas de ese idioma');
        //Un proyecto que sustituye el comodín con el mismo nombre, como dice la documentación (public_area_ignore_routes).
        $wildcard = ['/{name}[/]', 'GET', 'public-generic', 'Zz:genericas'];
        $early = PublicSite::registrablePages(['about', 'tema/pagina'], '', $takenWith([], [$wildcard]));
        $late = PublicSite::registrablePages(['about', 'tema/pagina'], '', $takenWith([], [], [], [$wildcard]));
        $check($early['skipped'] === ['about' => 'public-generic'] && $dispatches([['GET', '/{name}[/]'], ...$asRoutes(['about'])]) === \FastRoute\BadRouteException::class && $late['skipped'] === [], 'b12 el comodín del proyecto con el nombre del framework también cuenta si va antes: se salta la página en vez de caer todo; en un grupo de detrás, ganan las páginas', [$early, $late]);
        $borrowed = $takenWith([['/tema[/]', 'GET', 'public-site-tema']]);
        $ownPages = $takenWith([], [], [['/tema[/]', 'GET', 'public-site-tema', PublicSite::PAGE_CONTROLLER]]);
        $check(PublicSite::routeTaking('/tema', $borrowed) === 'public-site-tema' && PublicSite::routeTaking('/tema', $ownPages) === null, 'b13 lo que hace propia a una página del sitio es su controlador, no que la ruta se llame public-site-…', [$borrowed, $ownPages]);
        $lang = (string) (\PiecesPHP\Core\Config::get_allowed_langs()[0] ?? '');
        $themes = ['site-lists', 'parts', 'vendor', 'app', 'admin', 'site', $lang];
        $reserved = PublicSite::registrablePages(array_map(fn (string $theme): string => "{$theme}/x", $themes), '', []);
        $check($reserved['pages'] === [] && count($reserved['reserved']) === count($themes) && PublicSite::registrablePages(['site-lists', 'parts', 'vendor', $lang], '', [])['pages'] === ['site-lists', 'parts', 'vendor', $lang], 'b7 un primer tramo que usa el sistema no se registra en una anidada; las de la raíz con ese nombre siguen como estaban', $reserved);
        //Un grupo de mentira en la lista real, delante de los demás, como el de un módulo del framework; y luego, detrás.
        $group = new RouteGroup('/zz-modulo');
        $group->register([new Route('/{slug}[/]', PublicAreaController::class . ':indexView', 'zz-modulo-ficha', 'GET')]);
        $groups->setValue(null, [spl_object_id($group) => $group] + $previousGroups);
        $live = PublicSite::takenPaths();
        $check(PublicSite::routeTaking('/zz-modulo/pagina', $live) === 'zz-modulo-ficha' && PublicSite::routeTaking('/zz-modulo-2/pagina', $live) === null && PublicSite::routeTaking('/publications/zz', $live) !== null, 'b8 las rutas salen de los grupos registrados de verdad, con los de los módulos; los comodines del framework, que van después de las páginas, no cuentan', [PublicSite::routeTaking('/zz-modulo-2/pagina', $live)]);
        $rejected = $brief($importer($package('ocupada', ['site/pages/zz-modulo/pagina.html' => $html('zz-modulo/pagina')]))->check());
        $check($rejected === [['site/pages/zz-modulo/pagina.html', 'La página «zz-modulo/pagina» usaría una dirección que ya es del sistema (ruta zz-modulo-ficha).', 'Cambia el nombre de su carpeta (el primer tramo de la dirección) y sus enlaces.']], 'b9 y la importación la rechaza, con el nombre de la ruta', $rejected);
        $groups->setValue(null, $previousGroups + [spl_object_id($group) => $group]);
        $check($brief($importer("{$root}/paquetes/ocupada")->check()) === [], 'b9b con el grupo detrás del público, la página gana y se importa', $brief($importer("{$root}/paquetes/ocupada")->check()));
        $greedy = new RouteGroup('');
        $greedy->register([new Route('/{name}[/]', 'Zz:genericas', 'public-generic', 'GET')]);
        $groups->setValue(null, [spl_object_id($greedy) => $greedy] + $previousGroups);
        $swallowed = $brief($importer("{$root}/paquetes/ocupada")->check());
        $check($swallowed === [['site/servicios.html', 'La página «servicios» usaría una dirección que ya es del sistema (ruta public-generic).', 'Otro nombre no lo arregla: esa ruta es un comodín que se queda con todas las páginas como esta. El equipo del proyecto tiene que registrarla en un grupo de rutas suyo, que va detrás de las páginas.']], 'b14 ante un comodín del proyecto, la importación no aconseja cambiar el nombre, que no serviría', $swallowed);
        $groups->setValue(null, $previousGroups);
        $check($brief($importer("{$root}/paquetes/ocupada")->check()) === [], 'b10 DISCRIMINANTE: sin esa ruta, el mismo paquete vale', $brief($importer("{$root}/paquetes/ocupada")->check()));
        $reasons = [];
        foreach (['site-lists' => 'de ahí salen los datos de las listas', 'parts' => 'es la carpeta de las partes', 'vendor' => 'es una carpeta de la aplicación', \PiecesPHP\Core\ProjectStart::adminPath() => 'ahí está el panel de administración', 'tokens' => 'es una dirección del framework', $lang => 'es un idioma del sitio', 'documentos' => 'ahí empieza «documentos/», que sirve el proyecto (pcs.json)'] as $theme => $why) {
            $found = $brief($importer($package("tramo-{$theme}", ["site/pages/{$theme}/x.html" => $html("{$theme}/x"), 'pcs.json' => '{"name":"' . $site . '","formatVersion":' . MarkRules::formatVersion() . ',"served":["documentos/"],"files":{}}']))->check());
            if ($found !== [["site/pages/{$theme}/x.html", "La página «{$theme}/x» no puede empezar por «{$theme}»: ese primer tramo lo usa el sistema, {$why}.", 'Cambia el nombre de su carpeta (el primer tramo de la dirección) y sus enlaces.']]) {
                $reasons[$theme] = $found;
            }
        }
        $previousAdmin = get_config('admin_path');
        set_config('admin_path', 'zz-gestion');
        $moved = [PublicSite::reservedTheme('zz-gestion/acceso'), PublicSite::reservedTheme('admin/x'), PublicSite::reservedTheme('zz-gestion')];
        set_config('admin_path', $previousAdmin);
        $check($moved === ['ahí está el panel de administración', 'es una dirección del framework', null] && PublicSite::reservedTheme('zz-gestion/acceso') === null, 'b15 el panel cuenta donde diga admin_path, y solo en las anidadas', $moved);
        $notices = PublicSite::skippedNotices('zz', ['skipped' => ['b/2' => 'ruta-x', 'a/1' => 'ruta-y'], 'reserved' => ['en/x' => 'es un idioma del sitio']]);
        $check(count($notices) === 2 && str_contains($notices[0], '«a/1» (ruta-y), «b/2» (ruta-x).') && str_contains($notices[1], '«en/x» (es un idioma del sitio).') && $notices === PublicSite::skippedNotices('zz', ['skipped' => ['a/1' => 'ruta-y', 'b/2' => 'ruta-x'], 'reserved' => ['en/x' => 'es un idioma del sitio']]) && PublicSite::skippedNotices('zz', ['skipped' => [], 'reserved' => []]) === [] && substr_count((string) file_get_contents(basepath('app/controller/PublicAreaController.php')), 'logUnique(') === 1, 'b16 las que no se sirven se anotan en una entrada por motivo, con sus páginas y siempre en el mismo orden', $notices);
        $check($reasons === [], 'b11 la importación rechaza cada primer tramo reservado, y dice por qué', $reasons);
        echoTerminal(' ');

        echoTerminal('[3/8] Colocar y pintar');
        $folder = $package('base');
        $imported = $importer($folder)->import();
        $view = "{$root}/suelto/view/{$site}";
        $check($imported['ok'] && $brief($imported['problems']) === [] && is_file("{$view}/pages/servicios/riego.html") && !is_dir("{$view}/pages/pages") && PublicSite::pageNames("{$view}/pages", false) === ['index', 'servicios', 'servicios/poda', 'servicios/riego'] && PublicSite::pageNames("{$folder}/site", true) === ['index', 'servicios', 'servicios/poda', 'servicios/riego'], 'c1 site/pages/<tema>/ se coloca en pages/<tema>/, y las dos carpetas dan los mismos nombres', [$imported['problems'], PublicSite::pageNames("{$view}/pages", false)]);
        $manifest = json_decode((string) file_get_contents("{$view}/pcs.json"), true);
        $doubled = (new Compiler('zz', ['a/b'], []))->compile('<!DOCTYPE html><html><head><title>t</title></head><body><img src="../..//assets/a.svg"><img src="../../assets/a.svg"></body></html>', Compiler::KIND_PAGE, 'a/b');
        $check(substr_count(CompiledView::describe($doubled['pieces']), "«url 'statics/zz/a.svg'»") === 2, 'c10 una barra doble en la ruta no la rompe', $doubled['pieces']);
        $check(isset($manifest['files']['site/pages/servicios/riego.html']) && str_contains((string) file_get_contents("{$view}/parts/parts.js"), '"servicios/riego"'), 'c2 el manifiesto y parts.js la nombran', $manifest);
        $renderer = new SiteRenderer($site, $view, "{$root}/cache");
        $compiled = $renderer->compiled(Compiler::KIND_PAGE, 'servicios/riego');
        $text = CompiledView::describe(CompiledView::read($compiled['file'] ?? '')['pieces'] ?? []);
        $statics = "statics/{$site}/img";
        $check(($compiled['meta']['css'] ?? null) === ["statics/{$site}/zz.css"] && ($compiled['meta']['js'] ?? null) === [] && substr_count($text, "«url '{$statics}/a.svg'»") === 2 && substr_count($text, "«url '{$statics}/b.svg'»") === 2 && !str_contains($text, '../') && !str_contains($text, 'pcs.js') && $compiled['meta']['problems'] === 0, 'c3 sus ../../assets/ (src, srcset, url() y la hoja) van a los estáticos del sitio, y el lector se quita', $text);
        $check(str_contains($text, "«page 'servicios', '#x'»") && str_contains($text, "«page 'servicios/poda', '") && str_contains($text, "'page' => 'servicios/poda'") && str_contains($text, "'page' => 'index'") && !str_contains($text, 'index.html'), 'c4 los enlaces normales, los de marca y el de data-pcs-link con su href van a la página, desde su carpeta', $text);
        $painted = fn (string $page): array => preg_match_all('/<a [^>]*?class="zz-on" aria-current="(\w+)">(\w)</', $renderer->renderPage($page), $m) !== false ? array_combine($m[2], $m[1]) : [];
        $check($painted('servicios/riego') === ['S' => 'true'] && $painted('servicios') === ['S' => 'page'] && $painted('index') === ['I' => 'page'], 'c5 el menú marca la sección de la carpeta sin ninguna meta', [$painted('servicios/riego'), $painted('servicios')]);
        $parentOf = function (string $page, array $pages, string $head = ''): string {
            $result = (new Compiler('zz', $pages, []))->compile("<!DOCTYPE html><html><head><title>t</title>{$head}</head><body></body></html>", Compiler::KIND_PAGE, $page);
            return $result['parent'];
        };
        $check($parentOf('a/b/c', ['a', 'a/b', 'a/b/c']) === 'a/b' && $parentOf('a/b/c', ['a', 'a/b/c']) === 'a' && $parentOf('a/b/c', ['a/b/c', 'otra']) === '' && $parentOf('a/b/c', ['a', 'otra', 'a/b/c'], '<meta name="pcs-parent" content="otra">') === 'otra', 'c6 es la carpeta más cercana que exista como página, y la meta manda');
        $check(preg_match('#/page-servicios--riego-[0-9a-f]{24}\.json$#', (string) ($compiled['file'] ?? '')) === 1, 'c7 la vista en caché cambia «/» por «--»', $compiled['file'] ?? '');
        foreach (['servicios', 'servicios/poda', 'servicios/riego'] as $page) {
            $renderer->renderPage($page); //RETORNO-IGNORADO: deja las tres en la caché
        }
        SiteImporter::write("{$view}/pages/servicios-x.html", $html('servicios-x'));
        SiteImporter::write("{$view}/pages/servicios.html", $html('servicios', 'cambiada'));
        $renderer = new SiteRenderer($site, $view, "{$root}/cache");
        foreach (['servicios-x', 'servicios', 'servicios/riego', 'servicios/poda'] as $page) {
            $renderer->renderPage($page); //RETORNO-IGNORADO: se mira la caché
        }
        $again = SiteRenderer::compilations();
        $fresh = new SiteRenderer($site, $view, "{$root}/cache");
        foreach (['servicios-x', 'servicios', 'servicios/riego', 'servicios/poda'] as $page) {
            $fresh->renderPage($page); //RETORNO-IGNORADO: se cuentan las compilaciones
        }
        $check(SiteRenderer::compilations() === $again && count(glob("{$root}/cache/{$site}/page-servicios-*") ?: []) === 4, 'c8 al limpiar las vistas viejas de una página no se borran las de otra que empieza igual', glob("{$root}/cache/{$site}/page-servicios-*") ?: []);
        SiteImporter::write("{$root}/fuera/secreto.html", '<p>SECRETO</p>');
        $leaks = [];
        foreach ([...array_filter($bad, fn (string $n): bool => $n !== ''), '../../../fuera/secreto', 'servicios/../../../../fuera/secreto', 'pages/servicios/riego', 'servicios/no-existe', 'servicios/index'] as $name) {
            if ($fresh->compiled(Compiler::KIND_PAGE, $name) !== null || $fresh->compiled(Compiler::KIND_PART, $name) !== null || $fresh->renderPage($name) !== '') {
                $leaks[] = $name;
            }
        }
        SiteImporter::write("{$view}/lists.json", (string) json_encode(['zz-items' => ['servicios/riego', '../../fuera/secreto', 'servicios/%2e%2e/x', 'Servicios/riego', 'servicios//riego', 'index']]));
        $check($leaks === [] && PublicSite::listPagesIn($view) === ['zz-items' => ['servicios/riego', 'index']] && $fresh->compiled(Compiler::KIND_PART, 'servicios/riego') === null, 'c9 un nombre con «..», «%2e», «\», mayúsculas o un tramo vacío no llega a ningún archivo, ni pedido ni desde lists.json', [$leaks, PublicSite::listPagesIn($view)]);
        echoTerminal(' ');

        echoTerminal('[4/8] La ruta, la página que no existe y el mapa del sitio');
        $real = PublicSite::viewDirectory($site);
        if (file_exists($real)) {
            throw new \RuntimeException("{$real} ya existe: no es de esta prueba");
        }
        SiteImporter::write("{$real}/pcs.json", '{}');
        SiteImporter::write("{$real}/pages/servicios/riego.html", $html('servicios/riego'));
        set_config(PublicSite::CONFIG_KEY, $site);
        $suffix = PublicSite::routeSuffix('servicios/riego');
        (new Route('/servicios/riego[/]', PublicAreaController::class . ':publicSiteView', "public-{$suffix}", 'GET'))->register(get_router());
        $check(PublicSite::pages($site) === ['servicios/riego'] && str_ends_with(rtrim(PublicSite::pageURL('servicios/riego'), '/'), '/servicios/riego') && PublicSite::pageURL('servicios/no-existe') === '', 'd1 pageURL() da su dirección, y nada si no tiene ruta', PublicSite::pageURL('servicios/riego'));
        $served = PublicSite::servePage('servicios/riego', new ResponseRoute());
        $missing = array_filter(['servicios/no-existe', 'servicios', '../zz', 'servicios/../servicios/riego'], fn (string $name): bool => PublicSite::servePage($name, new ResponseRoute()) !== null);
        $check($served !== null && str_contains((string) $served->getBody(), 'ZZ servicios/riego') && $missing === [], 'd2 se sirve, y la que no existe da null, que el controlador convierte en el 404 de siempre', $missing);
        //La canónica y los otros idiomas de una página pedida sin su barra final: los de la barra, como en el sitemap.
        $request = array_intersect_key($_SERVER, ['HTTP_HOST' => 1, 'REQUEST_URI' => 1]);
        $alternatives = get_config('alternatives_url');
        $declared = function (string $path, string $url = ''): array {
            $state = (new \ReflectionClass(MetaTags::class))->getStaticProperties();
            $parts = (array) parse_url(PublicSite::pageURL('servicios/riego'));
            $_SERVER['HTTP_HOST'] = (string) ($parts['host'] ?? '');
            $_SERVER['REQUEST_URI'] = rtrim((string) ($parts['path'] ?? ''), '/') . $path;
            set_config('alternatives_url', ['en' => MetaTags::canonicalFor(get_current_url(), 'en')]);
            //La de la petición anterior se quedó calculada.
            (new \ReflectionClass(MetaTags::class))->setStaticPropertyValue('url', null);
            if ($url !== '') {
                MetaTags::setURL($url);
            }
            $html = (string) PublicSite::servePage('servicios/riego', new ResponseRoute())?->getBody();
            foreach ($state as $name => $value) {
                (new \ReflectionClass(MetaTags::class))->setStaticPropertyValue($name, $value);
            }
            return [preg_match("/rel='canonical' href='([^'?]*)/", $html, $one) === 1 ? $one[1] : '', preg_match("/hreflang='en' href='([^'?]*)/", $html, $two) === 1 ? $two[1] : ''];
        };
        $canonicals = [$declared(''), $declared('/'), $declared('?q=1'), $declared('', 'https://zz.test/otra')];
        $wantedURL = remove_url_params(PublicSite::pageURL('servicios/riego'), []);
        unset($_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI']);
        $_SERVER = $request + $_SERVER;
        set_config('alternatives_url', $alternatives);
        $check(str_ends_with($wantedURL, '/') && array_slice($canonicals, 0, 3) === array_fill(0, 3, [$wantedURL, $wantedURL]), 'd2b pedida sin la barra final, con ella o con parámetros, la canónica y la del otro idioma son la de la barra', [$wantedURL, $canonicals]);
        $check($canonicals[3][0] === 'https://zz.test/otra', 'd2c si un módulo puso la suya, se respeta', $canonicals[3]);
        //La portada pedida sin la barra final, como «/en» con el idioma en la dirección (la terminal solo da rutas sin él): la del sitemap.
        $langs = [Config::get_lang(), get_config('app_lang'), get_config('lang_by_cookie')];
        SiteImporter::write("{$real}/pages/index.html", $html('index'));
        Config::set_lang('en');
        set_config('app_lang', 'en');
        set_config('lang_by_cookie', false);
        $homeURL = PublicSite::pageURL('index');
        $parts = (array) parse_url($homeURL);
        $_SERVER['HTTP_HOST'] = (string) ($parts['host'] ?? '');
        $_SERVER['REQUEST_URI'] = rtrim((string) ($parts['path'] ?? ''), '/');
        $metas = new \ReflectionClass(MetaTags::class);
        $state = $metas->getStaticProperties();
        $metas->setStaticPropertyValue('url', null);
        $home = (string) PublicSite::servePage('index', new ResponseRoute())?->getBody();
        foreach ($state as $name => $value) {
            $metas->setStaticPropertyValue($name, $value);
        }
        unset($_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI']);
        $_SERVER = $request + $_SERVER;
        Config::set_lang($langs[0]);
        set_config('app_lang', $langs[1]);
        set_config('lang_by_cookie', $langs[2]);
        set_config('alternatives_url', $alternatives);
        unlink("{$real}/pages/index.html"); //RETORNO-IGNORADO: la carpeta entera se borra al final
        $check(str_ends_with($homeURL, '/') && str_contains($home, "rel='canonical' href='{$homeURL}'"), 'd2d la portada pedida sin la barra final declara la del sitemap', [$homeURL, strstr($home, "<link rel='canonical'")]);
        $addresses = array_map(fn (object $item): string => (string) json_encode($item instanceof \JsonSerializable ? $item : (array) $item, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), SiteFilesController::coreSitemapItems());
        $check(array_filter($addresses, fn (string $one): bool => str_contains($one, 'servicios/riego')) !== [], 'd3 sitemap.xml lleva las páginas anidadas', array_slice($addresses, 0, 3));
        //El cuadro de buscar de una parte, pintado desde una página de carpeta: su dirección se escribe desde site/.
        SiteImporter::write("{$real}/pages/buscar.html", $html('buscar'));
        SiteImporter::write("{$real}/parts/menu.html", '<form action="buscar.html" method="get"><input name="q"></form>');
        SiteImporter::write("{$real}/pages/servicios/poda.html", $html('servicios/poda', '<form action="../../buscar.html?a=1#zz"></form><template><form action="../../buscar.html"></form></template>'));
        foreach (['buscar', 'servicios/poda'] as $name) {
            (new Route("/{$name}[/]", PublicAreaController::class . ':publicSiteView', 'public-' . PublicSite::routeSuffix($name), 'GET'))->register(get_router());
        }
        $form = (string) PublicSite::servePage('servicios/poda', new ResponseRoute())?->getBody();
        $searchURL = escape_html(PublicSite::pageURL('buscar'));
        $check($searchURL !== '' && str_contains($form, "<form action=\"{$searchURL}\" method=\"get\">") && str_contains($form, "<form action=\"{$searchURL}#zz\"></form><template><form action=\"{$searchURL}\">"), 'd4 un formulario con GET a una página del sitio lleva a su dirección: el de una parte, el de una página de carpeta y el de una <template>', $form);
        $plainForms = [];
        foreach (['method="post" action="buscar.html"', 'method="POST" action="buscar.html"', 'method="dialog" action="buscar.html"', 'method="get" action="https://zz.test/buscar.html"', 'action="/buscar.html"', 'action="buscar"', 'action="buscar.php"', 'action="{{url}}.html"', 'action=""', 'action="#"', 'action="?q=1"', 'method="get"'] as $written) {
            $compiled = (new Compiler($site, ['buscar'], []))->compile("<form {$written}></form>", Compiler::KIND_PART, 'menu');
            if ($compiled['pieces'] !== ["<form {$written}></form>"] || $compiled['problems'] !== []) {
                $plainForms[] = [$written, $compiled['pieces'], $compiled['problems']];
            }
        }
        $check($plainForms === [], 'd5 uno que no es así se queda como estaba', $plainForms);
        $asGet = array_filter(['GET', 'zz', '', ' post'], fn (string $method): bool => (new Compiler($site, ['buscar'], []))->compile("<form method=\"{$method}\" action=\" ./buscar.html \"></form>", Compiler::KIND_PART, 'menu')['pieces'][1] !== [CompiledView::PAGE, 'buscar', '']);
        $check($asGet === [], 'd6 un method que no vale es GET, como en el navegador', $asGet);
        set_config(PublicSite::CONFIG_KEY, $previousSite);
        echoTerminal(' ');

        echoTerminal('[5/8] Las dos puertas dicen lo mismo');
        $lift = 'Desde esta página, lo de site/ se escribe con ../../ delante (por ejemplo, ../../assets/…).';
        $deep = 'Desde esta página, lo de site/ se escribe con ../../../ delante (por ejemplo, ../../../assets/…).';
        $climb = fn (string $path): string => "La ruta «{$path}» sube más carpetas de las que hay: se sale de site/.";
        //150 caracteres justos: el más largo que vale.
        $long = implode('/', [str_repeat('a', 50), str_repeat('b', 50), str_repeat('c', 24), str_repeat('d', 23)]);
        $deepMarks = fn (int $levels): string => str_repeat('<pcs-link page="index">', $levels) . 'x' . str_repeat('</pcs-link>', $levels);
        $doors = [
            'suelta' => [['site/pages/x.html' => $html('x')], ['site/pages/x.html', 'Las páginas de un solo nivel van en la raíz de site/.', 'Muévela a site/x.html.']],
            'portada de un tema' => [['site/pages/servicios/index.html' => $html('servicios/index')], ['site/pages/servicios/index.html', 'La portada de un tema no va dentro de su carpeta.', 'Es la página site/servicios.html.']],
            'portada de un subtema' => [['site/pages/servicios/agua/index.html' => $html('servicios/agua/index')], ['site/pages/servicios/agua/index.html', 'La portada de un tema no va dentro de su carpeta.', 'Es la página site/pages/servicios/agua.html.']],
            'cinco niveles' => [['site/pages/a/b/c/d/e.html' => $html('a/b/c/d/e')], ['site/pages/a/b/c/d/e.html', 'Esta página está en demasiadas carpetas, una dentro de otra.', 'Como mucho, 4 niveles contando la página: site/pages/a/b/c/pagina.html.']],
            'nombre' => [['site/pages/Servicios/riego.html' => $html('servicios/riego')], ['site/pages/Servicios/riego.html', 'El nombre de la página o de una de sus carpetas no vale.', 'Usa solo minúsculas, números y guiones (por ejemplo «servicios/sobre-nosotros.html») y cambia sus enlaces.']],
            'ficha' => [['site/pages/servicios/ficha.html' => $html('servicios/ficha', '<article data-pcs-record="zz-items"><template><h1>{{title}}</h1></template></article>', '<meta name="pcs-record" content="zz-items">')], ['site/pages/servicios/ficha.html', 'Una página que está en una carpeta no puede ser la ficha de un recurso.', 'Llévala a la raíz de site/, como site/<nombre>.html.']],
            'imagen que sube de más' => [['site/pages/servicios/alta.html' => $html('servicios/alta', '<img src="../../../assets/img/a.svg" alt="">')], ['site/pages/servicios/alta.html', $climb('../../../assets/img/a.svg'), $lift]],
            'srcset que sube de más' => [['site/pages/servicios/alta.html' => $html('servicios/alta', '<img src="../../assets/img/a.svg" srcset="../../assets/img/a.svg 1x, ../../../b.svg 2x" alt="">')], ['site/pages/servicios/alta.html', $climb('../../../b.svg'), $lift]],
            'url() que sube de más' => [['site/pages/servicios/alta.html' => $html('servicios/alta', '<p style="background:url(../../../b.svg)">x</p>')], ['site/pages/servicios/alta.html', $climb('../../../b.svg'), $lift]],
            '<style> que sube de más' => [['site/pages/servicios/agua/alta.html' => $html('servicios/agua/alta', '<style>p{background:url("../../../../b.svg")}</style>')], ['site/pages/servicios/agua/alta.html', $climb('../../../../b.svg'), $deep]],
            'archivo que no existe desde su carpeta' => [['site/pages/servicios/alta.html' => $html('servicios/alta', '<img src="assets/img/a.svg" alt="">')], ['site/pages/servicios/alta.html', 'El archivo «assets/img/a.svg» no existe.', 'Corrige la ruta o copia el archivo a site/assets/.']],
            'archivo dentro de pages/' => [['site/pages/servicios/foto.png' => 'x', 'site/pages/servicios/alta.html' => $html('servicios/alta', '<img src="foto.png" alt="">')], ['site/pages/servicios/alta.html', 'El archivo «foto.png» está en site/pages/, y de ahí solo se publican las páginas.', 'Muévelo a site/assets/ y cambia la ruta.']],
            'archivo de pages/ desde la raíz' => [['site/pages/servicios/foto.png' => 'x', 'site/servicios.html' => $html('servicios', '<img src="pages/servicios/foto.png" alt="">')], ['site/servicios.html', 'El archivo «pages/servicios/foto.png» está en site/pages/, y de ahí solo se publican las páginas.', 'Muévelo a site/assets/ y cambia la ruta.']],
            'archivo de pages/ desde una parte' => [['site/pages/servicios/foto.png' => 'x', 'site/parts/pie.html' => '<img src="../pages/servicios/foto.png" alt="">'], ['site/parts/pie.html', 'El archivo «../pages/servicios/foto.png» está en site/pages/, y de ahí solo se publican las páginas.', 'Muévelo a site/assets/ y cambia la ruta.']],
            'srcset de pages/ desde una parte' => [['site/pages/servicios/foto.png' => 'x', 'site/parts/pie.html' => '<img src="assets/img/a.svg" srcset="../pages/servicios/foto.png 2x" alt="">'], ['site/parts/pie.html', 'El archivo «../pages/servicios/foto.png» está en site/pages/, y de ahí solo se publican las páginas.', 'Muévelo a site/assets/ y cambia la ruta.']],
            'archivo de pages/ con / delante' => [['site/pages/servicios/foto.png' => 'x', 'site/pages/servicios/alta.html' => $html('servicios/alta', '<img src="/pages/servicios/foto.png" alt="">')], ['site/pages/servicios/alta.html', 'El archivo «/pages/servicios/foto.png» está en site/pages/, y de ahí solo se publican las páginas.', 'Muévelo a site/assets/ y cambia la ruta.']],
            'más marcas abiertas de las que se pintan' => [['site/servicios.html' => $html('servicios', $deepMarks(CompiledView::MAX_OPENED + 1))], ['site/servicios.html', 'Aquí hay más de 512 marcas abiertas, una dentro de otra: no se pintaría nada.', 'Cierra las que se quedaron abiertas (por ejemplo, un <pcs-link> sin su </pcs-link>).']],
            'enlace a la raíz del paquete' => [['site/servicios.html' => $html('servicios', '<a href="./">I</a>')], ['site/servicios.html', 'El enlace «./» no lleva a la portada del paquete.', 'Pon data-pcs-link="index" en ese mismo <a>, o cámbialo por <pcs-link page="index">…</pcs-link>: el sitio sirve la portada en su dirección.']],
            'formulario a una página que no existe' => [['site/servicios.html' => $html('servicios', '<form action="nada.html"></form>')], ['site/servicios.html', 'El formulario va a la página «nada», que no existe.', 'Crea site/nada.html o corrige el nombre.']],
            'formulario de carpeta a una que no existe' => [['site/pages/servicios/alta.html' => $html('servicios/alta', '<form method="GET" action="nada.html?a=1"></form>')], ['site/pages/servicios/alta.html', 'El formulario va a la página «servicios/nada», que no existe.', 'Crea site/pages/servicios/nada.html o corrige el nombre.']],
            'formulario a una ficha' => [['site/ficha.html' => $html('ficha', '<article data-pcs-record="zz-items"><template><h1>{{title}}</h1></template></article>', '<meta name="pcs-record" content="zz-items">'), 'site/data/zz-items.js' => DesignerKit::dataScripts()['data/zz-items.js'] ?? '', 'site/parts/pie.html' => '<form action="ficha.html"></form>'], ['site/parts/pie.html', 'Un enlace a la ficha de un recurso no lleva a ningún registro.', 'Enlaza la ficha desde una lista, con {{url}}.']],
            'formulario que sube de más' => [['site/pages/servicios/alta.html' => $html('servicios/alta', '<form action="../../../servicios.html"></form>')], ['site/pages/servicios/alta.html', $climb('../../../servicios.html'), $lift]],
            'formulario que sube de menos' => [['site/pages/servicios/alta.html' => $html('servicios/alta', '<form action="../servicios.html"></form>')], ['site/pages/servicios/alta.html', 'El archivo «../servicios.html» no existe.', 'Corrige la ruta o copia el archivo a site/assets/.']],
            'nombre demasiado largo' => [["site/pages/{$long}y.html" => $html("{$long}y")], ["site/pages/{$long}y.html", 'El nombre de esta página, con sus carpetas, es demasiado largo.', 'Como mucho, 150 caracteres entre todos los tramos.']],
            'ninguna en la raíz' => [['site/index.html' => null, 'site/servicios.html' => null, 'site/parts/menu.html' => '<p>m</p>', 'site/pages/servicios/riego.html' => $html('servicios/riego')], ['site/', 'No hay ninguna página en la raíz de site/.', 'En site/pages/ van las que cuelgan de un tema; la portada, site/index.html, va en la raíz, y sin ninguna página ahí no se recibe el paquete.']],
            'sección que no existe' => [['site/pages/servicios/alta.html' => $html('servicios/alta', '', '<meta name="pcs-parent" content="servicios/nada">')], ['site/pages/servicios/alta.html', 'La sección de esta página es «servicios/nada», una página que no existe.', 'Escribe el nombre de una página de site/, sin .html.']],
        ];
        //Con marca de orden de bytes y sin ella; una página, una parte y una parte que es solo texto.
        foreach (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF", 'UTF-32LE' => "\xFF\xFE\0\0", 'UTF-32BE' => "\0\0\xFE\xFF"] as $encoding => $bom) {
            foreach ([$bom, ''] as $start) {
                foreach (['site/aviso.html' => $html('aviso', '<p>ñ 漢字</p>'), 'site/pages/servicios/alta.html' => $html('servicios/alta', '<img src="no-esta.png" alt="">'), 'site/parts/pie.html' => '漢字<b>pie</b>', 'site/parts/lema.html' => 'Hola'] as $file => $content) {
                    $wide = $start . mb_convert_encoding($content, $encoding, 'UTF-8');
                    $doors["{$encoding}" . ($start !== '' ? ' con marca, ' : ', ') . $file] = [[$file => $wide], [$file, (str_contains($file, '/parts/') ? 'Esta parte' : 'Esta página') . ' está guardada en UTF-16 o UTF-32, y el sitio solo lee UTF-8: no se vería.', 'Guárdala como UTF-8 (en tu editor, «Guardar con codificación»).']];
                }
            }
        }
        //Sin los enlaces normales del paquete de partida, que solo da CHECK.html (la importación los lleva a su página).
        $ownErrors = fn (string $case): array => array_values(array_filter($brief($browser($case)), fn (array $p): bool => !str_contains($p[1], 'va a otra página con un enlace normal')));
        $different = [];
        foreach ($doors as $name => [$changes, $expected]) {
            $case = $package('puertas-' . md5($name), $changes);
            $server = $brief($importer($case)->check());
            $client = $ownErrors($case);
            if ($server !== [$expected] || $client !== [$expected]) {
                $different[$name] = [$server, $client];
            }
        }
        $check($different === [], 'e1 ' . count($doors) . ' errores, con el mismo archivo y los mismos textos al importar y en CHECK.html', $different);
        $fine = $package('puertas-bien', [
            'site/pages/servicios/foto.png' => 'x',
            'site/servicios.html' => $html('servicios', $deepMarks(CompiledView::MAX_OPENED) . '<iframe data-src="pages/servicios/riego.html" title="ZZ"></iframe>', '<link rel="next" href="pages/servicios/riego.html">'),
            'site/pages/servicios/alta.html' => $html('servicios/alta', '', '<link rel="prev" href="riego.html">'),
            'site/parts/pie.html' => "\xEF\xBB\xBFñ <!-- pages/servicios/foto.png --> 漢字",
            'site/pages/servicios/buscar.html' => $html('servicios/buscar', '<form action="riego.html"></form><form action="../../servicios.html#a" method="get"></form><form action="nada.html" method="post"></form><form action="https://zz.test/x.html"></form><form data-pcs-form="contact" action="nada.html"></form><form data-pcs-form="contact" action="../../../nada.html"></form><form data-pcs-form="contact" action="../nada.html"></form>'),
            'site/latin.html' => mb_convert_encoding($html('latin', '<p>ñé</p>'), 'ISO-8859-1', 'UTF-8'),
        ]);
        $check($brief($importer($fine)->check()) === [] && $ownErrors($fine) === [], 'e1b 512 marcas abiertas, un <link> a otra página, un formulario a otra página, un UTF-8 con su marca y un Latin-1 no dan ningún error en ninguna', [$brief($importer($fine)->check()), $ownErrors($fine)]);
        $lost = $package('perdida', ['site/otra/x.html' => $html('x'), 'site/otra/foto.png' => 'x']);
        $notice = ['site/otra/x.html', 'Esta página no se publicará: no está en la raíz de site/ ni en site/pages/.', 'Muévela a site/ o, si va dentro de un tema, a site/pages/<tema>/.'];
        $check(in_array($notice, $brief($importer($lost)->check(), 'aviso'), true) && in_array($notice, $brief($browser($lost), 'aviso'), true) && in_array(['site/otra/foto.png', 'No es parte del formato y no se importa.', 'Si es tuyo, muévelo a site/assets/.'], $brief($importer($lost)->check(), 'aviso'), true), 'e2 un .html en otra carpeta avisa con el mismo texto; los demás archivos conservan el suyo', [$brief($importer($lost)->check(), 'aviso'), $brief($browser($lost), 'aviso')]);
        $capital = $package('mayuscula', ['site/Pages/servicios/z.html' => $html('servicios/z')]);
        $capitalNotice = ['site/Pages/servicios/z.html', $notice[1], $notice[2]];
        $check(in_array($capitalNotice, $brief($importer($capital)->check(), 'aviso'), true) && in_array($capitalNotice, $brief($browser($capital), 'aviso'), true), 'e2b también si la carpeta es Pages/, con mayúscula: no es la misma', [$brief($importer($capital)->check(), 'aviso'), $brief($browser($capital), 'aviso')]);
        $hidden = $package('oculto', ['site/pages/servicios/._riego.html' => 'x', 'site/pages/.tmp/x.html' => 'x', 'site/.tmp/x.html' => 'x', 'site/__MACOSX/x.html' => 'x']);
        $about = fn (array $problems): array => array_values(array_filter($problems, fn (array $p): bool => preg_match('#\._|\.tmp|__MACOSX#', (string) $p['file']) === 1));
        $check($about($browser($hidden)) === [] && $about($importer($hidden)->check()) === [], 'e2c de lo oculto no dice nada ninguna de las dos', [$about($browser($hidden)), $about($importer($hidden)->check())]);
        $longest = $importer($package('largo', ["site/pages/{$long}.html" => $html($long)]), 'largo')->import();
        $longView = (new SiteRenderer($site, "{$root}/largo/view/{$site}", "{$root}/cache-largo"))->renderPage($long);
        $check(strlen($long) === 150 && $longest['ok'] && str_contains($longView, "ZZ {$long}") && PublicSite::isValidPageName($long) && !PublicSite::isValidPageName("{$long}y") && PublicSite::isValidPageName(str_repeat('a', 200)), 'e9 el nombre más largo que vale se importa y se pinta; en la raíz no hay tope nuevo', [strlen($long), $longest['problems']]);
        $plain = [$brief($browser($folder)), $brief($importer($folder)->check())];
        $check($ownErrors($folder) === [] && $plain[1] === [] && in_array(['site/pages/servicios/riego.html', 'El enlace <a href="poda.html"> va a otra página con un enlace normal, que no funcionará en el sitio real.', 'Pon data-pcs-link="servicios/poda" en ese mismo <a>, o cámbialo por <pcs-link page="servicios/poda">…</pcs-link>.'], $plain[0], true), 'e3 lo bueno no da ningún error, y un enlace normal a otra anidada dice su nombre entero', $plain);
        $rootClimb = $package('raiz-sube', ['site/servicios.html' => $html('servicios', '<img src="../assets/img/a.svg" alt=""><img src="../../assets/img/a.svg" alt="">')]);
        $check($brief($importer($rootClimb)->check()) === [] && $ownErrors($rootClimb) === [], 'e4 en una página de la raíz no cambia nada: lo que se aceptaba se acepta', $brief($browser($rootClimb)));
        $reader = $package('lector', ['site/pages/servicios/alta.html' => str_replace('<script src="../../.pcs/pcs.js"></script>', '', $html('servicios/alta'))]);
        $check(in_array(['site/pages/servicios/alta.html', 'La página no carga la vista previa.', 'Pon <script src="../../.pcs/pcs.js"></script> dentro de <head>: sin eso las marcas no se ven al abrirla.'], $brief($browser($reader), 'aviso'), true), 'e5 CHECK.html da la línea del lector con los ../ de esa página', $brief($browser($reader), 'aviso'));
        SiteContract::requireText('servicios/riego', 'ZZ-CONTRATO', 'Falta ZZ.');
        SiteContract::requireText('parts/menu', 'ZZ-PARTE', 'Falta en la parte.');
        $contract = [$brief($importer($folder)->check()), array_values(array_filter($brief($browser($folder)), fn (array $p): bool => str_starts_with($p[1], 'Falta')))];
        $check(array_column($contract[0], 0) === ['site/pages/servicios/riego.html', 'site/parts/menu.html'] && $contract[0] === $contract[1], 'e6 una exigencia del proyecto puede nombrar una anidada; «parts/<x>» es siempre la parte', $contract);
        $refused = 0;
        foreach (['servicios/../riego', 'a//b', 'A/b', 'a/b/c/d/e', 'parts/a/b'] as $target) {
            try {
                SiteContract::requireElement($target, 'form');
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        $check($refused === 5, 'e7 y un destino que no vale se rechaza al declararlo', (string) $refused);
        SiteContract::swapForTesting(null); //RETORNO-IGNORADO: quita las exigencias de este bloque
        $onlyNested = $package('sin-raiz', ['site/index.html' => null, 'site/servicios.html' => null, 'site/parts/menu.html' => '<p>m</p>', 'site/pages/servicios/riego.html' => $html('servicios/riego')]);
        $opened = (new \PiecesPHP\PublicSite\PackageReader("{$root}/temporal"))->open($onlyNested);
        $check(is_array($opened) && str_contains($opened['fix'], 'con index.html dentro'), 'e8 un paquete sin ninguna página en la raíz se rechaza al abrirlo y dice que falta index.html', $opened);
        $noRoot = $importer($onlyNested, 'sin-raiz')->import();
        $check(!$noRoot['ok'] && !is_dir("{$root}/sin-raiz/view/{$site}") && $brief($noRoot['problems']) === [['site/', 'No hay ninguna página en la raíz de site/.', 'En site/pages/ van las que cuelgan de un tema; la portada, site/index.html, va en la raíz, y sin ninguna página ahí no se recibe el paquete.']], 'e8b y también con public-site-import, que lee la carpeta sin abrir ningún paquete', $noRoot['problems']);
        $noIndex = $importer($package('sin-portada', ['site/index.html' => null, 'site/parts/menu.html' => '<p>m</p>', 'site/pages/servicios/riego.html' => $html('servicios/riego')]), 'sin-portada')->import();
        $check($noIndex['ok'] && str_contains((string) json_encode($brief($noIndex['problems'], 'aviso'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'No hay portada (site/index.html)'), 'e8c DISCRIMINANTE: con alguna página en la raíz y sin index.html se importa con su aviso de siempre', $noIndex['problems']);
        echoTerminal(' ');

        echoTerminal('[6/8] Un enlace simbólico en site/pages/');
        $linked = $package('enlace');
        //RETORNO-IGNORADO: si no se crean, la prueba cae.
        symlink("{$root}/fuera/secreto.html", "{$linked}/site/pages/servicios/enlace.html");
        //RETORNO-IGNORADO: si no se crean, la prueba cae.
        symlink("{$root}/fuera", "{$linked}/site/pages/carpeta");
        $found = $brief($importer($linked)->import()['problems']);
        $isLink = fn (string $path): array => [$path, 'Es un enlace simbólico.', 'Cópialo como archivo normal.'];
        $exported = (new SiteExporter($site, "{$root}/salida-enlace", false, null, "{$root}/nada/view", "{$root}/nada/statics", $linked, repositoryRoot: $root))->export();
        $check($found === [$isLink('site/pages/carpeta'), $isLink('site/pages/servicios/enlace.html')] && !$exported['ok'] && in_array($isLink('site/pages/carpeta'), $brief($exported['problems']), true) && !is_dir("{$root}/salida-enlace") && PublicSite::pageNames("{$linked}/site", true) === ['index', 'servicios', 'servicios/poda', 'servicios/riego'], 'f1 ni se importa ni se exporta, sea un archivo o una carpeta, y nada lo lee', [$found, $exported['problems']]);
        echoTerminal(' ');

        echoTerminal('[7/8] Recibir, exportar y volver atrás');
        TestRun::dropGitEnvironment(); //RETORNO-IGNORADO: los nombres quitados no hacen falta
        $repository = "{$root}/proyecto";
        [$repoView, $repoStatics, $repoBackups, $adapted] = ["{$repository}/src/app/view", "{$repository}/src/statics", "{$repository}/respaldos", "{$repository}/files/design/adaptado"];
        foreach (["{$root}/temporal", $repoView, $repoStatics] as $directory) {
            SiteImporter::ensureDirectory($directory);
        }
        TestRun::createToyRepository($repository);
        $git = function (string $arguments) use ($repository): void {
            $output = [];
            $status = -1;
            exec('git -C ' . escapeshellarg($repository) . ' -c user.name=zz -c user.email=zz@example.test -c commit.gpgsign=false -c core.hooksPath=/dev/null -c core.excludesFile=/dev/null ' . $arguments . ' 2>&1', $output, $status); //RETORNO-IGNORADO: decide el código de salida
            if ($status !== 0) {
                throw new \RuntimeException("git {$arguments}: " . implode(' ', $output));
            }
        };
        //committed=yes exige que el kit esté en el mismo repositorio.
        foreach (PublicSite::filesIn(DesignerKit::KIT_DIRECTORY) as $relative) {
            SiteImporter::copyFile(DesignerKit::KIT_DIRECTORY . "/{$relative}", "{$repository}/src/kit/{$relative}");
        }
        $commit = function () use ($git): void {
            $git('add -A');
            $git('commit -q --allow-empty -m zz');
        };
        SiteImporter::write("{$repository}/.gitignore", "/respaldos/\n");
        SiteImporter::write("{$repository}/files/design/PROJECT.md", "# ZZ\n\n## Pendientes conocidos\n\nNinguno.\n");
        $commit();
        $receive = fn (string $from, bool $onlyCheck = false, bool $removePages = false): array => (new SiteUpdater($from, null, $repository, $repoView, $repoStatics, $repoBackups, "{$root}/temporal", null, "{$root}/cache-2"))->run($onlyCheck, $removePages);
        $hashOf = fn (string $file): string => is_file($file) ? (string) hash_file('sha256', $file) : 'no está';
        $first = $receive($folder);
        $check($first['ok'] && $hashOf("{$adapted}/site/pages/servicios/riego.html") === $hashOf("{$folder}/site/pages/servicios/riego.html") && !is_dir("{$adapted}/site/servicios") && in_array('site/pages/servicios/riego.html', $first['changes']['added'] ?? [], true) && ($first['changes']['total'] ?? 0) === 4, 'g1 al recibir, adaptado/ la tiene en site/pages/ y cuenta como página', $first);
        $commit();
        $check(($receive($folder, true)['changes']['pages'] ?? null) === [], 'g2 el mismo paquete, sin cambios');
        $changed = $receive($package('cambia', ['site/pages/servicios/riego.html' => $html('servicios/riego', 'OTRA'), 'site/pages/servicios/nueva.html' => $html('servicios/nueva'), 'site/assets/img/b.svg' => '<svg/>']), true);
        $check($changed['ok'] && ($changed['changes']['added'] ?? null) === ['site/pages/servicios/nueva.html'] && in_array('site/pages/servicios/riego.html', $changed['changes']['changed'] ?? [], true) && ($changed['changes']['pages'] ?? null) === ['servicios/nueva', 'servicios/riego'], 'g3 una cambiada y una nueva salen como tales', $changed['changes']);
        $asset = $receive($package('recurso', ['site/assets/img/b.svg' => '<svg/>', 'site/pages/servicios/riego.html' => $html('servicios/riego', $nestedBody)]), true);
        $check(($asset['changes']['pages'] ?? null) === ['servicios/riego'], 'g4 un estático que solo pide ella con ../../ la da por afectada', $asset['changes']);
        $without = $package('sin-poda', ['site/pages/servicios/poda.html' => null, 'site/pages/servicios/riego.html' => $html('servicios/riego')]);
        $stopped = $receive($without);
        $stoppedText = (string) json_encode($stopped['problems'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $check(!$stopped['ok'] && !$stopped['placed'] && str_contains($stoppedText, 'no trae 1 página(s)') && str_contains($stoppedText, 'site/pages/servicios/poda.html') && is_file("{$repoView}/{$site}/pages/servicios/poda.html"), 'g5 si falta una anidada, se para y la nombra con su ruta', $stopped['problems']);
        SiteImporter::write("{$adapted}/site/pages/servicios/riego.html", $html('servicios/riego', 'A MANO'));
        $conflict = $receive($folder);
        $check(!$conflict['ok'] && str_contains((string) json_encode($conflict['problems'], JSON_UNESCAPED_SLASHES), 'files/design/adaptado/site/pages/servicios/riego.html'), 'g6 con un cambio sin commitear en la anidada de adaptado/, se para', $conflict['problems']);
        $own = $receive($adapted, true);
        $check($own['ok'] && ($own['changes']['pages'] ?? null) === ['servicios/riego'], 'g7 y recibir la propia adaptado/ no la toma por un archivo que se perdería', $own['problems']);
        $git('checkout -q -- .');
        $removed = $receive($without, false, true);
        $removedText = (string) json_encode($removed['problems'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $check($removed['ok'] && !is_file("{$repoView}/{$site}/pages/servicios/poda.html") && !is_file("{$adapted}/site/pages/servicios/poda.html") && is_file("{$removed['backup']}/view/pages/servicios/poda.html") && str_contains($removedText, 'Se quitó la página site/pages/servicios/poda.html') && ($removed['changes']['removed'] ?? null) === ['site/pages/servicios/poda.html'], 'g8 con remove-pages=yes se quita de los dos sitios y queda en el respaldo', $removed);
        //Los pasos de «volver atrás» de la guía del proyecto, tal como están escritos.
        $guide = (string) file_get_contents(DesignerKit::KIT_DIRECTORY . '/../project-files/guide.tpl');
        $steps = preg_match('/VUELTA=\$\(mktemp -d\)\n(.*?)bin\/public-site-compile/s', $guide, $match) === 1 ? $match[1] : 'false';
        SiteImporter::ensureDirectory("{$root}/vuelta");
        $status = -1;
        $output = [];
        exec('RESPALDO=' . escapeshellarg((string) $removed['backup']) . ' VUELTA=' . escapeshellarg("{$root}/vuelta") . ' bash -e -c ' . escapeshellarg($steps) . ' 2>&1', $output, $status); //RETORNO-IGNORADO: decide el código de salida
        $commit();
        $back = $receive("{$root}/vuelta");
        $check($status === 0 && $back['ok'] && is_file("{$repoView}/{$site}/pages/servicios/poda.html") && is_file("{$repoView}/{$site}/pages/index.html"), 'g9 la receta de LEEME.md para volver a un respaldo devuelve también las anidadas', [$status, $output, $back['problems']]);
        $commit();
        $export = fn (string $destination, ?string $from): array => (new SiteExporter($site, "{$root}/{$destination}", false, "{$repository}/src/kit", "{$repoView}/{$site}", "{$repoStatics}/{$site}", $from, null, $repository, true, true))->export();
        $byInstalled = $export('salida-1', null);
        $byFolder = $export('salida-2', 'files/design/adaptado');
        $tree = fn (string $where): array => array_values(array_filter(PublicSite::filesIn("{$root}/{$where}/site"), fn (string $file): bool => str_ends_with($file, '.html')));
        $check($byInstalled['ok'] && $byFolder['ok'] && $tree('salida-1') === $tree('salida-2') && in_array('pages/servicios/riego.html', $tree('salida-1'), true) && $brief($importer("{$root}/salida-1")->check()) === [], 'g10 exportar con committed=yes, del sitio instalado y de adaptado/, da el mismo árbol, y el paquete se puede importar', [$byInstalled['problems'], $byFolder['problems'], $tree('salida-1')]);
        SiteImporter::write("{$repoView}/{$site}/pages/servicios/suelta.html", $html('servicios/suelta'));
        SiteImporter::write("{$adapted}/site/pages/servicios/suelta.html", $html('servicios/suelta'));
        $dirty = [$export('salida-3', null), $export('salida-4', 'files/design/adaptado')];
        $check(!$dirty[0]['ok'] && !$dirty[1]['ok'] && str_contains((string) json_encode($dirty[0]['problems'], JSON_UNESCAPED_SLASHES), 'pages/servicios/suelta.html') && str_contains((string) json_encode($dirty[1]['problems'], JSON_UNESCAPED_SLASHES), 'pages/servicios/suelta.html'), 'g11 y una anidada sin commitear lo para, en los dos orígenes', array_column($dirty, 'problems'));
        echoTerminal(' ');

        echoTerminal('[8/8] La vista previa');
        $source = (string) file_get_contents(DesignerKit::KIT_DIRECTORY . '/pcs/pcs.js');
        $code = '';
        foreach (['openFile', 'decoded', 'openFolders', 'siteRelative', 'siteRelativeSet', 'siteRelativeCss', 'currentPage', 'currentSection', 'valueOf', 'recordPageOf', 'withRecordUrls'] as $name) {
            $code .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
        }
        $script = <<<'JS'
let text = ''
process.stdin.on('data', (chunk) => text += chunk).on('end', () => {
	const input = JSON.parse(text)
	const items = [{ title: 'a', url: 'index.html', photo: 'assets/a.png' }, { title: 'b', url: 'https://x.test/', photo: '/raiz.png' }]
	const data = { zz: { fields: { title: { type: 'text' }, url: { type: 'url' }, photo: { type: 'image' } }, items } }
	process.stdout.write(JSON.stringify(input.cases.map(([address, root, meta, records]) => {
		const window = { PCS_PAGES: ['servicios', 'index'], PCS_DATA: data, PCS_RECORDS: records }
		const run = new Function('window', 'location', 'siteRoot', 'namedMeta', input.code + 'var folders = openFolders(); var toSite = new Array(folders.length + 1).join("../"); window.PCSPreview = { toSite: toSite }; return { page: currentPage(), section: currentSection(), toSite: toSite, one: siteRelative, set: siteRelativeSet, css: siteRelativeCss, rows: withRecordUrls }')
		const api = run(window, { href: address, pathname: new URL(address).pathname }, { href: root }, () => meta ? { getAttribute: () => meta } : null)
		return [api.page, api.section, api.toSite, ['assets/a.png', './x', '/x', '//h/x', 'https://h/x', 'data:,x', '#x', '?x', '', '{{url}}', 'assets/{{x}}.png'].map(api.one), api.set('assets/a.png 1x, data:image/svg+xml,%3Csvg%3E 2x,assets/b.png 3x'), api.css('a{b:url("assets/a.png")}c{d:url(#x)}'), api.rows('zz', items).map((row) => [row.url, row.photo])]
	})))
})
JS;
        $file = 'file:///C:/Mis%20cosas/sitio/site/';
        $preview = $node($script, ['code' => $code, 'cases' => [["{$file}pages/servicios/riego.html?a=1#b", $file, null, []], ['http://zz.test/s/site/pages/servicios/agua/pozo.html', 'http://zz.test/s/site/', 'index', ['zz' => 'ficha']], ["{$file}servicios.html", $file, null, []], ["{$file}", $file, null, []]]]);
        $want = fn (string $prefix): array => ["{$prefix}assets/a.png", "{$prefix}./x", '/x', '//h/x', 'https://h/x', 'data:,x', '#x', '?x', '', '{{url}}', "{$prefix}assets/{{x}}.png"];
        $check(array_slice($preview[0] ?? [], 0, 3) === ['servicios/riego', 'servicios', '../../'] && array_slice($preview[1] ?? [], 0, 3) === ['servicios/agua/pozo', 'index', '../../../'] && array_slice($preview[2] ?? [], 0, 3) === ['servicios', '', ''] && ($preview[3][0] ?? null) === 'index', 'h1 con doble clic y por http, la página abierta es <tema>/<página>, su sección la carpeta (o la meta) y sabe volver a site/', $preview);
        $check(($preview[0][3] ?? null) === $want('../../') && ($preview[2][3] ?? null) === $want('') && ($preview[0][4] ?? null) === '../../assets/a.png 1x, data:image/svg+xml,%3Csvg%3E 2x,../../assets/b.png 3x' && ($preview[0][5] ?? null) === 'a{b:url("../../assets/a.png")}c{d:url(#x)}', 'h2 a las rutas de una parte se les pone delante lo que falta, y solo a las relativas', $preview);
        $check(($preview[0][6] ?? null) === [['../../index.html', '../../assets/a.png'], ['https://x.test/', '/raiz.png']] && ($preview[1][6] ?? null) === [['../../../ficha.html?pcs-item=0', '../../../assets/a.png'], ['../../../ficha.html?pcs-item=1', '/raiz.png']] && ($preview[2][6] ?? null) === [['index.html', 'assets/a.png'], ['https://x.test/', '/raiz.png']], 'h3 lo mismo con las direcciones y las imágenes de los datos y con el enlace a la ficha; en la raíz, nada cambia', $preview);
        $check(preg_match('/var fragment = holder\.content\n\t\trebasePart\(fragment\)/', $source) === 1, 'h4 las de una parte se cambian antes de insertarla: el navegador no llega a pedir la ruta mala');
        $constant = preg_match('/\tvar URL_ATTRIBUTES = [^\n]+\n/', $source, $match) === 1 ? $match[0] : '';
        $rebase = preg_match('/\tfunction rebasePart\(content\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
        $partForm = $node(<<<'JS'
let text = ''
process.stdin.on('data', (chunk) => text += chunk).on('end', () => {
	const element = (attributes) => ({ localName: 'form', attributes, hasAttribute: (name) => name in attributes, getAttribute: (name) => attributes[name], setAttribute: (name, value) => attributes[name] = value })
	const forms = ['buscar.html', 'pages/servicios/riego.html', 'https://zz.test/x.html', '#'].map((action) => element({ action, method: 'get' }))
	new Function('content', 'var toSite = "../../";' + JSON.parse(text).code + 'rebasePart(content)')({ querySelectorAll: () => forms })
	process.stdout.write(JSON.stringify(forms.map((form) => form.attributes.action)))
})
JS, ['code' => $constant . $rebase . (preg_match('/\tfunction siteRelative\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '')]);
        $check($partForm === ['../../buscar.html', '../../pages/servicios/riego.html', 'https://zz.test/x.html', '#'], 'h6 el formulario de una parte, abierto desde una página de carpeta, va al mismo sitio que en el servidor', $partForm);
        $example = DesignerKit::KIT_DIRECTORY . '/example';
        $check(is_file("{$example}/site/pages/about/workshop.html") && str_contains((string) file_get_contents("{$example}/site/about.html"), 'data-pcs-link="about/workshop"') && str_contains((string) file_get_contents("{$example}/site/parts/parts.js"), '"about/workshop"') && $browser($example) === [], 'h5 el ejemplo del kit trae una, enlazada, y CHECK.html no dice nada de él', $browser($example));
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        $groups->setValue(null, $previousGroups);
        $position->setValue(null, $previousPosition);
        set_config(PublicSite::CONFIG_KEY, $previousSite);
        set_config('_routes_', $previousRoutes);
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract[0]);
        SiteContract::swapFilesForTesting($previousContract[1]);
        SiteContract::swapHandledForTesting($previousContract[2]);
        $left = SiteImporter::removeTree($root) + SiteImporter::removeTree(PublicSite::viewDirectory($site)) + SiteImporter::removeTree(PublicSite::cacheDirectory() . "/{$site}");
        $check($left === 0 && !is_dir($root) && !is_dir(PublicSite::viewDirectory($site)), 'z1 el temporal, la vista y la caché de la prueba se borraron, y las rutas vuelven a como estaban', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Las páginas anidadas del sitio por marcas (site/pages/<tema>/<página>.html): su nombre y su ruta, los choques con otras rutas, lo que se comprueba en las dos puertas, recibir y exportar, y la vista previa.')->setEffects([CliActions::EFFECT_NONE])->register();
