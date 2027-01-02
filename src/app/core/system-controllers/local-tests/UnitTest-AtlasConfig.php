<?php

//El mapa del código, R4 (ADR 0091): las opciones de configuración y los dueños de sus archivos, sobre un corpus propio y
//sobre src/app. Escribe solo en su temporal, que borra; AtlasStore::app() pone al día files/atlas/.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\ConfigIndex;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\VerifyIntegrityTask;

CliActions::make('unit-tests:core/atlas-config', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasConfig] Las opciones de configuración del mapa del código y los dueños de sus archivos\e[39m");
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

    $classCode = <<<'CORPUS'
<?php
namespace Zz\Conf;

use PiecesPHP\Core\ConfigHelpers\ConfigOptions;

class ZzOwner
{
    const MAIN = 'zz_main';
    const NAMES = ['zz_loop_a', 'zz_loop_b'];
    const NESTED = ['x' => ['zz_nested_1'], 'y' => ['zz_nested_2']];

    public static function declareAll(): void
    {
        $owner = ZzOwner::class;
        ConfigOptions::declare(self::MAIN, ZzOwner::class, ConfigOptions::SHAPE_TEXT); //L-DECLARE-MAIN
        $wrap = fn (array $names, string $optionOwner, ?string $shape) => array_map(fn (string $name) => ConfigOptions::declare($name, $optionOwner, $shape), $names);
        $wrap(self::NAMES, $owner, ConfigOptions::SHAPE_BOOL); //L-WRAP-LOOP
        $wrap(array_merge(...array_map('array_values', array_values(self::NESTED))), $owner, ConfigOptions::SHAPE_JSON); //L-WRAP-NESTED
        $wrap(['zz_mail_box'], ZzOwner::class, ConfigOptions::SHAPE_SEALED); //L-WRAP-SEALED
        $wrap([self::computed('a')], $owner, null); //L-WRAP-CALL
        foreach (['es'] as $lang) {
            ConfigOptions::declare(self::computed($lang), ZzOwner::class, null); //L-DECLARE-LOOP
        }
    }

    public static function computed(string $x): string
    {
        return 'zz_c_' . $x;
    }

    public function reader(string $suffix): array
    {
        $a = get_config('zz_main'); //L-READ-EXACT
        $b = get_config(self::MAIN); //L-READ-CONST
        $c = get_config('zz_dyn_' . $suffix); //L-READ-DYN
        //@pcsphp-opcion zz_annotated
        $d = get_config('zz_ann_' . $suffix); //L-READ-ANN
        $e = \PiecesPHP\Core\Config::get_config('zz_visible'); //L-READ-CONFIG
        $f = get_config('sk zz otro-que-no-sale' . $suffix); //L-READ-MASKED
        set_config('zz_main', 'escrito-en-ejecucion'); //L-WRITE
        set_config($suffix, 1); //L-WRITE-DYN
        $g = $this->get_config('zz_method_no_cuenta');
        return [$a, $b, $c, $d, $e, $f, $g];
    }

    public function twice(string $lang): mixed
    {
        $n = 'zz_twice';
        $n .= '_' . $lang;
        return get_config($n); //L-READ-TWICE
    }
}
CORPUS;
    $configCode = <<<'CORPUS'
<?php

/**
 * @package Zz
 * @pcsphp-config ambos
 * Qué conviene editar aquí: lo del clon, abajo;
 * el resto no.
 */

//── Del framework: no lo edites ──
set_config('zz_main', 'por-omision'); //L-DEF-FW
$config['zz_array']['sub'] = ['x' => 1]; //L-DEF-ARRAY

//── Del clon ──
set_config('zz_api_token', 'sk-zz-que-no-sale-9f'); //L-DEF-SECRET
set_config('zz_visible', 'zz-valor-visible'); //L-DEF-VISIBLE
set_configs_from_secure_keys([['configName' => 'zz_from_file', 'fileKeyName' => 'zz-fichero-que-no-sale', 'override' => true]]); //L-DEF-KEYS
CORPUS;
    $frameworkCode = <<<'CORPUS'
<?php

/**
 * @pcsphp-config framework
 * Qué conviene editar aquí: nada.
 */

set_config('zz_fw_only', true); //L-FW-ONLY
CORPUS;
    //El corpus no lee src/app: las formas salen de este ConfigOptions de mentira, con los valores del de verdad.
    $stubCode = "<?php\nnamespace PiecesPHP\\Core\\ConfigHelpers;\n\nclass ConfigOptions\n{\n";
    foreach ((new \ReflectionClass(ConfigOptions::class))->getConstants() as $constant => $value) {
        if (str_starts_with($constant, 'SHAPE_') && is_string($value)) {
            $stubCode .= "    const {$constant} = '{$value}';\n";
        }
    }
    $stubCode .= "}\n";
    $lineOf = function (string $code, string $needle): int {
        foreach (explode("\n", $code) as $number => $text) {
            if (str_contains($text, $needle)) {
                return $number + 1;
            }
        }
        return 0;
    };
    $classFile = 'app/Zz/ZzOwner.php';
    $configFile = 'app/config/zz-config.php';
    $frameworkFile = 'app/core/zz-ext.php';
    $c = fn(string $needle): int => $lineOf($classCode, $needle);
    $k = fn(string $needle): int => $lineOf($configCode, $needle);

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-config-' . bin2hex(random_bytes(4));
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
        foreach ([$classFile => $classCode, $configFile => $configCode, $frameworkFile => $frameworkCode, 'app/core/ConfigOptions.php' => $stubCode] as $relative => $code) {
            if (!is_dir(dirname($root . '/' . $relative)) && !mkdir(dirname($root . '/' . $relative), 0777, true)) {
                throw new \RuntimeException("no se pudo crear la carpeta de {$relative} en {$root}");
            }
            if (file_put_contents($root . '/' . $relative, $code) === false) {
                throw new \RuntimeException("no se pudo escribir {$relative} en {$root}");
            }
        }
        $graph = (new AtlasStore($root . '/app', $root))->graph();
        $index = new ConfigIndex($graph, $root);
        $options = $index->options();
        $unseen = $index->unseen();
        $owner = 'Zz\\Conf\\ZzOwner';

        //─── a · Las declaraciones ──────────────────────────────────────────────────────────────────────
        echoTerminal('[a] Las declaraciones: directas, por un closure envoltorio y las que no se resuelven');
        $check(($options['zz_main']['declared'] ?? null) === ['file' => $classFile, 'line' => $c('//L-DECLARE-MAIN'), 'owner' => $owner, 'shape' => ConfigOptions::SHAPE_TEXT], 'a1 la directa por constante: archivo, línea, dueño por ::class y forma por constante', $show($options['zz_main']['declared'] ?? null));
        $loop = ['file' => $classFile, 'line' => $c('//L-WRAP-LOOP'), 'owner' => $owner, 'shape' => ConfigOptions::SHAPE_BOOL];
        $check(($options['zz_loop_a']['declared'] ?? null) === $loop && ($options['zz_loop_b']['declared'] ?? null) === $loop, 'a2 DISCRIMINANTE: el closure envoltorio sobre un array de constante da cada nombre, con el dueño de una variable', $show([$options['zz_loop_a']['declared'] ?? null, $options['zz_loop_b']['declared'] ?? null]));
        $check(($options['zz_nested_1']['declared']['shape'] ?? null) === ConfigOptions::SHAPE_JSON && ($options['zz_nested_2']['declared']['line'] ?? null) === $c('//L-WRAP-NESTED'), 'a3 array_merge(...array_map(\'array_values\', array_values(CONSTANTE))) se resuelve sin ejecutar nada', $show([$options['zz_nested_1'] ?? null, $options['zz_nested_2'] ?? null]));
        $check(($options['zz_mail_box']['declared'] ?? null) === ['file' => $classFile, 'line' => $c('//L-WRAP-SEALED'), 'owner' => $owner, 'shape' => ConfigOptions::SHAPE_SEALED], 'a4 un dueño distinto pasado al envoltorio por ::class', $show($options['zz_mail_box']['declared'] ?? null));
        $unseenDeclares = array_values(array_filter($unseen, fn(array $item): bool => $item['what'] === 'declare'));
        $lines = array_column($unseenDeclares, 'line');
        sort($lines);
        $check($lines === [$c('//L-WRAP-CALL'), $c('//L-DECLARE-LOOP')] && count(array_filter($unseenDeclares, fn(array $item): bool => str_contains($item['reason'], 'llamada que no se ejecuta al evaluar') && $item['symbol'] === $owner . '::declareAll')) === 2, 'a5 DISCRIMINANTE: los nombres que salen de una llamada (en el envoltorio y en un bucle) van a unseen() con su motivo y su método', $show($unseenDeclares));
        $check(!isset($options['zz_c_a']) && !isset($options['zz_c_es']) && $index->counts()['declare'] === ['seen' => 6, 'unseen' => 2], 'a6 lo calculado no se inventa: ni zz_c_a ni zz_c_es; seis declaradas y dos sin ver', $show($index->counts()['declare']));
        echoTerminal(' ');

        //─── b · Lecturas y escrituras ──────────────────────────────────────────────────────────────────
        echoTerminal('[b] Lecturas y escrituras, con su precisión');
        $symbol = $owner . '::reader';
        $check(($options['zz_main']['reads'] ?? null) === [
            ['file' => $classFile, 'line' => $c('//L-READ-EXACT'), 'symbol' => $symbol, 'precision' => ConfigIndex::EXACT, 'form' => 'get_config'],
            ['file' => $classFile, 'line' => $c('//L-READ-CONST'), 'symbol' => $symbol, 'precision' => ConfigIndex::CONSTANT, 'form' => 'get_config'],
        ], 'b1 la lectura con literal es «exacta» y la de constante, «constante», con el método que la contiene', $show($options['zz_main']['reads'] ?? null));
        $check(($options['zz_annotated']['reads'] ?? null) === [['file' => $classFile, 'line' => $c('//L-READ-ANN'), 'symbol' => $symbol, 'precision' => ConfigIndex::ANNOTATED, 'form' => 'get_config']], 'b2 DISCRIMINANTE: la calculada con su marca @pcsphp-opcion es «anotada» con el nombre de la marca', $show($options['zz_annotated'] ?? null));
        $check(($options['zz_visible']['reads'] ?? null) === [['file' => $classFile, 'line' => $c('//L-READ-CONFIG'), 'symbol' => $symbol, 'precision' => ConfigIndex::EXACT, 'form' => 'Config::get_config']], 'b3 Config::get_config() también es una lectura', $show($options['zz_visible']['reads'] ?? null));
        $dynamicGets = array_values(array_filter($unseen, fn(array $item): bool => $item['what'] === 'get'));
        $check($index->dynamicReads() === 3 && array_column($dynamicGets, 'line') === [$c('//L-READ-DYN'), $c('//L-READ-MASKED'), $c('//L-READ-TWICE')] && !isset($options['zz_twice']) && str_contains($dynamicGets[0]['reason'], "«'zz_dyn_'.\$suffix»"), 'b4 las tres lecturas dinámicas sin anotar (también la variable modificada con .=): cuentan para el trinquete y van a unseen()', $show($dynamicGets));
        $check(str_contains($dynamicGets[1]['reason'] ?? '', "'…'") && !str_contains($show($unseen), 'otro-que-no-sale'), 'b5 DISCRIMINANTE: en el texto de un nombre sin resolver, el literal que no parece un nombre sale «…»', $show($dynamicGets[1] ?? null));
        $check(($options['zz_main']['writes'] ?? null) === [['file' => $classFile, 'line' => $c('//L-WRITE'), 'symbol' => $symbol, 'precision' => ConfigIndex::EXACT, 'block' => null, 'blockOwner' => null, 'form' => 'set_config']]
            && count(array_filter($unseen, fn(array $item): bool => $item['what'] === 'set' && $item['line'] === $c('//L-WRITE-DYN'))) === 1, 'b6 la escritura fuera de un archivo de configuración va a writes; la dinámica, a unseen()', $show($options['zz_main']['writes'] ?? null));
        $check(!isset($options['zz_method_no_cuenta']), 'b7 DISCRIMINANTE: $this->get_config() no es la función get_config()');
        echoTerminal(' ');

        //─── c · Dueños, bloques y valores por omisión ──────────────────────────────────────────────────
        echoTerminal('[c] Los dueños de los archivos y los valores por omisión');
        $clonFrom = $k('//── Del clon ──');
        $blocks = [['owner' => 'framework', 'from' => $k('//── Del framework'), 'to' => $clonFrom - 1], ['owner' => 'clon', 'from' => $clonFrom, 'to' => count(explode("\n", $configCode))]];
        $check(($index->fileOwners()[$configFile] ?? null) === ['owner' => 'ambos', 'editHint' => 'lo del clon, abajo; el resto no.', 'blocks' => $blocks], 'c1 el archivo «ambos»: su indicación (de dos líneas) y los rangos de sus dos bloques', $show($index->fileOwners()[$configFile] ?? null));
        $check(($index->fileOwners()[$frameworkFile] ?? null) === ['owner' => 'framework', 'editHint' => 'nada.', 'blocks' => []] && !isset($index->fileOwners()[$classFile]), 'c2 el del framework sin bloques; el que no tiene cabecera no tiene dueño', $show($index->fileOwners()));
        $check(ConfigIndex::MARK_FRAMEWORK === VerifyIntegrityTask::CONFIG_MARK_FRAMEWORK && ConfigIndex::MARK_CLON === VerifyIntegrityTask::CONFIG_MARK_CLON, 'c3 las marcas de bloque son las de la comprobación 41');
        $check(($options['zz_main']['defaults'] ?? null) === [['file' => $configFile, 'line' => $k('//L-DEF-FW'), 'block' => $blocks[0], 'blockOwner' => 'framework', 'precision' => ConfigIndex::EXACT, 'form' => 'set_config']], 'c4 DISCRIMINANTE: el set_config del bloque del framework es un valor por omisión de ese bloque, no una escritura', $show($options['zz_main']['defaults'] ?? null));
        $check(($options['zz_array']['defaults'][0]['form'] ?? null) === '$config' && ($options['zz_array']['defaults'][0]['line'] ?? null) === $k('//L-DEF-ARRAY'), 'c5 `$config[\'nombre\'][…] = …` en un archivo de configuración también da valor por omisión', $show($options['zz_array'] ?? null));
        $check(($options['zz_from_file']['defaults'] ?? null) === [['file' => $configFile, 'line' => $k('//L-DEF-KEYS'), 'block' => $blocks[1], 'blockOwner' => 'clon', 'precision' => ConfigIndex::EXACT, 'form' => 'set_configs_from_secure_keys']], 'c6 cada configName de set_configs_from_secure_keys(), en el bloque del clon', $show($options['zz_from_file'] ?? null));
        $check(($options['zz_fw_only']['defaults'][0]['blockOwner'] ?? null) === 'framework' && array_key_exists('block', $options['zz_fw_only']['defaults'][0] ?? []) && $options['zz_fw_only']['defaults'][0]['block'] === null, 'c7 en un archivo sin bloques, el dueño es el del archivo', $show($options['zz_fw_only'] ?? null));
        echoTerminal(' ');

        //─── d · Secretos ───────────────────────────────────────────────────────────────────────────────
        echoTerminal('[d] Los secretos');
        $everything = (string) json_encode([$options, $unseen, $index->fileOwners()], \JSON_UNESCAPED_UNICODE);
        $check(($options['zz_api_token']['secret'] ?? null) === true && ($options['zz_mail_box']['secret'] ?? null) === true, 'd1 secreta por su nombre (sin declarar) y secreta por su forma SHAPE_SEALED (con nombre inocente)', $show([$options['zz_api_token'] ?? null, $options['zz_mail_box'] ?? null]));
        $check(($options['zz_visible']['secret'] ?? null) === false && ($options['zz_main']['secret'] ?? null) === false && ($options['zz_visible']['defaults'][0]['line'] ?? null) === $k('//L-DEF-VISIBLE'), 'd2 DISCRIMINANTE: la de al lado, en el mismo bloque, no es secreta y se ve dónde toma su valor', $show($options['zz_visible'] ?? null));
        $check(!str_contains($everything, 'que-no-sale') && !str_contains($everything, 'zz-valor-visible') && !str_contains($everything, 'por-omision'), 'd3 ningún valor sale del índice: ni el de la secreta, ni el de la visible, ni la llave del archivo');
        echoTerminal(' ');

        //─── e · src/app ────────────────────────────────────────────────────────────────────────────────
        echoTerminal('[e] Las opciones de src/app contra ConfigOptions::all()');
        $store = AtlasStore::app();
        $src = rtrim($store->absolute(''), '/');
        $app = new ConfigIndex($store->graph(), $src, TokenIndex::get());
        $declared = array_filter($app->options(), fn(array $option): bool => $option['declared'] !== null);
        $all = ConfigOptions::all();
        $missing = array_values(array_diff(array_keys($all), array_keys($declared)));
        $extra = array_values(array_diff(array_keys($declared), array_keys($all)));
        $mismatch = [];
        foreach ($declared as $name => $option) {
            if (isset($all[$name]) && ($all[$name]['owner'] !== $option['declared']['owner'] || $all[$name]['shape'] !== $option['declared']['shape'])) {
                $mismatch[$name] = ['índice' => $option['declared'], 'all' => $all[$name]];
            }
        }
        echoTerminal('   ConfigOptions::all(): ' . count($all) . '; declaradas en el índice: ' . count($declared) . '; en all() y no en el índice: ' . count($missing) . '; en el índice y no en all(): ' . count($extra));
        echoTerminal('   en all() y no en el índice: ' . (string) json_encode($missing, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        $check($extra === [] && $mismatch === [], 'e1 DISCRIMINANTE: todo lo que el índice declara está en ConfigOptions::all() con el mismo dueño y la misma forma', $show([$extra, $mismatch]));
        $check(count($declared) >= 91, 'e2 al menos las 91 resolubles por tokens', (string) count($declared));
        $owners = $app->fileOwners();
        $byOwner = array_count_values(array_column($owners, 'owner'));
        echoTerminal('   archivos con cabecera: ' . count($owners) . ' ' . $show($byOwner));
        $check(($owners['app/config/config.php']['owner'] ?? null) === 'ambos' && count($owners['app/config/config.php']['blocks'] ?? []) === 6 && ($owners['app/config/config.php']['blocks'][0]['owner'] ?? null) === 'clon', 'e3 config.php es «ambos», con sus seis bloques y el primero del clon', $show($owners['app/config/config.php'] ?? null));
        $check(($app->options()['OpenAIApiKey']['secret'] ?? null) === true && ($app->options()['mail']['secret'] ?? null) === true && ($app->options()['title_app']['secret'] ?? null) === false, 'e4 OpenAIApiKey (por su nombre) y mail (SHAPE_SEALED) son secretas; title_app, no');
        echoTerminal('   lecturas: ' . $show($app->counts()['get']) . '; escrituras: ' . $show($app->counts()['set']) . '; declaraciones: ' . $show($app->counts()['declare']) . '; dinámicas sin anotar: ' . $app->dynamicReads());
        foreach (array_filter($app->unseen(), fn(array $item): bool => $item['what'] === 'declare') as $item) {
            echoTerminal('   declaración no vista: ' . $show($item));
        }
        echoTerminal(' ');

        //─── f · Constantes con nombre de secreto y constantes globales ──────────────────────────────────
        echoTerminal('[f] Una constante con nombre de secreto no enseña un valor con forma de credencial; las globales se resuelven por su define');
        $keysCode = <<<'CORPUS'
<?php
namespace Zz\Keys;

class ZzKeys
{
    const PAYMENT_API_KEY = 'sk_live_51HzzQQ123456789xyz';
    const CONFIG_KEY = 'zz_cfg_ok';

    public function read(): array
    {
        return [
            get_config(self::PAYMENT_API_KEY), //F-SECRET
            get_config(self::CONFIG_KEY), //F-NAME
            get_config(ZZ_ROOT_NAME), //F-GLOBAL
            get_config(\ZZ_ROOT_NAME), //F-GLOBAL-FQ
            get_config(ZZ_DUP), //F-DUP
            get_config(ZZ_SECRET_TOKEN), //F-GLOBAL-SECRET
            get_config(ZZ_NAMED_TOKEN), //F-GLOBAL-NAMED
        ];
    }
}
CORPUS;
        $definesCode = "<?php\ndefine('ZZ_ROOT_NAME', 'zz_root_option');\ndefine('ZZ_DUP', 'zz_dup_a');\ndefine('ZZ_SECRET_TOKEN', 'zz_live_51HzzQQ987654321abc');\ndefine('ZZ_NAMED_TOKEN', 'zz_named_option');\n";
        $fRoot = $root . '/f';
        foreach (['app/Zz/ZzKeys.php' => $keysCode, 'app/config/zz-defines.php' => $definesCode, 'app/core/zz-dup.php' => "<?php\ndefine('ZZ_DUP', 'zz_dup_b');\n"] as $relative => $code) {
            if ((!is_dir(dirname($fRoot . '/' . $relative)) && !mkdir(dirname($fRoot . '/' . $relative), 0777, true)) || file_put_contents($fRoot . '/' . $relative, $code) === false) {
                throw new \RuntimeException("no se pudo escribir {$relative} en {$fRoot}");
            }
        }
        $keys = new ConfigIndex((new AtlasStore($fRoot . '/app', $fRoot))->graph(), $fRoot);
        $keysOptions = $keys->options();
        $keysUnseen = $keys->unseen();
        $f = fn(string $needle): int => $lineOf($keysCode, $needle);
        $readAt = fn(string $option, string $needle): array => array_values(array_filter((array) ($keysOptions[$option]['reads'] ?? []), fn(array $read): bool => $read['line'] === $f($needle)));
        $unseenAt = fn(string $needle): array => array_values(array_filter($keysUnseen, fn(array $item): bool => $item['line'] === $f($needle)));
        $keysAll = (string) json_encode([$keysOptions, $keysUnseen], \JSON_UNESCAPED_UNICODE);
        $check(!str_contains($keysAll, '51HzzQQ123456789') && str_contains((string) ($unseenAt('//F-SECRET')[0]['reason'] ?? ''), 'nombre de secreto'), 'f1 DISCRIMINANTE: PAYMENT_API_KEY con un valor que casa con NAME_PATTERN pero tiene forma de credencial: no sale como opción y la lectura va a unseen()', $show($unseenAt('//F-SECRET')));
        $check(($readAt('zz_cfg_ok', '//F-NAME')[0]['precision'] ?? null) === ConfigIndex::CONSTANT, 'f2 CONFIG_KEY (nombre de secreto) con un valor que es un nombre: se resuelve como siempre', $show($keysOptions['zz_cfg_ok'] ?? null));
        $check(count($readAt('zz_root_option', '//F-GLOBAL')) === 1 && count($readAt('zz_root_option', '//F-GLOBAL-FQ')) === 1 && ($readAt('zz_root_option', '//F-GLOBAL')[0]['precision'] ?? null) === ConfigIndex::CONSTANT, 'f3 DISCRIMINANTE: get_config(ZZ_ROOT_NAME) y get_config(\\ZZ_ROOT_NAME) se resuelven por su define, con precisión «constante»', $show($keysOptions['zz_root_option'] ?? null));
        $check(str_contains((string) ($unseenAt('//F-DUP')[0]['reason'] ?? ''), 'se define en 2 sitios') && !isset($keysOptions['zz_dup_a']) && !isset($keysOptions['zz_dup_b']), 'f4 una global definida en dos sitios no se elige: va a unseen() con su motivo', $show($unseenAt('//F-DUP')));
        $check(!str_contains($keysAll, '51HzzQQ987654321') && $unseenAt('//F-GLOBAL-SECRET') !== [] && ($readAt('zz_named_option', '//F-GLOBAL-NAMED')[0]['precision'] ?? null) === ConfigIndex::CONSTANT, 'f5 una global con nombre de secreto: con forma de credencial no se enseña; con forma de nombre, sí', $show([$unseenAt('//F-GLOBAL-SECRET'), $keysOptions['zz_named_option'] ?? null]));
        $check($keys->dynamicReads() === 3, 'f6 las tres sin resolver (las dos secretas con forma de credencial y la duplicada) son las únicas dinámicas del corpus', (string) $keys->dynamicReads());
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

})->setDescription('El mapa del código, R4 (ADR 0091): las opciones de configuración leídas por tokens (declaración, valor por omisión, escrituras y lecturas con su precisión) y los dueños de los archivos de configuración, sobre un corpus propio y sobre src/app.')->setEffects([CliActions::EFFECT_FILES])->register();
