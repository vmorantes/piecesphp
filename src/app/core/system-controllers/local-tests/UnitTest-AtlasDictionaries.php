<?php

//El mapa del código, R5 (ADR 0091): los diccionarios de PHP por tokens (Dictionaries), sus cuatro fuentes y el orden que
//decide qué texto gana. Lee el árbol y un árbol de prueba en un temporal propio, que borra al terminar.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\Dictionaries;
use PiecesPHP\Core\Config;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-dictionaries', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasDictionaries] Los diccionarios de PHP: fuentes, entradas, duplicados y precedencia\e[39m");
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
    $find = function (array $built, string $lang, string $group, string $key): array {
        return array_values(array_filter($built['entries'], fn(array $entry): bool => $entry['lang'] === $lang && $entry['group'] === $group && $entry['key'] === $key));
    };
    $fixture = rtrim(sys_get_temp_dir(), '/') . '/pcsphp-atlas-dictionaries-' . getmypid() . '-' . bin2hex(random_bytes(4));

    try {
        $started = hrtime(true);
        $built = Dictionaries::build();
        $milliseconds = round((hrtime(true) - $started) / 1e6, 1);
        echoTerminal("   construcción: {$milliseconds} ms; " . count($built['entries']) . " entradas; {$built['coverage']['files']['read']} de {$built['coverage']['files']['total']} archivos leídos; " . count($built['notRead']) . ' sin leer; ' . count($built['notSeen']) . ' no vistos');
        echoTerminal('   por fuente: ' . $show($built['coverage']['bySource']) . '; por idioma: ' . $show($built['coverage']['byLang']));
        $switched = array_filter($built['injectors'], fn(array $injector): bool => $injector['switches'] !== []);
        echoTerminal('   inyectores con interruptor: ' . count($switched) . ' de ' . count($built['injectors']));

        echoTerminal("\e[36m[a] Una entrada por fuente, en el árbol\e[39m");
        //El inglés del árbol se mira aunque la instalación no lo ofrezca; lo cargado se coteja en [d].
        $tree = Dictionaries::build(null, ['en']);
        $framework = $find($tree, 'en', 'usersProblems', 'Volver atrás');
        $check(count($framework) === 1 && $framework[0]['source'] === Dictionaries::SOURCE_FRAMEWORK && $framework[0]['step'] === Dictionaries::STEP_BASE && $framework[0]['file'] === 'app/lang/en.php' && $framework[0]['value'] === 'Go back' && str_starts_with((string) $framework[0]['injector'], 'app/core/Config.php:'),
            'a1 framework: usersProblems › «Volver atrás» sale de app/lang/en.php, agrupado, por Config::initAppTranslations()', $show($framework));
        $html = $find($built, 'es', 'usersProblems', 'PROBLEMS_LIST');
        $check(count($html) === 1 && $html[0]['file'] === 'app/lang/files/usersProblems/PROBLEMS_LIST-es.html' && $html[0]['value'] !== '',
            'a2 DISCRIMINANTE: el .html de files/<grupo>/ da su clave sin el sufijo de idioma y en ese idioma', $show(array_map(fn(array $e): array => ['file' => $e['file'], 'lang' => $e['lang']], $html)));
        $final = $find($tree, 'en', 'adminZone', 'Usuario');
        $check(count($final) === 1 && $final[0]['source'] === Dictionaries::SOURCE_FRAMEWORK && $final[0]['step'] === Dictionaries::STEP_FINAL && $final[0]['file'] === 'app/lang/adminZone/en.php',
            'a3 subcarpeta de app/lang: adminZone › «Usuario», grupo de AdminPanelController::ADMIN_LANG_GROUP, en la fase final-configurations', $show($final));
        $module = $find($tree, 'en', \News\NewsLang::LANG_GROUP, 'Noticias internas');
        $check(count($module) === 1 && $module[0]['source'] === Dictionaries::SOURCE_MODULE && $module[0]['step'] === Dictionaries::STEP_ROUTES && $module[0]['file'] === 'app/classes/News/lang/en.php' && str_starts_with((string) $module[0]['injector'], 'app/classes/News/NewsLang.php:'),
            'a4 módulo: news-lang › «Noticias internas», grupo por self::LANG_GROUP, inyectado desde NewsRoutes::routes()', $show($module));
        $locations = $find($tree, 'en', LOCATIONS_LANG_GROUP, 'País');
        $check(count($locations) === 1 && $locations[0]['file'] === 'app/classes/PiecesPHP/App/Locations/lang/en.php',
            'a5 DISCRIMINANTE: el grupo de LocationsLang sale de un define() (LOCATIONS_LANG_GROUP) leído por tokens', $show($locations));
        $project = $find($built, 'es', 'global', 'Francia');
        $check(count($project) === 1 && $project[0]['source'] === Dictionaries::SOURCE_PROJECT && $project[0]['step'] === Dictionaries::STEP_PROJECT && $project[0]['file'] === 'app/lang/project-translations/es/global.php',
            'a6 proyecto: global › «Francia» de project-translations/es/global.php (ADR 0094)', $show($project));
        $dynamic = $built['coverage']['sources'][Dictionaries::SOURCE_DYNAMIC];
        $check($dynamic['files'] === 1 && $dynamic['entries'] === 0 && is_string($dynamic['empty']) && !in_array(Dictionaries::DYNAMIC_FILE, array_column($built['notRead'], 'file'), true),
            'a7 dinámica: el JSON versionado se lee y no trae textos; se declara vacío, no se calla', $show($dynamic));
        $unresolved = array_filter($built['injectors'], fn(array $i): bool => $i['directory'] === null || ($i['method'] === 'injectGroup' && $i['group'] === null) || $i['step'] === null);
        $check($unresolved === [] && count($built['injectors']) > 0, 'a8 cada LangInjector del árbol tiene carpeta, grupo y fase resueltos (' . count($built['injectors']) . ')', $show(array_values($unresolved)));

        echoTerminal("\e[36m[b] La precedencia, leída en el código\e[39m");
        $precedence = $built['precedence'];
        $check($precedence['verified'] === true && $precedence['overwrites']['value'] === true && str_starts_with((string) $precedence['overwrites']['at'], 'app/core/Config.php:'),
            'b1 verificada: addLangMessage() sobrescribe (' . $precedence['overwrites']['at'] . ') y cada paso está donde se dice', $show($built['notSeen']));
        $order = array_column($precedence['steps'], 'step');
        $check($order === [Dictionaries::STEP_BASE, Dictionaries::STEP_ROUTES, Dictionaries::STEP_FINAL, Dictionaries::STEP_USER_TYPES, Dictionaries::STEP_PROJECT, Dictionaries::STEP_DYNAMIC, Dictionaries::STEP_REQUEST],
            'b2 el orden: base → rutas → final-configurations → tipos de usuario → proyecto → dinámica → petición', $show($order));
        $ranks = array_column($precedence['steps'], 'rank');
        $sorted = $ranks;
        sort($sorted);
        $check($ranks === $sorted && !in_array(null, array_merge(...array_column($precedence['steps'], 'at')), true), 'b3 los rangos crecen con el orden y cada paso tiene archivo:línea', $show($precedence['steps']));
        $ai = array_values(array_filter($precedence['exceptions'], fn(array $e): bool => $e['group'] === \PiecesPHP\AI\AILang::LANG_GROUP));
        $check(count($ai) === 1 && in_array(true, array_map(fn(string $at): bool => str_starts_with($at, 'app/classes/PiecesPHP/AI/AIGateway.php:'), $ai[0]['calledFrom']), true),
            'b4 DISCRIMINANTE: AILang se inyecta en petición (AIGateway), fuera de routes(): la excepción sale con sus llamadas', $show($ai));

        echoTerminal("\e[36m[c] Un árbol de prueba: duplicados, idiomas, .html y quién gana\e[39m");
        $write = function (string $rel, string $content) use ($fixture): void {
            $path = "{$fixture}/{$rel}";
            if ((!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true)) || file_put_contents($path, $content) === false) {
                throw new \RuntimeException("no se pudo escribir el árbol de prueba: {$path}");
            }
        };
        $write('app/config/lang.php', "<?php\nset_config('allowed_langs', ['es', 'en']);\n");
        $write('app/config/constants.php', "<?php\ndefine('ZZ_GROUP', 'zz-define');\n");
        $write('app/classes/Zz/ZzLang.php', "<?php\nnamespace Zz;\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\nclass ZzLang extends LangInjector\n{\n    const LANG_GROUP = ZZ_GROUP . '-mod';\n    public static function injectLang()\n    {\n        \$langs = Config::get_allowed_langs();\n        \$injector = new LangInjector(__DIR__ . '/lang', \$langs);\n        \$injector->injectGroup(self::LANG_GROUP);\n    }\n}\n");
        $write('app/classes/Zz/ZzRoutes.php', "<?php\nnamespace Zz;\nclass ZzRoutes\n{\n    public static function routes()\n    {\n        ZzLang::injectLang();\n    }\n}\n");
        $write('app/classes/Zz/lang/en.php', "<?php\nreturn [\n    'Hola' => 'Hi',\n    'Uno' => 'One',\n    \"Hola\" => \"Hello\\tthere\",\n    'Dos' => ['no', 'escalar'],\n];\n");
        $write('app/classes/Zz/lang/default.php', "<?php\nreturn ['Hola' => 'Por defecto'];\n");
        $write('app/classes/Zz/lang/fr.php', "<?php\nreturn ['Hola' => 'Salut'];\n");
        $write('app/classes/Zz/lang/files/Saludo-en.html', '<b>hi</b>');
        $write('app/classes/Zz/lang/files/Aviso.html', '<i>aviso</i>');
        $write('app/classes/Zz/Lazy/ZzLazyLang.php', "<?php\nnamespace Zz\\Lazy;\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\nclass ZzLazyLang\n{\n    const LANG_GROUP = 'zz-lazy';\n    public static function injectLang()\n    {\n        \$injector = new LangInjector(__DIR__ . '/lang', array_merge(Config::get_allowed_langs(), ['default']));\n        \$injector->injectGroup(self::LANG_GROUP);\n    }\n}\n");
        $write('app/classes/Zz/Lazy/ZzGateway.php', "<?php\nnamespace Zz\\Lazy;\nclass ZzGateway\n{\n    public static function use()\n    {\n        ZzLazyLang::injectLang();\n    }\n}\n");
        $write('app/classes/Zz/Lazy/lang/default.php', "<?php\nreturn ['Uno' => 'Uno perezoso'];\n");
        $write('app/lang/project-translations/en/zz-define-mod.php', "<?php\nreturn ['Uno' => 'One from project', 'Hola' => 'Hey project', 'Num' => 5];\n");
        $write('app/lang/dynamic-translations/current-translations.json', (string) json_encode(['data' => ['en' => ['zz-define-mod' => ['Hola' => 'Hey dynamic']], 'fr' => ['zz-define-mod' => ['Hola' => 'Salut dyn']]], 'updated' => '2026-01-01 00:00:00'], \JSON_PRETTY_PRINT));

        $zz = Dictionaries::build($fixture);
        $duplicate = array_values(array_filter($zz['duplicates'], fn(array $d): bool => $d['file'] === 'app/classes/Zz/lang/en.php' && $d['key'] === 'Hola'));
        $check(count($duplicate) === 1 && $duplicate[0]['lines'] === [3, 5] && $duplicate[0]['winnerLine'] === 5, 'c1 DISCRIMINANTE: la clave repetida en un archivo se lista con sus dos líneas y gana la última', $show($zz['duplicates']));
        $hola = array_values(array_filter($find($zz, 'en', 'zz-define-mod', 'Hola'), fn(array $e): bool => $e['source'] === Dictionaries::SOURCE_MODULE));
        $check(count($hola) === 1 && $hola[0]['value'] === "Hello\tthere" && $hola[0]['line'] === 5, 'c2 el módulo da una sola entrada para la repetida: la última, con su escape de comillas dobles resuelto', $show($hola));
        $check($find($zz, 'en', 'zz-define-mod', 'Uno') !== [] && $find($zz, 'en', 'zz-define', 'Uno') === [], 'c3 el grupo es la concatenación ZZ_GROUP . \'-mod\', con ZZ_GROUP de un define()', $show(array_unique(array_column($zz['entries'], 'group'))));
        $notRead = array_column($zz['notRead'], 'reason', 'file');
        $check(str_contains($notRead['app/classes/Zz/lang/default.php'] ?? '', "no pide 'default'") && str_contains($notRead['app/classes/Zz/lang/fr.php'] ?? '', 'fuera de allowed_langs'),
            "c4 DISCRIMINANTE: un default.php que el inyector no pide y un idioma no permitido no dan entradas y van a notRead con su motivo", $show($notRead));
        $alsoFrench = array_values(array_filter($find(Dictionaries::build($fixture, ['fr']), 'fr', 'zz-define-mod', 'Hola'), fn(array $e): bool => $e['source'] === Dictionaries::SOURCE_MODULE));
        $check(count($alsoFrench) === 1 && $alsoFrench[0]['value'] === 'Salut' && array_filter($find($zz, 'fr', 'zz-define-mod', 'Hola'), fn(array $e): bool => $e['source'] === Dictionaries::SOURCE_MODULE) === [],
            'c4b DISCRIMINANTE: pedido aparte, el idioma no permitido sí da sus entradas; sin pedirlo, no', $show($alsoFrench));
        $saludo = $find($zz, 'en', 'zz-define-mod', 'Saludo');
        $aviso = $find($zz, 'default', 'zz-define-mod', 'Aviso');
        $check(count($saludo) === 1 && $saludo[0]['value'] === '<b>hi</b>' && count($aviso) === 1, 'c5 files/*.html: Saludo-en.html es «en» sin sufijo y Aviso.html, sin idioma, va a «default»', $show([$saludo, $aviso]));
        $winners = Dictionaries::winners($zz);
        $check(($winners['en']['zz-define-mod']['Hola']['source'] ?? null) === Dictionaries::SOURCE_DYNAMIC && ($winners['en']['zz-define-mod']['Uno']['source'] ?? null) === Dictionaries::SOURCE_PROJECT,
            'c6 DISCRIMINANTE: quién gana — la dinámica pisa al proyecto y el proyecto al módulo', $show([$winners['en']['zz-define-mod']['Hola'] ?? null, $winners['en']['zz-define-mod']['Uno'] ?? null]));
        $num = array_values(array_filter($zz['skipped'], fn(array $s): bool => $s['path'] === ['zz-define-mod', 'Num']));
        $dos = array_values(array_filter($zz['skipped'], fn(array $s): bool => $s['path'] === ['zz-define-mod', 'Dos']));
        $check(count($num) === 1 && count($dos) === 1 && $find($zz, 'en', 'zz-define-mod', 'Num') === [], 'c7 proyecto solo toma cadenas (Num => 5 se salta) y el módulo salta un arreglo', $show($zz['skipped']));
        $lazy = array_values(array_filter($zz['injectors'], fn(array $i): bool => $i['group'] === 'zz-lazy'));
        $check(count($lazy) === 1 && $lazy[0]['step'] === Dictionaries::STEP_REQUEST && $lazy[0]['withDefault'] === true && count($zz['precedence']['exceptions']) === 1,
            'c8 un injectLang() llamado fuera de routes() es de la fase «petición», con su excepción; array_merge con «default» la pide', $show($lazy));
        $check(($winners['default']['zz-lazy']['Uno']['step'] ?? null) === Dictionaries::STEP_REQUEST && $find($zz, 'fr', 'zz-define-mod', 'Hola') !== [],
            'c9 la dinámica inyecta todo idioma de su JSON, también el no permitido', $show($find($zz, 'fr', 'zz-define-mod', 'Hola')));
        $check($zz['precedence']['verified'] === false && $zz['notSeen'] !== [], 'c10 DISCRIMINANTE: sin el código del arranque la precedencia no se da por verificada y dice qué no vio', $show(array_slice($zz['notSeen'], 0, 3)));
        $check($zz['coverage']['files']['read'] === 6 && $zz['coverage']['files']['total'] === 8 && count($zz['notRead']) === 2, "c11 cobertura: 6 de 8 archivos leídos (los 2 sin leer, con motivo)", $show($zz['coverage']['files']));

        $write('index.php', "<?php\nrequire_once basepath(\"app/config/routes.php\");\nrequire_once basepath(\"app/config/final-configurations.php\");\n");
        $write('app/core/Config.php', "<?php\nclass Config\n{\n    public function initAppConfigs()\n    {\n        \$this->initAppTranslations();\n    }\n    public function initAppTranslations()\n    {\n        \$langInjector->inject();\n    }\n    public static function addLangMessage(\$lang, \$groupName, \$messageKey, \$messageValue)\n    {\n        \$t[\$lang][\$groupName][\$messageKey] = \$messageValue;\n    }\n    public static function i18n(\$groupName)\n    {\n    }\n}\n");
        $write('app/config/final-configurations.php', "<?php\n\$injector->injectGroup(\$group);\nUserTypes::injectTranslations();\n\$dirs = [basepath('app/core/extensions')];\n");
        $write('app/core/extensions/add-dynamic-translations.php', "<?php\nProjectTranslations::load();\nConfig::addLangMessage(\$lang, \$group, \$key, \$value);\n");
        $write('app/classes/PiecesPHP/LocalizationSystem/Util/ProjectTranslations.php', "<?php\nConfig::addLangMessage(\$lang, \$group, (string) \$key, \$value);\n");
        $withoutInit = Dictionaries::build($fixture);
        $check($withoutInit['precedence']['verified'] === false && in_array(true, array_map(fn(array $n): bool => str_contains($n['reason'], 'Config::init();'), $withoutInit['notSeen']), true),
            'c12 DISCRIMINANTE: con todo el arranque menos Config::init() la precedencia no se verifica y dice cuál falta', $show(array_column($withoutInit['notSeen'], 'reason')));
        $write('app/core/bootstrap.php', "<?php\nConfig::init();\n");
        $complete = Dictionaries::build($fixture);
        $check($complete['precedence']['verified'] === true && $complete['precedence']['overwrites']['at'] === 'app/core/Config.php:14', 'c13 con el arranque entero, verificada; la sobrescritura, en su línea', $show([$complete['precedence']['overwrites'], array_column($complete['notSeen'], 'reason')]));

        echoTerminal("\e[36m[e] Interruptores de módulo y el orden dentro de una fase (R1, R2)\e[39m");
        $writeE = fn(string $rel, string $content) => $write('e/' . $rel, $content);
        $writeE('app/config/lang.php', "<?php\nset_config('allowed_langs', ['es', 'en']);\n");
        $writeE('app/config/constants.php', "<?php\ndefine('ZP_MODULE', false);\ndefine('ZQ_MODULE', true);\n");
        $writeE('app/classes/Zp/ZpRoutes.php', "<?php\nnamespace Zp;\nclass ZpRoutes\n{\n    const ENABLE = ZP_MODULE;\n    public static function routes()\n    {\n        if (self::ENABLE) {\n            ZpLang::injectLang();\n        }\n    }\n}\n");
        $writeE('app/classes/Zp/ZpLang.php', "<?php\nnamespace Zp;\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\nclass ZpLang\n{\n    public static function injectLang()\n    {\n        \$injector = new LangInjector(__DIR__ . '/lang', Config::get_allowed_langs());\n        \$injector->injectGroup('zp-lang');\n    }\n}\n");
        $writeE('app/classes/Zp/lang/en.php', "<?php\nreturn ['Apagado' => 'Off'];\n");
        $writeE('app/classes/Zp/Sub/ZpSubRoutes.php', "<?php\nnamespace Zp\\Sub;\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\nclass ZpSubRoutes\n{\n    const ENABLE = ZQ_MODULE && ZP_MODULE;\n    public static function routes()\n    {\n        if (self::ENABLE) {\n            \$injector = new LangInjector(__DIR__ . '/lang', Config::get_allowed_langs());\n            \$injector->injectGroup('zp-sub');\n        }\n    }\n}\n");
        $writeE('app/classes/Zp/Sub/lang/en.php', "<?php\nreturn ['Conjunción' => 'And'];\n");
        $writeE('app/classes/Zq/ZqRoutes.php', "<?php\nnamespace Zq;\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\nclass ZqRoutes\n{\n    public static function routes()\n    {\n        if (ZQ_MODULE && true) {\n            \$injector = new LangInjector(__DIR__ . '/lang', Config::get_allowed_langs());\n            \$injector->injectGroup('zq-lang');\n        }\n    }\n}\n");
        $writeE('app/classes/Zq/lang/en.php', "<?php\nreturn ['Saludo' => 'Hi php', 'Encendido' => 'On'];\n");
        $writeE('app/classes/Zq/lang/files/Saludo-en.html', '<b>hi html</b>');
        $writeE('app/core/extensions/zz-ext.php', "<?php\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\n\$injector = new LangInjector(basepath('app/lang/zzext'), Config::get_allowed_langs());\n\$injector->injectGroup('zz-ext');\n");
        $writeE('app/lang/zzext/en.php', "<?php\nreturn ['Hola' => 'ext'];\n");
        $writeE('app/lang/dynamic-translations/current-translations.json', (string) json_encode(['data' => ['en' => ['zz-ext' => ['Hola' => 'dyn']]], 'updated' => '2026-01-01 00:00:00']));
        $e = Dictionaries::build("{$fixture}/e");
        $eWinners = Dictionaries::winners($e);
        $apagado = $find($e, 'en', 'zp-lang', 'Apagado');
        $check(count($apagado) === 1 && array_column($apagado[0]['switches'], 'enabled', 'constant') === ['ZP_MODULE' => false] && !isset($eWinners['en']['zp-lang']['Apagado'])
            && in_array('ZP_MODULE', array_column($e['switchedOff'], 'constant'), true) && (array_column($e['switchedOff'], 'entries', 'constant')['ZP_MODULE'] ?? null) === 1,
            'e1 DISCRIMINANTE: un injectLang() que solo se llama dentro de if (self::ENABLE), con ENABLE = ZP_MODULE apagado: su entrada lleva el interruptor, no gana y se dice en switchedOff', $show([$apagado, $e['switchedOff']]));
        $sub = $find($e, 'en', 'zp-sub', 'Conjunción');
        $check(count($sub) === 1 && array_column($sub[0]['switches'], 'enabled', 'constant') === ['Zp\\Sub\\ZpSubRoutes::ENABLE' => false] && !isset($eWinners['en']['zp-sub']['Conjunción']),
            'e1b una ENABLE = ZQ_MODULE && ZP_MODULE (una conjunción) se lee apagada y su texto no gana', $show($sub));
        $live = [];
        foreach ($e['entries'] as $one) {
            if (!in_array($one['group'], ['zp-lang', 'zp-sub'], true)) {
                $live[$one['lang']][$one['group']][$one['key']] = $eWinners[$one['lang']][$one['group']][$one['key']]['value'] ?? $one['value'];
            }
        }
        $eCompare = Dictionaries::compareLive($e, $live);
        $check($eCompare['missingLiveCount'] === 0 && $eCompare['compared'] > 0, 'e2 DISCRIMINANTE: el cotejo no echa en falta lo de un módulo apagado (no se carga)', $show($eCompare));
        $encendido = $find($e, 'en', 'zq-lang', 'Encendido');
        $check(count($encendido) === 1 && array_column($encendido[0]['switches'], 'enabled', 'constant') === ['ZQ_MODULE' => true] && isset($eWinners['en']['zq-lang']['Encendido']),
            'e3 un inyector directo dentro de if (ZQ_MODULE && …), encendido: lleva el interruptor y gana', $show($encendido));
        $eSources = ['requests' => ['requests' => [], 'coverage' => [], 'ambiguous' => [], 'marks' => []], 'dictionaries' => $e, 'js' => ['status' => 'NO APLICA', 'reason' => 'prueba'], 'allowed' => ['es', 'en'], 'baseLang' => 'es', 'lookup' => []];
        $offOrigin = Atlas::textOrigin(null, 'zp-lang', 'Apagado', 'en', $eSources)['results'][0] ?? [];
        $onOrigin = Atlas::textOrigin(null, 'zq-lang', 'Encendido', 'en', $eSources)['results'][0] ?? [];
        $check(str_contains((string) ($offOrigin['entries']['php'][0]['onlyWith'] ?? ''), 'solo con ZP_MODULE encendido') && str_contains((string) ($offOrigin['entries']['php'][0]['onlyWith'] ?? ''), 'apagado')
            && ($offOrigin['resolves']['en']['php']['from'] ?? null) === 'clave' && ($onOrigin['resolves']['en']['php']['onlyWith'] ?? null) === 'solo con ZQ_MODULE encendido'
            && array_filter((array) (Atlas::textOrigin(null, 'zp-lang', 'Apagado', 'en', $eSources)['notSeen'] ?? []), fn(string $line): bool => str_contains($line, 'ZP_MODULE está apagado')) !== [],
            'e4 DISCRIMINANTE: text_origin dice «solo con <INTERRUPTOR> encendido»; con el interruptor apagado, el texto no se resuelve y lo dice', $show([$offOrigin['entries']['php'] ?? null, $offOrigin['resolves'] ?? null, $onOrigin['resolves'] ?? null]));
        $saludo = $eWinners['en']['zq-lang']['Saludo'] ?? null;
        $overlapOf = function (string $group, string $key) use ($e): ?array {
            foreach ($e['overlaps'] as $overlap) {
                if ($overlap['lang'] === 'en' && $overlap['group'] === $group && $overlap['key'] === $key) {
                    return $overlap;
                }
            }
            return null;
        };
        $check($saludo !== null && $saludo['file'] === 'app/classes/Zq/lang/files/Saludo-en.html' && ($overlapOf('zq-lang', 'Saludo')['winner'] ?? null) === $saludo['file'] . ':' . $saludo['line'],
            'e5 DISCRIMINANTE: el .php y el .html de un mismo inyector (misma fase): winners() no cae y gana el .html, como dice overlaps', $show([$saludo, $overlapOf('zq-lang', 'Saludo')]));
        $hola = $eWinners['en']['zz-ext']['Hola'] ?? null;
        $check($hola !== null && ($overlapOf('zz-ext', 'Hola')['winner'] ?? null) === $hola['file'] . ':' . $hola['line'] && $hola['source'] === Dictionaries::SOURCE_DYNAMIC,
            'e6 DISCRIMINANTE: dinámica y extensión (mismo rango): winners() no cae y su ganador es el de overlaps', $show([$hola, $overlapOf('zz-ext', 'Hola')]));

        echoTerminal("\e[36m[r] El interruptor como retorno temprano (R5, JRI)\e[39m");
        $writeR = fn(string $rel, string $content) => $write('r/' . $rel, $content);
        $writeR('app/config/lang.php', "<?php\nset_config('allowed_langs', ['es', 'en']);\n");
        $writeR('app/config/constants.php', "<?php\ndefine('ZR_MODULE', false);\ndefine('ZS_MODULE', true);\n");
        $injectorCode = fn(string $group): string => "\$injector = new LangInjector(__DIR__ . '/lang', Config::get_allowed_langs());\n        \$injector->injectGroup('{$group}');";
        $routesClass = fn(string $name, string $body): string => "<?php\nnamespace {$name};\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\nclass {$name}Routes\n{\n    const ENABLE = ZR_MODULE;\n    public static function routes(\$group, \$a)\n    {\n        {$body}\n    }\n}\n";
        $writeR('app/classes/Zr/ZrRoutes.php', $routesClass('Zr', "if (!self::ENABLE) {\n            return \$group;\n        }\n        ZrLang::injectLang();\n        return \$group;"));
        $writeR('app/classes/Zr/ZrLang.php', "<?php\nnamespace Zr;\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\nclass ZrLang\n{\n    public static function injectLang()\n    {\n        " . $injectorCode('zr-lang') . "\n    }\n}\n");
        $writeR('app/classes/Zs/ZsRoutes.php', $routesClass('Zs', "if (ZS_MODULE === false) return;\n        " . $injectorCode('zs-lang')));
        $writeR('app/classes/Zu/ZuRoutes.php', $routesClass('Zu', "if (!ZS_MODULE || !(self::ENABLE)) {\n            return;\n        }\n        " . $injectorCode('zu-lang')));
        $writeR('app/classes/Zta/ZtaRoutes.php', $routesClass('Zta', "if (\$a) {\n            if (!self::ENABLE) return;\n        }\n        \$f = function () {\n            if (!ZR_MODULE) return;\n        };\n        " . $injectorCode('zta-lang')));
        $writeR('app/classes/Ztb/ZtbRoutes.php', $routesClass('Ztb', "if (!self::ENABLE && \$a) return;\n        if (\$a && ZR_MODULE === false) return;\n        " . $injectorCode('ztb-lang')));
        $writeR('app/classes/Ztc/ZtcRoutes.php', $routesClass('Ztc', "if (\$a) {\n        } else if (!ZR_MODULE) {\n            return;\n        }\n        " . $injectorCode('ztc-lang')));
        foreach (['Zr', 'Zs', 'Zu', 'Zta', 'Ztb', 'Ztc'] as $module) {
            $writeR("app/classes/{$module}/lang/en.php", "<?php\nreturn ['Hola' => 'Hi'];\n");
        }
        $r = Dictionaries::build("{$fixture}/r");
        $rSwitches = [];
        foreach ($r['injectors'] as $injector) {
            $rSwitches[(string) $injector['group']] = array_column($injector['switches'], 'enabled', 'constant');
        }
        $check(($rSwitches['zr-lang'] ?? null) === ['ZR_MODULE' => false] && !isset(Dictionaries::winners($r)['en']['zr-lang']) && in_array('ZR_MODULE', array_column($r['switchedOff'], 'constant'), true),
            'r1 DISCRIMINANTE: if (!self::ENABLE) { return $group; } antes de ZrLang::injectLang(): el injectLang() lleva el interruptor (apagado) y su texto no gana', $show($rSwitches));
        $check(($rSwitches['zs-lang'] ?? null) === ['ZS_MODULE' => true] && isset(Dictionaries::winners($r)['en']['zs-lang']['Hola']),
            'r2 DISCRIMINANTE: if (ZS_MODULE === false) return; sin llaves, antes de un inyector directo: lo lleva, encendido, y gana', $show($rSwitches));
        $check(($rSwitches['zu-lang'] ?? null) === ['ZS_MODULE' => true, 'ZR_MODULE' => false],
            'r3 DISCRIMINANTE: if (!ZS_MODULE || !(self::ENABLE)) { return; }: exige los dos (la ENABLE que copia ZR_MODULE se nombra por el define)', $show($rSwitches));
        $check(($rSwitches['zta-lang'] ?? null) === [], 'r4 DISCRIMINANTE: un retorno temprano dentro de un if ya cerrado o de un closure no guarda lo que sigue', $show($rSwitches));
        $check(($rSwitches['ztb-lang'] ?? null) === [], 'r5 DISCRIMINANTE: if (!self::ENABLE && $a) return; y if ($a && ZR_MODULE === false) return; no exigen nada: con $a falso se sigue con el módulo apagado', $show($rSwitches));
        $check(($rSwitches['ztc-lang'] ?? null) === [], 'r6 DISCRIMINANTE: un else if (!ZR_MODULE) { return; } no cuenta: pudo entrar la otra rama', $show($rSwitches));

        echoTerminal("\e[36m[m] El interruptor por Clase::enabled(), en el if y en el retorno temprano (JTQ)\e[39m");
        $writeM = fn(string $rel, string $content) => $write('m/' . $rel, $content);
        $writeM('app/config/lang.php', "<?php\nset_config('allowed_langs', ['es', 'en']);\n");
        $writeM('app/config/constants.php', "<?php\ndefine('ZM_MODULE', false);\ndefine('ZN_MODULE', true);\n");
        $switchClass = fn(string $name, string $enable, string $body): string => "<?php\nnamespace {$name};\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\n" . ($name === 'Zn' ? '' : "use Zn\\ZnRoutes;\n") . "class {$name}Routes\n{\n    const ENABLE = {$enable};\n    private static ?bool \$forTesting = null;\n    public static function enabled(): bool\n    {\n        return self::\$forTesting ?? self::ENABLE;\n    }\n    public static function other(): bool\n    {\n        return true;\n    }\n    public static function routes(\$group)\n    {\n        {$body}\n    }\n}\n";
        $writeM('app/classes/Zm/ZmRoutes.php', $switchClass('Zm', 'ZM_MODULE', "if (self::enabled()) {\n            ZmLang::injectLang();\n        }"));
        $writeM('app/classes/Zm/ZmLang.php', "<?php\nnamespace Zm;\nuse PiecesPHP\\Core\\Config;\nuse PiecesPHP\\LangInjector;\nclass ZmLang\n{\n    public static function injectLang()\n    {\n        " . $injectorCode('zm-lang') . "\n    }\n}\n");
        $writeM('app/classes/Zn/ZnRoutes.php', $switchClass('Zn', 'ZN_MODULE && ZN_MODULE', 'return $group;'));
        $writeM('app/classes/Zo/ZoRoutes.php', $switchClass('Zo', 'ZM_MODULE', "if (ZnRoutes::enabled()) {\n            " . $injectorCode('zo-lang') . "\n        }"));
        $writeM('app/classes/Zx/ZxRoutes.php', $switchClass('Zx', 'ZM_MODULE', "if (self::other()) {\n            " . $injectorCode('zx-lang') . "\n        }"));
        $writeM('app/classes/Zea/ZeaRoutes.php', $switchClass('Zea', 'ZM_MODULE', "if (!self::enabled()) {\n            return \$group;\n        }\n        " . $injectorCode('zea-lang') . "\n        return \$group;"));
        $writeM('app/classes/Zeb/ZebRoutes.php', $switchClass('Zeb', 'ZM_MODULE', "if (!ZnRoutes::enabled()) return;\n        " . $injectorCode('zeb-lang')));
        $writeM('app/classes/Zec/ZecRoutes.php', $switchClass('Zec', 'ZM_MODULE', "if (!self::other()) return;\n        " . $injectorCode('zec-lang')));
        foreach (['Zm', 'Zo', 'Zx', 'Zea', 'Zeb', 'Zec'] as $module) {
            $writeM("app/classes/{$module}/lang/en.php", "<?php\nreturn ['Hola' => 'Hi'];\n");
        }
        $m = Dictionaries::build("{$fixture}/m");
        $mWinners = Dictionaries::winners($m);
        $mSwitches = [];
        foreach ($m['injectors'] as $injector) {
            $mSwitches[(string) $injector['group']] = array_column($injector['switches'], 'enabled', 'constant');
        }
        $check(($mSwitches['zm-lang'] ?? null) === ['ZM_MODULE' => false] && !isset($mWinners['en']['zm-lang']) && in_array('ZM_MODULE', array_column($m['switchedOff'], 'constant'), true),
            'm1 DISCRIMINANTE: if (self::enabled()) con ENABLE = ZM_MODULE apagado: el injectLang() lleva el define (apagado) y su texto no gana', $show($mSwitches));
        $check(($mSwitches['zo-lang'] ?? null) === ['Zn\\ZnRoutes::ENABLE' => true] && isset($mWinners['en']['zo-lang']['Hola']),
            'm2 DISCRIMINANTE: if (ZnRoutes::enabled()) de otra clase, con ENABLE = ZN_MODULE && ZN_MODULE: lleva Zn\\ZnRoutes::ENABLE encendido y gana', $show($mSwitches));
        $check(($mSwitches['zx-lang'] ?? null) === [], 'm3 if (self::other()) no es un interruptor: solo enabled()', $show($mSwitches));
        $check(($mSwitches['zea-lang'] ?? null) === ['ZM_MODULE' => false] && !isset($mWinners['en']['zea-lang']),
            'm4 DISCRIMINANTE: if (!self::enabled()) { return $group; } antes del inyector: lo lleva (apagado) y su texto no gana', $show($mSwitches));
        $check(($mSwitches['zeb-lang'] ?? null) === ['Zn\\ZnRoutes::ENABLE' => true] && isset($mWinners['en']['zeb-lang']['Hola']),
            'm5 DISCRIMINANTE: if (!ZnRoutes::enabled()) return; sin llaves: exige Zn\\ZnRoutes::ENABLE, encendido, y gana', $show($mSwitches));
        $check(($mSwitches['zec-lang'] ?? null) === [], 'm6 if (!self::other()) return; no exige nada: solo enabled()', $show($mSwitches));

        echoTerminal("\e[36m[d] compareLive: el índice frente a lo cargado (medida)\e[39m");
        $live = Config::get_translations();
        $compare = Dictionaries::compareLive($built, $live);
        echoTerminal("   medida: {$compare['equal']} de {$compare['compared']} iguales; " . count($compare['different']) . ' distintas (muestra); ' . $compare['missingLiveCount'] . " que no están cargadas; {$compare['extraLive']} cargadas que el índice no da por ganadoras; {$compare['skippedRequest']} en petición sin cotejar");
        if ($compare['different'] !== [] || $compare['missingLive'] !== []) {
            echoTerminal('   ' . $show(['different' => $compare['different'], 'missing' => $compare['missingLive'], 'extra' => $compare['extraLiveSample']]));
        }
        $check($compare['compared'] > 0, 'd1 se coteja algo', $show($compare));
        $one = $html[0] ?? null;
        $tampered = $live;
        if ($one !== null) {
            $tampered[$one['lang']][$one['group']][$one['key']] = 'zz-otro-texto';
        }
        $check($one !== null && count(Dictionaries::compareLive($built, $tampered)['different']) > count($compare['different']), 'd2 DISCRIMINANTE: otro texto en lo cargado sale como distinto');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        if (is_dir($fixture)) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($fixture, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            //RETORNO-IGNORADO: limpieza del temporal propio en el finally; no debe tapar el fallo que lo trajo aquí.
            rmdir($fixture);
        }
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R5 (ADR 0091): los diccionarios de PHP por tokens, sus cuatro fuentes, los duplicados, los idiomas y la precedencia de carga.')->setEffects([CliActions::EFFECT_FILES])->register();
