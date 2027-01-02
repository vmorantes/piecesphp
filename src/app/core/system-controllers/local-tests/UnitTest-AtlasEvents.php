<?php

//El mapa del código, R6b (ADR 0091): eventos, cola y tareas sobre un corpus y sobre el árbol, la 74 de eventos y la
//marca de escucha en la 78. Escribe solo en su temporal, que borra.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\AtlasMarks;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\EventIndex;
use PiecesPHP\Core\Atlas\SymbolIndex;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-events', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasEvents] Los eventos, la cola y las tareas: emisores, escuchadores y su par\e[39m");
    echoTerminal('');

    $detail = is_array($args) && in_array($args['detalle'] ?? null, ['yes', '1', 'si'], true);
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
    $prefix = SymbolIndex::MARK_PREFIX;

    $dispatcher = <<<'PHP'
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
    public static function defaultDispatch(string $defaultEventName, $payload = null): void
    {
        $event = self::DEFAULT_EVENTS[$defaultEventName];
        self::dispatch($event['context'], $event['event'], $payload);
    }
    public static function defaultListen(string $defaultEventName, callable $callback): void
    {
        $event = self::DEFAULT_EVENTS[$defaultEventName];
        self::listen($event['event'], $callback, $event['context']);
    }
    const ZZ_INIT_NAME = 'ZZ_INIT';
    const ZZ_INIT = ['event' => 'Init', 'context' => 'ZzApp'];
    const ZZ_ADDED_NAME = 'ZZ_ADDED';
    const DEFAULT_EVENTS = [
        self::ZZ_INIT_NAME => self::ZZ_INIT,
        self::ZZ_ADDED_NAME => ['event' => 'added', 'context' => 'ZzAdd'],
    ];
}

class BaseEntityMapper
{
    public function update()
    {
        BaseEventDispatcher::dispatch(get_class($this), 'updated', $this);
        return true;
    }
}
PHP;
    $terminal = <<<'PHP'
<?php
namespace PiecesPHP\Terminal;

class QueueTask
{
    public function __construct(string $name, callable $taskHandler)
    {
    }
    public static function make(string $name, callable $taskHandler): self
    {
        return new self($name, $taskHandler);
    }
    public static function dispatch(string $name, $data = null, int $maxAttempts = 3): ?int
    {
        return null;
    }
}

class CronJobTask
{
    public function __construct(string $name, callable $taskHandler)
    {
    }
    public static function make(string $name, callable $taskHandler): self
    {
        return new self($name, $taskHandler);
    }
}
PHP;
    $service = <<<'PHP'
<?php
namespace Zz;

use PiecesPHP\Core\BaseEntityMapper;
use PiecesPHP\Core\BaseEventDispatcher;

class ZzMapper extends BaseEntityMapper
{
}

class ZzOther extends BaseEntityMapper
{
}

class ZzSilent extends BaseEntityMapper
{
}

class A
{
}

class B
{
}

class ZzService
{
    const CTX = 'ZzCtx';

    public function save(ZzMapper $mapper, ZzOther $other)
    {
        $mapper->update(); //ZZ-CALL-MAPPER
        $other->update();
    }

    public function emit($x)
    {
        BaseEventDispatcher::dispatch('ZzLit', 'lit'); //ZZ-EMIT-LIT
        BaseEventDispatcher::dispatch(self::CTX, 'const'); //ZZ-EMIT-CONST
        BaseEventDispatcher::defaultDispatch(BaseEventDispatcher::ZZ_ADDED_NAME); //ZZ-EMIT-DEFAULT
        BaseEventDispatcher::defaultDispatch('ZZ_NOPE'); //ZZ-EMIT-NOPE
        BaseEventDispatcher::dispatch($x, 'dyn'); //ZZ-EMIT-DYN
        BaseEventDispatcher::dispatch(\Zz\ZzOther::class, 'updated'); //ZZ-EMIT-OTHER
    }

    public function listeners(array $classes, string $ev, string $ctx)
    {
        BaseEventDispatcher::listen('lit', fn() => 1, 'ZzLit'); //ZZ-LISTEN-LIT
        BaseEventDispatcher::listen('const', fn() => 1, self::CTX); //ZZ-LISTEN-CONST
        BaseEventDispatcher::listen('nocontext', fn() => 1); //ZZ-LISTEN-NOCONTEXT
        BaseEventDispatcher::listen('updated', fn() => 1, \Zz\ZzMapper::class); //ZZ-LISTEN-CLASS
        foreach ($classes as $class) {
            BaseEventDispatcher::listen('livev', fn() => 1, $class); //ZZ-LISTEN-LIVE
            BaseEventDispatcher::listen('updated', fn() => 1, $class); //ZZ-LISTEN-LIVE-UPDATED
        }
        //PREFIXescucha ZzLit:lit
        BaseEventDispatcher::listen($ev, fn() => 1, $ctx); //ZZ-LISTEN-MARKED
        //PREFIXescucha ZzLit-sin-par
        BaseEventDispatcher::listen($ev, fn() => 1, $ctx); //ZZ-LISTEN-BADMARK
        //PREFIXescucha ZzLit:lit
        BaseEventDispatcher::listen('lit', fn() => 1, 'ZzLit'); //ZZ-LISTEN-UNAPPLIED
        //PREFIXescucha ZzNadie:nada
        BaseEventDispatcher::listen($ev, fn() => 1, $ctx); //ZZ-LISTEN-SILENT
        //PREFIXescucha \Zz\ZzSilent:updated
        BaseEventDispatcher::listen($ev, fn() => 1, $ctx); //ZZ-LISTEN-BYCLASS-MARK
        BaseEventDispatcher::listen($ev, fn() => 1, $ctx); //ZZ-LISTEN-DYN
    }

    public function other($obj)
    {
        $obj->make('zz-no-es-cola'); //ZZ-BYNAME
    }
}
PHP;
    $service = str_replace('PREFIX', $prefix, $service);
    $tasks = <<<'PHP'
<?php

use PiecesPHP\Core\BaseEventDispatcher;
use PiecesPHP\Terminal\CronJobTask;
use PiecesPHP\Terminal\QueueTask;

BaseEventDispatcher::defaultListen(BaseEventDispatcher::ZZ_INIT_NAME, function () { //ZZ-LISTEN-DEFAULT
});

$handlers = [QueueTask::make('zz-queue', fn($data) => true)]; //ZZ-QUEUE-HANDLER
QueueTask::dispatch('zz-queue', ['a' => 1]); //ZZ-QUEUE-EMIT
$cronjobs = [CronJobTask::make('Zz tarea', fn() => true)]; //ZZ-CRON
if (ZZ_ON) {
    $cronjobs[] = CronJobTask::make('Zz condicional', fn() => true); //ZZ-CRON-IF
}
$cronjobs[] = new CronJobTask('Zz con new', fn() => true); //ZZ-CRON-NEW
PHP;
    $outside = "<?php\nuse PiecesPHP\\Core\\BaseEventDispatcher;\n\nBaseEventDispatcher::defaultDispatch(BaseEventDispatcher::ZZ_INIT_NAME, null); //ZZ-OUTSIDE\nBaseEventDispatcher::dispatch('ZzOut', 'out'); //ZZ-OUTSIDE-LIT\n";
    $files = [
        'app/core/BaseEventDispatcher.php' => $dispatcher,
        'app/core/Terminal.php' => $terminal,
        'app/Zz/ZzService.php' => $service,
        'app/config/tasks.php' => $tasks,
        'index.php' => $outside,
    ];
    $lineOf = function (string $file, string $needle) use ($files): int {
        foreach (explode("\n", $files[$file]) as $number => $text) {
            if (str_contains($text, $needle)) {
                return $number + 1;
            }
        }
        return 0;
    };
    $liveBase = [
        'listeners' => [
            'ZzApp' => ['Init' => 1],
            'ZzLit' => ['lit' => 1],
            'ZzCtx' => ['const' => 1],
            'Zz\\ZzMapper' => ['updated' => 1],
            'Zz\\A' => ['livev' => 1],
            'Zz\\B' => ['livev' => 1],
            '5f3a1b2c4d5e6' => ['nocontext' => 1],
        ],
        'defaultEvents' => ['ZZ_INIT' => ['event' => 'Init', 'context' => 'ZzApp'], 'ZZ_ADDED' => ['event' => 'added', 'context' => 'ZzAdd']],
        'queues' => ['zz-queue'],
        'cronjobs' => ['Zz tarea', 'Zz con new'],
    ];

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-events-' . bin2hex(random_bytes(4));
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
        $index = EventIndex::build($graph, $root, $tokenIndex, $liveBase);
        $site = function (array $built, string $file, string $needle) use ($lineOf): ?array {
            foreach ([...$built['emitters'], ...$built['listeners']] as $item) {
                if ($item['at'] === $file . ':' . $lineOf($file, $needle)) {
                    return $item;
                }
            }
            return null;
        };
        $svc = 'app/Zz/ZzService.php';
        $cfg = 'app/config/tasks.php';

        echoTerminal("\e[36m[a] Emisores: literal, constante, por defecto, por clase y dinámico\e[39m");
        $lit = $site($index, $svc, 'ZZ-EMIT-LIT');
        $const = $site($index, $svc, 'ZZ-EMIT-CONST');
        $default = $site($index, $svc, 'ZZ-EMIT-DEFAULT');
        $check(($lit['precision'] ?? null) === EventIndex::LITERAL && ($lit['pairs'] ?? null) === ['ZzLit:lit'] && ($lit['symbol'] ?? null) === 'Zz\\ZzService::emit', 'a1 dispatch(\'ZzLit\', \'lit\'): literal, con su símbolo', $show($lit));
        $check(($const['precision'] ?? null) === EventIndex::CONSTANT && ($const['pairs'] ?? null) === ['ZzCtx:const'], 'a2 dispatch(self::CTX, …): constante', $show($const));
        $check(($default['precision'] ?? null) === EventIndex::CONSTANT && ($default['pairs'] ?? null) === ['ZzAdd:added'] && ($default['defaultEvent'] ?? null) === 'ZZ_ADDED', 'a3 DISCRIMINANTE: defaultDispatch(CONSTANTE): el par sale de DEFAULT_EVENTS por tokens', $show($default));
        $nope = $site($index, $svc, 'ZZ-EMIT-NOPE');
        $dyn = $site($index, $svc, 'ZZ-EMIT-DYN');
        $check(($nope['precision'] ?? null) === EventIndex::DYNAMIC && str_contains((string) ($nope['reason'] ?? ''), 'no está en DEFAULT_EVENTS') && ($dyn['precision'] ?? null) === EventIndex::DYNAMIC && str_contains((string) ($dyn['reason'] ?? ''), 'el contexto'), 'a4 un nombre por defecto que no existe y un contexto variable: dinámicos, con su motivo', $show([$nope, $dyn]));
        $internal = array_filter([...$index['emitters'], ...$index['listeners']], fn(array $item): bool => str_starts_with($item['symbol'], 'PiecesPHP\\Core\\BaseEventDispatcher::') || str_starts_with($item['symbol'], 'PiecesPHP\\Terminal\\'));
        $check($internal === [], 'a5 DISCRIMINANTE: las llamadas de la propia API (self::dispatch en defaultDispatch, new self en make) no son sitios', $show($internal));
        $byClassEmitter = array_values(array_filter($index['emitters'], fn(array $item): bool => $item['symbol'] === 'PiecesPHP\\Core\\BaseEntityMapper::update'));
        $check(count($byClassEmitter) === 1 && $byClassEmitter[0]['precision'] === EventIndex::BY_CLASS && $byClassEmitter[0]['byClass'] === 'PiecesPHP\\Core\\BaseEntityMapper' && $byClassEmitter[0]['pairs'] === [], 'a6 dispatch(get_class($this), \'updated\'): «por clase», sin par propio', $show($byClassEmitter));
        echoTerminal(' ');

        echoTerminal("\e[36m[b] Por clase: se despliega por el receptor, solo en los pares con escuchador\e[39m");
        $mapperPair = $index['pairs']['Zz\\ZzMapper:updated'] ?? null;
        $calls = array_column((array) ($mapperPair['emitters'][0]['calls'] ?? []), 'at');
        $check($mapperPair !== null && count($mapperPair['emitters']) === 1 && $mapperPair['emitters'][0]['precision'] === EventIndex::BY_CLASS && $calls === [$svc . ':' . $lineOf($svc, 'ZZ-CALL-MAPPER')], 'b1 DISCRIMINANTE: Zz\\ZzMapper:updated tiene de emisor el update() de BaseEntityMapper, por la llamada $mapper->update() (no la de ZzOther)', $show($mapperPair));
        $otherPair = $index['pairs']['Zz\\ZzOther:updated'] ?? null;
        $check(is_array($otherPair) && count($otherPair['emitters']) === 1 && $otherPair['emitters'][0]['precision'] === EventIndex::CONSTANT && !isset($index['pairs']['PiecesPHP\\Core\\BaseEntityMapper:updated']), 'b2 DISCRIMINANTE: sin escuchador, el par por clase no se despliega (Zz\\ZzOther:updated solo tiene su emisor literal, aunque ZzOther se actualiza)', $show($otherPair));
        $check(in_array('Zz\\ZzMapper', $index['byClass']['PiecesPHP\\Core\\BaseEntityMapper'] ?? [], true) && EventIndex::emits($index, 'Zz\\ZzSilent', 'updated') && !EventIndex::emits($index, 'Zz\\ZzService', 'updated'), 'b3 emits(): una subclase de BaseEntityMapper recibe «updated» por clase; una clase que no lo es, no', $show($index['byClass']));
        echoTerminal(' ');

        echoTerminal("\e[36m[c] Escuchadores: literal, constante, por defecto, sin contexto, vivo y anotada\e[39m");
        $lLit = $site($index, $svc, 'ZZ-LISTEN-LIT');
        $lConst = $site($index, $svc, 'ZZ-LISTEN-CONST');
        $lClass = $site($index, $svc, 'ZZ-LISTEN-CLASS');
        $lDefault = $site($index, $cfg, 'ZZ-LISTEN-DEFAULT');
        $check(($lLit['pairs'] ?? null) === ['ZzLit:lit'] && ($lConst['pairs'] ?? null) === ['ZzCtx:const'] && ($lConst['precision'] ?? null) === EventIndex::CONSTANT && ($lClass['pairs'] ?? null) === ['Zz\\ZzMapper:updated'] && ($lDefault['pairs'] ?? null) === ['ZzApp:Init'] && ($lDefault['precision'] ?? null) === EventIndex::CONSTANT, 'c1 listen() en el orden (evento, callback, contexto); defaultListen() por DEFAULT_EVENTS', $show([$lLit, $lConst, $lClass, $lDefault]));
        $noContext = $site($index, $svc, 'ZZ-LISTEN-NOCONTEXT');
        $check(($noContext['noContext'] ?? null) === true && ($noContext['precision'] ?? null) === EventIndex::DYNAMIC && str_contains((string) ($noContext['reason'] ?? ''), 'uniqid'), 'c2 DISCRIMINANTE: listen() sin contexto sale con noContext y su motivo', $show($noContext));
        $live = $site($index, $svc, 'ZZ-LISTEN-LIVE');
        $check(($live['precision'] ?? null) === EventIndex::LIVE && ($live['pairs'] ?? null) === ['Zz\\A:livev', 'Zz\\B:livev'], 'c3 DISCRIMINANTE: el listen() de contexto variable y evento «livev» se resuelve por lo vivo con sus dos contextos', $show($live));
        $withoutLive = EventIndex::build($graph, $root, $tokenIndex);
        $check(($site($withoutLive, $svc, 'ZZ-LISTEN-LIVE')['precision'] ?? null) === EventIndex::DYNAMIC, 'c4 sin lo vivo, el mismo sitio es dinámico');
        $ambiguousLive = $liveBase;
        $ambiguousLive['listeners']['Zz\\C'] = ['zzev' => 1];
        $dynCount = count(array_filter(EventIndex::build($graph, $root, $tokenIndex, $ambiguousLive)['listeners'], fn(array $item): bool => $item['precision'] === EventIndex::LIVE));
        $check($dynCount === 1, 'c5 un vivo que no casa por evento ni por contexto resuelto con ningún sitio no resuelve nada más', (string) $dynCount);
        $fits = function (array $extra) use ($graph, $root, $tokenIndex, $liveBase, $site, $svc): array {
            $live = $liveBase;
            $live['listeners'] = $extra + $live['listeners'];
            $built = EventIndex::build($graph, $root, $tokenIndex, $live);
            return [$site($built, $svc, 'ZZ-LISTEN-LIVE-UPDATED'), $site($built, $svc, 'ZZ-LISTEN-LIVE'), EventIndex::failures($built, $live)['failures']];
        };
        [$updatedSite] = $fits(['Zz\\ZzOther' => ['updated' => 1]]);
        $check(($updatedSite['precision'] ?? null) === EventIndex::LIVE && ($updatedSite['pairs'] ?? null) === ['Zz\\ZzOther:updated'], 'c3b un vivo «updated» de una subclase de BaseEntityMapper (que lo emite por clase) se atribuye al escuchador que solo casa por el evento', $show($updatedSite));
        [$serviceSite, , $serviceFailures] = $fits(['Zz\\ZzService' => ['updated' => 1]]);
        $check(($serviceSite['precision'] ?? null) === EventIndex::DYNAMIC && count(array_filter($serviceFailures, fn(string $failure): bool => str_contains($failure, 'escuchador vivo sin sitio: Zz\\ZzService:updated'))) === 1, 'c3c DISCRIMINANTE: un vivo «updated» de una clase de src/app que no es de la familia de BaseEntityMapper no se atribuye: la 74 falla', $show([$serviceSite, $serviceFailures]));
        [, $vendorSite, $vendorFailures] = $fits(['Vendor\\Foo\\BarMapper' => ['livev' => 1]]);
        $check(($vendorSite['pairs'] ?? null) === ['Zz\\A:livev', 'Zz\\B:livev'] && count(array_filter($vendorFailures, fn(string $failure): bool => str_contains($failure, 'escuchador vivo sin sitio: Vendor\\Foo\\BarMapper:livev'))) === 1, 'c3d DISCRIMINANTE: un vivo cuyo contexto no es una clase de src/app (Vendor\\Foo\\BarMapper) no se atribuye por el evento: la 74 falla', $show([$vendorSite, $vendorFailures]));
        $marked = $site($index, $svc, 'ZZ-LISTEN-MARKED');
        $check(($marked['precision'] ?? null) === EventIndex::ANNOTATED && ($marked['pairs'] ?? null) === ['ZzLit:lit'] && ($marked['annotatedBy'] ?? null) === $svc . ':' . ($lineOf($svc, 'ZZ-LISTEN-MARKED') - 1), 'c6 DISCRIMINANTE: la marca de escucha anota el listen() dinámico de su sentencia', $show($marked));
        $badMarked = $site($index, $svc, 'ZZ-LISTEN-BADMARK');
        $plain = $site($index, $svc, 'ZZ-LISTEN-DYN');
        $check(($badMarked['precision'] ?? null) === EventIndex::DYNAMIC && ($plain['precision'] ?? null) === EventIndex::DYNAMIC, 'c7 una marca mal formada no anota, y sin marca sigue dinámico', $show([$badMarked, $plain]));
        echoTerminal(' ');

        echoTerminal("\e[36m[d] La cola, las tareas, src/index.php y lo que no se cuenta\e[39m");
        $queue = $index['queues']['zz-queue'] ?? null;
        $check($queue !== null && array_column($queue['emitters'], 'at') === [$cfg . ':' . $lineOf($cfg, 'ZZ-QUEUE-EMIT')] && array_column($queue['handlers'], 'at') === [$cfg . ':' . $lineOf($cfg, 'ZZ-QUEUE-HANDLER')], 'd1 la cola une su dispatch() con su make()', $show($queue));
        $check(array_keys($index['cronjobs']) === ['Zz con new', 'Zz condicional', 'Zz tarea'] && ($index['cronjobs']['Zz condicional'][0]['conditional'] ?? null) === true && ($index['cronjobs']['Zz tarea'][0]['conditional'] ?? null) === false, 'd2 las tareas, con make() y con new; la de dentro de un if, «conditional»', $show($index['cronjobs']));
        $outsideInit = array_values(array_filter($index['pairs']['ZzApp:Init']['emitters'] ?? [], fn(array $item): bool => $item['outside']));
        $check(count($outsideInit) === 1 && $outsideInit[0]['at'] === 'index.php:' . $lineOf('index.php', 'ZZ-OUTSIDE') && in_array('fuera del universo: src/index.php:' . $lineOf('index.php', 'ZZ-OUTSIDE'), $index['outsideUniverse'], true) && isset($index['pairs']['ZzOut:out']), 'd3 DISCRIMINANTE: src/index.php, fuera del universo, emite ZzApp:Init (por defecto) y ZzOut:out (literal)', $show(['par' => $index['pairs']['ZzApp:Init'] ?? null, 'fuera' => $index['outsideUniverse']]));
        $check(count($index['notSeen']) === 1 && $index['notSeen'][0]['at'] === $svc . ':' . $lineOf($svc, 'ZZ-BYNAME') && array_filter([...$index['emitters'], ...$index['listeners']], fn(array $item): bool => $item['at'] === $index['notSeen'][0]['at']) === [], 'd4 DISCRIMINANTE: $obj->make() «por nombre» no es un sitio de la cola ni de las tareas: va a notSeen, una vez', $show($index['notSeen']));
        $coverage = $index['coverage'];
        $check($coverage['total'] === count($index['emitters']) + count($index['listeners']) && $coverage['resolved'] === $coverage['total'] - count($index['unresolved']) && array_sum($coverage['emitters']) + array_sum($coverage['listeners']) === $coverage['total'] && $coverage['noContext'] === 1 && $coverage['live'] === 1, 'd5 la cobertura suma los sitios; un sin contexto y un vivo', $show($coverage));
        $check(array_filter($index['unresolved'], fn(array $item): bool => $item['reason'] === '') === [] && is_string(json_encode($index)), 'd6 todo lo no resuelto lleva motivo, y el índice se serializa');
        echoTerminal(' ');

        echoTerminal("\e[36m[e] La 74 de eventos: failures()\e[39m");
        $base = EventIndex::failures($index, $liveBase);
        $noContextFailure = array_values(array_filter($base['failures'], fn(string $failure): bool => str_contains($failure, 'sin contexto')));
        $check(count($base['failures']) === 1 && count($noContextFailure) === 1 && count($base['info']) === 1 && str_contains($base['info'][0], 'Zz condicional'), 'e1 DISCRIMINANTE: con lo vivo del corpus, solo falla el listen() sin contexto (su uniqid no cuenta como vivo sin sitio); la tarea condicional no registrada es INFO', $show($base));
        $extraLive = $liveBase;
        $extraLive['listeners']['ZzFantasma'] = ['boo' => 2];
        $extra = EventIndex::failures(EventIndex::build($graph, $root, $tokenIndex, $extraLive), $extraLive);
        $check(count(array_filter($extra['failures'], fn(string $failure): bool => str_contains($failure, 'escuchador vivo sin sitio: ZzFantasma:boo'))) === 1, 'e2 DISCRIMINANTE: un escuchador vivo que ningún sitio registra falla', $show($extra));
        $catalogLive = $liveBase;
        $catalogLive['defaultEvents']['ZZ_ADDED']['context'] = 'ZzOtro';
        $catalog = EventIndex::failures($index, $catalogLive);
        $check(count(array_filter($catalog['failures'], fn(string $failure): bool => str_contains($failure, 'DEFAULT_EVENTS'))) === 1, 'e3 DISCRIMINANTE: DEFAULT_EVENTS por tokens distinto del vivo falla', $show($catalog));
        $queueLive = $liveBase;
        $queueLive['queues'] = ['zz-otra'];
        $queueFailures = EventIndex::failures($index, $queueLive)['failures'];
        $check(count(array_filter($queueFailures, fn(string $failure): bool => str_contains($failure, '«zz-otra»') || str_contains($failure, '«zz-queue»'))) === 2, 'e4 DISCRIMINANTE: la cola viva distinta de la del índice falla por los dos lados', $show($queueFailures));
        $cronLive = $liveBase;
        $cronLive['cronjobs'] = ['Zz tarea'];
        $cronFailures = EventIndex::failures($index, $cronLive)['failures'];
        $check(count(array_filter($cronFailures, fn(string $failure): bool => str_contains($failure, '«Zz con new»'))) === 1, 'e5 DISCRIMINANTE: una tarea del índice, sin condición, que no se registró falla', $show($cronFailures));
        echoTerminal(' ');

        echoTerminal("\e[36m[f] La marca de escucha en la 78\e[39m");
        $collected = AtlasMarks::collect($store);
        $listenMarks = array_values(array_filter($collected[$svc] ?? [], fn(array $mark): bool => $mark['type'] === EventIndex::MARK_TYPE));
        $result = AtlasMarks::check($collected, $graph, [], null, null, $index);
        $failuresAt = function (array $failures, string $needle) use ($svc, $lineOf): array {
            $line = $lineOf($svc, $needle) - 1;
            return array_values(array_filter($failures, fn(string $failure): bool => str_starts_with($failure, "{$svc}:{$line}:")));
        };
        $check(count($listenMarks) === 5 && $result['malformed'] === 1 && count($failuresAt($result['failures'], 'ZZ-LISTEN-BADMARK')) === 1, 'f1 DISCRIMINANTE: «ZzLit-sin-par» (pasa la expresión de SymbolIndex) es una marca mal formada en la 78', $show($result['failures']));
        $check(count($failuresAt($result['failures'], 'ZZ-LISTEN-UNAPPLIED')) === 1 && str_contains($failuresAt($result['failures'], 'ZZ-LISTEN-UNAPPLIED')[0], 'no anota'), 'f2 DISCRIMINANTE: sobre un listen() literal no anota nada: falla', $show($result['failures']));
        $check(count($failuresAt($result['failures'], 'ZZ-LISTEN-SILENT')) === 1 && str_contains($failuresAt($result['failures'], 'ZZ-LISTEN-SILENT')[0], 'nadie emite'), 'f3 DISCRIMINANTE: un par que nadie emite falla', $show($result['failures']));
        $check($failuresAt($result['failures'], 'ZZ-LISTEN-MARKED') === [] && $failuresAt($result['failures'], 'ZZ-LISTEN-BYCLASS-MARK') === [] && count($result['failures']) === 3 && ($result['byType']['escucha'] ?? null) === 4, 'f4 la buena y la de una subclase de BaseEntityMapper (emitida por clase) no fallan: 3 fallos en total', $show($result));
        $formOnly = AtlasMarks::check($collected, $graph, []);
        $check(count($formOnly['failures']) === 1 && $formOnly['malformed'] === 1, 'f5 sin eventos, la 78 solo mira la forma de la marca de escucha', $show($formOnly['failures']));
        $check(EventIndex::parseMarkValue('\\Zz\\ZzMapper:updated') === ['context' => 'Zz\\ZzMapper', 'event' => 'updated', 'class' => true] && EventIndex::parseMarkValue('ZzLit:lit') !== null && EventIndex::parseMarkValue('Zz\\ZzMapper:updated') === null && EventIndex::parseMarkValue('a:b:c') === null && EventIndex::parseMarkValue(':b') === null, 'f6 la forma: contexto:evento, y un contexto de clase con su \\ inicial');
        echoTerminal(' ');

        echoTerminal("\e[36m[r] El árbol, con canarios por símbolo y lo vivo\e[39m");
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $liveReal = EventIndex::live();
        $real = EventIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get(), $liveReal);
        $cov = $real['coverage'];
        echoTerminal("   {$real['milliseconds']} ms; sitios resueltos: {$cov['resolved']} de {$cov['total']}; fuera del universo: {$cov['outside']}; vivos: {$cov['live']}; no vistos: {$cov['notSeen']}");
        echoTerminal('   emisores: ' . $show($cov['emitters']) . '; escuchadores: ' . $show($cov['listeners']));
        if ($detail) {
            foreach ([...$real['emitters'], ...$real['listeners']] as $item) {
                echoTerminal("   {$item['at']} [{$item['kind']} {$item['role']}] {$item['precision']} " . implode(', ', $item['pairs'] ?: [(string) $item['event']]));
            }
            foreach ($real['notSeen'] as $item) {
                echoTerminal("   NO VISTO {$item['at']} {$item['symbol']}: {$item['reason']}");
            }
        }
        $handlers = include $src . '/' . EventIndex::CANARY_LIVE['configurations'];
        $mappers = [];
        $enabled = 0;
        foreach (is_array($handlers) ? $handlers : [] as $handler) {
            //Solo los manejadores encendidos registran su escuchador (SystemApprovalManager mira isEnabled()).
            if (!is_string($handler) || !class_exists($handler) || (method_exists($handler, 'isEnabled') && !$handler::isEnabled())) {
                continue;
            }
            $enabled++;
            $mappers[] = (string) (new \ReflectionClass($handler))->getStaticPropertyValue('MAPPER_NAME');
        }
        $canaries = EventIndex::canaryFailures($real, \PiecesPHP\Core\TestQueueRequest::QUEUE_NAME, $mappers, $liveReal);
        $check(count($mappers) === $enabled && $canaries === [], 'r1 los canarios por símbolo: literal, por defecto, por clase (con PublicationMapper::save), INIT_ROUTES desde src/index.php, el vivo de SystemApprovalManager con los mappers de configurations.php y la cola de prueba', $show(['fallos' => $canaries, 'mappers' => $mappers]));
        $broken = $real;
        $broken['emitters'] = array_values(array_filter($real['emitters'], fn(array $item): bool => $item['symbol'] !== EventIndex::CANARY_LITERAL['symbol']));
        $broken['queues'] = [];
        //El canario vivo es el escuchador de SystemApprovalManager: sin el módulo no hay mapper que quitar.
        $sinAprobaciones = \Terminal\ConfigConditions::unmet('constant:SYSTEM_APPROVALS_MODULE');
        if ($sinAprobaciones !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m r2: {$sinAprobaciones}.");
        } else {
            $check(count(EventIndex::canaryFailures($broken, \PiecesPHP\Core\TestQueueRequest::QUEUE_NAME)) === 2 && count(EventIndex::canaryFailures($real, \PiecesPHP\Core\TestQueueRequest::QUEUE_NAME, array_slice($mappers, 0, 2))) === 1, 'r2 DISCRIMINANTE: sin el emisor literal ni la cola, dos canarios caen; con un mapper de menos, el vivo cae');
        }
        $liveNoPair = $liveReal;
        unset($liveNoPair['listeners']['Publications\\Mappers\\PublicationMapper']['updated']);
        $realNoPair = EventIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get(), $liveNoPair);
        $noPairFailures = EventIndex::canaryFailures($realNoPair, \PiecesPHP\Core\TestQueueRequest::QUEUE_NAME, null, $liveNoPair);
        $blind = EventIndex::canaryFailures($realNoPair, \PiecesPHP\Core\TestQueueRequest::QUEUE_NAME);
        $check($noPairFailures === [] && isset(EventIndex::canariesNotApplicable($liveNoPair)['byClass']) && count(array_filter($blind, fn(string $failure): bool => str_starts_with($failure, 'canario byClass'))) === 1, 'r2b DISCRIMINANTE: sin escuchador vivo de ' . EventIndex::CANARY_BY_CLASS['pair'] . ' (Publications o SystemApprovals apagado), el canario byClass NO APLICA con su motivo; sin lo vivo, caería', $show([$noPairFailures, $blind, EventIndex::canariesNotApplicable($liveNoPair)]));
        $liveDeaf = $liveReal;
        foreach ($liveDeaf['listeners'] as $context => $events) {
            unset($liveDeaf['listeners'][$context][EventIndex::CANARY_LIVE['event']]);
        }
        $realDeaf = EventIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get(), $liveDeaf);
        $check(EventIndex::canaryFailures($realDeaf, \PiecesPHP\Core\TestQueueRequest::QUEUE_NAME, [], $liveDeaf) === [] && array_keys(EventIndex::canariesNotApplicable($liveDeaf)) === ['byClass', 'live'] && EventIndex::canariesNotApplicable($liveReal) === (isset($liveReal['listeners']['Publications\\Mappers\\PublicationMapper']['updated']) ? [] : EventIndex::canariesNotApplicable($liveReal)), 'r2c sin nadie que escuche «updated» (SystemApprovals apagado), tampoco aplica el vivo; con lo vivo del árbol, aplican', $show(EventIndex::canaryFailures($realDeaf, \PiecesPHP\Core\TestQueueRequest::QUEUE_NAME, [], $liveDeaf)));
        $realFailures = EventIndex::failures($real, $liveReal);
        $check($realFailures['failures'] === [], 'r3 la 74 de eventos sobre el árbol y lo registrado al arrancar: sin fallos', $show($realFailures));
        $liveSites = count(array_filter($real['listeners'], fn(array $item): bool => $item['precision'] === EventIndex::LIVE));
        $liveCount = 0;
        foreach ($liveReal['listeners'] as $events) {
            $liveCount += count($events);
        }
        //El único escuchador de precisión «vivo» es el de SystemApprovalManager: sin el módulo, ese término no se mide.
        if ($sinAprobaciones !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m r4 (el escuchador «vivo» de sitio): {$sinAprobaciones}.");
        }
        $check($liveCount > 0 && array_keys($real['queues']) == $liveReal['queues'] && count($real['cronjobs']) >= count($liveReal['cronjobs']) && ($liveSites >= 1 || $sinAprobaciones !== null), "r4 lo vivo contra el índice: {$liveCount} pares vivos, " . count($liveReal['queues']) . ' cola(s), ' . count($liveReal['cronjobs']) . ' tarea(s)', $show($liveReal));
        $check(is_string(json_encode($real)), 'r5 el resultado del árbol se serializa a JSON');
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

})->setDescription('El mapa del código, R6b (ADR 0091): los eventos, la cola y las tareas (emisores, escuchadores y su par por literal, constante, clase, lo vivo o la marca), la lógica de la 74 de eventos y la marca de escucha en la 78, sobre un corpus propio y con canarios del árbol fijados por símbolo.')->setEffects([CliActions::EFFECT_FILES])->register();
