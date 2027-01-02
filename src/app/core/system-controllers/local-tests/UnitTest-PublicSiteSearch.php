<?php

//El buscador de todo el sitio público (ADR 0109): el recurso `search`, sus fuentes, el índice de las páginas, el orden, lo que
//no puede salir y lo que pasa si algo falla. Siembra publicaciones en una transacción que se deshace.
//@areas nucleo
//@areas src/app/classes/Publications/
//@areas src/app/classes/SystemApprovals/

use App\Controller\PublicAreaController;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Route;
use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteLists;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\PublicSite\SiteSearch;
use PiecesPHP\PublicSite\SiteSearchIndex;
use PiecesPHP\Terminal\CliActions;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsRoutes;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/public-site-search', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteSearch] El buscador de todo el sitio público\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $dump = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $check = function (bool $condition, string $name, mixed $detail = '') use (&$passed, &$failed, $dump): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? ' — ' . mb_substr($dump($detail), 0, 900) : ''));
        }
    };
    $throws = function (callable $run): string {
        try {
            $run();
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        return '';
    };

    $mark = 'zz-search-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = $mark;
    $root = rtrim((string) realpath(sys_get_temp_dir()), '/') . "/{$mark}";
    $view = "{$root}/view";
    $cache = "{$root}/cache";
    $logs = rtrim(defined('LOG_ERRORS_PATH') ? (string) LOG_ERRORS_PATH : basepath('app/logs'), '/');
    //Lo que anota un trozo de código en un registro, solo con el texto que se busca: otra corrida a la vez escribe en el mismo.
    $logged = function (string $file, string $needle, callable $run) use ($logs): int {
        $count = fn (): int => is_file("{$logs}/{$file}") ? substr_count((string) file_get_contents("{$logs}/{$file}"), $needle) : 0;
        $before = $count();
        $run();
        return $count() - $before;
    };
    $context = new MarkContext($site, 'zz', null, 'https://zz.invalid/zz', null, '', []);
    $ask = fn (string $text, array $more = []): array => SiteLists::data('search', $more + ['q' => $text, 'limit' => '50'], $context)['body'];
    $titles = fn (string $text, array $more = []): array => array_column($ask($text, $more)['items'], 'title');
    $pagesFor = fn (string $text): array => $titles($text, ['kind' => 'pages']);
    $page = fn (string $title, string $body = '', string $head = ''): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>{$title}</title>{$head}</head>\n<body>\n<pcs-part name=\"menu\"></pcs-part>\n<main>{$body}</main>\n</body>\n</html>\n";
    $put = function (string $file, string $content) use ($view): void {
        SiteImporter::write("{$view}/{$file}", $content);
    };
    $indexes = fn (): array => glob("{$cache}/{$site}/search-*") ?: [];
    $fields = ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'T'], 'excerpt' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'R'], 'url' => ['type' => ResourceContract::TYPE_URL, 'example' => 'index.html'], 'date' => ['type' => ResourceContract::TYPE_DATE, 'example' => '1/2/2026'], 'dateISO' => ['type' => ResourceContract::TYPE_DATE, 'example' => '2026-02-01'], 'group' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'a']];
    $local = function (bool $isLocal, callable $run): mixed {
        $previous = $_SERVER['PCSPHP_TERMINAL_DATA'] ?? null;
        $_SERVER['PCSPHP_TERMINAL_DATA'] = array_merge(is_array($previous) ? $previous : [], ['isTerminal' => true, 'local' => $isLocal]);
        try {
            return $run();
        } finally {
            $_SERVER['PCSPHP_TERMINAL_DATA'] = $previous;
        }
    };

    //__() lee app_lang, y las publicaciones, get_lang().
    $speak = function (string $lang): void {
        Config::set_lang($lang);
        set_config('app_lang', $lang);
    };
    $langSaved = Config::get_lang();
    $previousRoutes = get_config('_routes_');
    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousSearch = SiteSearch::swapForTesting(null, $view, $cache);
    //Una marca del proyecto que solo enseña su contenido con sesión, en sus dos formas.
    $private = ['attributes' => ['rol' => ['required' => true]], 'content' => MarkRules::CONTENT_ANY, 'attribute' => ['on' => '*', 'value' => 'rol', 'keep' => true]];
    $registerPrivate = fn () => MarkRegistry::register('pcs-privada', fn (): string => '', $private);
    $registerPrivate();
    $database = null;
    try {
        $speak('es');
        echoTerminal('[1/9] Un recurso que dice cómo se busca en él');
        $asked = 0;
        $rows = array_map(fn (int $i): array => ['title' => "Fila {$i}", 'url' => "/zz/{$i}"], range(1, 5));
        $paginator = function (int $offset, int $limit) use (&$asked, $rows): array {
            $asked++;
            return array_slice($rows, $offset, $limit);
        };
        $make = fn (array $search): ResourceContract => new ResourceContract('zz-texto', $fields, fn (int $count): array => array_slice($rows, 0, $count), [], $paginator, ['group' => ['field' => 'group']], $search);
        $refused = array_map(fn (array $search): bool => $throws(fn () => $make($search)) !== '', [['fields' => ['zz']], ['fields' => []], ['fields' => 'title'], ['fields' => [1]], ['required' => 'si'], ['otra' => true]]);
        $check($refused === array_fill(0, 6, true), 'a1 un campo que no existe, una lista vacía o una clave que no es suya: excepción', $refused);
        $html = new ResourceContract('zz-html', ['content' => ['type' => ResourceContract::TYPE_HTML, 'example' => 'x']], fn (): array => []);
        $check($throws(fn () => new ResourceContract('zz-html', $html->fields, fn (): array => [], [], null, [], ['fields' => ['content']])) !== '', 'a2 ni un campo html, que no llega a las listas');
        $plain = (new ResourceContract('zz-texto', $fields, fn (): array => [], [], $paginator, ['group' => ['field' => 'group']]))->exampleScript();
        $script = $make(['fields' => ['title', 'excerpt'], 'required' => true])->exampleScript();
        $decode = fn (string $script): array => (array) json_decode(rtrim((string) preg_replace('/^.*?\] = /s', '', $script), ";\n"), true);
        $check($make([])->exampleScript() === $plain && $make(['required' => false])->exampleScript() === $plain && !str_contains($plain, '"search"') && array_keys($decode($script)) === ['fields', 'items', 'paginated', 'filters', 'search'] && $decode($script)['search'] === ['fields' => ['title', 'excerpt'], 'required' => true], 'a3 va en data/<recurso>.js; sin declararlo, el archivo es el de siempre', $script);
        ResourceRegistry::register($make(['required' => true]));
        ResourceRegistry::register(new ResourceContract('zz-libre', $fields, fn (int $count): array => array_slice($rows, 0, $count), [], $paginator));
        $data = fn (string $resource, array $query): array => SiteLists::data($resource, $query, $context)['body'];
        $initial = [$data('zz-texto', []), $data('zz-texto', ['q' => "  \x01", 'group' => 'a', 'offset' => '10']), $data('zz-texto', ['q' => "\u{A0} \u{A0}"])];
        $check($initial === [['items' => [], 'isFinal' => true, 'initial' => true, 'next' => 0], ['items' => [], 'isFinal' => true, 'initial' => true, 'next' => 10], ['items' => [], 'isFinal' => true, 'initial' => true, 'next' => 0]] && $asked === 0, 'a4 si necesita texto y no lo hay (tampoco si son espacios duros), ni con filtros se llama al paginador, y la respuesta dice `initial`', [$initial, $asked]);
        $check(count($data('zz-texto', ['q' => 'x'])['items']) === 5 && !array_key_exists('initial', $data('zz-texto', ['q' => 'x'])) && !array_key_exists('initial', $data('zz-libre', [])) && !array_key_exists('initial', $data('zz-texto', ['q' => "\xff"])), 'a5 con texto, las filas; y en ningún otro caso aparece `initial`');
        $paint = fn (string $resource, array $query, array $attributes = ['data-pcs-url' => '']): string => MarkRegistry::renderAttributeList($resource, $attributes + ['data-pcs-count' => '2'], '{{title}};', 'VACÍO', 'ANTES', 'zz-key', new MarkContext($site, 'zz', null, 'https://zz.invalid/zz', null, '', $query));
        $painted = [$paint('zz-texto', []), $paint('zz-texto', ['q' => 'x'], []), $paint('zz-texto', ['group' => 'a']), $paint('zz-texto', ['q' => "\u{A0}"]), $paint('zz-texto', ['q' => 'x']), $paint('zz-texto', ['q' => "\xff"]), $paint('zz-libre', [])];
        $check($painted === ['ANTES', 'ANTES', 'ANTES', 'ANTES', 'Fila 1;Fila 2;', 'VACÍO', 'Fila 1;Fila 2;'], 'a6 la primera página pinta lo de antes de buscar, nunca «sin resultados»; con texto, las filas', $painted);
        $paint('zz-texto', []);
        $check(MarkRegistry::listState('zz-key') === ['next' => 0, 'final' => true] && MarkRegistry::render('pcs-list', ['resource' => 'zz-texto'], '{{title}}', $context) === '' && MarkRegistry::render('pcs-list', ['resource' => 'zz-libre', 'count' => '1'], '{{title}}', $context) === 'Fila 1', 'a7 «Cargar más» no se ve, y en <pcs-list> tampoco hay filas');
        SiteImporter::write("{$root}/otro/pages/index.html", $page('ZZ'));
        $compiledAs = fn (): string => basename((new SiteRenderer($site, "{$root}/otro", "{$root}/otro-cache"))->compiled(Compiler::KIND_PAGE, 'index')['file'] ?? '');
        $before = $compiledAs();
        $same = $compiledAs();
        ResourceRegistry::replace($make([]));
        $check($before !== '' && $same === $before && $compiledAs() !== $before, 'a8 cambiarlo rehace las vistas compiladas; sin cambios, no');
        ResourceRegistry::remove('zz-texto');
        ResourceRegistry::remove('zz-libre');
        echoTerminal(' ');

        echoTerminal('[2/9] Las fuentes');
        $reader = fn (string $query): array => [['title' => "Suya {$query}", 'url' => '/zz-suya', 'zz' => 'no sale']];
        $factory = ResourceRegistry::get('search');
        $kinds = fn (): array => ResourceRegistry::get('search')?->filterOptions('kind', $context) ?? [];
        $shipped = PublicationsRoutes::ENABLE ? ['pages' => 'Página', 'publications' => 'Publicación'] : ['pages' => 'Página'];
        $spanish = $kinds();
        $speak('en');
        $english = $kinds();
        $speak('es');
        $check($spanish === $shipped && $english === (PublicationsRoutes::ENABLE ? ['pages' => 'Page', 'publications' => 'Publication'] : ['pages' => 'Page']), 'b1 las de fábrica, con su texto en el idioma de quien busca y la misma clave', [$spanish, $english]);
        SiteSearch::addResource('zz-tarde', 'key', [], [], 'zz-uno');
        SiteSearch::addResource('zz-tarde', fn (): string => 'Dos', ['title' => 'group', 'date' => 'dateISO'], ['group' => 'b'], 'zz-dos');
        SiteSearch::addSource('zz-lector', fn (): string => throw new \RuntimeException('zz'), $reader);
        $refused = array_map(fn (callable $run): bool => $throws($run) !== '', [
            fn () => SiteSearch::addResource('zz-tarde', 'x', [], [], 'zz-uno'),
            fn () => SiteSearch::addSource('pages', 'x', $reader),
            fn () => SiteSearch::addSource('Mal', 'x', $reader),
            fn () => SiteSearch::addResource('search', 'x', [], [], 'zz-bucle'),
            fn () => SiteSearch::addResource('zz-otro', 'x', ['kind' => 'title']),
            fn () => SiteSearch::addResource('zz-otro', 'x', [], ['group' => '']),
        ]);
        $check($refused === array_fill(0, 6, true), 'b2 una clave repetida o sin forma de nombre, el propio buscador, un campo que no es suyo o un filtro vacío: excepción', $refused);
        SiteSearch::addResource($mark, 'x');
        $skipped = $logged(GenericHandler::FILE_UNIQUE, "se salta la fuente «{$mark}»: el recurso «{$mark}» no está registrado", function () use ($titles): void {
            foreach ([1, 2] as $again) {
                $titles('algo');
            }
        });
        $check(SiteSearch::remove($mark) && $skipped === 1 && !isset($kinds()['zz-uno']) && $titles('algo', ['kind' => 'zz-lector']) === ['Suya algo'], 'b3 un recurso que todavía no existe se salta, se anota una vez y no se lleva a las demás', $skipped);
        $seen = [];
        ResourceRegistry::register(new ResourceContract('zz-tarde', $fields, fn (): array => [], [], function (int $offset, int $limit, string $query, MarkContext $context, array $filters = []) use (&$seen): array {
            $seen[] = [$offset, $limit, $query, $filters];
            return [['title' => 'Tarde', 'excerpt' => 'Resumen', 'url' => '/zz-tarde' . ($filters['group'] ?? ''), 'date' => '1 de mayo', 'dateISO' => '2026-05-01', 'group' => 'Grupo b']];
        }, ['group' => ['field' => 'group']]));
        $labels = $kinds();
        $found = $ask('Tárde', ['kind' => 'zz-uno'])['items'];
        $check($labels['zz-uno'] === 'key' && $labels['zz-dos'] === 'Dos' && $labels['zz-lector'] === 'zz-lector' && $found === [['title' => 'Tarde', 'excerpt' => 'Resumen', 'url' => '/zz-tarde', 'kind' => 'key', 'source' => 'zz-uno', 'date' => '1 de mayo', 'dateISO' => '2026-05-01']], 'b4 registrado después, sale: da igual el orden de carga. Un texto que se llama como una función de PHP es un texto; si la función falla, la clave', [$labels, $found]);
        $second = $ask('Tárde', ['kind' => 'zz-dos', 'offset' => '7', 'limit' => '3']);
        $first = $ask('Tárde', ['kind' => 'zz-dos'])['items'][0] ?? [];
        $check(array_unique(array_map(fn (array $one): string => $dump($one), $seen)) === [0 => $dump([0, 101, 'Tárde', []]), 1 => $dump([0, 101, 'Tárde', ['group' => 'b']])] && $second['items'] === [] && $first['title'] === 'Grupo b' && $first['date'] === '2026-05-01' && $first['url'] === '/zz-tardeb', 'b5 a cada fuente se le pide siempre lo mismo, con el texto tal cual y sus filtros; y sus campos se pueden cambiar', [$seen, $first]);
        SiteSearch::addResource('zz-tarde', 'x', [], ['no-declarado' => 'b'], 'zz-sin-filtro');
        $check($titles('tarde', ['kind' => 'zz-sin-filtro']) === [], 'b6 un filtro que el recurso no declara no da todas sus filas: la fuente se salta');
        $untitled = array_diff_key($fields, ['title' => 1]) + ['name' => $fields['title'], 'body' => ['type' => ResourceContract::TYPE_HTML, 'example' => '<b>x</b>'], 'dateLong' => $fields['date']];
        ResourceRegistry::register(new ResourceContract("{$mark}-sin-titulo", $untitled, fn (): array => [], [], fn (): array => [['name' => 'Con nombre', 'body' => '<b>x</b>', 'url' => '/zz-nombre', 'date' => '01/05/2026', 'dateLong' => '1 de mayo de 2026']]));
        $variants = ['zz-f-nada' => [], 'zz-f-html' => ['title' => 'name', 'excerpt' => 'body'], 'zz-f-no-existe' => ['title' => 'name', 'excerpt' => 'zz'], 'zz-f-bien' => ['title' => 'name']];
        $notices = $logged(GenericHandler::FILE_UNIQUE, "el recurso «{$mark}-sin-titulo» no tiene el campo «title», o es de tipo html. Di en \$fields qué campo suyo vale para «title»", function () use ($variants, $mark, $ask): void {
            foreach ($variants as $key => $map) {
                SiteSearch::addResource("{$mark}-sin-titulo", 'x', $map, [], $key);
                $ask('algo', ['kind' => $key]);
            }
        });
        $byFields = array_map(fn (string $key): array => $ask('algo', ['kind' => $key])['items'], array_combine(array_keys($variants), array_keys($variants)));
        $check($byFields['zz-f-nada'] === [] && $byFields['zz-f-html'] === [] && $byFields['zz-f-no-existe'] === [] && $notices === 1 && !isset($kinds()['zz-f-nada']) && array_column($byFields['zz-f-bien'], 'title') === ['Con nombre'], 'b6b DISCRIMINANTE: sin título o dirección de los que tirar, con un campo html o con uno que no existe, la fuente se salta y dice qué hacer; con $fields, sale', [$byFields, $notices]);
        $check(array_column($byFields['zz-f-bien'], 'date') === ['1 de mayo de 2026'], 'b6c la fecha es la larga si el recurso la tiene', $byFields['zz-f-bien']);
        foreach (array_keys($variants) as $key) {
            SiteSearch::remove($key); //RETORNO-IGNORADO: b9 comprueba que no queda ninguna
        }
        $check($titles('tarde', ['kind' => 'zz-nada']) === [] && $titles('tarde', ['kind' => 'PAGES']) === [], 'b7 una clase que no existe no da nada');
        $matches = [SiteSearch::matches('  ACCIÓN  plan ', 'Plan de', 'acción'), SiteSearch::matches('accion plan', 'acción'), SiteSearch::matches('', 'x'), SiteSearch::matches("a\u{0301}rbol", 'ÁRBOL'), SiteSearch::matches('uno dos tres cuatro cinco seis siete ocho nueve', 'uno dos tres cuatro cinco seis siete ocho'), SiteSearch::matches('ia', "\xffIA")];
        $check($matches === [true, false, false, true, true, true], 'b8 matches(): todas las palabras, sin mayúsculas ni tildes, hasta ocho, en cualquiera de los textos', $matches);
        $slow = fn (string $text): string => (string) preg_replace('/[\x{0300}-\x{036F}]+/u', '', (string) \Normalizer::normalize(mb_strtolower(strtr($text, SiteSearchIndex::INVISIBLE), 'UTF-8'), \Normalizer::FORM_D));
        $different = array_values(array_filter(array_map(fn (int $code): string => "x{$code} Á" . (string) mb_chr($code, 'UTF-8') . 'b', array_merge(range(32, 0x1FFF), range(0x2002, 0x2FFF), [0xC548, 0x1F600, 0x1D400])), fn (string $text): bool => SiteSearchIndex::fold($text) !== $slow($text)));
        $check($different === [], 'b8b el atajo para las letras con tilde da lo mismo que descomponer el texto, carácter por carácter', array_slice($different, 0, 10));
        $removed = array_map(SiteSearch::remove(...), ['zz-uno', 'zz-dos', 'zz-lector', 'zz-sin-filtro', 'zz-uno']);
        $check($removed === [true, true, true, true, false] && $kinds() === $shipped, 'b9 una fuente se quita');
        $check($factory !== null && $factory === SiteSearch::contract() && $throws(fn () => ResourceRegistry::register(new ResourceContract('zz-tarde', $fields, fn (): array => []))) !== '', 'b10 con cualquier otro nombre, registrar dos veces sigue siendo una excepción');
        $own = new ResourceContract('search', $fields, fn (): array => [], [], fn (): array => [['title' => 'La del proyecto', 'url' => '/']]);
        ResourceRegistry::register($own);
        $check(ResourceRegistry::get('search') === $own && $titles('x') === ['La del proyecto'] && $throws(fn () => ResourceRegistry::register($own)) !== '' && DesignerKit::dataScripts()['data/search.js'] === $own->exampleScript(), 'b11 el `search` de un proyecto gana al de fábrica, también en la vista previa; el suyo ya no cede');
        ResourceRegistry::swapForTesting(null);
        echoTerminal(' ');

        echoTerminal('[3/9] Las páginas del diseño');
        $group = PublicSite::langGroup($site);
        $site100 = [
            'index' => $page('Inicio | Casa Zeta', '<p>Bienvenida <b>pere</b>grina</p><ul><li>uno</li><li>dos</li></ul><p><pcs-text key="LEMA">Un lema en español</pcs-text></p>', '<meta name="description" content="La portada">'),
            'about' => $page('Quiénes somos | Casa Zeta', '<h1 data-pcs-text="TITULO"> Nuestra historia </h1><p>' . str_repeat('relleno ', 60) . 'Molino de agua &amp; &lt;b&gt;viento&lt;/b&gt; ' . str_repeat('después ', 60) . '</p>'),
            'servicios/riego' => $page('Riego | Casa Zeta', '<p>Turnos</p><a href="../../about.html#equipo">El equipo fundador</a><a href="../otros/pozo.html">Pozo hondo</a>'),
            'otros/pozo' => $page('Agua subterránea', '<p>Texto</p>'),
            'oculta' => $page('Plan reservado | Casa Zeta', '<a href="about.html">Enlace delator</a><pcs-part name="secreta"></pcs-part>'),
            'sin-buscador' => $page('Gracias | Casa Zeta', '<p>Recibimos tu mensaje reservado</p>', '<meta name="ROBOTS" content="NoIndex, follow">'),
            'ficha' => $page('Ficha reservada', '<p>Molde reservado</p><a href="about.html">Enlace desde ficha</a>', '<meta name="pcs-record" content="publications">'),
            'buscar' => $page('Resultados | Casa Zeta', '<ul data-pcs-list="search"><template><li>{{title}}</li></template></ul>'),
            'marcas' => $page('Marcas | Casa Zeta', '<!-- comentado --><template>moldeado</template><script>guionizado</script><style>estilado</style><noscript>desnudado</noscript><pcs-list resource="zz">enmoldado</pcs-list><p hidden>escondido</p><div hidden><p>anidado</p></div><pcs-propia><p>propiado</p></pcs-propia><p data-pcs-privada="zz">atribuido</p><pcs-form action="contact"><p>Etiquetado</p></pcs-form>'),
            'sin-ruta' => $page('Sin ruta | Casa Zeta', '<p>Turnos</p><a href="about.html">Enlace varado</a>'),
        ];
        foreach ($site100 as $name => $content) {
            $put("pages/{$name}.html", $content);
            if (!in_array($name, ['index', 'sin-ruta', 'ficha'], true)) {
                (new Route("/{$mark}/{$name}[/]", PublicAreaController::class . ':publicSiteView', 'public-' . PublicSite::routeSuffix($name), 'GET'))->register(get_router());
            }
        }
        $put('parts/menu.html', '<nav><p>textodelmenu</p><pcs-link page="about">Conócenos</pcs-link><ul hidden><li><a data-pcs-link="servicios/riego" data-pcs-text="MENU_RIEGO">Regadío</a></li></ul><a href="buscar.html">Buscar</a><a href="ficha.html">Ficha</a><a href="https://zz.invalid/about.html">Fuera</a></nav>');
        $put('parts/secreta.html', '<pcs-link page="about">Parte secreta</pcs-link>');
        $put('parts/suelta.html', '<pcs-link page="about">Parte suelta</pcs-link>');
        $put('records.json', '{"publications":"ficha"}');
        SiteSearch::hidePages(fn (string $name, MarkContext $where): bool => $name === 'oculta' && $where->site === $site);
        $riego = $ask('RIEGO', ['kind' => 'pages'])['items'][0] ?? [];
        $check($riego === ['title' => 'Riego', 'excerpt' => 'Turnos El equipo fundador Pozo hondo', 'url' => PublicSite::pageURL('servicios/riego'), 'kind' => 'Página', 'source' => 'pages', 'date' => '', 'dateISO' => ''], 'c1 una página, con su dirección y sin la coletilla del sitio', $riego);
        $check($pagesFor('RESERVADO') === [] && $pagesFor('reservada') === [] && $pagesFor('gracias') === [] && $pagesFor('resultados') === [] && $pagesFor('sin ruta') === [], 'c2 DISCRIMINANTE: ni la que lleva noindex, ni la ficha, ni la oculta, ni la de resultados, ni una sin dirección', [$pagesFor('RESERVADO'), $pagesFor('reservada'), $pagesFor('gracias'), $pagesFor('resultados')]);
        $check($pagesFor('delator') === [] && $pagesFor('secreta') === [] && $pagesFor('suelta') === [] && $pagesFor('varado') === [] && $pagesFor('desde ficha') === ['Quiénes somos'], 'c3 DISCRIMINANTE: lo que dice una página oculta o sin dirección no se deduce por el nombre de sus enlaces, ni por una parte que solo usa ella o nadie; el de una ficha, que sí se ve, cuenta', [$pagesFor('varado'), $pagesFor('desde ficha'), $pagesFor('delator'), $pagesFor('secreta'), $pagesFor('suelta')]);
        $check($pagesFor('conocenos') === ['Quiénes somos'] && $pagesFor('regadio') === ['Riego'] && $pagesFor('equipo fundador')[0] === 'Quiénes somos' && $pagesFor('pozo hondo')[0] === 'Agua subterránea' && $pagesFor('fuera') === [], 'c4 se encuentra por cómo la llaman los enlaces: del menú, aunque empiece escondido, y los escritos con su archivo desde una carpeta', [$pagesFor('conocenos'), $pagesFor('regadio'), $pagesFor('equipo fundador'), $pagesFor('pozo hondo'), $pagesFor('fuera')]);
        $hiddenWords = array_filter(['textodelmenu', 'comentado', 'moldeado', 'guionizado', 'estilado', 'desnudado', 'enmoldado', 'escondido', 'anidado', 'propiado', 'atribuido'], fn (string $word): bool => $pagesFor($word) !== []);
        $check($hiddenWords === [] && $pagesFor('etiquetado') === ['Marcas'], 'c5 no cuentan las partes, los moldes, los guiones, los estilos, los comentarios ni lo que lleva hidden, ni el contenido de una marca que no es del kit; el de una del kit, sí', $hiddenWords);
        $check($pagesFor('peregrina') === ['Inicio'] && $pagesFor('unodos') === [], 'c6 una negrita no parte una palabra, y dos elementos de una lista no se pegan');
        $check($pagesFor('historia molino') === ['Quiénes somos'] && $pagesFor('historia inexistente') === [] && $pagesFor('casa zeta') === [], 'c7 todas las palabras, estén donde estén; el nombre del sitio en el título no hace casar a todas', [$pagesFor('historia molino'), $pagesFor('casa zeta')]);
        $excerpt = $ask('molino', ['kind' => 'pages'])['items'][0]['excerpt'] ?? '';
        $inside = mb_trim($excerpt, '…');
        $check(str_starts_with($excerpt, '…') && str_ends_with($excerpt, '…') && str_contains($excerpt, 'Molino de agua & <b>viento</b>') && mb_strlen($inside) <= 160 && mb_strlen($inside) > 140 && array_diff(explode(' ', $inside), ['relleno', 'Molino', 'de', 'agua', '&', '<b>viento</b>', 'después']) === [], 'c8 el extracto, unas 160 letras alrededor de la palabra, sin cortar ninguna y en texto plano', $excerpt);
        $check(($ask('inicio', ['kind' => 'pages'])['items'][0]['excerpt'] ?? '') === 'La portada', 'c9 si casó por el título, la descripción');
        Config::addLangMessage('en', $group, 'Quiénes somos | Casa Zeta', 'About us | Casa Zeta');
        Config::addLangMessage('en', $group, 'TITULO', 'Our story');
        Config::addLangMessage('en', $group, 'MENU_RIEGO', 'Watering');
        $file = $indexes();
        $speak('en');
        $inEnglish = [$pagesFor('about us'), $pagesFor('story'), $pagesFor('historia'), $pagesFor('watering'), $pagesFor('regadio'), $pagesFor('lema')];
        $speak('es');
        $check($inEnglish === [['About us'], ['About us'], [], ['Riego'], [], ['Inicio']] && $pagesFor('historia') === ['Quiénes somos'] && $indexes() === $file, 'c10 en otro idioma, sus textos, y donde no hay traducción, los del diseño; el índice es el mismo', $inEnglish);
        Config::addLangMessage('default', $group, 'TITULO', 'Nuestra reserva');
        $check($pagesFor('reserva') === ['Quiénes somos'] && $pagesFor('historia') === [], 'c10b sin traducción en su idioma, la del idioma de reserva, como __()', [$pagesFor('reserva'), $pagesFor('historia')]);
        Config::addLangMessage('default', $group, 'TITULO', 'Nuestra historia');
        $small = function (array $pages, array $parts = []) use ($root, $cache, $site, $mark): callable {
            static $number = 0;
            $folder = "{$root}/pequeno-" . ++$number;
            foreach ($pages as $name => $content) {
                SiteImporter::write("{$folder}/pages/{$name}.html", $content);
                if (PublicSite::pageURL($name) === '') {
                    (new Route("/{$mark}/{$name}[/]", PublicAreaController::class . ':publicSiteView', 'public-' . PublicSite::routeSuffix($name), 'GET'))->register(get_router());
                }
            }
            foreach ($parts as $name => $content) {
                SiteImporter::write("{$folder}/parts/{$name}.html", $content);
            }
            return fn (string $text): array => array_column(SiteSearchIndex::ofSite($site, $folder, "{$cache}-pequeno")->search(SiteSearchIndex::words($text), [], []), 'title');
        };
        $odd = $small([
            'zz-invisible' => $page('Invisible', "<p>elec\u{00AD}tro\u{200B}mag\u{200C}né\u{200D}ti\u{2060}co\u{FEFF}s</p>"),
            'zz-letras' => $page('Letras', '<h1><span>H</span><span>O</span><b>L</b><em>A</em></h1><p><a href="x">Uno</a><a href="x">Dos</a><span>Tres</span><time>2026</time><span>Cuatro</span></p>'),
            'zz-descrita' => $page('Descrita', '<p>zz</p>', '<meta name="description" content="Solo aquí dice alcachofa">'),
        ]);
        $texts = array_column(SiteSearchIndex::ofSite($site, "{$root}/pequeno-1", "{$cache}-pequeno")->search(['invisible'], [], []), 'excerpt');
        $check($texts === ['electromagnéticos'], 'c12b y no salen en el extracto', $texts);
        $check($odd('electromagnéticos') === ['Invisible'] && $odd("electro\u{00AD}magneti\u{200B}cos") === ['Invisible'], 'c12 DISCRIMINANTE: los caracteres invisibles no impiden casar, ni en el texto ni en la búsqueda', $odd('electromagnéticos'));
        $check($odd('hola') === ['Letras'] && $odd('unodos') === [] && $odd('dostres') === [] && $odd('tres2026') === [] && $odd('2026cuatro') === [], 'c13 DISCRIMINANTE: un titular letra a letra se encuentra; un enlace o una fecha no se pega a lo de al lado', [$odd('hola'), $odd('unodos'), $odd('dostres'), $odd('tres2026'), $odd('2026cuatro')]);
        $check($odd('alcachofa') === ['Descrita'] && $odd('zz alcachofa') === ['Descrita'], 'c14 la descripción cuenta para encontrarla', $odd('alcachofa'));
        $ending = fn (array $titles): array => $small(array_combine(array_map(fn (int $i): string => "zz-coletilla-{$i}", array_keys($titles)), array_map(fn (string $title): string => $page($title, '<p>comun</p>'), $titles)))('comun');
        $endings = [$ending(['A | Z', 'B | Z']), $ending(['A | Z', 'B | Z', 'C', 'D']), $ending(['A | Z', 'B | Z', 'C'])];
        $check($endings === [['A | Z', 'B | Z'], ['A | Z', 'B | Z', 'C', 'D'], ['A', 'B', 'C']], 'c15 DISCRIMINANTE: la coletilla se quita con más de la mitad; no con justo la mitad, ni con menos de tres páginas', $endings);
        $nested = $small(['zz-destino' => $page('Destino', '<p>zz</p>')], ['menu' => '<div><pcs-part name="dentro"></pcs-part></div>', 'dentro' => '<pcs-part name="mas-dentro"></pcs-part>', 'mas-dentro' => '<pcs-part name="menu"></pcs-part><pcs-link page="zz-destino">Apodo hondo</pcs-link>']);
        $check($nested('apodo') === ['Destino'], 'c16 DISCRIMINANTE: cuenta el enlace de una parte que está dentro de otra, aunque se llamen en círculo', $nested('apodo'));
        $unnamed = $small(['zz-anonima' => $page('', '<p>comun</p>'), 'zz-enlazada' => $page('', '<p>comun</p>'), 'zz-otra' => $page('Otra', '<p>comun</p><a href="zz-enlazada.html">aquí</a>')], ['menu' => '<pcs-link page="zz-enlazada"> Nombre del menú </pcs-link>']);
        $check($unnamed('comun') === ['zz-anonima', 'Nombre del menú', 'Otra'], 'c17 DISCRIMINANTE: una página sin <title> se llama como la llama el menú y, si nadie la enlaza, por su nombre', $unnamed('comun'));
        $robots = '<meta name="robots" content="none">';
        $viaPart = $small([
            'zz-r-libre' => $page('Libre', '<p>comun</p><pcs-part name="robots"></pcs-part>'),
            'zz-r-cuerpo' => $page('Cuerpo', '<p>comun</p><pcs-part name="metas"></pcs-part>'),
            'zz-r-cabeza' => $page('Cabeza', '<p>comun</p>', '<pcs-part name="metas"></pcs-part>'),
            'zz-r-anidada' => $page('Anidada', '<p>comun</p>', '<pcs-part name="cabecera"></pcs-part>'),
        ], ['metas' => $robots, 'cabecera' => '<pcs-part name="metas"></pcs-part>', 'robots' => '<p>zz</p>']);
        $check($viaPart('comun') === ['Libre'], 'c18 DISCRIMINANTE: un noindex que llega desde una parte, en el cuerpo, en el <head> o dentro de otra, excluye la página como si fuera suyo', $viaPart('comun'));
        foreach (['Uno', 'Dos', 'Tres'] as $i => $title) {
            SiteImporter::write("{$root}/ocultas/pages/zz-o{$i}.html", $page("{$title} | Z", '<p>comun</p>'));
        }
        $some = SiteSearchIndex::ofSite($site, "{$root}/ocultas", "{$cache}-pequeno");
        $endings = [array_column($some->search(['comun'], [], []), 'title'), array_column($some->search(['comun'], [], ['zz-o2' => true]), 'title'), array_column($some->examples(['zz-o2' => true]), 'title')];
        $check($endings === [['Uno', 'Dos', 'Tres'], ['Uno | Z', 'Dos | Z'], ['Uno | Z', 'Dos | Z']], 'c19 DISCRIMINANTE: una página oculta no cuenta para la coletilla, ni al buscar ni en los ejemplos: no se deduce que existe', $endings);
        //Cortos a propósito: sin el tope, un título de miles de separadores ahogaría el equipo antes de que la prueba fallara.
        $long = str_repeat('x - ', 10) . 'fin';
        $private = fn (string $method, mixed $value): array => (new \ReflectionMethod(SiteSearchIndex::class, $method))->invoke(null, $value);
        $found = $private('endingsOf', $long);
        $check($found === [' - x - x - x - fin', ' - x - x - fin', ' - x - fin', ' - fin'], 'c20 DISCRIMINANTE: de un <title> con diez separadores se guardan cuatro finales, no diez: su memoria no crece con él', $found);
        $found = $private('shownTitles', [$long, "A\n \t\n | Z", 'B | Z', 'C | Z', 'D | Z | 1 | 2 | 3 | 4']);
        $check($found === [$long, 'A', 'B', 'C', 'D | Z | 1 | 2 | 3 | 4'], 'c20b la coletilla sale con blancos de cualquier clase delante, y si está entre los cuatro últimos separadores', $found);
        $silent = [];
        foreach ([null, 0, '', 'no'] as $answer) {
            $kept = SiteSearch::swapForTesting(null, $view, $cache);
            //Por reflexión: lo que se prueba es una función que no respeta su tipo.
            (new \ReflectionMethod(SiteSearch::class, 'hidePages'))->invoke(null, fn (string $name): mixed => $name === 'about' ? $answer : false);
            $silent[] = $pagesFor('molino');
            SiteSearch::swapForTesting($kept); //RETORNO-IGNORADO: vuelve a lo de antes; lo de esta prueba no se guarda
        }
        $check($silent === [[], [], [], []] && $pagesFor('molino') === ['Quiénes somos'], 'c21 DISCRIMINANTE: solo un false exacto enseña la página', $silent);
        $inside = '<p>zzclave</p><a href="zz-d-otra.html">zzapodo</a><pcs-link page="zz-d-otra">zzmenu</pcs-link><pcs-text key="ZZ">zztexto</pcs-text><pcs-part name="interna"></pcs-part><meta name="description" content="zzdescrita">';
        $privatePages = ['zz-d-elemento' => $page('Con marca', "<pcs-privada rol=\"x\"><div>{$inside}</div></pcs-privada>"), 'zz-d-atributo' => $page('Con atributo', "<section data-pcs-privada=\"x\">{$inside}</section>"), 'zz-d-otra' => $page('Otra', '<p>zz</p>')];
        foreach ($privatePages as $name => $content) {
            SiteImporter::write("{$root}/privada/pages/{$name}.html", $content);
            (new Route("/{$mark}/{$name}[/]", PublicAreaController::class . ':publicSiteView', "public-site-{$name}", 'GET'))->register(get_router());
        }
        SiteImporter::write("{$root}/privada/parts/interna.html", '<pcs-link page="zz-d-otra">zzdeparte</pcs-link>');
        $kept = SiteSearch::swapForTesting(null, "{$root}/privada", "{$cache}-privada");
        $leaks = array_filter(['zzclave', 'zzapodo', 'zzmenu', 'zztexto', 'zzdeparte', 'zzdescrita'], fn (string $word): bool => $pagesFor($word) !== []);
        $answer = $dump($ask('con', ['kind' => 'pages']));
        $exampled = SiteSearch::exampleScript("{$root}/privada/pages", "{$root}/privada/parts", false);
        $file = glob("{$cache}-privada/{$site}/search-*") ?: [];
        $check($leaks === [] && $pagesFor('con marca') === ['Con marca'] && $pagesFor('con atributo') === ['Con atributo'], 'c22 DISCRIMINANTE: nada de lo que hay dentro de una marca del proyecto encuentra una página: ni su texto, ni sus enlaces, ni los de una parte que lleva dentro, en sus dos formas', $leaks);
        $check(preg_match('/zz(?:clave|apodo|menu|texto|departe|descrita)/', $answer . $exampled . file_get_contents($file[0] ?? '')) === 0 && str_contains($answer, 'Con marca'), 'c23 DISCRIMINANTE: ni sale en la respuesta de datos, ni en data/search.js, ni en el índice guardado', $answer);
        MarkRegistry::remove('pcs-privada');
        $pagesFor('zzclave');
        $other = glob("{$cache}-privada/{$site}/search-*") ?: [];
        $registerPrivate();
        $check(count($file) === 1 && count($other) === 1 && $file !== $other, 'c24 DISCRIMINANTE: si cambian las marcas del proyecto, el índice se rehace', [$file, $other]);
        MarkRegistry::register('pcs-zz-sin-regla', fn (): string => '');
        $pagesFor('zzclave');
        $ruleless = glob("{$cache}-privada/{$site}/search-*") ?: [];
        MarkRegistry::remove('pcs-zz-sin-regla');
        $check($ruleless !== $file, 'c24b también con una marca que no declara su regla');
        SiteSearch::swapForTesting($kept); //RETORNO-IGNORADO: vuelve a lo de antes; lo de esta prueba no se guarda
        //Las del kit que cambia el proyecto: lo de dentro no se lee, y el índice de antes no vale.
        $kitPages = [
            'zz-k-uno' => $page('Uno', '<pcs-text key="ZZ">zzktexto</pcs-text><h2 data-pcs-text="ZZ">zzkatributo</h2><pcs-form action="contact"><p>zzkforma</p></pcs-form><form data-pcs-form="contact"><p>zzkformatributo</p></form><p>zzkfuera</p>'),
            'zz-k-dos' => $page('Dos', '<p>zz</p><pcs-link page="zz-k-tres">zzkenlace</pcs-link><a href="#" data-pcs-link="zz-k-tres">zzkenlaceatributo</a><a href="zz-k-tres.html">zzkcorriente</a>', '<pcs-part name="arriba"></pcs-part>'),
            'zz-k-tres' => $page('Tres', '<p>zz</p>'),
        ];
        $kit = $small($kitPages, ['menu' => '<a href="zz-k-tres.html">zzkmenu</a>', 'arriba' => '<a href="zz-k-tres.html">zzkarriba</a>']);
        $kitWords = ['zzktexto', 'zzkatributo', 'zzkforma', 'zzkformatributo', 'zzkfuera', 'zzkenlace', 'zzkenlaceatributo', 'zzkcorriente', 'zzkmenu', 'zzkarriba'];
        $unread = fn (): array => array_values(array_filter($kitWords, fn (string $word): bool => $kit($word) === []));
        $kitIndex = function () use ($kit, $cache, $site): array {
            $kit('zz');
            return glob("{$cache}-pequeno/{$site}/search-*") ?: [];
        };
        $untouched = [$unread(), MarkRegistry::changed()];
        $expected = ['pcs-text' => ['zzktexto', 'zzkatributo'], 'pcs-form' => ['zzkforma', 'zzkformatributo'], 'pcs-link' => ['zzkenlace', 'zzkenlaceatributo'], 'pcs-part' => ['zzkmenu', 'zzkarriba']];
        $registry = MarkRegistry::swapForTesting(null);
        //Con las de fábrica y ninguna más: así lo único que cambia es la del kit.
        $factoryIndex = $kitIndex();
        $changes = $stale = [];
        foreach (array_keys($expected) as $name) {
            foreach (['sustituida' => fn () => MarkRegistry::replace($name, fn (): string => ''), 'quitada' => fn (): bool => MarkRegistry::remove($name)] as $how => $change) {
                $change();
                if ($unread() !== $expected[$name] || MarkRegistry::changed() !== [$name]) {
                    $changes["{$name} {$how}"] = [$unread(), MarkRegistry::changed()];
                }
                if ($kitIndex() === $factoryIndex) {
                    $stale[] = "{$name} {$how}";
                }
                MarkRegistry::swapForTesting(null); //RETORNO-IGNORADO: las de fábrica, para la siguiente
            }
        }
        MarkRegistry::swapForTesting($registry); //RETORNO-IGNORADO: las de antes de esta prueba
        $check($untouched[0] === [] && $untouched[1] === [] && MarkRegistry::changed() === [] && $unread() === [], 'c25 CANARIO: con las marcas del kit sin tocar, también tras cambiar el registro entero y devolverlo, se lee todo', $untouched);
        $check($changes === [], 'c26 DISCRIMINANTE: una marca del kit que el proyecto sustituye o quita es del proyecto: no se lee nada de lo suyo, en sus dos formas; las demás, sí', $changes);
        $check(count($factoryIndex) === 1 && $stale === [], 'c26b DISCRIMINANTE: y el índice se rehace', $stale);
        $drawn = $small(['zz-svg' => $page('Dibujo', '<svg viewBox="0 0 9 9"><text>zzsvisible</text><pcs-privada rol="x"><text>zzselemento</text></pcs-privada><g data-pcs-privada="x"><text>zzsatributo</text></g></svg>')]);
        $inSvg = array_map($drawn, ['zzsvisible', 'zzselemento', 'zzsatributo']);
        $check($inSvg === [['Dibujo'], [], []], 'c27 DISCRIMINANTE: una marca del proyecto dentro de un <svg> tampoco se lee', $inSvg);
        $controls = $small(['zz-controles' => $page('Controles', '<h3><button type="button" aria-expanded="false">¿Cuánto zzcpregunta?</button></h3><p>zzcrespuesta</p>'
            . '<form><fieldset><legend>zzcleyenda</legend><label>zzcrotulo</label><select><optgroup label="x"><option>zzcopcion</option></optgroup></select><textarea>zzcarea</textarea><p>zzcayuda</p><div><button>zzcenviar</button></div></fieldset></form>'
            . '<pcs-form action="contact"><button>zzcmarca</button></pcs-form><form data-pcs-form="contact"><button>zzcatributo</button></form><form id="zz-f"></form><button form="zz-f">zzcasociado</button>'
            . '<label for="z">zzcsuelto</label><datalist><option>zzcdatos</option></datalist><button type="button" data-pcs-more="l">zzcmas</button><button type="button" name="kind" data-pcs-filter="l">zzcfiltro</button><button type="button" data-pcs-text="ZZ">zzctraducido</button><button data-pcs-more="l" data-pcs-text="ZZ">zzcmastraducido</button>'
            . '<a href="zz-controles.html">zzcenlace <button>zzcdentro</button><label>zzcrotulado</label></a>')]);
        $kept = array_values(array_filter(['zzcpregunta', 'zzcrespuesta', 'zzcleyenda', 'zzcrotulo', 'zzcopcion', 'zzcarea', 'zzcayuda', 'zzcenviar', 'zzcmarca', 'zzcatributo', 'zzcasociado', 'zzcsuelto', 'zzcdatos', 'zzcmas', 'zzcfiltro', 'zzctraducido', 'zzcmastraducido', 'zzcenlace', 'zzcdentro', 'zzcrotulado'], fn (string $word): bool => $controls($word) !== []));
        $check($kept === ['zzcpregunta', 'zzcrespuesta', 'zzcayuda', 'zzctraducido', 'zzcenlace', 'zzcdentro'], 'c28 DISCRIMINANTE: los rótulos, las opciones y los botones de un formulario (dentro o con form="id") o de una lista no se buscan; una pregunta escrita como botón, sí', $kept);
        $newsBody = '<h1>Noticias</h1><form data-pcs-search="l"><label for="q">Buscar</label><input id="q" name="q"><label>Tema <select name="category" data-pcs-filter="l"><option>Todos los temas</option></select></label><button>Enviar mensaje</button></form><ul id="l" data-pcs-list="publications"><template><li>{{title}}</li></template></ul><button type="button" data-pcs-more="l">Cargar más</button><p>Lo que pasa en casa.</p>';
        SiteImporter::write("{$root}/noticias/pages/zz-noticias.html", $page('Actualidad', $newsBody));
        $news = SiteSearchIndex::ofSite($site, "{$root}/noticias", "{$cache}-pequeno");
        $excerpts = array_column([...$news->search(['actualidad'], [], []), ...$news->examples([])], 'excerpt');
        $check($excerpts === array_fill(0, 2, 'Noticias Lo que pasa en casa.') && $news->search(['cargar'], [], []) === [] && $news->search(['enviar'], [], []) === [], 'c29 DISCRIMINANTE: el extracto de una página de noticias no lleva sus controles, ni en data/search.js', $excerpts);
        $missing = basepath("app/lang/missing-lang-messages/{$group}");
        $check(!file_exists($missing), 'c11 y buscar no llena la carpeta de textos sin traducir');
        echoTerminal(' ');

        echoTerminal('[4/9] El índice guardado');
        $file = $indexes()[0] ?? '';
        $stored = (string) file_get_contents($file);
        $decoded = (array) json_decode($stored, true);
        $check(count($indexes()) === 1 && preg_match('/^search-[0-9a-f]{24}\.json$/D', basename($file)) === 1 && array_keys($decoded) === ['pages', 'links'] && str_contains($stored, '["TITULO","Nuestra historia"]') && !str_contains($stored, 'Our story'), 'd1 uno por sitio, con la clave y el texto de reserva, no la traducción', mb_substr($stored, 0, 400));
        $variants = [
            'roto' => '{"pages":[',
            'vacío' => '',
            'otra cosa' => '"hola"',
            'sin enlaces' => '{"pages":[]}',
            'una página que no es una lista' => '{"pages":["x"],"links":[]}',
            'un título que es una lista' => '{"pages":[{"page":"about","title":["x"],"description":"","text":[]}],"links":[]}',
            'un trozo con tres partes' => '{"pages":[{"page":"about","title":"","description":"","text":[["a","b","c"]]}],"links":[]}',
            'un trozo que es un número' => '{"pages":[{"page":"about","title":"","description":"","text":[7]}],"links":[]}',
            'una página con «..»' => '{"pages":[{"page":"../../x","title":"zz","description":"","text":[]}],"links":[]}',
            'un enlace mal hecho' => '{"pages":[],"links":[{"pages":["about"],"names":[["about","x"]]}]}',
            'un origen mal hecho' => '{"pages":[],"links":[{"pages":[["about"]],"names":[]}]}',
            'demasiado hondo' => '{"pages":' . str_repeat('[', 40) . str_repeat(']', 40) . ',"links":[]}',
            'enorme' => '{"pages":[],"links":[],"x":"' . str_repeat('z', 16777216) . '"}',
        ];
        $wrong = [];
        foreach ($variants as $name => $content) {
            SiteImporter::write($file, $content);
            if ($pagesFor('molino') !== ['Quiénes somos'] || file_get_contents($file) !== $stored) {
                $wrong[] = $name;
            }
        }
        $check($wrong === [], 'd2 DISCRIMINANTE: un índice roto, con otros tipos, demasiado hondo o enorme se rehace (' . count($variants) . ' formas)', $wrong);
        $quiet = $logged(GenericHandler::FILE_ENTRIES, $mark, function () use ($file, $pagesFor, &$unreadable): void {
            $unreadable = [chmod($file, 0), $pagesFor('molino')];
        });
        $check($unreadable === [true, ['Quiénes somos']] && $quiet === 0 && file_get_contents($file) === $stored, 'd2b DISCRIMINANTE: si el archivo está pero no se deja leer (otra petición lo borra entre medias), se rehace sin anotar nada', [$unreadable, $quiet]);
        $evil = ['pages' => [['page' => 'about', 'title' => '<script>zz()</script>', 'description' => '"><img src=x onerror=zz()> {{url}}', 'text' => ['molino <?php zz(); ?>']], ['page' => 'ficha', 'title' => 'molino', 'description' => '', 'text' => []], ['page' => 'no-existe', 'title' => 'molino', 'description' => '', 'text' => []], ['page' => 'oculta', 'title' => 'molino', 'description' => '', 'text' => []]], 'links' => []];
        SiteImporter::write($file, (string) json_encode($evil));
        $list = MarkRegistry::renderAttributeList('search', ['data-pcs-count' => '10', 'data-pcs-url' => ''], '<a href="{{@url}}" title="{{excerpt}}">{{title}}</a>', '', '', 'zz-key', new MarkContext($site, 'zz', null, 'https://zz.invalid/zz', null, '', ['q' => 'zz', 'kind' => 'pages']));
        $check($list === '<a href="' . escape_html(PublicSite::pageURL('about')) . '" title="&quot;&gt;&lt;img src=x onerror=zz()&gt; {{url}}">&lt;script&gt;zz()&lt;/script&gt;</a>' && $pagesFor('molino') === ['<script>zz()</script>'], 'd3 DISCRIMINANTE: uno bien formado con otro contenido sale escapado, sin rellenar un {{campo}} suyo, y no añade una ficha, una oculta ni una página que no existe', $list);
        SiteImporter::write($file, $stored);
        SiteImporter::write("{$cache}/{$site}/page-zz-" . str_repeat('a', 24) . '.json', 'vista');
        $put('pages/about.html', str_replace('Molino', 'Aserradero', $site100['about']));
        $check($pagesFor('aserradero') === ['Quiénes somos'] && $pagesFor('molino') === [] && count($indexes()) === 1 && $indexes()[0] !== $file && count(glob("{$cache}/{$site}/page-*") ?: []) === 1, 'd4 al cambiar una página se rehace y se borra el anterior, y nada más', $indexes());
        $byPart = $indexes()[0];
        $put('parts/menu.html', str_replace('Conócenos', 'Presentación', (string) file_get_contents("{$view}/parts/menu.html")));
        $check($pagesFor('presentacion') === ['Quiénes somos'] && $indexes()[0] !== $byPart, 'd5 y al cambiar una parte, también');
        $put('pages/about.html', $site100['about']);
        SiteImporter::write("{$cache}/{$site}/search-" . str_repeat('b', 24) . '.json.tmp-0123abcd', 'x');
        SiteImporter::write("{$cache}/{$site}/search-notas.json", 'x');
        $pagesFor('molino');
        $left = (new SiteRenderer($site, $view, $cache))->clearCache();
        $check($left === 0 && array_map(basename(...), glob("{$cache}/{$site}/*") ?: []) === ['search-notas.json'], 'd6 vaciar la caché lo borra, con sus temporales, y deja lo que no es suyo', glob("{$cache}/{$site}/*"));
        SiteImporter::removeTree("{$cache}/{$site}");
        SiteImporter::write("{$root}/ajena/zz.txt", 'x');
        $linked = symlink("{$root}/ajena", "{$cache}/{$site}");
        $notices = $logged(GenericHandler::FILE_UNIQUE, "El índice del buscador no se pudo guardar en {$cache}/{$site}", function () use ($pagesFor, &$unsaved): void {
            $unsaved = [$pagesFor('molino'), $pagesFor('molino')];
        });
        $check($linked && $unsaved === [['Quiénes somos'], ['Quiénes somos']] && $notices === 1 && array_map(basename(...), glob("{$root}/ajena/*") ?: []) === ['zz.txt'], 'd7 si no se puede guardar se busca igual, se anota una vez y no se escribe donde apunta un enlace', [$unsaved, $notices]);
        $check(unlink("{$cache}/{$site}"), 'd8 el enlace de la prueba se quitó');
        echoTerminal(' ');

        echoTerminal('[5/9] El orden, las direcciones y una fuente que falla');
        $dated = fn (string $title, string $url, string $iso): array => ['title' => $title, 'url' => $url, 'dateISO' => $iso];
        //Por reflexión: lleva una fila que no lo es.
        (new \ReflectionMethod(SiteSearch::class, 'addSource'))->invoke(null, 'zz-a', 'A', fn (): array => [$dated('A vieja', '/zz-a1', '2020-01-01'), $dated('A sin fecha', '/zz-a2', ''), $dated('A nueva', '/zz-a3', '2026-01-01'), $dated('Sin dirección', '', '2027-01-01'), $dated('Peligrosa', 'javascript:zz()', '2027-01-01'), $dated('Ilegible', 'http:///zz', '2027-01-01'), 'no es una fila']);
        SiteSearch::addSource('zz-b', 'B', fn (): array => [$dated('B igual', '/zz-b1', '2026-01-01'), $dated('Repetida', baseurl('zz-a3/?'), '2010-01-01'), $dated('Repetida con ancla', '/zz-a3#x', '2010-01-01'), $dated('Otro sitio', 'https://zz.invalid/zz-a3', '2009-01-01'), $dated('Con consulta', '/zz-a3?id=2', '2008-01-01'), $dated("Mal \xff escrita", '/zz-b2', '2007-01-01')]);
        $base = (string) parse_url(baseurl(), PHP_URL_PATH);
        $order = $titles('turnos');
        $expected = ['Riego', 'A nueva', 'B igual', 'A vieja', 'Otro sitio', 'Con consulta', 'Mal ? escrita', 'A sin fecha'];
        $check(($base === '' || $base === '/') ? $order === $expected : array_slice($order, 0, 3) === array_slice($expected, 0, 3), 'e1 las páginas, lo fechado de nuevo a viejo y lo que no lleva fecha; una dirección, una vez; sin dirección, con una peligrosa o con una que no se puede leer, no sale', $order);
        $named = $pagesFor('agua');
        $check($named === ['Agua subterránea', 'Quiénes somos'], 'e2 la que casa por el título va delante de la que lo dice en su texto', $named);
        $walk = [];
        $offset = 0;
        for ($step = 0; $step < 20; $step++) {
            $body = SiteLists::data('search', ['q' => 'turnos', 'limit' => '3', 'offset' => (string) $offset], $context)['body'];
            $walk = array_merge($walk, array_column($body['items'], 'title'));
            $offset = $body['next'] ?? 0;
            if ($body['isFinal']) {
                break;
            }
        }
        $check($walk === $order, 'e3 de tres en tres sale lo mismo, en el mismo orden', $walk);
        SiteSearch::addSource("{$mark}-mala", 'Mala', fn (): array => throw new \RuntimeException('zz'));
        ResourceRegistry::register(new ResourceContract('zz-rota', $fields, fn (): array => [], [], fn (): array => throw new \RuntimeException("{$mark}-paginador")));
        SiteSearch::addResource('zz-rota', 'Rota');
        $outcomes = [];
        foreach ([true, false] as $isLocal) {
            $local($isLocal, function () use (&$outcomes, $titles, $logged, $mark): void {
                $noted = [];
                $noted['única'] = $logged(GenericHandler::FILE_UNIQUE, "«{$mark}-mala» del buscador del sitio público falló: RuntimeException en UnitTest-PublicSiteSearch.php:", function () use (&$outcomes, &$noted, $titles, $logged, $mark): void {
                    $noted['registro'] = $logged(GenericHandler::FILE_ENTRIES, "«{$mark}-mala»", function () use (&$outcomes, &$noted, $titles, $logged, $mark): void {
                        $noted['recurso'] = $logged(GenericHandler::FILE_ENTRIES, "falló: {$mark}-paginador", function () use (&$outcomes, $titles): void {
                            $outcomes[] = $titles('turnos');
                        });
                    });
                });
                $outcomes[] = [$noted['única'], $noted['registro'], $noted['recurso']];
            });
        }
        $check($outcomes === [$order, [1, 0, 1], $order, [0, 0, 1]], 'e4 DISCRIMINANTE: una fuente que lanza no se lleva a las demás, en local ni fuera; la propia se anota una sola vez en el registro de únicos, y la de un recurso, una por petición, como en cualquier lista', $outcomes);
        $changing = fn (string $where): \RuntimeException => new \RuntimeException("{$mark}-secreto {$where} " . hrtime(true));
        SiteSearch::addSource("{$mark}-varia", fn (): string => throw $changing('texto'), fn (string $query): array => $query === 'turnos' || $query === 'agua' ? throw $changing($query) : [['title' => 'x', 'url' => '/zz-x']]);
        $kept = SiteSearch::swapForTesting(null, $view, $cache);
        SiteSearch::swapForTesting($kept); //RETORNO-IGNORADO: solo se quería una copia, para quitar luego la función que falla
        SiteSearch::hidePages(fn (string $name): bool => $name === 'index' ? throw $changing($name) : false);
        $noted = [];
        $noted['secreto'] = $logged(GenericHandler::FILE_UNIQUE, "{$mark}-secreto", function () use (&$noted, $logged, $titles, $mark): void {
            $noted['ocultar'] = $logged(GenericHandler::FILE_UNIQUE, 'no salen en el buscador: RuntimeException en UnitTest-PublicSiteSearch.php:', function () use (&$noted, $logged, $titles, $mark): void {
                $noted['texto'] = $logged(GenericHandler::FILE_UNIQUE, "El texto de la fuente «{$mark}-varia» del buscador", function () use (&$noted, $logged, $titles, $mark): void {
                    $noted['fuente'] = $logged(GenericHandler::FILE_UNIQUE, "La fuente «{$mark}-varia» del buscador", function () use ($titles): void {
                        foreach (['turnos', 'agua', 'turnos', 'otra', 'otra más'] as $text) {
                            $titles($text);
                        }
                    });
                });
            });
        });
        SiteSearch::swapForTesting($kept); //RETORNO-IGNORADO: sin la función que falla
        SiteSearch::remove("{$mark}-varia"); //RETORNO-IGNORADO: solo limpia para lo que sigue
        $check($noted === ['fuente' => 1, 'texto' => 1, 'ocultar' => 1, 'secreto' => 0], 'e4c DISCRIMINANTE: si lo que lanza el proyecto dice algo distinto en cada búsqueda, se anota una vez, dónde está y no qué dice: el registro no crece', $noted);
        SiteSearch::addSource('zz-larga', 'L', fn (): array => array_map(fn (int $i): array => ['title' => "Larga {$i}", 'url' => "/zz-l{$i}"], range(1, 150)));
        $check(count($titles('x', ['kind' => 'zz-larga'])) === 50 && count($titles('x', ['kind' => 'zz-larga', 'offset' => '50'])) === 50 && $titles('x', ['kind' => 'zz-larga', 'offset' => '100']) === [], 'e4b DISCRIMINANTE: de una fuente que da de más, solo cien');
        SiteSearch::remove('zz-larga'); //RETORNO-IGNORADO: solo limpia para lo que sigue
        SiteSearch::hidePages(fn (string $name): bool => $name === 'about' ? throw new \RuntimeException('zz') : false);
        $check($pagesFor('agua') === ['Agua subterránea'], 'e5 si no se sabe si una página está oculta, no sale', $pagesFor('agua'));
        $calls = 0;
        SiteSearch::addSource('zz-cuenta', 'C', function () use (&$calls): array {
            $calls++;
            return [];
        });
        SiteImporter::removeTree("{$cache}/{$site}");
        $empty = [$ask(''), $ask('  ', ['kind' => 'zz-cuenta']), $paint('search', ['kind' => 'zz-cuenta']), MarkRegistry::render('pcs-list', ['resource' => 'search'], '{{title}}', $context)];
        $check($calls === 0 && ($empty[0]['initial'] ?? false) === true && ($empty[1]['initial'] ?? false) === true && $empty[2] === 'ANTES' && $empty[3] === '' && $indexes() === [], 'e6 DISCRIMINANTE: sin texto no se pregunta a ninguna fuente ni se hace el índice', [$calls, $empty]);
        $titles("\u{0301}");
        $titles('uno', ['kind' => 'pages']);
        $check($calls === 0, 'e7 ni con un texto sin palabras, ni con el filtro de otra clase');
        $titles('uno');
        $check($calls === 1, 'e7b CANARIO: con texto, sí');
        echoTerminal(' ');

        $calls = 0;
        SiteSearch::swapForTesting(null, "{$root}/sin-buscador", "{$cache}-ruta");
        SiteSearch::addSource('zz-cuenta', 'C', function () use (&$calls): array {
            $calls++;
            return [];
        });
        $route = fn (string $resource = 'search'): array => SiteLists::data($resource, ['q' => 'comun', 'limit' => '50'], new MarkContext($site, SiteLists::ROUTE_PAGE));
        $write = fn (string $file, string $content) => SiteImporter::write("{$root}/sin-buscador/{$file}", $content);
        $write('pages/about.html', $page('Sobre', '<p>comun</p><!-- <ul data-pcs-list="search"></ul> --><p>pcs-list search</p><ul data-pcs-list="publications"></ul>'));
        $closed = [$route(), $route('zz-no-existe')];
        $check($closed[0] === $closed[1] && $closed[0]['status'] === 404 && $calls === 0 && glob("{$cache}-ruta/*/*") === [], 'e8 DISCRIMINANTE: un sitio que no lista el buscador (tampoco en un comentario) responde lo mismo que con un recurso que no existe, sin preguntar a nadie ni hacer el índice', [$closed, $calls]);
        $write('pages/lista.html', $page('Lista', '<form role="search" data-pcs-search="l"></form><ul id="l" data-pcs-list="publications" class="search"></ul>'));
        $parsed = 0;
        Compiler::parserForTesting(function (string $html) use (&$parsed): \Dom\HTMLDocument {
            $parsed++;
            return \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        });
        $route();
        Compiler::parserForTesting(null);
        $check($parsed === 1 && unlink("{$root}/sin-buscador/pages/lista.html"), 'e8b DISCRIMINANTE: una página con otra lista y un formulario de búsqueda se descarta por su texto, sin analizarla; solo se analiza la que lo dice en un comentario', $parsed);
        $forms = [
            'comillas' => '<ul data-pcs-list="search"></ul>', 'simples' => "<ul data-pcs-list = 'search'></ul>", 'sin comillas' => '<ul data-pcs-list=search></ul>', 'mayúsculas' => '<UL DATA-PCS-LIST="search"></UL>',
            'marca' => '<pcs-list resource="search"><template></template></pcs-list>', 'marca suelta' => "<PCS-LIST\n RESOURCE=search ></PCS-LIST>", 'entidades' => '<ul data-pcs-list="&#115;earch"></ul>',
        ];
        $opened = [];
        $removed = 0;
        foreach ($forms as $form => $written) {
            foreach (['pages/buscar.html' => $page('Buscar', $written), 'parts/panel.html' => $written] as $where => $content) {
                $write($where, $content);
                $answer = $route();
                $opened["{$form}, {$where}"] = [$answer['status'], array_column($answer['body']['items'], 'title')];
                $removed += unlink("{$root}/sin-buscador/{$where}") ? 1 : 0;
            }
        }
        $check(array_filter($opened, fn (array $one): bool => $one !== [200, ['Sobre']]) === [] && $calls === count($opened) && $removed === count($opened) && $route()['status'] === 404, 'e9 DISCRIMINANTE: con la lista en una página o solo en una parte, en cualquiera de sus formas, funciona sin limpiar nada; al quitarla, deja de responder', $opened);
        $check(count($ask('comun')['items']) === 1 && $paint('search', ['q' => 'comun', 'kind' => 'pages']) === 'Sobre;', 'e10 la página que pinta la lista no depende de esa comprobación');
        $own = new ResourceContract('search', $fields, fn (): array => [], [], fn (): array => [['title' => 'La del proyecto', 'url' => '/']]);
        ResourceRegistry::register($own);
        $check($route()['status'] === 200, 'e11 el `search` de un proyecto responde siempre, como cualquier recurso suyo');
        ResourceRegistry::swapForTesting(null);
        echoTerminal(' ');

        echoTerminal('[6/9] Lo escrito sale como texto');
        SiteSearch::swapForTesting(null, $view, $cache);
        $nasty = '<script>zz("1")</script> \' {{url}} {{!title}}';
        SiteSearch::addSource('zz-texto', $nasty, fn (string $query): array => [['title' => "{$query} {$nasty}", 'excerpt' => $nasty, 'url' => '/zz?a=1&b="2"', 'date' => $nasty]]);
        $list = MarkRegistry::renderAttributeList('search', ['data-pcs-count' => '10', 'data-pcs-url' => ''], '<a href="{{@url}}">{{title}}</a><p>{{excerpt}}{{date}}</p><i>{{kind}}</i>', '', '', 'zz-key', new MarkContext($site, 'zz', null, 'https://zz.invalid/zz', null, '', ['q' => $nasty, 'kind' => 'zz-texto']));
        $safe = escape_html($nasty);
        $check($list === '<a href="/zz?a=1&amp;b=&quot;2&quot;">' . "{$safe} {$safe}</a><p>{$safe}{$safe}</p><i>{$safe}</i>", 'f1 en el título, el resumen, la fecha, la clase y el texto buscado, sin ejecutar ni rellenar nada', $list);
        $options = MarkRegistry::renderFilterOptions('search', 'kind', $context);
        $check(str_contains($options, "<option value=\"zz-texto\">{$safe}</option>") && !str_contains($options, '<script'), 'f2 y en las opciones del filtro', $options);
        $exampled = DesignerKit::dataScripts()['data/search.js'];
        $check(!str_contains($exampled, '<script') && !str_contains($exampled, '</script') && str_contains($exampled, 'zz('), 'f3 y en data/search.js, sin cerrar el <script> que lo carga', $exampled);
        echoTerminal(' ');

        echoTerminal('[7/9] Los ejemplos de la vista previa');
        SiteSearch::swapForTesting(null, $view, $cache);
        ResourceRegistry::swapForTesting(null);
        ResourceRegistry::register(new ResourceContract('zz-actos', $fields, fn (): array => [], [['title' => 'Acto a', 'url' => 'index.html', 'dateISO' => '2026-01-01', 'group' => 'a'], ['title' => 'Acto b', 'url' => 'index.html', 'dateISO' => '2027-01-01', 'group' => 'b']], fn (): array => [], ['group' => ['field' => 'group']]));
        SiteSearch::addResource('zz-actos', 'Acto', [], ['group' => 'b'], 'zz-actos-b');
        SiteSearch::addSource('zz-propia', 'Propia', fn (): array => [], [['title' => 'Sin fecha', 'url' => 'about.html']]);
        $package = "{$root}/paquete";
        $files = [];
        foreach (['index', 'about', 'servicios/riego', 'sin-buscador', 'buscar'] as $name) {
            $files['site/' . PublicSite::pagePath($name)] = str_replace('<pcs-part name="menu"></pcs-part>', '<pcs-part name="menu"></pcs-part><script src="' . str_repeat('../', substr_count(PublicSite::pagePath($name), '/')) . '.pcs/pcs.js"></script>', $site100[$name]);
        }
        $files['site/pages/servicios/riego.html'] = $page('Riego | Casa Zeta', '<p>Turnos</p>');
        $files['site/acto.html'] = $page('Acto | Casa Zeta', '<article data-pcs-record="zz-actos"><template><h1>{{title}}</h1></template></article>', '<meta name="pcs-record" content="zz-actos">');
        $files['site/parts/menu.html'] = '<nav><pcs-link page="about">Conócenos</pcs-link></nav>';
        $files['pcs.json'] = (string) json_encode(['name' => $site, 'formatVersion' => MarkRules::formatVersion(), 'files' => new \stdClass()]);
        foreach ($files as $relative => $content) {
            SiteImporter::write("{$package}/{$relative}", $content);
        }
        $generate = function () use ($package): array {
            $generated = SiteImporter::generated("{$package}/site/parts", "{$package}/site", true);
            foreach ($generated as $relative => $content) {
                SiteImporter::write("{$package}/site/{$relative}", $content);
            }
            return $generated;
        };
        $cached = $indexes();
        $generated = $generate();
        $example = $decode($generated['data/search.js']);
        $shown = array_map(fn (array $row): array => [$row['title'], $row['url'], $row['source']], array_values(array_filter($example['items'], fn (array $row): bool => $row['source'] !== 'publications')));
        $check($shown === [['Quiénes somos', 'about.html', 'pages'], ['Inicio', 'index.html', 'pages'], ['Riego', 'pages/servicios/riego.html', 'pages'], ['Acto b', 'acto.html?pcs-item=1', 'zz-actos-b'], ['Sin fecha', 'about.html', 'zz-propia']], 'g1 las páginas del paquete, con su dirección desde site/, y los ejemplos de cada fuente; con ficha, a la suya', $shown);
        $check($example['search'] === ['fields' => ['title', 'excerpt'], 'required' => true] && ($example['paginated'] ?? false) === true && array_column($example['filters']['kind']['options'] ?? [], 'label', 'value') === $shipped + ['zz-actos-b' => 'Acto', 'zz-propia' => 'Propia'] && $example['filters']['kind']['field'] === 'source' && str_starts_with($example['items'][0]['excerpt'], 'Nuestra historia relleno') && $example['items'][1]['excerpt'] === 'La portada', 'g2 con lo que necesita la vista previa para buscar y filtrar', $example['filters']);
        $check(str_contains($generated['parts/parts.js'], '"search"') && $indexes() === $cached, 'g3 la vista previa sabe que hay data/search.js, y generarlo no toca la caché');
        SiteImporter::write("{$package}/instalado/pages/index.html", $files['site/index.html']);
        SiteImporter::write("{$package}/instalado/pages/servicios/riego.html", $files['site/pages/servicios/riego.html']);
        $installed = $decode(SiteImporter::generated("{$package}/instalado/parts", "{$package}/instalado/pages", false)['data/search.js']);
        $check(array_slice(array_column($installed['items'], 'url'), 0, 2) === ['index.html', 'pages/servicios/riego.html'], 'g4 desde el sitio importado salen las mismas direcciones', array_column($installed['items'], 'url'));
        $empty = $decode(SiteSearch::exampleScript());
        $check(array_filter($empty['items'], fn (array $row): bool => $row['source'] === 'pages') === [], 'g5 sin páginas, solo las demás fuentes');
        SiteSearch::hidePages(fn (string $name): bool => $name === 'about');
        $withHidden = $decode(DesignerKit::dataScripts("{$package}/site", "{$package}/site/parts")['data/search.js']);
        $check(!in_array('Quiénes somos', array_column($withHidden['items'], 'title'), true) && in_array('Inicio | Casa Zeta', array_column($withHidden['items'], 'title'), true), 'g5b DISCRIMINANTE: una página que esconde el proyecto tampoco sale en data/search.js', array_column($withHidden['items'], 'title'));
        for ($i = 1; $i <= 130; $i++) {
            SiteImporter::write("{$root}/muchas/zz-m{$i}.html", $page("M {$i}"));
        }
        $many = $decode(SiteSearch::exampleScript("{$root}/muchas", "{$root}/muchas/parts"));
        $check(count(array_filter($many['items'], fn (array $row): bool => $row['source'] === 'pages')) === 130, 'g5c DISCRIMINANTE: los ejemplos llevan todas las páginas, no solo cien', count($many['items']));
        $inSpanish = SiteSearch::exampleScript();
        $speak('en');
        $inEnglish = SiteSearch::exampleScript();
        $after = [Config::get_lang(), get_config('app_lang')];
        Compiler::parserForTesting(fn (): mixed => false);
        try {
            SiteSearch::exampleScript("{$package}/site", "{$package}/site/parts");
            $after[] = 'no lanzó';
        } catch (\RuntimeException) {
            $after[] = Config::get_lang();
        } finally {
            Compiler::parserForTesting(null);
        }
        $speak('es');
        $check(Config::get_default_lang() === 'es' && $inEnglish === $inSpanish && $after === ['en', 'en', 'en'], 'g5d DISCRIMINANTE: el archivo es el mismo sea cual sea el idioma activo, que vuelve a ser el que era, también si algo lanza', $after);
        //Lo que dicen las dos puertas de un paquete, sin lo que ya decían antes de añadir la página.
        $problems = function () use ($package, $site, $root): array {
            $php = (new SiteImporter($package, $site, "{$root}/i/view", "{$root}/i/statics", "{$root}/i/backups"))->check();
            $files = [];
            foreach (PublicSite::filesIn($package) as $relative) {
                $files[$relative] = ['text' => (string) file_get_contents("{$package}/{$relative}")];
            }
            $process = proc_open(['node', '-e', 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};new Function("module",a.check)(m);process.stdout.write(JSON.stringify(m.exports.run(a.files,a.rules).problems))})'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            $said = null;
            if (is_resource($process)) {
                //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
                fwrite($pipes[0], (string) json_encode(['check' => (string) file_get_contents(DesignerKit::KIT_DIRECTORY . '/pcs/check.js'), 'files' => $files, 'rules' => MarkRules::rules()]));
                //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
                fclose($pipes[0]);
                $said = json_decode((string) stream_get_contents($pipes[1]), true);
                //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
                proc_close($process);
            }
            $brief = fn (array $problems): array => array_values(array_filter(array_map(fn (array $one): string => "{$one['level']} {$one['file']} {$one['message']}", $problems), fn (string $one): bool => str_contains($one, 'search') || str_contains($one, 'zz-nueva')));
            return [$brief($php), is_array($said) ? $brief($said) : null];
        };
        SiteImporter::write("{$package}/site/zz-nueva.html", str_replace('../../', '', $files['site/pages/servicios/riego.html']));
        $came = $problems();
        $came[0] = array_values(array_filter($came[0], fn (string $one): bool => str_contains($one, 'data/')));
        $came[1] = $came[1] === null ? null : array_values(array_filter($came[1], fn (string $one): bool => str_contains($one, 'data/')));
        $check($came === [[], []], 'g6 un paquete al que el diseñador le añade una página vuelve sin un error ni un aviso por data/search.js, en las dos puertas', $came);
        $term = 'co' . 'der';
        $exempt = SiteExporter::withSearchData(['site/about.html' => [$term], 'site/parts/menu.html' => ['x']]);
        $outside = ['AGENTS.md' => ['x'], 'site/assets/zz.js' => ['x']];
        $check($exempt['site/data/search.js'] === [$term, 'x'] && SiteExporter::withSearchData([]) === [] && SiteExporter::withSearchData($outside) === $outside, 'g7 lo que PROJECT.md exime en una página o en una parte vale también en data/search.js, que repite su título o el nombre que le da un enlace; lo de otros archivos, no', $exempt);
        foreach (['zz-anonima.html' => $page('', '<p>zz</p>'), 'parts/menu.html' => "<pcs-link page=\"zz-anonima\">Ruta {$term}</pcs-link>"] as $relative => $content) {
            SiteImporter::write("{$root}/eximido/site/{$relative}", $content);
        }
        SiteImporter::write("{$root}/eximido/site/data/search.js", SiteSearch::exampleScript("{$root}/eximido/site", "{$root}/eximido/site/parts"));
        $trace = fn (array $exemptions): bool => SiteExporter::traceCheck("{$root}/eximido", [], $exemptions)[0];
        $own = ['site/parts/menu.html' => [$term]];
        $check(!$trace($own) && $trace(SiteExporter::withSearchData($own)), 'g7b DISCRIMINANTE: el nombre que un enlace de una parte da a una página sin <title> no impide exportar si está eximido en la parte');
        echoTerminal(' ');

        echoTerminal('[8/9] Las publicaciones: lo que no ve el público y «Cargar más»');
        SiteSearch::swapForTesting(null, $view, $cache);
        ResourceRegistry::swapForTesting(null);
        if (!PublicationsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m h1 a h5: Publicaciones está apagado (PublicationsRoutes::ENABLE).");
        } else {
            $database = (new BaseModel())->getDatabase() ?? throw new \RuntimeException('No hay conexión a la base.');
            $userID = (int) $database->query('SELECT MIN(id) FROM `' . \PiecesPHP\UserSystem\ORM\UsersModel::TABLE . '`')->fetchColumn();
            $now = date('Y-m-d H:i:s');
            $check($database->beginTransaction(), 'h1 la siembra va en una transacción');
            $seed = function (string $title, array $changes = [], bool $isApproved = true) use ($database, $mark, $userID, $now): void {
                $row = $changes + ['title' => $title, 'content' => 'zz', 'seoDescription' => 'zz', 'author' => $userID, 'category' => PublicationCategoryMapper::UNCATEGORIZED_ID, 'mainImage' => '', 'thumbImage' => '', 'ogImage' => '', 'folder' => $mark, 'visits' => 0, 'publicDate' => $now, 'createdAt' => $now, 'createdBy' => $userID, 'status' => PublicationMapper::ACTIVE, 'featured' => 0, 'meta' => (string) json_encode(['baseLang' => 'es', 'langData' => new \stdClass()])];
                $insert = fn (string $table, array $row): bool => $database->prepare("INSERT INTO `{$table}` (`" . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
                $insert(PublicationMapper::TABLE, $row);
                if ($isApproved) {
                    $insert(SystemApprovalsMapper::TABLE, ['referenceAlias' => $mark, 'referenceValue' => (string) $database->lastInsertId(), 'referenceTable' => PublicationMapper::TABLE, 'referenceDate' => $now, 'createdAt' => $now, 'createdBy' => $userID, 'status' => SystemApprovalsMapper::STATUS_APPROVED]);
                }
            };
            for ($i = 1; $i <= 120; $i++) {
                $seed("{$mark} n{$i}", ['featured' => $i % 7 === 0 ? 1 : 0, 'publicDate' => date('Y-m-d H:i:s', strtotime('2026-01-01') + ($i * 7919 % 120) * 86400)]);
            }
            $seed("{$mark} futura", ['startDate' => date('Y-m-d H:i:s', time() + 864000)]);
            $seed("{$mark} vencida", ['endDate' => date('Y-m-d H:i:s', time() - 864000)]);
            $seed("{$mark} borrador", ['status' => PublicationMapper::DRAFT]);
            $seed("{$mark} eliminada", ['status' => PublicationMapper::INACTIVE]);
            $seed("{$mark} inglesa", ['meta' => (string) json_encode(['baseLang' => 'en', 'langData' => new \stdClass()])]);
            $visible = $titles($mark);
            foreach (['futura', 'vencida', 'borrador', 'eliminada', 'inglesa'] as $which) {
                $check($titles("{$mark} {$which}") === [] && !in_array("{$mark} {$which}", $visible, true), "h2 DISCRIMINANTE: una publicación {$which} no sale");
            }
            $check(count($visible) === 50, 'h2b CANARIO: las publicadas, sí', count($visible));
            $walk = $dates = [];
            $offset = 0;
            for ($step = 0; $step < 30; $step++) {
                $body = SiteLists::data('search', ['q' => $mark, 'limit' => '7', 'offset' => (string) $offset], $context)['body'];
                $walk = array_merge($walk, array_column($body['items'], 'title'));
                $dates = array_merge($dates, array_column($body['items'], 'dateISO'));
                $offset = $body['next'] ?? 0;
                if ($body['isFinal']) {
                    break;
                }
            }
            $sorted = $dates;
            rsort($sorted);
            $check(count($walk) === SiteSearch::WINDOW && count(array_unique($walk)) === SiteSearch::WINDOW && $dates === $sorted, 'h3 DISCRIMINANTE: «Cargar más» hasta el final, con destacadas: cien, sin repetir ni saltar, y de nueva a vieja', [count($walk), count(array_unique($walk))]);
            echoTerminal(' ');

            echoTerminal('[9/9] Lo que cuesta');
            $big = "{$root}/grande";
            $vocabulary = ['ciudad', 'servicio', 'atención', 'trámite', 'documento', 'información', 'pública', 'biblioteca', 'horario', 'inscripción', 'comunidad', 'programa', 'de', 'la', 'para', 'también', 'huerta', 'jardín', 'región', 'reunión'];
            $bytes = 0;
            for ($i = 1; $i <= 100; $i++) {
                $body = '';
                for ($p = 0; strlen($body) < 29000; $p++) {
                    $words = implode(' ', array_map(fn (int $w): string => $vocabulary[($w * 7 + $p * 3 + $i) % 20], range(1, 40)));
                    $body .= "<section class=\"zz-block\"><h2><pcs-text key=\"P{$i}_{$p}\">Bloque {$p}</pcs-text></h2><p>{$words}. <a href=\"zz-p" . ($p % 100 + 1) . ".html\">ver</a></p></section>\n";
                }
                $content = $page("Página {$i} | Casa Zeta", "{$body}<p>{$mark}</p>");
                $bytes += strlen($content);
                SiteImporter::write("{$big}/pages/zz-p{$i}.html", $content);
                (new Route("/{$mark}/zz-p{$i}[/]", PublicAreaController::class . ':publicSiteView', "public-site-zz-p{$i}", 'GET'))->register(get_router());
            }
            SiteImporter::write("{$big}/parts/menu.html", '<nav>' . implode('', array_map(fn (int $i): string => "<pcs-link page=\"zz-p{$i}\">Sección {$i}</pcs-link>", range(1, 100))) . '</nav>');
            SiteSearch::swapForTesting(null, $big, $cache);
            $times = [];
            for ($i = 0; $i < 12; $i++) {
                $start = hrtime(true);
                $found = $ask($mark, ['offset' => (string) ($i * 10), 'limit' => '10']);
                $times[] = (hrtime(true) - $start) / 1e6;
            }
            $firstTime = array_shift($times);
            sort($times);
            $median = $times[intdiv(count($times), 2)];
            echoTerminal(sprintf('   100 páginas de %d bytes y 100 publicaciones: la primera búsqueda, %.0f ms; las siguientes, mediana de %.0f ms.', intdiv($bytes, 100), $firstTime, $median));
            $without = [];
            for ($i = 0; $i < 11; $i++) {
                $start = hrtime(true);
                $status = SiteLists::data('search', ['q' => 'zznada'], new MarkContext($site, SiteLists::ROUTE_PAGE))['status'];
                $without[] = (hrtime(true) - $start) / 1e6;
            }
            sort($without);
            echoTerminal(sprintf('   Sin buscador en esas 100 páginas, la ruta contesta %d en %.1f ms.', $status, $without[5]));
            SiteImporter::write("{$big}/pages/zz-ultima.html", $page('Buscar', '<ul data-pcs-list="search"></ul>'));
            $ask($mark);
            $extra = [];
            for ($i = 0; $i < 21; $i++) {
                foreach (['zz', SiteLists::ROUTE_PAGE] as $where) {
                    $start = hrtime(true);
                    SiteLists::data('search', ['q' => 'zznada', 'kind' => 'pages'], new MarkContext($site, $where));
                    $extra[$where][] = (hrtime(true) - $start) / 1e6;
                }
            }
            sort($extra['zz']);
            sort($extra[SiteLists::ROUTE_PAGE]);
            $added = $extra[SiteLists::ROUTE_PAGE][10] - $extra['zz'][10];
            echoTerminal(sprintf('   Comprobar en la ruta que el sitio lleva buscador añade %.1f ms (medianas de 21; la lista, en la última página).', $added));
            $check(count($found['items']) === 10, 'i1 CANARIO: la búsqueda llena las dos fuentes', count($found['items']));
            //Con mucho margen sobre los 150 ms del criterio, que se mide por HTTP: aquí la máquina corre otras suites a la vez.
            $check($median < 1500, 'i2 y no se dispara', $times);
        }
        SiteSearch::swapForTesting(null, "{$root}/otro", $cache);
        SiteImporter::removeTree("{$cache}/{$site}");
        $touched = 0;
        SiteSearch::addSource('zz-nada', function () use (&$touched): string {
            $touched++;
            return 'x';
        }, function () use (&$touched): array {
            $touched++;
            return [];
        });
        SiteSearch::hidePages(function () use (&$touched): bool {
            $touched++;
            return false;
        });
        $questions = fn (): int => $database !== null ? (int) $database->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1] : 0;
        $before = $questions();
        ResourceRegistry::swapForTesting(null);
        $painted = (new SiteRenderer($site, "{$root}/otro", $cache))->paintPage('index');
        $spent = $questions() - $before - ($database !== null ? 1 : 0);
        $check(is_string($painted) && str_contains($painted, '<main></main>') && $touched === 0 && $spent === 0 && $indexes() === [], 'i3 DISCRIMINANTE: pintar una página sin buscador no pregunta a ninguna fuente, ni a la base, ni hace el índice', [$touched, $spent, $indexes()]);
        ResourceRegistry::get('search')?->filterOptions('kind', $context);
        $check($touched === 1, 'i4 CANARIO: el filtro del buscador sí pide sus textos');
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        $undone = $database === null || !$database->inTransaction() || $database->rollBack();
        $remaining = 0;
        if ($database !== null) {
            $count = $database->prepare('SELECT (SELECT COUNT(*) FROM `' . PublicationMapper::TABLE . '` WHERE folder = ?) + (SELECT COUNT(*) FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceAlias = ?)');
            $count->execute([$mark, $mark]);
            $remaining = (int) $count->fetchColumn();
        }
        $speak($langSaved);
        set_config('_routes_', $previousRoutes);
        SiteSearch::swapForTesting($previousSearch);
        MarkRegistry::remove('pcs-privada'); //RETORNO-IGNORADO: si no estaba, no hay nada que quitar
        ResourceRegistry::swapForTesting($previousResources);
        $left = SiteImporter::removeTree($root);
        $check($undone && $remaining === 0 && $left === 0 && !is_dir($root), 'z1 la transacción se deshizo, el temporal se borró y los registros vuelven a como estaban', [$undone, $remaining, $left]);
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El buscador de todo el sitio público: el recurso search, sus fuentes, el índice de las páginas del diseño, el orden y «Cargar más», lo que no puede salir, un índice manipulado, una fuente que falla y lo que cuesta.')->setEffects([CliActions::EFFECT_DATABASE])->register();
