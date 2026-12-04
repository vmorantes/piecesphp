<?php

//El mapa del código (ADR 0091): Expression sin autocarga, sin enseñar secretos y sin confundir un «(» de una cadena con
//código, sobre un corpus propio. Escribe solo en su temporal, que borra.
//@areas nucleo

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\Expression;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Core\Atlas\WriteSinks;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-expression', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasExpression] Expression: sin autocarga, sin secretos y con las cadenas interpoladas\e[39m");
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
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 700);

    //Cada sitio lleva al final de su línea una etiqueta para localizarlo. Ninguna clase del corpus se carga nunca.
    $corpus = <<<'CORPUS'
<?php
namespace Zz\X;

use PiecesPHP\Core\DataStructures\IntegerArray;

class ZzBase {
    const INHERITED = 'from-base';
}

class ZzParamBase {
    public static $plain2 = 'zz-propiedad';
}

class ZzParam extends ZzParamBase {
    public static function make($plain2 = 'zz-parametro'): void {}
}

class ZzRepo extends ZzBase {
    const DB_PASSWORD = 'zz-no-se-ve';
    const TABLE = 'zz_items';
    const NEG = -3;
    const MAP = ['a' => 1, 'b' => self::TABLE];
    const ONE = 1, TWO = 'dos';
    public static $plain = 'zz-estatica';
    const ZZ_LIVE = 'zz_live_51HzzQQ987654321abc';

    public function run(\PDO $pdo, string $y): void {
        $secret = 'SELECT ' . self::DB_PASSWORD . ' FROM ' . self::TABLE; //SECRETO
        $inherited = self::INHERITED; //HEREDADA
        $other = ZzBase::INHERITED . '-' . ZzRepo::TWO; //OTRA
        $neg = [self::NEG, self::ONE, self::MAP]; //LITERALES
        $static = ZzRepo::$plain; //ESTATICA
        $live = self::ZZ_LIVE; //VIVA
        $key = 'zz-indice';
        $map[$key] = 1;
        $fromIndex = $key; //INDICE
        [$pair, $rest] = ['zz-a', 'zz-b'];
        $fromList = $pair; //DESESTRUCTURA
        $param = ZzParam::$plain2; //PARAMETRO
        $wrapped = new IntegerArray([1, 2], "($y"); //PARENTESIS
        $pdo->exec('DELETE FROM zz_items WHERE k = ' . self::DB_PASSWORD); //SUMIDERO
    }
}
CORPUS;
    $lines = explode("\n", $corpus);
    $lineOf = function (string $needle) use ($lines): int {
        foreach ($lines as $number => $text) {
            if (str_ends_with(rtrim($text), '//' . $needle)) {
                return $number + 1;
            }
        }
        return 0;
    };
    $inheritedLine = 1 + (int) array_search("    const INHERITED = 'from-base';", $lines, true);

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-expression-' . bin2hex(random_bytes(4));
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

    //Un espía de la autocarga: anota cada clase del corpus que alguien intente cargar, y no la carga.
    $requested = [];
    $spy = function (string $class) use (&$requested): void {
        if (str_starts_with($class, 'Zz\\X\\')) {
            $requested[] = $class;
        }
    };
    $corpusClasses = ['Zz\\X\\ZzBase', 'Zz\\X\\ZzRepo', 'Zz\\X\\ZzParam', 'Zz\\X\\ZzParamBase'];
    $loaded = fn(): array => array_values(array_filter($corpusClasses, fn(string $class): bool => class_exists($class, false)));

    //[d]: una clase indexada y otra fuera del índice que SÍ se cargan, con un sufijo para no chocar si la suite se repite.
    $suffix = bin2hex(random_bytes(4));
    $wCode = "<?php\nnamespace Zz\\W;\n\nclass ZzW{$suffix}\n{\n    const API_KEY = 'zz-w-secreta';\n    const MIXED = self::API_KEY . PHP_EOL;\n    const SAFE = 'zz-w' . PHP_EOL;\n    const COPY = self::API_KEY;\n    const LIVE = 'zz_live_51HzzQQ123456789abc';\n}\n";
    $outsideCode = "<?php\nnamespace Zz\\Y;\n\nclass ZzY{$suffix}\n{\n    const API_KEY = 'zz-y-secreta';\n    const ALIAS = self::API_KEY;\n    const CRED = 'zz_live_51HzzQQ123456789xyz';\n    const PLAIN = 'zz-y-visible';\n    const DB_PASSWORD = \\Zz\\Missing{$suffix}::X;\n}\n";
    $usesCode = "<?php\nnamespace Zz\\U;\n\nfunction zz_u(): void {\n"
        . "    \$mixed = \\Zz\\W\\ZzW{$suffix}::MIXED; //MEZCLA\n"
        . "    \$safe = \\Zz\\W\\ZzW{$suffix}::SAFE; //SEGURA\n"
        . "    \$alias = \\Zz\\Y\\ZzY{$suffix}::ALIAS; //ALIAS\n"
        . "    \$cred = \\Zz\\Y\\ZzY{$suffix}::CRED; //CRED\n"
        . "    \$plain = \\Zz\\Y\\ZzY{$suffix}::PLAIN; //PLANA\n"
        . "    \$lazy = \\Zz\\Y\\ZzY{$suffix}::DB_PASSWORD; //PEREZOSA\n}\n";

    try {
        if (!mkdir($root . '/app', 0777, true) || file_put_contents($root . '/app/e.php', $corpus) === false
            || file_put_contents($root . '/app/w.php', $wCode) === false || file_put_contents($root . '/app/u.php', $usesCode) === false || file_put_contents($root . '/outside.php', $outsideCode) === false) {
            throw new \RuntimeException("no se pudo escribir el corpus en {$root}");
        }
        //Un índice de tokens del corpus: el de src/ no lo contiene.
        $reflection = new \ReflectionClass(TokenIndex::class);
        $index = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($index, $root);
        $tokens = $index->file('app/e.php')['tokens'] ?? [];
        //El valor de `$variable = …;` de la línea marcada.
        $evaluate = function (string $needle) use ($index, $tokens, $lineOf): array {
            $line = $lineOf($needle);
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                if ($tokens[$i]->line !== $line || $tokens[$i]->id !== ord('=')) {
                    continue;
                }
                for ($end = $i + 1; $end < $count && $tokens[$end]->id !== ord(';'); $end++) {
                }
                return Expression::evaluate($index, 'app/e.php', $i + 1, $end);
            }
            return ['resolved' => false, 'value' => null, 'reason' => "sin «=» en la línea {$line}"];
        };

        $before = $loaded();
        spl_autoload_register($spy, true, true);
        try {
            //─── a · Sin autocarga ──────────────────────────────────────────────────────────────────────────
            echoTerminal('[a] Las constantes del corpus salen de los tokens, sin cargar su clase');
            $inherited = $evaluate('HEREDADA');
            $check($inherited['resolved'] && $inherited['value'] === 'from-base' && $inherited['symbol'] === 'Zz\\X\\ZzBase::INHERITED' && $inherited['at']['line'] === $inheritedLine, 'a1 self::INHERITED: la del padre leído por tokens, con su símbolo y su línea', $show($inherited));
            $other = $evaluate('OTRA');
            $check($other['resolved'] && $other['value'] === 'from-base-dos', 'a2 ZzBase::INHERITED . \'-\' . ZzRepo::TWO: por su nombre, y la segunda de `const ONE = 1, TWO = \'dos\'`', $show($other));
            $literals = $evaluate('LITERALES');
            $check($literals['resolved'] && $literals['value'] === [-3, 1, ['a' => 1, 'b' => 'zz_items']], 'a3 un negativo, un entero y un array con claves (que se conservan)', $show($literals));
            $static = $evaluate('ESTATICA');
            $plainLine = 1 + (int) array_search(true, array_map(fn(string $text): bool => str_contains($text, 'public static $plain ='), explode("\n", $corpus)), true);
            $check($static['resolved'] && $static['value'] === 'zz-estatica' && $static['at']['line'] === $plainLine, 'a4 la estática de una clase sin cargar sale de su declaración por tokens, sin cargarla (R4)', $show($static));
            $fromIndex = $evaluate('INDICE');
            $check($fromIndex['resolved'] && $fromIndex['value'] === 'zz-indice', 'a4b `$map[$key] = 1` escribe en un índice, no desestructura $key: sigue saliendo su literal', $show($fromIndex));
            $fromList = $evaluate('DESESTRUCTURA');
            $check(!$fromList['resolved'] && str_contains((string) $fromList['reason'], 'se desestructura'), 'a4c `[$pair, $rest] = …` sí desestructura: no se resuelve y lo dice', $show($fromList));
            $param = $evaluate('PARAMETRO');
            $check($param['resolved'] && $param['value'] === 'zz-propiedad', 'a4d la estática del padre, no el parámetro homónimo de un método estático del hijo', $show($param));
            $check($before === [] && $loaded() === [], 'a5 class_exists(…, false) es falso para las clases del corpus antes y después de evaluar', $show(['antes' => $before, 'después' => $loaded()]));
            $check($requested === [], 'a6 DISCRIMINANTE: nadie pidió a la autocarga ninguna clase del corpus', $show($requested));
            echoTerminal(' ');

            //─── b · Los secretos ───────────────────────────────────────────────────────────────────────────
            echoTerminal('[b] El valor de una constante con nombre de secreto sale como «…»');
            $secret = $evaluate('SECRETO');
            $check($secret['resolved'] && $secret['value'] === 'SELECT ' . Expression::HIDDEN . ' FROM zz_items', 'b1 DISCRIMINANTE: SELECT con DB_PASSWORD y TABLE: la secreta sale «…» y la de al lado, con su valor', $show($secret));
            $check(!str_contains((string) json_encode($secret), 'zz-no-se-ve'), 'b2 el valor secreto no aparece en ningún campo del resultado', $show($secret));
            $graph = (new AtlasStore($root . '/app', $root))->graph();
            $sinks = (new WriteSinks($graph, fn(string $fqcn): ?string => null, $root, ['zz_items'], $index))->sinks();
            $sink = array_values(array_filter($sinks, fn(array $item): bool => $item['line'] === $lineOf('SUMIDERO')));
            $check(($sink[0]['table'] ?? null) === 'zz_items' && str_contains((string) ($sink[0]['why'] ?? ''), Expression::HIDDEN) && !str_contains((string) json_encode($sinks), 'zz-no-se-ve'), 'b3 el sumidero con la constante secreta: su tabla, y el «why» con «…» en lugar del valor', $show($sink));
            echoTerminal(' ');

            //─── c · El «(» de una cadena interpolada ──────────────────────────────────────────────────────
            echoTerminal('[c] Un «(» dentro de una cadena interpolada no es código');
            $wrapped = $evaluate('PARENTESIS');
            $check($wrapped['resolved'] && $wrapped['value'] === [1, 2], 'c1 DISCRIMINANTE: new IntegerArray([1, 2], "($y"): el paréntesis de la cadena no descuadra la llamada', $show($wrapped));
            $check($requested === [] && $loaded() === [], 'c2 al acabar, sigue sin pedirse ni cargarse ninguna clase del corpus', $show(['pedidas' => $requested, 'cargadas' => $loaded()]));
        } finally {
            spl_autoload_unregister($spy);
        }
        echoTerminal(' ');

        //─── d · El respaldo por reflexión ─────────────────────────────────────────────────────────────
        echoTerminal('[d] El respaldo por reflexión no enseña lo que los tokens habrían escondido');
        require_once $root . '/app/w.php';
        require_once $root . '/outside.php';
        $usesTokens = $index->file('app/u.php')['tokens'] ?? [];
        $usesLines = explode("\n", $usesCode);
        $evaluateUse = function (string $needle) use ($index, $usesTokens, $usesLines): array {
            $line = 1 + (int) array_key_first(array_filter($usesLines, fn(string $text): bool => str_ends_with(rtrim($text), '//' . $needle)));
            $count = count($usesTokens);
            for ($i = 0; $i < $count; $i++) {
                if ($usesTokens[$i]->line !== $line || $usesTokens[$i]->id !== ord('=')) {
                    continue;
                }
                for ($end = $i + 1; $end < $count && $usesTokens[$end]->id !== ord(';'); $end++) {
                }
                return Expression::evaluate($index, 'app/u.php', $i + 1, $end);
            }
            return ['resolved' => false, 'value' => null, 'reason' => "sin «=» en la línea {$line}"];
        };
        $mixed = $evaluateUse('MEZCLA');
        $safe = $evaluateUse('SEGURA');
        $alias = $evaluateUse('ALIAS');
        $cred = $evaluateUse('CRED');
        $plain = $evaluateUse('PLANA');
        $check($mixed['resolved'] && $mixed['value'] === Expression::HIDDEN, 'd1 DISCRIMINANTE: MIXED = self::API_KEY . PHP_EOL (indexada, cargada; los tokens no la evalúan): por reflexión sale «…»', $show($mixed));
        $check($safe['resolved'] && $safe['value'] === "zz-w\n", 'd2 la de al lado, \'zz-w\' . PHP_EOL, sí sale por reflexión con su valor', $show($safe));
        $check($alias['resolved'] && $alias['value'] === Expression::HIDDEN, 'd3 DISCRIMINANTE: ALIAS = self::API_KEY de una clase fuera del índice: se lee su archivo y sale «…»', $show($alias));
        $check($cred['resolved'] && $cred['value'] === Expression::HIDDEN && $plain['resolved'] && $plain['value'] === 'zz-y-visible', 'd4 DISCRIMINANTE: un valor con forma de credencial y nombre inocuo sale «…»; el de al lado, con su valor', $show([$cred, $plain]));
        $check(!preg_match('/zz-[wy]-secreta|51HzzQQ/', (string) json_encode([$mixed, $safe, $alias, $cred, $plain])), 'd5 ningún valor secreto aparece en ningún campo de los resultados');
        $live = $evaluate('VIVA');
        $check($live['resolved'] && $live['value'] === Expression::HIDDEN && !str_contains((string) json_encode($live), '51HzzQQ'), 'd6 DISCRIMINANTE (R10): por la vía del índice, un valor con forma de credencial y nombre inocuo sale «…»', $show($live));
        $wClass = "Zz\\W\\ZzW{$suffix}";
        if (!class_exists($wClass, false)) {
            throw new \RuntimeException("{$wClass} tendría que estar cargada (require_once de w.php)");
        }
        $shownCopy = Atlas::constantValueShown(new \ReflectionClassConstant($wClass, 'COPY'), $index);
        $shownLive = Atlas::constantValueShown(new \ReflectionClassConstant($wClass, 'LIVE'), $index);
        $shownSafe = Atlas::constantValueShown(new \ReflectionClassConstant($wClass, 'SAFE'), $index);
        $check($shownCopy['value'] === null && str_contains((string) $shownCopy['note'], 'nombra') && $shownLive['value'] === null && str_contains((string) $shownLive['note'], 'credencial') && $shownSafe['value'] === "zz-w\n",
            'd7 DISCRIMINANTE (R10): symbol_uses no enseña `const COPY = self::API_KEY` ni un valor con forma de credencial; la de al lado, sí', $show([$shownCopy, $shownLive, $shownSafe]));
        $missing = [];
        $missingSpy = function (string $class) use (&$missing, $suffix): void {
            if (str_starts_with($class, "Zz\\Missing{$suffix}")) {
                $missing[] = $class;
            }
        };
        spl_autoload_register($missingSpy, true, true);
        try {
            $lazy = $evaluateUse('PEREZOSA');
        } catch (\Throwable $error) {
            $lazy = ['resolved' => false, 'value' => null, 'reason' => get_class($error) . ': ' . $error->getMessage()];
        } finally {
            spl_autoload_unregister($missingSpy);
        }
        $check($lazy['resolved'] && $lazy['value'] === Expression::HIDDEN && $missing === [], 'd8 DISCRIMINANTE (R11): DB_PASSWORD = \\Zz\\Missing::X, de una clase cargada fuera del índice: sale «…» sin evaluar el inicializador (nadie pide la clase que nombra)', $show(['resultado' => $lazy, 'pedidas' => $missing]));
        echoTerminal(' ');

        //─── e · autoloadFile(), el respaldo por el cargador de Composer ──────────────────────────────
        echoTerminal('[e] autoloadFile(): el archivo del índice que daría Composer, sin cargar la clase');
        $autoloadFile = new \ReflectionMethod(Expression::class, 'autoloadFile');
        $srcIndex = TokenIndex::get();
        $found = 'PiecesPHP\\Core\\PDFManager';
        $loadedBefore = class_exists($found, false);
        $foundFile = $autoloadFile->invoke(null, $srcIndex, '\\' . $found);
        $loadedAfter = class_exists($found, false);
        $check(!$loadedBefore && $foundFile === 'app/core/psr4/PiecesPHP/Core/PDFManager.php' && !$loadedAfter, 'e1 DISCRIMINANTE: \\PiecesPHP\\Core\\PDFManager, que Composer encuentra: su archivo relativo del índice, sin cargarla (class_exists(…, false) falso antes y después)', $show(['archivo' => $foundFile, 'cargada antes' => $loadedBefore, 'cargada después' => $loadedAfter]));
        $unknown = "Zz\\Desconocida{$suffix}";
        $unknownFile = $autoloadFile->invoke(null, $srcIndex, $unknown);
        $check($unknownFile === null && !class_exists($unknown, false), 'e2 una clase que el cargador no encuentra: null', $show($unknownFile));
        $vendorFile = $autoloadFile->invoke(null, $srcIndex, 'Slim\\App');
        $check($vendorFile === null, 'e3 DISCRIMINANTE: Slim\\App, que Composer encuentra en vendor/, fuera del índice: null', $show($vendorFile));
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

})->setDescription('El mapa del código (ADR 0091): Expression evalúa las constantes por tokens sin autocargar clases, esconde las de nombre de secreto (también en los sumideros) y no confunde un «(» de una cadena interpolada con código; sobre un corpus propio.')->setEffects([CliActions::EFFECT_FILES])->register();
