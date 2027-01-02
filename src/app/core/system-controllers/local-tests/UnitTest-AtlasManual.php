<?php

//El mapa del código, R6b (ADR 0091): el capítulo «Un módulo de verdad: Publicaciones», sus textos fijos, su determinismo
//y sus enlaces. No escribe en files/atlas/; su temporal lo borra.
//@areas nucleo
//@requires-module Publications\PublicationsRoutes
//@shares atlas

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasManual;
use PiecesPHP\Core\Atlas\AtlasMarkdown;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-manual', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasManual] El manual del código: «Un módulo de verdad: Publicaciones»\e[39m");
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

    //Los enlaces que no resuelven contra el manual o contra las páginas del mapa dadas.
    $broken = function (array $pages, array $mapPages): array {
        $known = array_flip($mapPages);
        foreach (array_keys($pages) as $page) {
            $known[AtlasManual::ROOT . '/' . $page] = true;
        }
        $bad = [];
        foreach ($pages as $page => $content) {
            foreach (AtlasManual::linksOf($page, $content) as $target) {
                if (!isset($known[$target])) {
                    $bad[] = "{$page} → {$target}";
                }
            }
        }
        return $bad;
    };
    //Los archivo:línea citados que no caen dentro de su archivo según $files.
    $badLocations = function (array $pages, array $files): array {
        $bad = [];
        foreach (AtlasManual::locations($pages) as $location) {
            $count = $files[$location['file']] ?? 0;
            if ($location['line'] < 1 || $location['line'] > $count) {
                $bad[] = $location['file'] . ':' . $location['line'];
            }
        }
        return $bad;
    };
    $titlesOk = function (array $pages): array {
        $bad = [];
        foreach (AtlasManual::PAGES as $page => [$title, $phrase]) {
            if (!str_starts_with($pages[$page] ?? '', "# {$title}\n\n{$phrase}\n")) {
                $bad[] = $page;
            }
        }
        return $bad;
    };

    $module = 'app/classes/Publications/Controllers/PublicationsController.php';
    $view = 'app/classes/Publications/Views/publications/list.php';
    $synthetic = [
        'module' => 'Publications',
        'moduleDir' => 'app/classes/Publications',
        'applies' => true,
        'reason' => null,
        'flowReason' => null,
        'switch' => [
            'key' => 'PUBLICATIONS_MODULE',
            'routesClass' => 'Publications\\PublicationsRoutes',
            'declaredAt' => 'app/classes/Publications/PublicationsRoutes.php:43',
            'origin' => ['kind' => 'define', 'constant' => 'PUBLICATIONS_MODULE', 'file' => 'app/config/constants.php', 'line' => 54],
            'sites' => [
                ['file' => 'app/core/extensions/cronjobs.php', 'lines' => [10, 12], 'polarity' => 'encendido', 'kind' => 'if', 'contents' => [['kind' => 'otro', 'line' => 11, 'detail' => "set_config('zz_option', 'zz-valor-de-opcion')"]]],
                ['file' => 'app/core/extensions/cronjobs.php', 'lines' => [20, 20], 'polarity' => 'apagado', 'kind' => 'if', 'contents' => [['kind' => 'otro', 'line' => 20, 'detail' => "\$password = 'zz-contrasena-plana'"]]],
            ],
        ],
        'routes' => [
            'zz-b-route' => [
                'pattern' => '/zz/b[/]', 'method' => 'POST', 'requireLogin' => true, 'handler' => 'Publications\\Controllers\\PublicationsController::action',
                'handlerAt' => $module . ':355', 'summary' => 'Guarda [esto](http://zz.example) <script>x</script> `crudo`', 'declaredAt' => $module . ':2152',
                'roles' => ['text' => '$list', 'at' => $module . ':2121'], 'granted' => ['Usuario general' => false, 'Principal' => true], 'anonymous' => false,
                'views' => [],
                'writes' => [
                    ['table' => 'publications_elements', 'at' => $module . ':904', 'operation' => 'update', 'precision' => 'exacta'],
                    ['table' => 'publications_elements', 'at' => $module . ':690', 'operation' => 'save', 'precision' => 'exacta'],
                    ['table' => '*', 'at' => $module . ':710', 'operation' => 'update', 'precision' => 'dinámica'],
                    ['table' => 'system_approvals', 'at' => 'app/classes/SystemApprovals/Util/SystemApprovalManager.php:83', 'operation' => 'update', 'precision' => 'dinámica', 'through' => 'evento'],
                    ['table' => 'system_approvals', 'at' => 'app/classes/SystemApprovals/Util/SystemApprovalManager.php:83', 'operation' => 'update', 'precision' => 'dinámica', 'through' => 'evento'],
                ],
                'assets' => [['at' => $module . ':120', 'function' => 'add_global_asset', 'type' => 'css', 'mode' => 'acumula', 'precision' => 'archivo', 'asset' => 'app/classes/Publications/Statics/css/publications.css']],
                'emits' => [['event' => 'Publications\\Mappers\\PublicationMapper:updated', 'at' => $module . ':904', 'precision' => 'por clase', 'listeners' => [['at' => 'app/classes/SystemApprovals/Util/SystemApprovalManager.php:52', 'symbol' => 'SystemApprovals\\Util\\SystemApprovalManager::__construct']]]],
                'notSeen' => [
                    ['what' => 'llamada', 'at' => $module . ':700', 'reason' => "por nombre: set_config('zz_option', 'zz-motivo-secreto')"],
                    ['what' => 'universo', 'at' => null, 'reason' => 'fuera del universo: zz'],
                    ['what' => 'escritura', 'at' => $module . ':710', 'reason' => 'update: el tipo del objeto no se sabe'],
                    ['what' => 'evento', 'at' => $module . ':95', 'reason' => 'evento sin resolver'],
                ],
            ],
            'zz-a-route' => [
                'pattern' => '/zz/a[/]', 'method' => 'GET', 'requireLogin' => false, 'handler' => null, 'handlerAt' => null, 'summary' => '', 'declaredAt' => null,
                'roles' => null, 'granted' => [], 'anonymous' => true,
                'views' => [['file' => $view, 'kind' => 'módulo', 'owner' => 'código del framework', 'renderedAt' => [$module . ':98', $module . ':109'], 'data' => ['$title', '$langGroup'], 'groups' => ['publications-lang']]],
                'writes' => [],
                'assets' => [['at' => $module . ':130', 'function' => 'set_custom_assets', 'type' => 'js', 'mode' => 'reemplaza', 'precision' => 'dinámica', 'asset' => "'Bearer zz-portador-secreto'"], ['at' => $module . ':132', 'function' => 'add_global_asset', 'type' => 'js', 'mode' => 'acumula', 'precision' => 'externa', 'asset' => 'https://zz-usuario:Sup3rS3cret@maps.zz.example/api/js?key=AIzaSyAbCdEfGhIjKlMnOpQrStUvWxYz'], ['at' => $module . ':131', 'function' => 'add_global_asset', 'type' => 'css', 'mode' => 'acumula', 'precision' => 'ruta servida', 'asset' => 'zz-b-route']],
                'emits' => [],
                'notSeen' => [
                    ['what' => 'activo', 'at' => $module . ':130', 'reason' => 'la ruta del archivo es una variable'],
                    ['what' => 'universo', 'at' => null, 'reason' => 'fuera del universo: zz'],
                    ['what' => 'escritura', 'at' => $module . ':710', 'reason' => 'update: el tipo del objeto no se sabe'],
                ],
            ],
        ],
        'options' => ['zz_option' => [['use' => 'reads', 'at' => $module . ':622', 'precision' => 'exacta'], ['use' => 'declared', 'at' => $module . ':20', 'precision' => '']]],
        'texts' => ['groups' => ['publications-lang' => ['requests' => 3, 'keys' => ['Uno', 'Dos', 'Uno']]], 'unresolved' => [['at' => $module . ':53', 'precision' => 'grupo dinámico']]],
        'files' => [$module => 2200, $view => 50, 'app/config/constants.php' => 100, 'app/classes/Publications/PublicationsRoutes.php' => 200, 'app/core/extensions/cronjobs.php' => 30, 'app/classes/SystemApprovals/Util/SystemApprovalManager.php' => 100],
        'mapPages' => [AtlasMarkdown::routePage('zz-a-route'), AtlasMarkdown::routePage('zz-b-route'), AtlasMarkdown::viewPage($view), AtlasMarkdown::tablePage('publications_elements'), AtlasMarkdown::optionPage('zz_option'), AtlasMarkdown::modulePage('PUBLICATIONS_MODULE'), AtlasMarkdown::textPage('publications-lang')],
    ];

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-manual-' . bin2hex(random_bytes(4));

    try {
        echoTerminal("\e[36m[a] build(): las ocho páginas y sus textos fijos\e[39m");
        $pages = AtlasManual::build($synthetic);
        $expected = array_keys(AtlasManual::PAGES);
        sort($expected);
        $check(array_keys($pages) === $expected && count($pages) === 8, 'a1 ocho páginas, las de PAGES', $show(array_keys($pages)));
        $check($titlesOk($pages) === [], 'a2 cada página abre con su título y su frase, literales', $show($titlesOk($pages)));
        $check(AtlasManual::PAGES[AtlasManual::README] === ['El manual del código', 'Capítulos que enseñan el framework en orden, sobre un módulo real. Cada dato sale del código de esta instalación: si el código cambia, el capítulo cambia con él.']
            && AtlasManual::PAGES[AtlasManual::CHAPTER_README][0] === 'Un módulo de verdad: Publicaciones'
            && AtlasManual::PAGES[AtlasManual::PAGE_OFF] === ['Apagar: el interruptor del módulo', 'Qué desaparece cuando el módulo se apaga.'], 'a3 los textos de PAGES son los dictados (muestra de tres)');
        $unsafe = array_filter(array_keys($pages), fn(string $page): bool => !AtlasMarkdown::isSafePage(AtlasManual::ROOT . '/' . $page));
        $check($unsafe === [], 'a4 toda ruta de página, bajo manual/, pasa isSafePage()', $show($unsafe));
        $headings = [];
        foreach ($pages as $page => $content) {
            if (preg_match_all('/^#+ .*$/m', $content, $found) === false) {
                $headings[] = "{$page}: no se pudieron leer sus encabezados";
                continue;
            }
            foreach ($found[0] as $heading) {
                if (!str_starts_with($heading, '# ') && $heading !== '## ' . AtlasManual::NOT_SEEN_TITLE && preg_match('/^## \[?`[^`]+`\]?(\([^)]+\))?$/', $heading) !== 1) {
                    $headings[] = "{$page}: {$heading}";
                }
            }
        }
        $check($headings === [], 'a5 ningún encabezado de sección que no sea un dato en `código` (sin frases nuevas)', $show($headings));
        $enter = $pages[AtlasManual::PAGE_ENTER];
        $check(strpos($enter, '`zz-a-route`') < strpos($enter, '`zz-b-route`') && str_contains($enter, '| Entran | Principal |'), 'a6 01-entrar: las rutas en orden de nombre y solo los tipos que entran', $show(mb_substr($enter, 0, 600)));
        $check(str_contains($pages[AtlasManual::PAGE_SAVE], 'Publications\\Mappers\\PublicationMapper:updated') && str_contains($pages[AtlasManual::PAGE_SAVE], 'system_approvals') && substr_count($pages[AtlasManual::PAGE_ASSETS], '| sí |') === 2 && substr_count($pages[AtlasManual::PAGE_ASSETS], '| no |') === 2,
            'a7 04-guardar lleva el evento, su escuchador y lo que se escribe por él; 03-estaticos: del módulo, un archivo de su carpeta o una ruta suya (dos), y no lo demás (dos)', $show($pages[AtlasManual::PAGE_ASSETS]));

        $save = $pages[AtlasManual::PAGE_SAVE];
        $check(substr_count($save, '| Tabla | Operación | Precisión | Sitio | Vía |') === 1 && substr_count($save, 'SystemApprovalManager.php:83') === 1 && substr_count($save, '| evento |') === 1 && substr_count($save, '| llamada |') === 3,
            'a7b DISCRIMINANTE: 04-guardar, una sola tabla con la vía; cada sitio una vez por ruta (el del evento venía dos veces)', $show($save));
        $section = "## Lo que el mapa no ve\n\nLo que el código decide al ejecutarse y el mapa no puede seguir. Cada línea dice dónde está y por qué.\n";
        $withSection = array_keys(array_filter($pages, fn(string $content): bool => str_contains($content, $section)));
        $check($withSection === [AtlasManual::PAGE_ENTER, AtlasManual::PAGE_ASSETS, AtlasManual::PAGE_SAVE], 'a8 «Lo que el mapa no ve», con su frase literal, solo en las páginas con no vistos (01, 03 y 04), y al final', $show($withSection));
        $save = $pages[AtlasManual::PAGE_SAVE];
        $saveTail = mb_substr($save, (int) mb_strpos($save, $section));
        $check(substr_count($save, 'el tipo del objeto no se sabe') === 1 && str_contains($saveTail, "- `{$module}:95` — evento sin resolver\n- `{$module}:710` — update: el tipo del objeto no se sabe") && !str_contains($saveTail, '| Tabla |'),
            'a9 una línea por cosa (la repetida en dos rutas sale una vez), con su sitio y su motivo, en orden natural', $show($saveTail));
        $enterTail = mb_substr($pages[AtlasManual::PAGE_ENTER], (int) mb_strpos($pages[AtlasManual::PAGE_ENTER], $section));
        $check(str_contains($enterTail, "- `{$module}:700` — por nombre: set_config('zz_option', '…')\n- fuera del universo: zz\n") && !str_contains($enterTail, 'zz-motivo-secreto'), 'a10 el motivo pasa por hideValues(); lo sin sitio va al final, sin sitio', $show($enterTail));
        $labels = implode('', $pages);
        $check(str_contains($labels, '| Qué hace | ') && str_contains($labels, '| Vista | Profundidad | Dueño |') && str_contains($labels, '| Sitio | Corre con el módulo | Forma | Contenido |') && str_contains($labels, '| encendido |') && preg_match('/Docblock|Nivel|Polaridad/', $labels) === 0,
            'a11 las etiquetas: «Qué hace», «Profundidad» y «Corre con el módulo» (encendido o apagado); ninguna de las viejas');
        $quiet = $synthetic;
        foreach (array_keys($quiet['routes']) as $name) {
            $quiet['routes'][$name]['notSeen'] = [];
        }
        $check(!str_contains(implode('', AtlasManual::build($quiet)), AtlasManual::NOT_SEEN_TITLE), 'a12 DISCRIMINANTE: sin no vistos, ninguna página lleva la sección');

        echoTerminal("\e[36m[b] determinismo\e[39m");
        $again = AtlasManual::build($synthetic);
        $check($again === $pages, 'b1 dos build() con los mismos datos dan los mismos bytes');
        $shuffled = $synthetic;
        $shuffled['routes'] = array_reverse($shuffled['routes'], true);
        $shuffled['routes']['zz-b-route']['writes'] = array_reverse($shuffled['routes']['zz-b-route']['writes']);
        $shuffled['routes']['zz-b-route']['granted'] = array_reverse($shuffled['routes']['zz-b-route']['granted'], true);
        $shuffled['routes']['zz-a-route']['views'][0]['data'] = array_reverse($shuffled['routes']['zz-a-route']['views'][0]['data']);
        $shuffled['switch']['sites'] = array_reverse($shuffled['switch']['sites']);
        $shuffled['options']['zz_option'] = array_reverse($shuffled['options']['zz_option']);
        $shuffled['mapPages'] = array_reverse($shuffled['mapPages']);
        $shuffled['routes']['zz-b-route']['notSeen'] = array_reverse($shuffled['routes']['zz-b-route']['notSeen']);
        $check(AtlasManual::build($shuffled) === $pages, 'b2 DISCRIMINANTE: con las mismas cosas en otro orden, los mismos bytes');
        $save = $pages[AtlasManual::PAGE_SAVE];
        $check(strpos($save, ':690`') < strpos($save, ':904`') && strpos($pages[AtlasManual::PAGE_PAINT], ':98`') < strpos($pages[AtlasManual::PAGE_PAINT], ':109`'), 'b3 las líneas en orden natural (:98 antes que :109)');

        echoTerminal("\e[36m[c] enlaces y archivo:línea\e[39m");
        $check($broken($pages, $synthetic['mapPages']) === [], 'c1 todo enlace resuelve a una página del manual o del mapa', $show($broken($pages, $synthetic['mapPages'])));
        $check(str_contains($pages[AtlasManual::PAGE_ENTER], '](../../' . AtlasMarkdown::routePage('zz-a-route') . ')') && str_contains($pages[AtlasManual::PAGE_SAVE], '](../../' . AtlasMarkdown::tablePage('publications_elements') . ')'), 'c2 los enlaces al mapa salen de manual/01-un-modulo/ con ../../');
        $without = $synthetic;
        $without['mapPages'] = array_values(array_diff($synthetic['mapPages'], [AtlasMarkdown::routePage('zz-a-route'), AtlasMarkdown::tablePage('publications_elements')]));
        $withoutPages = AtlasManual::build($without);
        $check(!str_contains(implode('', $withoutPages), AtlasMarkdown::routePage('zz-a-route')) && !str_contains(implode('', $withoutPages), AtlasMarkdown::tablePage('publications_elements')) && str_contains($withoutPages[AtlasManual::PAGE_ENTER], '## `zz-a-route`'),
            'c3 DISCRIMINANTE: sin la página en el mapa, el dato sale sin enlace (y con ella, enlazado: c2)');
        $check(!str_contains($pages[AtlasManual::PAGE_SAVE], '[`*`]'), 'c4 la tabla sin resolver («*») no se enlaza: el mapa no la tiene');
        $check(AtlasManual::linksOf(AtlasManual::PAGE_ENTER, '[x](../../routes/a.md) [y](02-pintar.md)') === ['routes/a.md', 'manual/01-un-modulo/02-pintar.md'], 'c5 linksOf() resuelve respecto de la carpeta del mapa');
        $check($badLocations($pages, $synthetic['files']) === [] && count(AtlasManual::locations($pages)) > 10, 'c6 todo archivo:línea cae dentro de su archivo', $show($badLocations($pages, $synthetic['files'])));
        $short = $synthetic;
        $short['files'][$module] = 700;
        $check(in_array($module . ':904', $badLocations(AtlasManual::build($short), $short['files']), true), 'c7 DISCRIMINANTE: con el archivo más corto, la comprobación caza la línea que se sale');
        $siteAt = new \ReflectionMethod(AtlasManual::class, 'siteAt');
        $sites = array_map(fn(string $id): mixed => $siteAt->invoke(null, 'app/zz.php:161#' . $id), ['1234', '1234t', '1234c007']);
        $check($sites === array_fill(0, 3, 'app/zz.php:161'), 'c8 el sitio de una vista sale como archivo:línea con sus tres formas de id: la llamada, la tabla (t) y el capítulo (c007)', $show($sites));

        echoTerminal("\e[36m[d] escapado y secretos\e[39m");
        $all = implode("\n", $pages);
        $check(str_contains($enter, 'Guarda \\[esto\\](http://zz.example) &lt;script&gt;x&lt;/script&gt; `crudo`') && !str_contains($all, '<script>'), 'd1 el docblock se escapa como en AtlasMarkdown::prose() (sin enlaces ni HTML)', $show(mb_substr($enter, 0, 900)));
        $leaks = array_filter(['zz-valor-de-opcion', 'zz-contrasena-plana', 'zz-portador-secreto', 'Sup3rS3cret', 'zz-usuario', 'AIzaSyAbCdEfGhIjKlMnOpQrStUvWxYz'], fn(string $secret): bool => str_contains($all, $secret));
        $check($leaks === [] && str_contains($all, '`https://maps.zz.example/api/js?key=…`') && str_contains($all, "set_config('zz_option', '…')") && str_contains($all, "\$password = '…'"), 'd2 ningún valor de opción, contraseña ni credencial HTTP: el código sale con «…»', $show($leaks));
        $check(str_contains($pages[AtlasManual::PAGE_PAINT], '`$title`') && !str_contains($pages[AtlasManual::PAGE_PAINT], '<?'), 'd3 de una vista, solo los nombres de sus datos: nunca su cuerpo');

        echoTerminal("\e[36m[e] un clon sin Publicaciones\e[39m");
        $clone = ['applies' => false, 'reason' => 'sin la carpeta', 'routes' => [], 'mapPages' => []];
        $clonePages = AtlasManual::build($clone);
        $missing = array_keys(array_filter($clonePages, fn(string $content): bool => !str_contains($content, AtlasManual::NOT_APPLICABLE)));
        $check(count($clonePages) === 8 && $missing === [] && $titlesOk($clonePages) === [], 'e1 las ocho páginas, con su título y su frase, dicen «' . AtlasManual::NOT_APPLICABLE . '»', $show($missing));
        $check(!str_contains(implode('', $clonePages), '## ') && $broken($clonePages, []) === [], 'e2 sin datos ni enlaces fuera del manual');
        $check(!str_contains(implode('', $pages), AtlasManual::NOT_APPLICABLE), 'e3 DISCRIMINANTE: con el módulo, ninguna página dice «No aplica»');

        //Lo que cuelga del escuchador de SystemApprovalManager: sin el módulo no se registra y el caso no se mide.
        $sinAprobaciones = \Terminal\ConfigConditions::unmet('constant:SYSTEM_APPROVALS_MODULE');
        $checkAprobaciones = function (bool $condition, string $name, string $detail = '') use ($check, $sinAprobaciones): void {
            if ($sinAprobaciones !== null) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m " . explode(' ', $name)[0] . ": {$sinAprobaciones}.");
                return;
            }
            $check($condition, $name, $detail);
        };
        echoTerminal("\e[36m[f] collect() sobre el árbol\e[39m");
        $started = hrtime(true);
        $collected = AtlasManual::collect();
        $milliseconds = round((hrtime(true) - $started) / 1e6);
        $real = AtlasManual::build($collected);
        $registered = (array) (Atlas::moduleOff('Publications')['registered']['items'] ?? []);
        $check(($collected['applies'] ?? false) === true && count((array) $collected['routes']) === count($registered) && count($registered) > 0, "f1 Publicaciones aplica, con sus " . count($registered) . " rutas registradas ({$milliseconds} ms)", $show([$collected['reason'] ?? null, array_keys((array) $collected['routes'])]));
        $list = (array) ($collected['routes']['publications-admin-list'] ?? []);
        $check(($list['handler'] ?? null) === 'Publications\\Controllers\\PublicationsController::listView' && in_array($view, array_column((array) ($list['views'] ?? []), 'file'), true), 'f2 publications-admin-list: la atiende listView y pinta list.php', $show([$list['handler'] ?? null, array_column((array) ($list['views'] ?? []), 'file')]));
        $add = (array) ($collected['routes']['publications-admin-actions-add'] ?? []);
        $check(in_array('publications_elements', array_column((array) ($add['writes'] ?? []), 'table'), true), 'f3 publications-admin-actions-add escribe en publications_elements', $show(array_column((array) ($add['writes'] ?? []), 'table')));
        $edit = (array) ($collected['routes']['publications-admin-actions-edit'] ?? []);
        $editRows = array_map(fn(array $write): string => $write['table'] . '|' . $write['at'] . '|' . $write['operation'], (array) ($edit['writes'] ?? []));
        $approval = array_values(array_filter((array) ($edit['writes'] ?? []), fn(array $write): bool => str_starts_with($write['at'], 'app/classes/SystemApprovals/Util/SystemApprovalManager.php:')));
        $checkAprobaciones($editRows !== [] && count($editRows) === count(array_unique($editRows)) && $approval !== [] && array_unique(array_column($approval, 'through')) === ['evento'] && !isset($edit['eventWrites']), 'f3b DISCRIMINANTE: publications-admin-actions-edit, cada sitio una vez; la escritura de SystemApprovalManager, solo por «evento»', $show([array_count_values($editRows), $approval]));
        $check($titlesOk($real) === [] && count($real) === 8, 'f4 las ocho páginas reales con sus textos fijos');
        $check($broken($real, (array) $collected['mapPages']) === [] && count(AtlasManual::linksOf(AtlasManual::PAGE_ENTER, $real[AtlasManual::PAGE_ENTER])) > 10, 'f5 todo enlace real resuelve contra las páginas que genera el mapa', $show(array_slice($broken($real, (array) $collected['mapPages']), 0, 10)));
        $check($badLocations($real, (array) $collected['files']) === [] && count(AtlasManual::locations($real)) > 50, 'f6 todo archivo:línea real existe (contado en disco por collect())', $show(array_slice($badLocations($real, (array) $collected['files']), 0, 10)));
        $check(AtlasManual::build($collected) === $real, 'f7 dos build() sobre lo recogido dan los mismos bytes');
        $notSeenCounts = [];
        foreach ($real as $page => $content) {
            $position = mb_strpos($content, '## ' . AtlasManual::NOT_SEEN_TITLE);
            $notSeenCounts[$page] = $position === false ? 0 : preg_match_all('/^- /m', mb_substr($content, $position));
        }
        $check(array_sum($notSeenCounts) > 0, 'f11 lo no visto del árbol, líneas por página: ' . $show($notSeenCounts));
        $secretValues = [];
        foreach (['app_key', 'osTicketAPIKey', 'OpenAIApiKey'] as $option) {
            $value = get_config($option);
            if (is_string($value) && strlen($value) >= 6) {
                $secretValues[] = $value;
            }
        }
        $realAll = implode("\n", $real);
        $check(array_filter($secretValues, fn(string $value): bool => str_contains($realAll, $value)) === [] && str_contains($realAll, '`osTicketAPIKey`'), 'f8 el valor de ninguna opción secreta (' . count($secretValues) . ' con valor) aparece, aunque su nombre sí');
        if (class_exists(AtlasManual::FLOW_CLASS)) {
            $assets = array_merge(...array_map(fn(array $route): array => (array) ($route['assets'] ?? []), array_values((array) $collected['routes'])));
            $check(($collected['flowReason'] ?? null) === null && $assets !== [] && str_contains($real[AtlasManual::PAGE_ASSETS], '| Archivo |'), 'f9 con Flow: los activos de cada pantalla salen en 03-estaticos', $show(array_slice($assets, 0, 3)));
            $errors = array_filter(array_map(fn(array $route): ?string => $route['flowError'] ?? null, (array) $collected['routes']));
            $check($errors === [], 'f10 Flow::trace() contesta para cada ruta del módulo', $show($errors));
        } else {
            $check(is_string($collected['flowReason'] ?? null) && !str_contains($real[AtlasManual::PAGE_ASSETS], '| Archivo |'), 'f9 sin Flow: collect() lo dice (flowReason) y 03-estaticos no inventa activos', $show($collected['flowReason'] ?? null));
        }

        echoTerminal("\e[36m[g] las páginas en un temporal propio\e[39m");
        $made = mkdir($root . '/' . AtlasManual::ROOT . '/' . AtlasManual::CHAPTER, 0777, true);
        $written = 0;
        foreach ($real as $page => $content) {
            $written += file_put_contents($root . '/' . AtlasManual::ROOT . '/' . $page, $content) === strlen($content) ? 1 : 0;
        }
        $check($made && $written === 8, 'g1 las ocho páginas se escriben en el temporal ' . $root);
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        foreach (array_keys(AtlasManual::PAGES) as $page) {
            //RETORNO-IGNORADO: la limpieza; el check de abajo comprueba que el temporal ya no existe.
            @unlink($root . '/' . AtlasManual::ROOT . '/' . $page);
        }
        foreach (['/' . AtlasManual::ROOT . '/' . AtlasManual::CHAPTER, '/' . AtlasManual::ROOT, ''] as $folder) {
            //RETORNO-IGNORADO: la limpieza; el check de abajo comprueba que el temporal ya no existe.
            @rmdir($root . $folder);
        }
    }
    $check(!file_exists($root), 'g2 el temporal queda borrado', $root);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R6b (ADR 0091): el primer capítulo del manual (Publicaciones): las ocho páginas con sus textos fijos, el determinismo, los enlaces y los archivo:línea, el «No aplica», ningún secreto y collect() sobre el árbol.')->setEffects([CliActions::EFFECT_FILES])->register();
