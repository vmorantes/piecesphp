<?php

//El mapa del código, R6b (ADR 0091): flow sobre un corpus propio y sobre el árbol (el canario de la edición de una
//publicación y los rechazos). Escribe solo en su temporal, que borra.
//@areas nucleo
//@requires-module Publications\PublicationsRoutes
//@shares atlas

use PiecesPHP\Core\Atlas\AssetIndex;
use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\ConfigIndex;
use PiecesPHP\Core\Atlas\EventIndex;
use PiecesPHP\Core\Atlas\Flow;
use PiecesPHP\Core\Atlas\TextIndex;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Core\Atlas\ViewIndex;
use PiecesPHP\Core\Atlas\WriteSinks;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-flow', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasFlow] flow: el recorrido de una ruta, un símbolo o un evento por el grafo\e[39m");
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
    $stepsOf = fn(array $result, string $id): array => array_values(array_filter((array) ($result['steps'] ?? []), fn(array $step): bool => $step['id'] === $id));
    $fullOf = function (array $result, string $id) use ($stepsOf): ?array {
        foreach ($stepsOf($result, $id) as $step) {
            if (!array_key_exists('seenAt', $step)) {
                return $step;
            }
        }
        return null;
    };

    //Los secretos del corpus: ninguno puede salir en una respuesta de flow.
    $secrets = ['sk_live_51HxQzSECRET9876543210', 'AKIAZZ12345678901234', 'ghp_zzSecretToken1234567890abcd', 'sk_live_51HxQzEVENT9876543210'];
    $fan = '';
    $fanSmall = '';
    $leaves = '';
    for ($i = 0; $i < 450; $i++) {
        $fan .= "        self::f{$i}();\n";
        $fanSmall .= $i < 10 ? "        self::f{$i}();\n" : '';
        $leaves .= "    public static function f{$i}(): void\n    {\n    }\n";
    }
    $files = [
        'app/zz-functions.php' => <<<'PHP'
<?php
function __($group, $key)
{
    return $key;
}
function add_global_asset($asset, $type)
{
}
PHP,
        'app/Core/BaseEventDispatcher.php' => <<<'PHP'
<?php
namespace PiecesPHP\Core;

class BaseEventDispatcher
{
    protected static array $listeners = [];
    public static function listen(string $event, callable $callback, ?string $context = null): string
    {
        return (string) $context;
    }
    public static function dispatch(string $context, string $event, $payload = null): void
    {
    }
}
PHP,
        'app/Zz/ZzFlow.php' => <<<PHP
<?php
namespace Zz\\Flow;

use PiecesPHP\\Core\\BaseEventDispatcher;

class ZzFlow
{
    /**
     * Usa la credencial {$secrets[0]} para nada. Segunda frase.
     */
    public static function root(): void
    {
        self::alpha();
        self::beta();
    }
    public static function alpha(): void
    {
        self::gamma();
    }
    public static function beta(): void
    {
        self::gamma();
    }
    public static function gamma(): void
    {
    }
    public static function d0(): void
    {
        self::d1();
    }
    public static function d1(): void
    {
        self::d2();
    }
    public static function d2(): void
    {
        self::d3();
    }
    public static function d3(): void
    {
        self::d4();
    }
    public static function d4(): void
    {
        self::d5();
    }
    public static function d5(): void
    {
    }
    public static function emitter(): void
    {
        self::e1();
    }
    public static function e1(): void
    {
        self::e2();
    }
    public static function e2(): void
    {
        self::e3();
    }
    public static function e3(): void
    {
        BaseEventDispatcher::dispatch('ZzCtx', 'zzDone');
        BaseEventDispatcher::dispatch('ZzCtx', 'zzNobody');
    }
    public static function register(): void
    {
        BaseEventDispatcher::listen('zzDone', function () {
            self::after();
        }, 'ZzCtx');
    }
    public static function after(): void
    {
        self::after2();
    }
    public static function after2(): void
    {
        self::after3();
    }
    public static function after3(): void
    {
        self::after4();
    }
    public static function after4(): void
    {
    }
    public static function registerWriter(\\PDO \$pdo): void
    {
        \$pdo->exec("DELETE FROM zz_secret");
        BaseEventDispatcher::listen('zzWrote', function (\\PDO \$pdo) {
            \$pdo->exec("UPDATE zz_secret SET note = 'y'");
        }, 'ZzCtx');
    }
    public static function saveChain(): void
    {
        \$leaf = new ZzLeaf();
        \$leaf->save();
    }
    public static function cutChain(): void
    {
        self::cutStep();
    }
    public static function cutStep(): void
    {
        \$leaf = new ZzLeaf();
        \$leaf->save();
    }
    public static function hear(): void
    {
        BaseEventDispatcher::listen('zzSaved', function () {
        }, 'Zz\\Flow\\ZzLeaf');
    }
    public static function secrets(\\PDO \$pdo): void
    {
        add_global_asset('https://cdn.zz.test/lib.js?key={$secrets[1]}', 'js');
        __('zzgroup', '{$secrets[2]}');
        \$pdo->exec("UPDATE zz_secret SET note = 'x'");
        BaseEventDispatcher::dispatch('ZzCtx', '{$secrets[3]}');
    }
    public static function fan(): void
    {
{$fan}    }
    public static function fanSmall(): void
    {
{$fanSmall}    }
{$leaves}}
PHP,
        'app/Zz/ZzBase.php' => <<<'PHP'
<?php
namespace Zz\Flow;

use PiecesPHP\Core\BaseEventDispatcher;

class ZzBase
{
    public function save(): void
    {
        BaseEventDispatcher::dispatch(get_class($this), 'zzSaved', $this);
    }
}
class ZzMid extends ZzBase
{
    public function save(): void
    {
        parent::save();
    }
}
class ZzLeaf extends ZzMid
{
    public function save(): void
    {
        parent::save();
    }
}
PHP,
    ];

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-flow-' . bin2hex(random_bytes(4));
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
        foreach ($files as $file => $code) {
            $directory = dirname($root . '/' . $file);
            if (!is_dir($directory) && !mkdir($directory, 0777, true)) {
                throw new \RuntimeException("no se pudo crear {$directory}");
            }
            if (file_put_contents($root . '/' . $file, $code) === false) {
                throw new \RuntimeException("no se pudo escribir {$file}");
            }
        }
        $store = new AtlasStore($root . '/app', $root);
        $graph = $store->graph();
        //Un índice de tokens del corpus para Expression: el de src/ no lo contiene.
        $reflection = new \ReflectionClass(TokenIndex::class);
        $tokenIndex = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($tokenIndex, $root);
        $views = ViewIndex::build($graph, $root, $tokenIndex);
        $sources = [
            'graph' => $graph,
            'tokens' => $tokenIndex,
            'views' => $views,
            'texts' => TextIndex::build($graph, $root, $tokenIndex, $views),
            'events' => EventIndex::build($graph, $root, $tokenIndex),
            'assets' => AssetIndex::build($graph, $root, $tokenIndex),
            'config' => new ConfigIndex($graph, $root, $tokenIndex),
            'writes' => new WriteSinks($graph, fn(string $class): ?string => null, $root, ['zz_secret'], $tokenIndex),
            'marks' => [],
        ];

        echoTerminal("\e[36m[c] El corpus: el orden, ya visto, la profundidad y el tope\e[39m");
        $result = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::root', 3, $sources);
        $ids = array_map(fn(array $step): string => $step['id'] . (array_key_exists('seenAt', $step) ? '=' . $step['seenAt'] : ''), $result['steps'] ?? []);
        $check($ids === ['Zz\\Flow\\ZzFlow::root', 'Zz\\Flow\\ZzFlow::alpha', 'Zz\\Flow\\ZzFlow::gamma', 'Zz\\Flow\\ZzFlow::beta', 'Zz\\Flow\\ZzFlow::gamma=3'], 'c1 preorden por la línea y cada símbolo una vez: gamma bajo beta es «ya visto en el paso 3»', $show($ids));
        $stub = $result['steps'][4] ?? [];
        $check(($stub['summary'] ?? null) === 'ya visto en el paso 3' && ($stub['parent'] ?? null) === 4 && !isset($stub['writes']), 'c2 DISCRIMINANTE: el segundo gamma no se despliega y dice su paso', $show($stub));
        $check(($result['precision'] ?? null) === Flow::PRECISION && $result['entry'] === null && ($result['counts']['seen'] ?? null) === 1, 'c3 la precisión fija, sin entrada de ruta, y el «ya visto» contado', $show($result['counts'] ?? null));

        $deep = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::d0', 3, $sources);
        $deepIds = array_map(fn(array $step): string => $step['id'], $deep['steps'] ?? []);
        $check($deepIds === ['Zz\\Flow\\ZzFlow::d0', 'Zz\\Flow\\ZzFlow::d1', 'Zz\\Flow\\ZzFlow::d2', 'Zz\\Flow\\ZzFlow::d3'] && ($deep['counts']['notExpanded'] ?? null) === 1, 'c4 profundidad 3: tres saltos desde la entrada; el cuarto se cuenta sin desplegar', $show([$deepIds, $deep['counts'] ?? null]));
        $one = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::d0', 1, $sources);
        $check(count($one['steps'] ?? []) === 2, 'c5 DISCRIMINANTE: con profundidad 1, solo d0 y d1', $show($one['steps'] ?? null));
        foreach ([0, 5, -1] as $badDepth) {
            $bad = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::d0', $badDepth, $sources);
            $check(isset($bad['error']) && !isset($bad['steps']), "c6 profundidad {$badDepth} fuera de rango: error en el arreglo, sin excepción", $show($bad));
        }

        $capped = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::fan', 3, $sources);
        $check(count($capped['steps'] ?? []) === Flow::MAX_STEPS && ($capped['counts']['truncated'] ?? null) === true && ($capped['counts']['skipped'] ?? null) === 451 - Flow::MAX_STEPS, 'c7 DISCRIMINANTE: 451 pasos posibles se cortan en ' . Flow::MAX_STEPS . ' y counts lo dice', $show($capped['counts'] ?? null));
        $small = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::fanSmall', 3, $sources);
        $check(count($small['steps'] ?? []) === 11 && ($small['counts']['truncated'] ?? null) === false, 'c8 once pasos no se cortan', $show($small['counts'] ?? null));

        //Más capítulos que el tope, escritos antes que las tres vistas de la pantalla, como en MySpaceController::manual().
        $owner = $graph->symbol('Zz\\Flow\\ZzFlow::secrets') ?? [];
        $siteAt = fn(int $offset, string $view, string $precision): array => ['file' => $owner['file'], 'line' => $owner['line'] + $offset, 'family' => ViewIndex::FAMILY_RENDER, 'resolved' => $view, 'precision' => $precision];
        $screen = ['header.php', 'manual.php', 'footer.php'];
        $chapters = array_map(fn(int $n): array => $siteAt(0, "manual/{$n}.php", ViewIndex::BY_CONVENTION), range(0, Flow::FACET_LIMIT + 5));
        $manual = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::secrets', 1, ['views' => ['sites' => [...$chapters, $siteAt(3, $screen[2], ViewIndex::EXACT), $siteAt(1, $screen[0], ViewIndex::EXACT), $siteAt(2, $screen[1], ViewIndex::EXACT)]]] + $sources);
        $renders = $manual['steps'][0]['renders'] ?? [];
        $check(array_slice(array_column($renders, 'view'), 0, 4) === [...$screen, 'manual/0.php'] && count($renders) === Flow::FACET_LIMIT, 'c9 DISCRIMINANTE: con más capítulos del manual que el tope, la cabecera, la pantalla y el pie salen, por línea, y los capítulos detrás', $show(array_column($renders, 'view')));
        $check(($manual['steps'][0]['totals']['renders'] ?? null) === count($chapters) + 3, 'c10 el total cuenta también los que no caben', $show($manual['steps'][0]['totals'] ?? null));
        echoTerminal(' ');

        echoTerminal("\e[36m[e] El corpus: eventos\e[39m");
        $emitted = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::emitter', 3, $sources);
        $e3 = $fullOf($emitted, 'Zz\\Flow\\ZzFlow::e3');
        $pairs = array_map(fn(array $emit): ?string => $emit['pair'], (array) ($e3['emits'] ?? []));
        $check($pairs === ['ZzCtx:zzDone', 'ZzCtx:zzNobody'] && ($emitted['counts']['eventsWithoutListeners'] ?? null) === 1, 'e1 e3 emite dos pares; el que no tiene escuchador se cuenta y no se despliega', $show([$pairs, $emitted['counts'] ?? null]));
        $listener = null;
        foreach ($emitted['steps'] ?? [] as $step) {
            if (($step['via']['type'] ?? null) === Flow::VIA_EVENT) {
                $listener = $step;
            }
        }
        $check($listener !== null && ($listener['via']['name'] ?? null) === 'ZzCtx:zzDone' && $listener['parent'] === ($e3['number'] ?? -1) && str_starts_with((string) $listener['id'], 'app/Zz/ZzFlow.php:'), 'e2 el escuchador (la closure de register) cuelga de e3 por «evento»', $show($listener));
        $after = $fullOf($emitted, 'Zz\\Flow\\ZzFlow::after3');
        $check($after !== null && $fullOf($emitted, 'Zz\\Flow\\ZzFlow::after4') === null, 'e3 DISCRIMINANTE: el evento no gasta profundidad: desde la closure, tres saltos (after, after2, after3) aunque e3 ya estaba a tres', $show(array_map(fn(array $step): string => $step['id'], $emitted['steps'] ?? [])));
        $register = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::register', 3, $sources);
        $registerIds = array_column($register['steps'] ?? [], 'id');
        $check($registerIds === ['Zz\\Flow\\ZzFlow::register', 'PiecesPHP\\Core\\BaseEventDispatcher::listen'] && !isset($register['steps'][0]['closures']) && ($register['steps'][0]['totals']['emits'] ?? null) === 0, 'e4 la closure de un listen() no es parte de quien la registra (ni paso ni pieza): corre después, por su evento', $show($registerIds));
        $pair = Flow::trace('event', 'ZzCtx:zzDone', 3, $sources);
        $check(($pair['steps'][0]['via']['type'] ?? null) === Flow::VIA_EVENT && count($pair['emitters'] ?? []) === 1, 'e5 «contexto:evento» despliega sus escuchadores y da sus emisores', $show($pair));
        $alone = Flow::trace('event', 'zzDone', 3, $sources);
        $check(($alone['steps'] ?? null) === [] && array_column($alone['candidates'] ?? [], 'pair') === ['ZzCtx:zzDone'], 'e6 un evento solo da sus candidatos y no despliega', $show($alone));
        $nobody = Flow::trace('event', 'ZzCtx:zzNobody', 3, $sources);
        $check(!isset($nobody['error']) && ($nobody['steps'] ?? null) === [] && ($nobody['counts']['eventsWithoutListeners'] ?? null) === 1, 'e7 un par sin escuchador: vacío y contado, sin error', $show($nobody));
        $none = Flow::trace('event', 'ZzCtx:zzNadie', 3, $sources);
        $check(isset($none['error']), 'e8 un par que nadie emite ni escucha es un error', $show($none));
        echoTerminal(' ');

        echoTerminal("\e[36m[h] El corpus: la herencia no gasta profundidad, el corte se dice y la closure de un listen() no es de quien la registra\e[39m");
        $leafPair = 'Zz\\Flow\\ZzLeaf:zzSaved';
        $saved = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::saveChain', 1, $sources);
        $baseSave = $fullOf($saved, 'Zz\\Flow\\ZzBase::save');
        $check($baseSave !== null && in_array($leafPair, array_column((array) ($baseSave['emits'] ?? []), 'pair'), true) && in_array(Flow::VIA_EVENT, array_column(array_column($saved['steps'] ?? [], 'via'), 'type'), true), 'h1 DISCRIMINANTE: con profundidad 1, ZzLeaf::save → parent:: → parent:: llega a ZzBase::save, que emite ' . $leafPair . ' por clase y despliega su escuchador', $show(array_column($saved['steps'] ?? [], 'id')));
        $cut = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::cutChain', 1, $sources);
        $cutNotes = array_values(array_filter(array_column((array) ($cut['notSeen'] ?? []), 'reason'), fn(string $reason): bool => str_starts_with($reason, Flow::CUT_EVENT . ': ' . $leafPair)));
        $check(count($cutNotes) === 1 && $fullOf($cut, 'Zz\\Flow\\ZzLeaf::save') === null, 'h2 DISCRIMINANTE: si la profundidad corta antes de ZzLeaf::save, notSeen dice «' . Flow::CUT_EVENT . ': ' . $leafPair . '»', $show($cut['notSeen'] ?? null));
        $deeper = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::cutChain', 2, $sources);
        $check(array_filter(array_column((array) ($deeper['notSeen'] ?? []), 'reason'), fn(string $reason): bool => str_starts_with($reason, Flow::CUT_EVENT)) === [] && $fullOf($deeper, 'Zz\\Flow\\ZzBase::save') !== null, 'h3 con profundidad 2 no hay corte: no se dice', $show($deeper['notSeen'] ?? null));
        $callbacks = Flow::callbackIds($sources);
        $withListener = array_column($sources['writes']->writesFrom('Zz\\Flow\\ZzFlow::registerWriter', 4), 'operation');
        $own = array_column($sources['writes']->writesFrom('Zz\\Flow\\ZzFlow::registerWriter', 4, $callbacks), 'operation');
        sort($withListener);
        $check($withListener === ['delete', 'update'] && $own === ['delete'], 'h4 DISCRIMINANTE: writesFrom() con Flow::callbackIds() no cuenta el UPDATE de la closure del listen() (se alcanza por su evento); sin ellas, sí', $show([$withListener, $own, count($callbacks)]));
        echoTerminal(' ');

        echoTerminal("\e[36m[s] El corpus: ningún secreto en una faceta\e[39m");
        $secretRun = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::secrets', 3, $sources);
        $rootRun = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::root', 3, $sources);
        $step = $secretRun['steps'][0] ?? [];
        $check(count($step['assets'] ?? []) === 1 && count($step['texts'] ?? []) === 1 && ($step['writes'][0]['table'] ?? null) === 'zz_secret' && count($step['emits'] ?? []) === 1, 's1 el paso tiene su activo, su texto, su escritura y su emisión', $show($step));
        //El índice de activos ya esconde la clave de la dirección (AtlasSecrets::url()): se la devuelve a mano para ver que flow también.
        $rawSources = $sources;
        foreach ($rawSources['assets']['sites'] as $index => $site) {
            if (str_starts_with((string) ($site['resolved'] ?? ''), 'https://cdn.zz.test/')) {
                $rawSources['assets']['sites'][$index]['resolved'] = 'https://cdn.zz.test/lib.js?key=' . $secrets[1];
            }
        }
        $check(!str_contains((string) json_encode($sources['assets'], \JSON_UNESCAPED_SLASHES), $secrets[1]) && str_contains((string) json_encode($sources['assets'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 'lib.js?key=…'), 's2b la clave de la dirección del activo ya no está en el índice de activos (url())', $show($sources['assets']['sites'] ?? null));
        $raw = json_encode([$rawSources['assets'], $sources['texts'], $sources['events'], $graph->symbol('Zz\\Flow\\ZzFlow::root')], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $inSources = array_filter($secrets, fn(string $secret): bool => str_contains((string) $raw, $secret));
        $check(count($inSources) === count($secrets), 's2 DISCRIMINANTE: los cuatro secretos están en los índices de los que flow lee (el del activo, devuelto a mano)', $show(array_values($inSources)));
        $secretRun = Flow::trace('symbol', 'Zz\\Flow\\ZzFlow::secrets', 3, $rawSources);
        $out = json_encode([$secretRun, $rootRun, Flow::trace('event', 'ZzCtx:zzDone', 3, $sources)], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $leaked = array_filter($secrets, fn(string $secret): bool => str_contains((string) $out, $secret));
        $check($leaked === [] && str_contains((string) $out, '…'), 's3 ninguno sale en flow (el resumen, el activo, la clave del texto y el par del evento van como «…»)', $show(array_values($leaked)));
        $check(($rootRun['steps'][0]['summary'] ?? null) === 'Usa la credencial … para nada.', 's4 el resumen es la primera frase, con la credencial escondida', $show($rootRun['steps'][0]['summary'] ?? null));
        echoTerminal(' ');

        echoTerminal("\e[36m[r] Los rechazos\e[39m");
        $asked = [];
        $spy = function (string $class) use (&$asked): void {
            $asked[] = $class;
        };
        $ghost = 'Zz\\FlowNoExiste\\Fantasma';
        $before = class_exists($ghost, false);
        spl_autoload_register($spy, true, true);
        try {
            $notIndexed = Flow::trace('symbol', $ghost . '::run');
            $notIndexedClass = Flow::trace('symbol', $ghost);
        } finally {
            spl_autoload_unregister($spy);
        }
        $after = class_exists($ghost, false);
        $check(isset($notIndexed['error'], $notIndexedClass['error']) && !$before && !$after && !in_array($ghost, $asked, true), 'r1 DISCRIMINANTE: un símbolo no indexado es un error y no se autocarga (class_exists sin autocarga, antes y después, y nadie se lo pidió al cargador)', $show([$notIndexed, $asked]));
        $noRoute = Flow::trace('route', 'zz-flow-no-existe');
        $check(isset($noRoute['error']) && !isset($noRoute['steps']), 'r2 una ruta que no está registrada es un error', $show($noRoute));
        $badKind = Flow::trace('ruta', 'publications-admin-actions-edit');
        $check(isset($badKind['error']), 'r3 un tipo de entrada que no existe es un error', $show($badKind));
        $noFlow = Flow::trace('flujo', 'zz-sin-marca');
        $check(!isset($noFlow['error']) && ($noFlow['steps'] ?? null) === [] && str_contains($show($noFlow['notSeen'] ?? []), '@pcsphp-flujo zz-sin-marca'), 'r4 un flujo sin marcas: vacío con su motivo', $show($noFlow['notSeen'] ?? null));
        $check(isset(Flow::trace('flujo', 'Mal Formado')['error']), 'r5 un nombre de flujo mal formado es un error');
        foreach ([0, 5] as $badDepth) {
            $check(isset(Flow::trace('route', 'publications-admin-actions-edit', $badDepth)['error']), "r6 la ruta con profundidad {$badDepth}: error");
        }
        echoTerminal(' ');

        echoTerminal("\e[36m[t] El árbol: el canario de la edición de una publicación\e[39m");
        $route = 'publications-admin-actions-edit';
        $handler = 'Publications\\Controllers\\PublicationsController::action';
        $mapperUpdate = 'Publications\\Mappers\\PublicationMapper::update';
        $baseUpdate = 'PiecesPHP\\Core\\BaseEntityMapper::update';
        $pairName = 'Publications\\Mappers\\PublicationMapper:updated';
        $listenerFile = 'app/classes/SystemApprovals/Util/SystemApprovalManager.php';
        //Lo que cuelga del escuchador de SystemApprovalManager: sin el módulo no se registra y el caso no se mide.
        $sinAprobaciones = \Terminal\ConfigConditions::unmet('constant:SYSTEM_APPROVALS_MODULE');
        $checkAprobaciones = function (bool $condition, string $name, string $detail = '') use ($check, $sinAprobaciones): void {
            if ($sinAprobaciones !== null) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m " . explode(' ', $name)[0] . ": {$sinAprobaciones}.");
                return;
            }
            $check($condition, $name, $detail);
        };
        $started = hrtime(true);
        $tree = Flow::trace('route', $route);
        $cold = round((hrtime(true) - $started) / 1e6, 1);
        $started = hrtime(true);
        $again = Flow::trace('route', $route);
        $warm = round((hrtime(true) - $started) / 1e6, 1);
        echoTerminal("   en frío (con los índices) {$cold} ms; en caliente {$warm} ms; pasos " . count($tree['steps'] ?? []) . '; ' . $show($tree['counts'] ?? null));
        $check(($tree['entry']['handler'] ?? null) === $handler && ($tree['entry']['requireLogin'] ?? null) === true && ($tree['module']['switch'] ?? null) === 'PUBLICATIONS_MODULE' && ($tree['access']['requireLogin'] ?? null) === true, 't1 la entrada: el manejador, el acceso y el interruptor que la guarda', $show([$tree['entry'] ?? null, $tree['module'] ?? null]));
        $table = Atlas::tableIndex()->tableOfMapper('Publications\\Mappers\\PublicationMapper');
        $first = $tree['steps'][0] ?? [];
        $check($first['id'] === $handler && in_array($table, array_column((array) $first['writes'], 'table'), true), "t2 el manejador escribe en su tabla ({$table})", $show($first['writes'] ?? null));
        $update = $fullOf($tree, $mapperUpdate);
        $check($update !== null && ($update['parent'] ?? null) === 1 && str_contains((string) ($update['via']['at'] ?? ''), 'PublicationsController.php:'), 't3 PublicationMapper::update cuelga del manejador, por su llamada directa', $show($update));
        $base = $fullOf($tree, $baseUpdate);
        $emit = null;
        foreach ((array) ($base['emits'] ?? []) as $item) {
            if ($item['pair'] === $pairName) {
                $emit = $item;
            }
        }
        $checkAprobaciones($base !== null && $emit !== null && str_starts_with((string) ($emit['listeners'][0]['at'] ?? ''), $listenerFile . ':'), "t4 BaseEntityMapper::update emite {$pairName} («por clase», por el receptor de la cadena) con el escuchador de SystemApprovalManager", $show($base['emits'] ?? null));
        $chain = [];
        for ($current = $base; is_array($current); $current = $current['parent'] !== null ? ($tree['steps'][$current['parent'] - 1] ?? null) : null) {
            $chain[] = $current['id'];
        }
        $check(in_array($mapperUpdate, $chain, true) && end($chain) === $handler, 't5 BaseEntityMapper::update desciende de PublicationMapper::update', $show($chain));
        $closure = null;
        foreach ($tree['steps'] ?? [] as $step) {
            if (($step['via']['type'] ?? null) === Flow::VIA_EVENT && ($step['via']['name'] ?? null) === $pairName) {
                $closure = $step;
            }
        }
        $checkAprobaciones($closure !== null && str_starts_with((string) $closure['id'], $listenerFile . ':') && $closure['parent'] === ($base['number'] ?? -1) && ($closure['via']['precision'] ?? null) === EventIndex::LIVE, 't6 la closure de SystemApprovalManager cuelga de BaseEntityMapper::update por «evento», precisión «vivo»', $show($closure));
        $approvalTable = Atlas::tableIndex()->tableOfMapper('SystemApprovals\\Mappers\\SystemApprovalsMapper');
        $closureWrites = (array) ($closure['writes'] ?? []);
        $resolved = in_array($approvalTable, array_column($closureWrites, 'table'), true);
        $update83 = array_filter($closureWrites, fn(array $write): bool => $write['operation'] === 'update');
        $checkAprobaciones($resolved || $update83 !== [], 't7 la closure escribe: ' . ($resolved ? "en {$approvalTable}" : "un update «dinámica» (la tabla, {$approvalTable}, no se resuelve: el receptor sale de un retorno condicional)"), $show($closureWrites));
        $check(($again['steps'] ?? null) == ($tree['steps'] ?? null), 't8 la segunda pasada da lo mismo');
        $writes = Flow::writesThroughEvents($route);
        $throughEvent = [];
        foreach ($writes['tables'] ?? [] as $items) {
            foreach ($items as $item) {
                if ($item['through'] === Flow::VIA_EVENT && str_starts_with((string) $item['at'], $listenerFile . ':')) {
                    $throughEvent[] = $item;
                }
            }
        }
        $constructor = $fullOf($tree, 'SystemApprovals\\Util\\SystemApprovalManager::__construct');
        $atConstructor = array_filter((array) ($constructor['writes'] ?? []), fn(array $item): bool => str_starts_with((string) $item['at'], $listenerFile . ':'));
        $checkAprobaciones($throughEvent !== [] && ($writes['throughEvents'] ?? 0) >= 1 && ($throughEvent[0]['caller'] ?? null) === ($closure['id'] ?? false), 't9 writesThroughEvents da la escritura del escuchador, alcanzada por «evento» y atribuida a su closure', $show([$throughEvent, $writes['throughEvents'] ?? null]));
        $check($constructor !== null && $atConstructor === [], 't10 DISCRIMINANTE: SystemApprovalManager::__construct, que registra el escuchador (y está en el árbol por init()), no se queda con su escritura', $show($constructor['writes'] ?? null));
        $atlasWrites = Atlas::writes($route) ?? [];
        $rows = [];
        foreach ((array) ($atlasWrites['tables'] ?? []) as $writeTable => $items) {
            foreach ((array) $items as $item) {
                $rows[] = $writeTable . '|' . $item['at'] . '|' . $item['operation'];
            }
        }
        $atListener = array_values(array_filter(array_merge(...array_values((array) ($atlasWrites['tables'] ?? []))), fn(array $item): bool => str_starts_with((string) $item['at'], $listenerFile . ':')));
        $checkAprobaciones(count($rows) === count(array_unique($rows)) && $atListener !== [] && array_unique(array_column($atListener, 'through')) === [Flow::VIA_EVENT] && count(array_unique(array_column($atListener, 'at'))) === count($atListener), 't11 DISCRIMINANTE: Atlas::writes da cada sitio una vez por tabla y operación, y la escritura de SystemApprovalManager solo por «evento» (la closure del listen() no es de __construct)', $show([array_count_values($rows), $atListener]));
        $check(($atlasWrites['throughEvents'] ?? null) === count(array_unique(array_map(fn(array $item): string => $item['at'] . '|' . $item['operation'], array_filter(array_merge(...array_values((array) ($atlasWrites['tables'] ?? []))), fn(array $item): bool => ($item['through'] ?? Flow::VIA_CALL) !== Flow::VIA_CALL)))), 't12 throughEvents cuenta escrituras (sitio y operación), no filas por tabla', $show($atlasWrites['throughEvents'] ?? null));
        $organizationsRoute = 'organizations-admin-actions-edit';
        $organizationsPair = 'Organizations\\Mappers\\OrganizationMapper:updated';
        if (isset(get_routes()[$organizationsRoute])) {
            $organizationsTree = Flow::trace('route', $organizationsRoute);
            $organizationsBase = $fullOf($organizationsTree, $baseUpdate);
            $organizationsWrites = Atlas::writes($organizationsRoute) ?? [];
            $check($organizationsBase !== null && in_array($organizationsPair, array_column((array) ($organizationsBase['emits'] ?? []), 'pair'), true) && $fullOf($organizationsTree, 'Organizations\\Mappers\\OrganizationMapper::update') !== null, "t13 DISCRIMINANTE: {$organizationsRoute} llega por OrganizationMapper::update → parent:: → parent:: a BaseEntityMapper::update, que emite {$organizationsPair}", $show(array_column($organizationsTree['steps'] ?? [], 'id')));
            $checkAprobaciones(array_filter((array) ($organizationsWrites['tables'][$approvalTable] ?? []), fn(array $item): bool => ($item['through'] ?? null) === Flow::VIA_EVENT) !== [], "t14 y Atlas::writes de {$organizationsRoute} llega a {$approvalTable} por «evento»", $show(array_keys((array) ($organizationsWrites['tables'] ?? []))));
        } else {
            echoTerminal("   NO APLICA t13-t14: la ruta {$organizationsRoute} no está registrada (Organizaciones apagado)");
        }
        echoTerminal(' ');

        echoTerminal("\e[36m[v] El árbol: símbolo, evento, cola y tarea\e[39m");
        $symbolRun = Flow::trace('symbol', $mapperUpdate, 2);
        $checkAprobaciones(($symbolRun['steps'][0]['id'] ?? null) === $mapperUpdate && $fullOf($symbolRun, $baseUpdate) !== null && in_array(Flow::VIA_EVENT, array_column(array_column($symbolRun['steps'] ?? [], 'via'), 'type'), true), 'v1 symbol: desde PublicationMapper::update, con profundidad 2, llega al emisor y despliega el escuchador', $show($symbolRun['counts'] ?? null));
        $updated = Flow::trace('event', 'updated');
        $checkAprobaciones(($updated['steps'] ?? null) === [] && in_array($pairName, array_column($updated['candidates'] ?? [], 'pair'), true), 'v2 «updated» solo da candidatos, entre ellos el de PublicationMapper', $show($updated['candidates'] ?? null));
        $pairRun = Flow::trace('event', $pairName);
        $checkAprobaciones(str_starts_with((string) ($pairRun['steps'][0]['id'] ?? ''), $listenerFile . ':') && ($pairRun['steps'][0]['via']['type'] ?? null) === Flow::VIA_EVENT, 'v3 el par despliega la closure de SystemApprovalManager', $show($pairRun['steps'][0] ?? null));
        $silent = Flow::trace('event', 'Backups:BackupCreated');
        $check(!isset($silent['error']) && ($silent['steps'] ?? null) === [] && ($silent['counts']['eventsWithoutListeners'] ?? null) === 1, 'v4 Backups:BackupCreated, sin escuchador: vacío y contado', $show($silent['counts'] ?? null));
        $queue = Flow::trace('event', \PiecesPHP\Core\TestQueueRequest::QUEUE_NAME);
        $check(($queue['steps'][0]['via']['type'] ?? null) === Flow::VIA_QUEUE && str_starts_with((string) ($queue['steps'][0]['id'] ?? ''), 'app/core/extensions/queues.php:'), 'v5 una cola despliega su manejador', $show($queue['steps'][0] ?? null));
        $task = Flow::trace('event', 'Procesar la cola');
        $check(($task['steps'][0]['via']['type'] ?? null) === Flow::VIA_TASK && $fullOf($task, 'Terminal\\Tasks\\ProcessQueueTask::processPending') !== null, 'v6 una tarea programada despliega su closure y lo que llama', $show(array_column($task['steps'] ?? [], 'id')));
        $check(is_string(json_encode([$tree, $writes, $symbolRun])), 'v7 todo se serializa a JSON');
        $manualIndex = basepath('app/classes/MySpace/Views/manual/index.php');
        if (is_file($manualIndex)) {
            $manualStep = Flow::trace('symbol', 'MySpace\\Controllers\\MySpaceController::manual', 1)['steps'][0] ?? [];
            $manualViews = array_column($manualStep['renders'] ?? [], 'view');
            $check(array_slice($manualViews, 0, 3) === ['app/view/panel/layout/header.php', 'app/classes/MySpace/Views/manual.php', 'app/view/panel/layout/footer.php'] && ($manualStep['totals']['renders'] ?? null) === 3 + count(require $manualIndex), 'v8 el manual del panel: cabecera, manual.php y pie antes que los capítulos, y el total entero', $show([array_slice($manualViews, 0, 4), $manualStep['totals'] ?? null]));
        } else {
            echoTerminal('   v8 NO APLICA: el árbol no tiene manual generado');
        }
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

})->setDescription('El mapa del código, R6b (ADR 0091): la herramienta flow, sobre un corpus propio (el orden, «ya visto en el paso N», la profundidad que un evento repone, el tope de pasos, los pares sin escuchador y ningún secreto en una faceta) y sobre el árbol (el canario de la edición de una publicación hasta el escuchador de SystemApprovalManager, fijado por símbolo; símbolo, evento, cola y tarea; y los rechazos sin autocarga).')->setEffects([CliActions::EFFECT_FILES])->register();
