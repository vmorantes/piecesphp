<?php

//El mapa del código, R4 (ADR 0091): qué apaga cada módulo, sobre un corpus propio y cotejado con el framework vivo
//(el conmutador de prueba, que se restaura siempre). Escribe solo en su temporal, que borra.
//@areas nucleo
//@requires-module Publications\PublicationsRoutes

use PiecesPHP\Core\Atlas\ModuleSwitches;
use PiecesPHP\Terminal\CliActions;
use Terminal\Seeding\ModuleSeeder;
use Terminal\Seeding\SeedPlanner;

CliActions::make('unit-tests:core/atlas-modules', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasModules] Qué apaga cada módulo: interruptores, sitios guardados y rutas, por tokens\e[39m");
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

    $files = [
        'app/config/constants.php' => <<<'PHP'
<?php
define('ZZ_ALPHA_MODULE', true);
define('ZZ_BETA_MODULE', true);
define('ZZ_GAMMA', true);
define('ZZ_OFF_MODULE', false);
PHP,
        'app/classes/Zz/ZzRoutes.php' => <<<'PHP'
<?php
namespace Zz;

use PiecesPHP\Core\Route;

class ZzRoutes
{
    const ENABLE = ZZ_ALPHA_MODULE;
    const ENABLE_EXTRA = ZZ_BETA_MODULE;

    private static ?bool $testing = null;

    public static function enabled(): bool
    {
        return self::$testing ?? self::ENABLE; //L-VALUE
    }

    public static function routes($group)
    {
        if (self::ENABLE) { //L-IF
            ZzController::routes($group);
            $group->register([new Route('zz/a', 'x', 'zz-a')]);
        } else {
            log_it('apagado'); //L-ELSE
        }
        if (self::ENABLE_EXTRA) {
            extra_thing(); //L-SUB
        }
        return $group;
    }
}
PHP,
        'app/classes/Zz/ZzController.php' => <<<'PHP'
<?php
namespace Zz;

use PiecesPHP\Core\Route;

class ZzController
{
    public static function routes($group)
    {
        return $group->register([new Route('zz/b', 'y', 'zz-b')]);
    }
}
PHP,
        'app/classes/Zz/Sub/ZzSubRoutes.php' => <<<'PHP'
<?php
namespace Zz\Sub;

use PiecesPHP\Core\Route;

class ZzSubRoutes
{
    const ENABLE = ZZ_BETA_MODULE && \Zz\ZzRoutes::ENABLE;

    public static function routes($group)
    {
        return $group->register([new Route('zz/sub', 'z', 'zz-sub')]);
    }
}
PHP,
        'app/classes/Zz/Lit/ZzLitRoutes.php' => <<<'PHP'
<?php
namespace Zz\Lit;

use PiecesPHP\Core\Route;

class ZzLitRoutes
{
    const ENABLE = true;

    public static function routes($group)
    {
        if (self::ENABLE) {
            $group->register([new Route('zz/lit', 'w', 'zz-lit')]); //L-LIT
        }
        return $group;
    }
}
PHP,
        'app/classes/Zz/Off/ZzOffRoutes.php' => <<<'PHP'
<?php
namespace Zz\Off;

use PiecesPHP\Core\Route;

class ZzOffRoutes
{
    const ENABLE = ZZ_OFF_MODULE;

    public static function routes($group)
    {
        if (self::ENABLE) {
            $group->register([new Route('zz/off', 'v', 'zz-off')]);
        }
        return $group;
    }
}
PHP,
        'app/classes/Zz/Seeds/ZzSeeder.php' => <<<'PHP'
<?php
namespace Zz\Seeds;

use Zz\ZzRoutes;

class ZzSeeder
{
    public function enabled(): bool
    {
        return ZzRoutes::enabled(); //L-SEEDER
    }
}
PHP,
        'app/classes/Zz/Views/zz.php' => <<<'PHP'
<?php if (\Zz\ZzRoutes::ENABLE): ?>
<p>zz encendido</p>
<?php else: ?>
<p>zz apagado</p>
<?php endif; ?>
PHP,
        'app/core/extensions/zz-uses.php' => <<<'PHP'
<?php
use PiecesPHP\Core\Statics\ProtectFileMiddleware;
use PiecesPHP\Terminal\CronJobTask;
use Zz\ZzRoutes;

if (ZzRoutes::ENABLE) {
    CronJobTask::make('Tarea zz', fn () => true); //L-CRON
}
$v = ZZ_ALPHA_MODULE && register_zz(); //L-AND
$w = ZzRoutes::ENABLE ? 'encendido-zz' : 'apagado-zz'; //L-TERN

function zz_early()
{
    if (!ZzRoutes::enabled()) {
        return null;
    }
    ProtectFileMiddleware::protect('zz-dir', []); //L-EARLY
    return true;
}

function zz_early_bare()
{
    if (!\Zz\ZzRoutes::ENABLE) return false;
    zz_bare_rest(); //L-BARE
}

function zz_early_nested($c)
{
    if ($c) {
        if (!\Zz\ZzRoutes::ENABLE) {
            return false;
        }
        zz_nested_inside(); //L-NEST-IN
    }
    zz_nested_after(); //L-NEST-OUT
}

if (ZZ_GAMMA) {
    gamma_thing(); //L-GAMMA
}
if (ZZ_BETA_MODULE) {
    beta_thing(); //L-BETA
}
$saved = ZzRoutes::ENABLE; //L-SAVED
if (ZzRoutes::ENABLE || $other) {
    either(); //L-OR
}
$group->active(ZZ_ALPHA_MODULE); //L-ACTIVE
$any = constant("{$routesClass}::ENABLE"); //L-GENERIC
$anyToo = constant($routesClass . '::ENABLE'); //L-GENERIC2
$notSwitch = constant($routesClass . '::OTHER'); //L-NOT-GENERIC
$method = $index->constant($routesClass . '::ENABLE'); //L-METHOD
$methodByName = $index->constant('ZZ_ALPHA_MODULE'); //L-METHOD-STR
PHP,
    ];
    $lineOf = function (string $file, string $needle) use ($files): int {
        foreach (explode("\n", $files[$file]) as $number => $text) {
            if (str_contains($text, $needle)) {
                return $number + 1;
            }
        }
        return 0;
    };
    $uses = 'app/core/extensions/zz-uses.php';
    $routesFile = 'app/classes/Zz/ZzRoutes.php';
    /** Los sitios de una clave en un archivo que cubren una línea. */
    $sitesAt = fn(?array $module, string $file, int $line): array => array_values(array_filter($module['sites'] ?? [], fn(array $site): bool => $site['file'] === $file && $site['lines'][0] <= $line && $line <= $site['lines'][1]));
    $kinds = fn(array $sites): array => array_map(fn(array $site): string => $site['kind'] . '/' . $site['polarity'], $sites);
    $contentKinds = fn(array $sites): array => array_merge([], ...array_map(fn(array $site): array => array_map(fn(array $item): string => $item['kind'] . ':' . $item['detail'], $site['contents']), $sites));

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-modules-' . bin2hex(random_bytes(4));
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
        foreach ($files as $relative => $code) {
            $directory = dirname($root . '/' . $relative);
            if ((!is_dir($directory) && !mkdir($directory, 0777, true)) || file_put_contents($root . '/' . $relative, $code) === false) {
                throw new \RuntimeException("no se pudo escribir el corpus en {$root}");
            }
        }
        $index = new ModuleSwitches($root);
        $modules = $index->modules();

        //─── a · Los interruptores y su origen ──────────────────────────────────────────────────────────
        echoTerminal('[a] Los interruptores y su origen');
        $alpha = $index->byConstant('ZZ_ALPHA_MODULE');
        $check(($alpha['routesClass'] ?? null) === 'Zz\\ZzRoutes' && ($alpha['origin']['kind'] ?? null) === 'define' && ($alpha['origin']['line'] ?? null) === 2 && ($alpha['enabled'] ?? null) === true,
            'a1 ZZ_ALPHA_MODULE: su clase *Routes, el define de constants.php:2 y encendido', $show($alpha['origin'] ?? null));
        $literal = $index->byConstant('Zz\\Lit\\ZzLitRoutes::ENABLE');
        $check(($literal['origin'] ?? null) === ['kind' => 'literal', 'value' => true] && $sitesAt($literal, 'app/classes/Zz/Lit/ZzLitRoutes.php', $lineOf('app/classes/Zz/Lit/ZzLitRoutes.php', 'L-LIT')) !== [],
            'a2 una ENABLE literal es su propia clave (Clase::ENABLE) y guarda su bloque', $show($literal['origin'] ?? null));
        $off = $index->byConstant('ZZ_OFF_MODULE');
        $check(!isset($modules['ZZ_GAMMA']) && ($off['enabled'] ?? null) === false && in_array('zz-off', array_column($off['routes'] ?? [], 'name'), true),
            'a3 ZZ_GAMMA no es de módulo; ZZ_OFF_MODULE se sabe apagado y sus rutas salen igual por tokens', $show($off['routes'] ?? null));
        $sub = $index->byConstant('Zz\\Sub\\ZzSubRoutes::ENABLE');
        $check(($sub['origin']['kind'] ?? null) === 'expression' && ($sub['origin']['conjunction'] ?? null) === true
            && in_array('Zz\\Sub\\ZzSubRoutes::ENABLE', $alpha['alsoOff'] ?? [], true) && in_array('Zz\\Sub\\ZzSubRoutes::ENABLE', $index->byConstant('ZZ_BETA_MODULE')['alsoOff'] ?? [], true),
            'a4 una ENABLE con && se apaga con cada uno de sus interruptores (alsoOff)', $show([$sub['origin'] ?? null, $alpha['alsoOff'] ?? null]));
        $subSwitches = array_column($index->subSwitches(), 'copies', 'constant');
        $check(($subSwitches['Zz\\ZzRoutes::ENABLE_EXTRA'] ?? null) === 'ZZ_BETA_MODULE' && $sitesAt($index->byConstant('ZZ_BETA_MODULE'), $routesFile, $lineOf($routesFile, 'L-SUB')) !== [],
            'a5 un subinterruptor (ENABLE_EXTRA) se lista aparte y lo que guarda se apaga con el define que copia (ZZ_BETA_MODULE)', $show([$index->subSwitches(), $index->byConstant('ZZ_BETA_MODULE')['sites'] ?? null]));

        //─── b · Los sitios guardados ───────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[b] Los sitios guardados, su polaridad y su contenido');
        $ifSites = $sitesAt($alpha, $routesFile, $lineOf($routesFile, 'L-IF') + 1);
        $ifContents = $contentKinds($ifSites);
        $check($kinds($ifSites) === ['if/encendido'] && in_array('rutas:ZzController::routes()', $ifContents, true) && in_array("rutas:new Route: 'zz-a'", $ifContents, true),
            'b1 if (self::ENABLE): su bloque, encendido, con las rutas que registra', $show($ifSites));
        $check($kinds($sitesAt($alpha, $routesFile, $lineOf($routesFile, 'L-ELSE'))) === ['else/apagado'], 'b2 su else: solo apagado', $show($sitesAt($alpha, $routesFile, $lineOf($routesFile, 'L-ELSE'))));
        $check($kinds($sitesAt($alpha, $uses, $lineOf($uses, 'L-AND'))) === ['cortocircuito/encendido'], 'b3 X && f(): f() solo encendido', $show($sitesAt($alpha, $uses, $lineOf($uses, 'L-AND'))));
        $ternary = $sitesAt($alpha, $uses, $lineOf($uses, 'L-TERN'));
        $check($kinds($ternary) === ['ternario/encendido', 'ternario/apagado'] && $contentKinds($ternary) === ["otro:'encendido-zz'", "otro:'apagado-zz'"], 'b4 el ternario: cada rama con su polaridad', $show($ternary));
        $early = $sitesAt($alpha, $uses, $lineOf($uses, 'L-EARLY'));
        $check($kinds($early) === ['return temprano/encendido'] && in_array("archivo protegido:protect('zz-dir')", $contentKinds($early), true),
            'b5 if (!X::enabled()) { return; }: el resto de la función, encendido, con su archivo protegido', $show($early));
        $check($kinds($sitesAt($alpha, $uses, $lineOf($uses, 'L-BARE'))) === ['return temprano/encendido'], 'b6 el return temprano sin llaves guarda también el resto', $show($sitesAt($alpha, $uses, $lineOf($uses, 'L-BARE'))));
        $check($kinds($sitesAt($alpha, $uses, $lineOf($uses, 'L-NEST-IN'))) === ['return temprano/encendido'] && $sitesAt($alpha, $uses, $lineOf($uses, 'L-NEST-OUT')) === [],
            'b6b DISCRIMINANTE: un return temprano anidado guarda el resto de su bloque, no lo de fuera', $show($sitesAt($alpha, $uses, $lineOf($uses, 'L-NEST-OUT'))));
        $hiddenText = ModuleSwitches::hideValues('set_config(\'zz_x\', \'zz-v-uno\'); $opts = [\'pass\' => \'zz-v-dos\', \'host\' => \'zz-visible\']; $h = "Bearer zz-v-tres";');
        $check(!str_contains($hiddenText, 'zz-v-') && str_contains($hiddenText, 'zz-visible'), 'b6c DISCRIMINANTE: el texto de un sitio esconde el valor de una opción, de una clave con nombre de secreto y una credencial; lo de al lado sale', $hiddenText);
        $credentialText = ModuleSwitches::hideValues("\$client->setTokenValue('eyJhbGciOiJIUzI1NiJ9.zz'); zz_call('zz_live_51HzzQQ123456789abc', 'zz-visible');");
        $check(!str_contains($credentialText, 'eyJ') && !str_contains($credentialText, '51HzzQQ') && str_contains($credentialText, "'zz-visible'") && str_contains($credentialText, 'setTokenValue'), 'b6d DISCRIMINANTE (R10): un literal con forma de credencial se esconde también como argumento posicional y tras un método con Token en el nombre', $credentialText);
        $check(in_array("tarea programada:'Tarea zz'", $contentKinds($sitesAt($alpha, $uses, $lineOf($uses, 'L-CRON'))), true), 'b7 la tarea programada se nombra por su primer argumento');
        $beta = $index->byConstant('ZZ_BETA_MODULE');
        $check($sitesAt($alpha, $uses, $lineOf($uses, 'L-GAMMA')) === [] && $sitesAt($alpha, $uses, $lineOf($uses, 'L-BETA')) === [] && $kinds($sitesAt($beta, $uses, $lineOf($uses, 'L-BETA'))) === ['if/encendido'],
            'b8 DISCRIMINANTE: un if con OTRA constante del mismo valor (true) no es de ZZ_ALPHA_MODULE');
        $view = 'app/classes/Zz/Views/zz.php';
        $check($kinds($sitesAt($alpha, $view, 2)) === ['if/encendido'] && $kinds($sitesAt($alpha, $view, 4)) === ['else/apagado'], 'b9 la sintaxis alternativa de las vistas (if: else: endif;)', $show($sitesAt($alpha, $view, 2)));
        $seederSites = $sitesAt($alpha, 'app/classes/Zz/Seeds/ZzSeeder.php', $lineOf('app/classes/Zz/Seeds/ZzSeeder.php', 'L-SEEDER'));
        $check(in_array('Zz\\ZzRoutes::enabled', $alpha['accessors'] ?? [], true) && ($seederSites[0]['contents'][0]['symbol'] ?? null) === 'Zz\\Seeds\\ZzSeeder::enabled',
            'b10 un método estático que devuelve el interruptor es otra forma de leerlo, y quien lo devuelve es un sitio «valor»', $show([$alpha['accessors'] ?? null, $seederSites]));
        $check($contentKinds($sitesAt($alpha, $uses, $lineOf($uses, 'L-ACTIVE'))) === ['rutas:RouteGroup::active(): apagado, el grupo no registra sus rutas'], 'b11 ->active(INTERRUPTOR) de un grupo de rutas');

        //─── c · Lo no visto, por archivo y las rutas ───────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[c] Lo no visto, la vista por archivo y las rutas');
        $unseenLines = array_map(fn(array $u): string => $u['file'] . ':' . $u['line'] . ':' . $u['constant'], $index->unseen());
        $check(in_array($uses . ':' . $lineOf($uses, 'L-SAVED') . ':ZZ_ALPHA_MODULE', $unseenLines, true) && in_array($uses . ':' . ($lineOf($uses, 'L-OR') - 1) . ':ZZ_ALPHA_MODULE', $unseenLines, true)
            && $index->unclassifiedCount() === count($index->unseen()) && $index->unclassifiedCount() === 2,
            'c1 unseen(): guardar el interruptor en una variable y un || que no lo hace necesario, y nada más ($objeto->constant(…) es un método: no cuenta, R8)', $show($index->unseen()));
        $check(isset($index->bySite()[$uses]) && count($index->bySite()[$uses]) >= 8 && ($index->bySite()[$uses][0]['constant'] ?? null) !== null, 'c2 bySite(): los sitios de un archivo con su clave');
        $alphaRoutes = array_column($alpha['routes'] ?? [], 'name');
        sort($alphaRoutes);
        $check($alphaRoutes === ['zz-a', 'zz-b'] && is_array($alpha) && array_key_exists('registered', $alpha) && $alpha['registered'] === null, 'c3 las rutas de la carpeta de ZzRoutes, sin las de la subcarpeta de otra *Routes; registered null fuera de la aplicación', $show($alpha['routes'] ?? null));
        $generic = array_map(fn(array $read): string => $read['file'] . ':' . $read['line'], $index->genericReads());
        $check($generic === [$uses . ':' . $lineOf($uses, 'L-GENERIC'), $uses . ':' . $lineOf($uses, 'L-GENERIC2')],
            'c4 DISCRIMINANTE: constant("{$clase}::ENABLE") y constant($clase . \'::ENABLE\') cuentan como lecturas de un interruptor cualquiera; ::OTHER y el método $objeto->constant(…) (R8), no (y ninguna va a unseen())', $show($index->genericReads()));
        $stats = $index->stats();
        $check($stats['passes'] >= 2 && $stats['tokenized'] <= count($files), "c5 DISCRIMINANTE: {$stats['passes']} pasadas y {$stats['tokenized']} tokenizaciones para " . count($files) . ' archivos: cada uno, una vez como mucho', $show($stats));

        //─── d · El framework vivo ──────────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[d] El framework vivo');
        $live = new ModuleSwitches();
        //Un espía de la autocarga (no la impide): construir los interruptores no puede pedir ninguna clase de fuera del atlas.
        $requested = [];
        $spy = function (string $class) use (&$requested): void {
            if (!str_starts_with($class, 'PiecesPHP\\Core\\Atlas\\')) {
                $requested[] = $class;
            }
        };
        spl_autoload_register($spy, true, true);
        try {
            $live->modules();
        } finally {
            spl_autoload_unregister($spy);
        }
        $check($requested === [], 'd0 DISCRIMINANTE: construir los interruptores del framework no pide a la autocarga ninguna clase (ni controladores ni *Routes)', $show($requested));
        $publications = $live->byConstant('PUBLICATIONS_MODULE');
        //Por símbolo, no por línea: el sitio que lee PublicationsRoutes::ENABLE y guarda lo que se nombra.
        $siteOf = function (string $file, string $content) use ($publications, $contentKinds): ?array {
            foreach ($publications['sites'] ?? [] as $site) {
                if ($site['file'] === $file && str_contains((string) $site['read']['text'], 'PublicationsRoutes::ENABLE') && array_filter($contentKinds([$site]), fn(string $kind): bool => str_starts_with($kind, $content)) !== []) {
                    return $site;
                }
            }
            return null;
        };
        $readLine = function (string $file, string $needle): int {
            foreach (explode("\n", (string) @file_get_contents(basepath($file))) as $number => $text) {
                if (str_contains($text, $needle)) {
                    return $number + 1;
                }
            }
            return 0;
        };
        $cron = $siteOf('app/core/extensions/cronjobs.php', "tarea programada:'Sincronizar visibilidad de publicaciones'");
        $cronLine = $readLine('app/core/extensions/cronjobs.php', 'if (\\Publications\\PublicationsRoutes::ENABLE)');
        $check($cron !== null && $cronLine > 0 && ($cron['read']['line'] ?? null) === $cronLine && $cron['kind'] === 'if',
            "d1 PUBLICATIONS_MODULE guarda la tarea programada de cronjobs.php (su if, en la línea {$cronLine})", $show($cron));
        $protected = $siteOf('app/core/extensions/protected-files.php', 'archivo protegido:protect(');
        $protectedLine = $readLine('app/core/extensions/protected-files.php', 'if (PublicationsRoutes::ENABLE)');
        $check($protected !== null && $protectedLine > 0 && ($protected['read']['line'] ?? null) === $protectedLine && $protected['kind'] === 'if',
            "d2 y la carpeta protegida de protected-files.php (su if, en la línea {$protectedLine})", $show($protected));
        $liveGeneric = array_map(fn(array $read): string => $read['file'] . ':' . $read['line'], $live->genericReads());
        $gatesLine = $readLine('app/classes/Terminal/Tasks/GatesTask.php', 'constant("{$class}::ENABLE")');
        $verifyLine = $readLine('app/classes/Terminal/Tasks/VerifyIntegrityTask.php', "constant(\$className . '::ENABLE')");
        $check($gatesLine > 0 && $verifyLine > 0 && in_array('app/classes/Terminal/Tasks/GatesTask.php:' . $gatesLine, $liveGeneric, true) && in_array('app/classes/Terminal/Tasks/VerifyIntegrityTask.php:' . $verifyLine, $liveGeneric, true),
            'd2b las lecturas de la ENABLE calculada de GatesTask y VerifyIntegrityTask están en genericReads()', $show($live->genericReads()));
        $registry = get_routes();
        $registry = is_array($registry) ? $registry : [];
        $declared = array_values(array_unique(array_filter(array_column(array_filter($publications['routes'] ?? [], fn(array $r): bool => $r['from'] === 'carpeta'), 'name'))));
        $registered = $publications['registered'] ?? [];
        $notRegistered = array_values(array_diff($declared, array_keys($registry)));
        $check($declared !== [] && $notRegistered === [], 'd3 CANARIO: cada nombre resuelto de las rutas de la carpeta de Publicaciones está registrado (el módulo está encendido)', $show($notRegistered));
        $check(array_values(array_diff($registered, $declared)) === [] && array_values(array_diff($declared, $registered)) === [],
            'd4 las rutas por tokens son las que PermissionModel::moduleOfRoute() une con PublicationsRoutes', $show(['soloTokens' => array_values(array_diff($declared, $registered)), 'soloNarrowings' => array_values(array_diff($registered, $declared))]));

        //El conmutador de prueba cambia los accesores (enabled(), switchedOn()), no las rutas, que se registraron al arrancar.
        $classOf = fn(object $seeder): string => get_class($seeder);
        $swappable = [];
        foreach ($live->modules() as $module) {
            $class = $module['routesClass'];
            if (is_string($class) && class_exists($class) && method_exists($class, 'swapEnabledForTesting') && !in_array($class, $swappable, true)) {
                $swappable[] = $class;
            }
        }
        $check(count($swappable) >= 5, 'd5 CANARIO: hay clases *Routes con conmutador de prueba', $show($swappable));
        foreach ($swappable as $class) {
            $key = null;
            foreach ($live->modules() as $candidate => $module) {
                $accessors = $module['accessors'];
                if (in_array($class . '::switchedOn', $accessors, true) || (in_array($class . '::enabled', $accessors, true) && $module['routesClass'] === $class)) {
                    $key = $candidate;
                }
            }
            if ($key === null) {
                $check(false, "d6 {$class}: el índice no sabe qué interruptor emula su conmutador");
                continue;
            }
            $expected = [];
            foreach ($live->byConstant($key)['sites'] ?? [] as $site) {
                foreach ($site['contents'] as $item) {
                    $symbol = $item['symbol'] ?? null;
                    $owner = is_string($symbol) ? explode('::', $symbol)[0] : '';
                    if ($site['kind'] === 'valor' && $owner !== '' && class_exists($owner) && is_subclass_of($owner, ModuleSeeder::class)) {
                        $expected[] = $owner;
                    }
                }
            }
            sort($expected);
            $routesBefore = count($registry);
            $before = array_map($classOf, SeedPlanner::discover('all'));
            $previous = $class::swapEnabledForTesting(false);
            try {
                $after = array_map($classOf, SeedPlanner::discover('all'));
                $routesAfter = get_routes();
            } finally {
                $class::swapEnabledForTesting($previous);
            }
            $gone = array_values(array_diff($before, $after));
            sort($gone);
            //Con el módulo ya apagado en la instalación, apagarlo otra vez no quita ningún sembrador: no hay nada que comparar.
            $yaApagado = \Terminal\ConfigConditions::unmet("constant:{$key}");
            if ($yaApagado !== null) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m d6 {$class}: {$yaApagado}.");
            } else {
                $check($gone === array_values(array_unique($expected)), "d6 {$class} apagado ({$key}): los sembradores que el índice da por guardados son los que salen de la siembra", $show(['índice' => $expected, 'vivo' => $gone]));
            }
            $check(is_array($routesAfter) && count($routesAfter) === $routesBefore, "d7 {$class} apagado: el conmutador no cambia las rutas registradas ({$routesBefore})");
        }
        $left = [];
        foreach ($swappable as $class) {
            $state = $class::swapEnabledForTesting(null);
            $class::swapEnabledForTesting($state);
            if ($state !== null) {
                $left[] = $class;
            }
        }
        $check($left === [], 'd8 los conmutadores quedan como estaban (null)', $show($left));

        echoTerminal('');
        echoTerminal('   cobertura: ' . $show($live->stats()) . ' · ' . count($live->modules()) . ' interruptores · ' . $live->unclassifiedCount() . ' lecturas sin clasificar · ' . count($live->subSwitches()) . ' subinterruptores');
        foreach ($live->unseen() as $item) {
            echoTerminal('   no visto: ' . $show($item));
        }
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $remove($root);
    }
    $check(!file_exists($root), 'el temporal de la suite queda borrado', $root);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R4 (ADR 0091): qué apaga cada módulo (interruptores, sitios guardados con su polaridad y contenido, rutas), sobre un corpus propio y cotejado con el framework vivo mediante el conmutador de prueba.')->setEffects([CliActions::EFFECT_FILES])->register();
