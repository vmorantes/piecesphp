<?php

//El mapa del código, R5 (ADR 0091): las peticiones de texto en PHP con sus precisiones, sobre un corpus propio y sobre
//el árbol, con canarios fijados por símbolo. Escribe solo en su temporal, que borra. Lee el índice.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\Dictionaries;
use PiecesPHP\Core\Atlas\SymbolIndex;
use PiecesPHP\Core\Atlas\TextIndex;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-texts', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasTexts] Las peticiones de texto: exacta, envoltorio, anotada, grupo y clave dinámicos\e[39m");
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
    //Cada sitio se localiza por su clave literal, única en el corpus.
    $corpus = <<<'CORPUS'
<?php
namespace Zz\T;

use PiecesPHP\Core\Config;
use PiecesPHP\Notifications\NotificationMessage;

class ZzLang {
    const LANG_GROUP = 'zz-class';
    const NUMBER = 7;
}

class ZzWrap {
    const LANG_GROUP = 'zz-wrap';
    public static function t(string $text): string {
        return __(self::LANG_GROUP, $text);
    }
    public function say(): string {
        return self::t('Desde dentro');
    }
}

class ZzOther {
    public function t(string $x): string { return $x; }
}

class ZzGroupWrap {
    public static function pass(string $group, string $key): string {
        return __($group, $key);
    }
}

class ZzTexts {
    public function exact(): void {
        __('zz-lit', 'Literal');
        __(ZzLang::LANG_GROUP, 'Por constante');
        __(ZZ_DEF_GROUP, 'Por define');
        $group = ZzLang::LANG_GROUP;
        __($group, 'Por variable');
        lang('zz-lit', 'Otro idioma', 'en');
        Config::i18n('zz-lit', 'Por i18n');
        __(type: 'zz-lit', message: 'Con nombre');
        __('zz-lit', ZzLang::NUMBER);
        __('zz-whole');
    }
    public function dynamic(string $group, array $row): void {
        __($group, 'Grupo de un parámetro');
        __(ZZ_TWICE, 'Define doble');
        __('zz-lit', $row['k']);
        __(...$row);
        PREFIXtexto zz-mark
        __($row['g'], 'Anotada por grupo');
        PREFIXtexto zz-mark › Clave anotada, con coma
        __($row['g'], $row['k'] . 'MARCA-CLAVE');
        PREFIXtexto zz-otro › No aplica
        __('zz-lit', $row['k'] . 'MARCA-OTRO');
        PREFIXtexto zz-lit
        __('zz-lit', $row['k'] . 'MARCA-SIN-CLAVE');
        PREFIXtexto zz mal
        __($row['g'], 'Marca mal formada');
    }
    public function branches(bool $x): void {
        $g = 'grupo-a';
        foreach (['grupo-b', 'grupo-c'] as $g) {
            __($g, 'Clave uno');
        }
        if ($x) { $h = 'grupo-d'; } else { $h = 'grupo-e'; }
        __($h, 'Clave dos');
        if ($x) { $s = 'grupo-f'; } else { $s = 'grupo-f'; }
        __($s, 'Clave tres');
        $t = 'grupo-g';
        if ($x) { $t = 'grupo-h'; }
        __($t, 'Clave cuatro');
        $u = 'grupo-i';
        __($u, 'Clave cinco');
        foreach (['k' => 'v'] as $k => $w) {
            $k = 'grupo-j';
            __($k, 'Clave seis');
        }
        $m = 'grupo-k';
        $m .= '-mas';
        __($m, 'Clave siete');
    }
    public function wrapped($unknown, string $k, $obj): void {
        ZzWrap::t('Por envoltorio');
        ZzWrap::t($k . 'VIA-DINAMICA');
        $unknown->t('Por nombre');
        $obj->__('zz-lit', 'Método, no la función');
        ZzGroupWrap::pass(ZzLang::LANG_GROUP, 'Grupo del que llama');
        $n = new NotificationMessage(kind: 'k', level: 'info', langGroup: ZzLang::LANG_GROUP, titleKey: 'Título', bodyKey: 'Cuerpo');
        $m = new NotificationMessage(kind: 'k', level: 'info', langGroup: 'zz-n', titleKey: 'Solo título', bodyKey: null);
        $p = new NotificationMessage('k', 'info', 'zz', 'Posicional');
    }
}
CORPUS;
    $corpus = str_replace('PREFIX', '//' . $prefix, $corpus);
    $defines = "<?php\ndefine('ZZ_DEF_GROUP', 'zz-def');\ndefine('ZZ_TWICE', 'zz-a');\n";
    $defines2 = "<?php\ndefine('ZZ_TWICE', 'zz-b');\n";
    $shadow = "<?php\nnamespace Zz\\S;\n\nfunction __(\$a, \$b = null) { return \$a; }\n\nfunction f() {\n    return __('zz-lit', 'Tapada');\n}\n";
    $view = "<?php \$langGroup = \\Zz\\T\\ZzLang::LANG_GROUP; ?>\n<p><?= __(\$langGroup, 'En vista') ?></p>\n<p><?= __(\$viewGroup, 'Sin asignar') ?></p>\n<?php \$items = array_map(fn(\$x) => __(\$langGroup, 'En flecha'), []); ?>\n";
    $view2 = "<?php \$vg = 'grupo-a'; foreach (['x', 'y'] as \$vg): ?>\n<p><?= __(\$vg, 'Vista uno') ?></p>\n<?php endforeach; ?>\n"
        . "<?php if (\$c): \$vh = 'grupo-d'; else: \$vh = 'grupo-e'; endif; ?>\n<p><?= __(\$vh, 'Vista dos') ?></p>\n"
        . "<?php \$vi = 'grupo-i'; if (\$c): ?>\n<b>x</b>\n<?php endif; ?>\n<p><?= __(\$vi, 'Vista tres') ?></p>\n";
    //R4: una estática que el constructor reescribe en ejecución; el espacio de nombres con sufijo, porque la suite la carga.
    $staticSuffix = bin2hex(random_bytes(4));
    $staticNamespace = "Zz\\St{$staticSuffix}";
    $static = "<?php\nnamespace {$staticNamespace};\n\nclass ZzStatic\n{\n    public static \$title = 'zz-declarada';\n    public function __construct()\n    {\n        self::\$title = 'zz-mutada';\n    }\n}\n\nclass ZzStaticUse\n{\n    public function run(): void\n    {\n        __(ZzStatic::\$title, 'Por estática');\n        __('zz-lit', ZzStatic::\$title);\n    }\n}\n";
    //R6a: una vista cuyos grupos da quien la pinta (ViewIndex, sintético abajo), y una clave con escapes de comillas dobles.
    $view3 = "<p><?= __(\$oneSite, 'Por un sitio') ?></p>\n<p><?= __(\$twoSites, 'Por dos sitios') ?></p>\n<p><?= __(\$badSite, 'Sitio sin resolver') ?></p>\n"
        . "<p><?= __(\$noSites, 'Sin sitios') ?></p>\n<?php \$copied = \$oneSite; ?>\n<p><?= __(\$copied, 'Por copia') ?></p>\n<p><?= __(\$oneSite, \$row['k']) ?></p>\n"
        . "<p><?= __('zz-lit', \"Escape\\a\\u{e9}\\$\\q\") ?></p>\n"
        . "<p><?= __(\$pisada, 'Pisada por global') ?></p>\n";
    $files = ['app/t.php' => $corpus, 'app/v3.php' => $view3, 'app/d.php' => $defines, 'app/d2.php' => $defines2, 'app/s.php' => $shadow, 'app/v.php' => $view, 'app/v2.php' => $view2, 'app/st.php' => $static];
    $lineOf = function (string $file, string $needle) use ($files): int {
        foreach (explode("\n", $files[$file]) as $number => $text) {
            if (str_contains($text, $needle)) {
                return $number + 1;
            }
        }
        return 0;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-texts-' . bin2hex(random_bytes(4));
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
        if (!mkdir($root . '/app', 0777, true)) {
            throw new \RuntimeException("no se pudo crear {$root}");
        }
        foreach ($files as $file => $code) {
            if (file_put_contents($root . '/' . $file, $code) === false) {
                throw new \RuntimeException("no se pudo escribir {$file}");
            }
        }
        $graph = (new AtlasStore($root . '/app', $root))->graph();
        //Un índice de tokens del corpus para Expression: el de src/ no lo contiene.
        $reflection = new \ReflectionClass(TokenIndex::class);
        $tokenIndex = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($tokenIndex, $root);
        $index = TextIndex::build($graph, $root, $tokenIndex);
        $at = function (string $file, string $needle) use ($index, $lineOf): array {
            $line = $lineOf($file, $needle);
            return array_values(array_filter($index['requests'], fn(array $request): bool => $request['file'] === $file && $request['line'] === $line));
        };
        $one = function (string $file, string $needle) use ($at): ?array {
            $found = $at($file, $needle);
            return count($found) === 1 ? $found[0] : null;
        };
        $is = fn(?array $request, string $precision, ?string $group, ?string $key): bool => $request !== null && $request['precision'] === $precision && $request['group'] === $group && $request['key'] === $key;

        echoTerminal("\e[36m[a] Exactas\e[39m");
        $check($is($one('app/t.php', "'Literal'"), TextIndex::EXACT, 'zz-lit', 'Literal') && ($one('app/t.php', "'Literal'")['symbol'] ?? null) === 'Zz\\T\\ZzTexts::exact', 'a1 __(literal, literal): exacta, dentro de ZzTexts::exact', $show($one('app/t.php', "'Literal'")));
        $check($is($one('app/t.php', 'Por constante'), TextIndex::EXACT, 'zz-class', 'Por constante'), 'a2 DISCRIMINANTE: grupo por Clase::CONSTANTE (Expression)', $show($one('app/t.php', 'Por constante')));
        $check($is($one('app/t.php', 'Por define'), TextIndex::EXACT, 'zz-def', 'Por define') && ($one('app/t.php', 'Por define')['groupFrom'] ?? null) === 'define', 'a3 DISCRIMINANTE: grupo por define()', $show($one('app/t.php', 'Por define')));
        $check($is($one('app/t.php', 'Por variable'), TextIndex::EXACT, 'zz-class', 'Por variable'), 'a4 grupo por variable asignada en el método', $show($one('app/t.php', 'Por variable')));
        $check($is($one('app/t.php', 'Otro idioma'), TextIndex::EXACT, 'zz-lit', 'Otro idioma') && ($one('app/t.php', 'Otro idioma')['form'] ?? null) === TextIndex::FORM_LANG, 'a5 lang(): forma lang', $show($one('app/t.php', 'Otro idioma')));
        $check($is($one('app/t.php', 'Por i18n'), TextIndex::EXACT, 'zz-lit', 'Por i18n') && ($one('app/t.php', 'Por i18n')['form'] ?? null) === TextIndex::FORM_I18N, 'a6 DISCRIMINANTE: Config::i18n() por su `use`', $show($one('app/t.php', 'Por i18n')));
        $check($is($one('app/t.php', 'Con nombre'), TextIndex::EXACT, 'zz-lit', 'Con nombre'), 'a7 argumentos con nombre (type:, message:)', $show($one('app/t.php', 'Con nombre')));
        $check($is($one('app/t.php', 'ZzLang::NUMBER'), TextIndex::EXACT, 'zz-lit', '7'), 'a8 una clave entera de constante: «7», como la pasa PHP', $show($one('app/t.php', 'ZzLang::NUMBER')));
        $whole = $one('app/t.php', "'zz-whole'");
        $check($whole !== null && $whole['precision'] === TextIndex::EXACT && ($whole['whole'] ?? false) === true && $whole['key'] === null, 'a9 __(grupo) sin clave: el grupo entero', $show($whole));
        $check($is($one('app/v.php', 'En vista'), TextIndex::EXACT, 'zz-class', 'En vista') && ($one('app/v.php', 'En vista')['symbol'] ?? null) === 'app/v.php', 'a10 DISCRIMINANTE: en una vista, la variable asignada arriba en el archivo; su símbolo es el archivo', $show($one('app/v.php', 'En vista')));
        $check($is($one('app/v.php', 'En flecha'), TextIndex::EXACT, 'zz-class', 'En flecha'), 'a11 una flecha de la vista ve la variable de la vista', $show($one('app/v.php', 'En flecha')));

        echoTerminal("\e[36m[b] Dinámicas, con su motivo\e[39m");
        $param = $one('app/t.php', 'Grupo de un parámetro');
        $check($param !== null && $param['precision'] === TextIndex::DYNAMIC_GROUP && $param['key'] === 'Grupo de un parámetro' && ($param['reason'] ?? '') !== '', 'b1 grupo de un parámetro con clave literal: grupo dinámico (no es envoltorio: la clave no es el parámetro)', $show($param));
        $twice = $one('app/t.php', 'Define doble');
        $check($twice !== null && $twice['precision'] === TextIndex::DYNAMIC_GROUP && str_contains((string) ($twice['reason'] ?? ''), 'más de una definición'), 'b2 DISCRIMINANTE: un define con dos valores no se resuelve a uno de ellos', $show($twice));
        $key = $at('app/t.php', "__('zz-lit', \$row['k']);");
        $check(count($key) === 1 && $key[0]['precision'] === TextIndex::DYNAMIC_KEY && $key[0]['group'] === 'zz-lit', 'b3 clave de un arreglo: clave dinámica, con el grupo resuelto', $show($key));
        $unassigned = $one('app/v.php', 'Sin asignar');
        $check($unassigned !== null && $unassigned['precision'] === TextIndex::DYNAMIC_GROUP && str_contains((string) ($unassigned['reason'] ?? ''), 'no se asigna en el archivo'), 'b4 variable de vista sin asignar: grupo dinámico, «la da quien lo pinta»', $show($unassigned));
        $spread = array_values(array_filter($index['notSeen'], fn(array $item): bool => $item['file'] === 'app/t.php' && $item['line'] === $lineOf('app/t.php', '__(...$row)')));
        $check(count($spread) === 1 && str_contains($spread[0]['reason'], 'desplegados'), 'b5 __(...$args): no visto, con su motivo', $show($spread));
        $check(array_filter($index['unresolved'], fn(array $item): bool => $item['reason'] === '') === [], 'b6 toda no resuelta lleva su motivo');

        echoTerminal("\e[36m[c] Anotadas\e[39m");
        $check($is($one('app/t.php', 'Anotada por grupo'), TextIndex::ANNOTATED, 'zz-mark', 'Anotada por grupo'), 'c1 @pcsphp-texto grupo: el grupo de la marca, la clave literal', $show($one('app/t.php', 'Anotada por grupo')));
        $check($is($one('app/t.php', 'MARCA-CLAVE'), TextIndex::ANNOTATED, 'zz-mark', 'Clave anotada, con coma'), 'c2 DISCRIMINANTE: @pcsphp-texto grupo › clave, con coma dentro de la clave', $show($one('app/t.php', 'MARCA-CLAVE')));
        $otro = $one('app/t.php', 'MARCA-OTRO');
        $check($otro !== null && $otro['precision'] === TextIndex::DYNAMIC_KEY && $otro['group'] === 'zz-lit', 'c3 DISCRIMINANTE: una marca que contradice el grupo resuelto no anota', $show($otro));
        $noKey = $one('app/t.php', 'MARCA-SIN-CLAVE');
        $check($noKey !== null && $noKey['precision'] === TextIndex::DYNAMIC_KEY, 'c4 DISCRIMINANTE: una marca sin clave no anota una clave dinámica', $show($noKey));
        $bad = $one('app/t.php', 'Marca mal formada');
        $check($bad !== null && $bad['precision'] === TextIndex::DYNAMIC_GROUP, 'c5 una marca mal formada no anota', $show($bad));
        $marks = array_column($index['marks'], null, 'line');
        $check(($marks[$lineOf('app/t.php', 'texto zz-otro')]['applied'] ?? null) === 0 && ($marks[$lineOf('app/t.php', 'texto zz-mark ›')]['applied'] ?? null) === 1 && ($marks[$lineOf('app/t.php', 'texto zz mal')]['error'] ?? null) !== null, 'c6 las marcas dicen cuántas peticiones anotan y su error', $show($index['marks']));

        echoTerminal("\e[36m[d] Envoltorios, por el grafo\e[39m");
        $wrappers = array_column($index['wrappers'], null, 'id');
        $check(isset($wrappers['Zz\\T\\ZzWrap::t']) && $wrappers['Zz\\T\\ZzWrap::t']['group'] === 'zz-wrap' && $wrappers['Zz\\T\\ZzWrap::t']['keyParam'] === 0, 'd1 ZzWrap::t es envoltorio de zz-wrap con la clave en el parámetro 0', $show($wrappers['Zz\\T\\ZzWrap::t'] ?? $index['wrappers']));
        $check(!isset($wrappers['Zz\\T\\ZzOther::t']) && !isset($wrappers['Zz\\T\\ZzTexts::dynamic']), 'd2 DISCRIMINANTE: ni un método que no traduce ni uno con grupo de parámetro y clave literal son envoltorios', $show(array_keys($wrappers)));
        $via = $one('app/t.php', "ZzWrap::t('Por envoltorio')");
        $check($is($via, TextIndex::WRAPPER, 'zz-wrap', 'Por envoltorio') && ($via['via'] ?? null) === 'Zz\\T\\ZzWrap::t' && $via['symbol'] === 'Zz\\T\\ZzTexts::wrapped', 'd3 DISCRIMINANTE: la llamada al envoltorio se resuelve en el sitio que llama', $show($via));
        $check($is($one('app/t.php', "self::t('Desde dentro')"), TextIndex::WRAPPER, 'zz-wrap', 'Desde dentro'), 'd4 self::t() desde la propia clase', $show($one('app/t.php', "self::t('Desde dentro')")));
        $viaDynamic = $one('app/t.php', 'VIA-DINAMICA');
        $check($viaDynamic !== null && $viaDynamic['precision'] === TextIndex::DYNAMIC_KEY && $viaDynamic['group'] === 'zz-wrap' && ($viaDynamic['via'] ?? null) === 'Zz\\T\\ZzWrap::t', 'd5 envoltorio con clave calculada: clave dinámica, con el grupo del envoltorio', $show($viaDynamic));
        $inner = $one('app/t.php', 'return __(self::LANG_GROUP, $text)');
        $check($inner !== null && $inner['precision'] === TextIndex::WRAPPER && ($inner['delegated'] ?? false) === true && $inner['key'] === null, 'd6 la llamada interior del envoltorio: delegada, sin clave', $show($inner));
        $byName = array_values(array_filter($index['ambiguous'], fn(array $item): bool => $item['line'] === $lineOf('app/t.php', "\$unknown->t('Por nombre')")));
        $check(count($byName) === 1 && $at('app/t.php', "\$unknown->t('Por nombre')") === [] && $byName[0]['candidates'] === 2, 'd7 DISCRIMINANTE: por nombre entre un envoltorio y otro método: ambigua, fuera del universo y listada', $show($byName));
        $check($at('app/t.php', 'Método, no la función') === [], 'd8 DISCRIMINANTE: $obj->__() es un método, no la función de traducción', $show($at('app/t.php', 'Método, no la función')));
        $pass = $one('app/t.php', 'Grupo del que llama');
        $check($is($pass, TextIndex::WRAPPER, 'zz-class', 'Grupo del que llama') && ($wrappers['Zz\\T\\ZzGroupWrap::pass']['groupParam'] ?? null) === 0, 'd9 envoltorio con el grupo en un parámetro: el grupo sale del argumento del que llama', $show($pass));
        $check($at('app/s.php', 'Tapada') === [], 'd10 DISCRIMINANTE: una función __ del espacio de nombres tapa a la global: no es una petición', $show($at('app/s.php', 'Tapada')));

        echoTerminal("\e[36m[e] NotificationMessage\e[39m");
        $named = $at('app/t.php', "titleKey: 'Título'");
        $check(count($named) === 2 && $named[0]['form'] === TextIndex::FORM_NOTIFICATION && array_column($named, 'group') === ['zz-class', 'zz-class'] && array_column($named, 'precision') === [TextIndex::EXACT, TextIndex::EXACT], 'e1 con nombre: titleKey y bodyKey, grupo por constante', $show($named));
        $check(count($at('app/t.php', "'Solo título'")) === 1, 'e2 bodyKey: null no es una petición', $show($at('app/t.php', "'Solo título'")));
        $positional = array_values(array_filter($index['notSeen'], fn(array $item): bool => $item['line'] === $lineOf('app/t.php', 'Posicional')));
        $check(count($positional) === 1 && $positional[0]['form'] === TextIndex::FORM_NOTIFICATION && $at('app/t.php', 'Posicional') === [], 'e3 DISCRIMINANTE: con posicionales, no visto con su motivo y sin petición', $show($positional));

        echoTerminal("\e[36m[g] Una variable con más de un valor posible (R3)\e[39m");
        $isDynamicGroup = fn(?array $request, string $needle): bool => $request !== null && $request['precision'] === TextIndex::DYNAMIC_GROUP && $request['group'] === null && str_contains((string) ($request['reason'] ?? ''), $needle);
        $check($isDynamicGroup($one('app/t.php', 'Clave uno'), 'foreach'), 'g1 DISCRIMINANTE: $g = \'grupo-a\' y luego foreach (… as $g): grupo dinámico, no grupo-a', $show($one('app/t.php', 'Clave uno')));
        $check($isDynamicGroup($one('app/t.php', 'Clave dos'), 'ramas distintas'), 'g2 DISCRIMINANTE: if ($x) { $h = \'grupo-d\'; } else { $h = \'grupo-e\'; }: grupo dinámico, no grupo-e', $show($one('app/t.php', 'Clave dos')));
        $check($is($one('app/t.php', 'Clave tres'), TextIndex::EXACT, 'grupo-f', 'Clave tres'), 'g3 las dos ramas con el mismo literal: exacta', $show($one('app/t.php', 'Clave tres')));
        $check($isDynamicGroup($one('app/t.php', 'Clave cuatro'), 'ramas distintas'), 'g4 DISCRIMINANTE: una asignación antes y otra dentro de un if: grupo dinámico', $show($one('app/t.php', 'Clave cuatro')));
        $check($is($one('app/t.php', 'Clave cinco'), TextIndex::EXACT, 'grupo-i', 'Clave cinco'), 'g5 una sola asignación sin condición: exacta', $show($one('app/t.php', 'Clave cinco')));
        $check($is($one('app/t.php', 'Clave seis'), TextIndex::EXACT, 'grupo-j', 'Clave seis'), 'g6 la clave del foreach reasignada dentro del cuerpo, antes del uso: manda la asignación', $show($one('app/t.php', 'Clave seis')));
        $check($isDynamicGroup($one('app/t.php', 'Clave siete'), '.='), 'g7 DISCRIMINANTE: $m .= \'-mas\' tras la asignación: grupo dinámico, no grupo-k', $show($one('app/t.php', 'Clave siete')));
        $check($isDynamicGroup($one('app/v2.php', 'Vista uno'), 'foreach'), 'g8 DISCRIMINANTE: en una vista, foreach (… as $vg): tras $vg = \'grupo-a\': grupo dinámico', $show($one('app/v2.php', 'Vista uno')));
        $check($isDynamicGroup($one('app/v2.php', 'Vista dos'), 'ramas distintas'), 'g9 DISCRIMINANTE: en una vista, if: … else: … endif;: grupo dinámico, no grupo-e', $show($one('app/v2.php', 'Vista dos')));
        $check($is($one('app/v2.php', 'Vista tres'), TextIndex::EXACT, 'grupo-i', 'Vista tres'), 'g10 en una vista, una sintaxis alternativa entera entre la asignación y el uso no la vuelve condicional', $show($one('app/v2.php', 'Vista tres')));

        echoTerminal("\e[36m[h] Una estática: su valor declarado, cargada o no su clase (R4)\e[39m");
        $requestsOf = fn(array $built): array => array_values(array_filter($built['requests'], fn(array $request): bool => $request['file'] === 'app/st.php'));
        $beforeLoading = $requestsOf($index);
        $wasLoaded = class_exists($staticNamespace . '\\ZzStatic', false);
        require_once $root . '/app/st.php';
        $staticClass = $staticNamespace . '\\ZzStatic';
        new $staticClass();
        $afterLoading = $requestsOf(TextIndex::build($graph, $root, $tokenIndex));
        $byStatic = array_values(array_filter($beforeLoading, fn(array $request): bool => $request['key'] === 'Por estática'));
        $check(!$wasLoaded && count($byStatic) === 1 && $byStatic[0]['precision'] === TextIndex::EXACT && $byStatic[0]['group'] === 'zz-declarada', 'h1 sin cargar la clase, ZzStatic::$title da su valor declarado, exacta', $show($beforeLoading));
        $check($afterLoading === $beforeLoading, 'h2 DISCRIMINANTE: cargada la clase y reescrita la estática en su constructor, TextIndex::build() da lo mismo', $show(['antes' => $beforeLoading, 'después' => $afterLoading]));

        echoTerminal("\e[36m[i] Una sola gramática para las marcas de texto (R6)\e[39m");
        $accented = TextIndex::parseMark($prefix . 'texto configuración › Clave');
        $accentedLine = SymbolIndex::parseMarkLine('//' . $prefix . 'texto configuración › Clave');
        $check($accented === ['group' => 'configuración', 'key' => 'Clave', 'error' => null] && is_array($accentedLine) && $accentedLine['error'] === null,
            'i1 DISCRIMINANTE: un grupo con tilde lo aceptan las dos lecturas de la marca (SymbolIndex y parseMark)', $show($accented));
        $strayMark = ['file' => 'app/zz.php', 'line' => 7, 'from' => 8, 'to' => 8, 'text' => $prefix . 'texto zz-ok', 'group' => null, 'key' => null, 'error' => 'grupo mal formado «zz-ok»', 'applied' => 0];
        $strayFailures = Atlas::textMarkFailuresOf([$strayMark], []);
        $check(count($strayFailures) === 1 && str_contains($strayFailures[0], 'app/zz.php:7') && str_contains($strayFailures[0], 'no se entiende'), 'i2 DISCRIMINANTE: una marca de texto que parseMark() no entiende hace fallar la 78, no se salta', $show($strayFailures));

        echoTerminal("\e[36m[j] El grupo de una vista, de quien la pinta (R6a)\e[39m");
        $views = ['bound' => ['app/v3.php' => [
            '$oneSite' => [['value' => 'zz-uno', 'site' => 'Zz\\C::a', 'from' => 'literal', 'at' => 'app/c.php:10']],
            '$twoSites' => [['value' => 'zz-b', 'site' => 'Zz\\C::a', 'from' => 'literal', 'at' => 'app/c.php:11'], ['value' => 'zz-a', 'site' => 'Zz\\C::b', 'from' => 'constante', 'at' => 'app/c.php:20'], ['value' => 'zz-b', 'site' => 'Zz\\C::c', 'from' => 'literal', 'at' => 'app/c.php:30']],
            'badSite' => [['value' => 'zz-uno', 'site' => 'Zz\\C::a', 'from' => 'literal', 'at' => 'app/c.php:12'], ['site' => 'Zz\\C::d', 'from' => 'parámetro', 'at' => 'app/c.php:40', 'reason' => 'ZZ-MOTIVO']],
            '$pisada' => [['value' => 'zz-pisado', 'site' => 'Zz\\C::e', 'from' => 'data', 'at' => 'app/c.php:50', 'overridden' => true], ['value' => 'zz-global', 'site' => 'Zz\\C::e', 'from' => 'global', 'at' => 'app/b.php:5']],
        ]]];
        $byView = TextIndex::build($graph, $root, $tokenIndex, $views);
        $inView = function (string $needle) use ($byView, $lineOf): ?array {
            $found = array_values(array_filter($byView['requests'], fn(array $request): bool => $request['file'] === 'app/v3.php' && $request['line'] === $lineOf('app/v3.php', $needle)));
            return count($found) === 1 ? $found[0] : null;
        };
        $one3 = $inView('Por un sitio');
        $check($is($one3, TextIndex::VIEW, 'zz-uno', 'Por un sitio') && ($one3['groups'] ?? null) === ['zz-uno'] && ($one3['via'] ?? null) === [['site' => 'Zz\\C::a', 'at' => 'app/c.php:10']], 'j1 DISCRIMINANTE: un sitio que pinta la vista con un grupo: «por vista», groups de 1 y via el sitio', $show($one3));
        $two3 = $inView('Por dos sitios');
        $check($is($two3, TextIndex::VIEW, 'zz-a', 'Por dos sitios') && ($two3['groups'] ?? null) === ['zz-a', 'zz-b'] && count($two3['via'] ?? []) === 3, 'j2 DISCRIMINANTE: tres sitios con dos grupos distintos: una sola petición, groups de 2 ordenados y sin repetir, group el primero', $show($two3));
        $bad3 = $inView('Sitio sin resolver');
        $check($bad3 !== null && $bad3['precision'] === TextIndex::DYNAMIC_GROUP && $bad3['group'] === null && !isset($bad3['groups']) && str_contains((string) ($bad3['reason'] ?? ''), 'Zz\\C::d (app/c.php:40)') && str_contains((string) ($bad3['reason'] ?? ''), 'ZZ-MOTIVO'), 'j3 DISCRIMINANTE: si un sitio no resuelve, grupo dinámico con el sitio y su motivo (la variable, también sin `$`)', $show($bad3));
        $none3 = $inView('Sin sitios');
        $check($none3 !== null && $none3['precision'] === TextIndex::DYNAMIC_GROUP && str_contains((string) ($none3['reason'] ?? ''), 'ningún sitio'), 'j4 una variable sin sitios que la den: grupo dinámico, con su motivo', $show($none3));
        $check($is($inView('Por copia'), TextIndex::VIEW, 'zz-uno', 'Por copia'), 'j5 DISCRIMINANTE: $copied = $oneSite en la vista: el grupo de quien la pinta llega a la copia', $show($inView('Por copia')));
        $keyByView = $inView("\$row['k']");
        $check($keyByView !== null && $keyByView['precision'] === TextIndex::DYNAMIC_KEY && $keyByView['group'] === 'zz-uno', 'j6 grupo por vista con clave dinámica: clave dinámica, con el grupo', $show($keyByView));
        $plain = $index;
        $nullViews = TextIndex::build($graph, $root, $tokenIndex, null);
        unset($plain['milliseconds'], $nullViews['milliseconds']);
        $plainV3 = array_values(array_filter($index['requests'], fn(array $request): bool => $request['file'] === 'app/v3.php' && $request['line'] <= 4));
        $check($nullViews === $plain && array_column($plainV3, 'precision') === array_fill(0, 4, TextIndex::DYNAMIC_GROUP) && array_filter($plainV3, fn(array $request): bool => !str_ends_with((string) $request['reason'], 'la da quien lo pinta o lo incluye')) === [], 'j7 DISCRIMINANTE: con $views null, todo como sin vistas (grupo dinámico, «la da quien lo pinta»)', $show($plainV3));
        $overridden = $inView('Pisada por global');
        $check($is($overridden, TextIndex::VIEW, 'zz-global', 'Pisada por global') && ($overridden['groups'] ?? null) === ['zz-global'] && ($overridden['via'] ?? null) === [['site' => 'Zz\\C::e', 'at' => 'app/b.php:5']], 'j11 DISCRIMINANTE: una entrada que pisa una global del mismo sitio (overridden) no da su grupo: solo el de la global', $show($overridden));
        $check(($byView['coverage'][TextIndex::VIEW] ?? null) === 4 && in_array(TextIndex::VIEW, TextIndex::RESOLVED, true) && array_sum($byView['coverage']) === $byView['universe'] && array_filter($byView['unresolved'], fn(array $item): bool => $item['precision'] === TextIndex::VIEW) === [], 'j8 «por vista» cuenta en la cobertura como resuelta y no va a unresolved', $show($byView['coverage']));
        $literals = ["'a\\'b\\\\c\\n'", '"x\\a\\b\\u{e9}\\$\\q\\x41\\101\\t"', '"\\\\\\""', 'b\'bin\''];
        $same = array_map(fn(string $literal): array => [TextIndex::unquote($literal), Dictionaries::literal($literal)], $literals);
        $check(array_filter($same, fn(array $pair): bool => $pair[0] !== $pair[1]) === [] && $same[1][0] === "x\\a\\b\u{e9}\$\\qAA\t" && $same[0][0] === "a'b\\c\\n", 'j9 DISCRIMINANTE: TextIndex desescapa como Dictionaries::literal (\\a, \\b y \\q se quedan; \\u{…} sí)', $show($same));
        $check($is($one('app/v3.php', 'Escape'), TextIndex::EXACT, 'zz-lit', "Escape\\a\u{e9}\$\\q"), 'j10 la clave pedida con escapes sale como la escribe PHP', $show($one('app/v3.php', 'Escape')));

        echoTerminal("\e[36m[f] Cobertura\e[39m");
        $check(array_sum($index['coverage']) === $index['universe'] && $index['universe'] === count($index['requests']) + count($index['notSeen']), "f1 la cobertura suma el universo ({$index['universe']})", $show($index['coverage']));
        $check(TextIndex::parseMark($prefix . 'texto g › a › b') === ['group' => 'g', 'key' => 'a › b', 'error' => null] && TextIndex::parseMark($prefix . 'texto g ›')['error'] !== null, 'f2 parseMark: la clave es todo lo que sigue al primer «›»; vacía, error');

        echoTerminal("\e[36m[r] El árbol, con canarios por símbolo\e[39m");
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $real = TextIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get());
        echoTerminal("   universo: {$real['universe']} peticiones en {$real['files']} archivos; {$real['milliseconds']} ms");
        foreach ($real['coverage'] as $precision => $count) {
            echoTerminal(sprintf('   %-15s %5d de %d (%.2f %%)', $precision, $count, $real['universe'], $real['universe'] > 0 ? 100 * $count / $real['universe'] : 0));
        }
        echoTerminal('   formas: ' . $show($real['byForm']) . '; por nombre, ambiguas (fuera del universo): ' . count($real['ambiguous']) . '; definiciones: ' . count($real['definitions']));
        foreach ($real['wrappers'] as $wrapper) {
            echoTerminal("   envoltorio {$wrapper['id']} (grupo " . ($wrapper['group'] ?? 'del parámetro ' . $wrapper['groupParam']) . ", {$wrapper['callers']} sitios)");
        }
        if ($detail) {
            foreach ($real['unresolved'] as $item) {
                echoTerminal("   {$item['file']}:{$item['line']} [{$item['precision']}] {$item['symbol']}: {$item['reason']}");
            }
            foreach ($real['notSeen'] as $item) {
                echoTerminal("   NO VISTO {$item['file']}:{$item['line']} {$item['symbol']}: {$item['reason']}");
            }
        }
        $realWrappers = array_column($real['wrappers'], null, 'id');
        $cache = ['PiecesPHP\\Core\\Cache\\CacheControllersCriteries::__', 'PiecesPHP\\Core\\Cache\\CacheControllersCritery::__', 'PiecesPHP\\Core\\Cache\\CacheControllersManager::__'];
        $check(array_filter($cache, fn(string $id): bool => ($realWrappers[$id]['group'] ?? null) !== \PiecesPHP\Core\Cache\CacheControllersManager::LANG_GROUP) === [], 'r1 los tres __ de Core/Cache son envoltorios de su LANG_GROUP (cotejado con la constante viva)', $show(array_intersect_key($realWrappers, array_flip($cache))));
        $health = $realWrappers['PiecesPHP\\SystemStatus\\SystemHealth::t'] ?? null;
        $check($health !== null && $health['group'] === \PiecesPHP\SystemStatus\Controllers\SystemStatusController::LANG_GROUP && $health['callers'] > 0, 'r2 SystemHealth::t, hallado midiendo: envoltorio del grupo de SystemStatusController, con sitios que lo llaman', $show($health));
        $viaManager = array_values(array_filter($real['requests'], fn(array $request): bool => ($request['via'] ?? null) === 'PiecesPHP\\Core\\Cache\\CacheControllersManager::__'));
        $check($viaManager !== [] && array_filter($viaManager, fn(array $request): bool => $request['precision'] !== TextIndex::WRAPPER || $request['group'] !== 'cache_manager_messages' || !is_string($request['key'])) === [], 'r3 DISCRIMINANTE: lo pedido por CacheControllersManager::__ sale en el sitio que llama, con grupo y clave', $show($viaManager));
        $site = array_values(array_filter($real['requests'], fn(array $request): bool => str_starts_with($request['symbol'], 'PiecesPHP\\Settings\\Controllers\\SiteFilesController::') && $request['form'] === TextIndex::FORM_LANG && $request['key'] === 'Inicio'));
        $check(count($site) === 1 && $site[0]['precision'] === TextIndex::EXACT && $site[0]['group'] === \PiecesPHP\Settings\Controllers\SettingsController::LANG_GROUP, 'r4 lang(SettingsController::LANG_GROUP, \'Inicio\', …) en SiteFilesController: exacta, con el grupo vivo', $show($site));
        $notices = array_values(array_filter($real['requests'], fn(array $request): bool => $request['symbol'] === 'PiecesPHP\\UserSystem\\AccountChangeNotice::message'));
        $check(count($notices) === 6 && array_unique(array_column($notices, 'precision')) === [TextIndex::EXACT] && array_unique(array_column($notices, 'group')) === [\PiecesPHP\UserSystem\UserSystemFeaturesLang::LANG_GROUP], 'r5 AccountChangeNotice::message: tres NotificationMessage con nombre, seis claves exactas', $show($notices));
        $scan = array_values(array_filter($real['requests'], fn(array $request): bool => str_starts_with($request['symbol'], 'Terminal\\Tasks\\ScanMissingLangTask::') && $request['form'] === TextIndex::FORM_LANG));
        $check($scan !== [] && array_unique(array_column($scan, 'precision')) === [TextIndex::DYNAMIC_GROUP], 'r6 lang($grupo, $mensaje) de ScanMissingLangTask: grupo dinámico', $show($scan));
        $check(array_values(array_unique(array_column($real['definitions'], 'symbol'))) === ['\\__', '\\lang'], 'r7 DISCRIMINANTE: las llamadas de dentro de __ y lang son su definición, fuera del universo', $show($real['definitions']));
        $cross = $real['graph'];
        $check($cross['edges'] > 0 && $cross['edges'] === $cross['tokens'] && $cross['onlyInGraph'] === [] && $cross['onlyInTokens'] === [], "r8 DISCRIMINANTE: las __( por tokens cuadran con las aristas exactas del grafo hacia \\__ ({$cross['tokens']} y {$cross['edges']}, por archivo:línea)", $show($cross));
        $users = array_values(array_filter($real['requests'], fn(array $request): bool => ($request['via'] ?? null) === 'PiecesPHP\\UserSystem\\Controllers\\UsersController::getMessage'));
        $check($users !== [] && array_unique(array_column($users, 'group')) === ['users'] && count(array_filter($real['ambiguous'], fn(array $item): bool => $item['method'] === 'getMessage')) > 0, 'r9 UsersController::getMessage: sus llamadas exactas son envoltorio de users; las getMessage por nombre (excepciones) quedan ambiguas', $show(count($users)));
        $export = array_values(array_filter($real['requests'], fn(array $request): bool => $request['symbol'] === 'app/classes/DataImportExportUtility/Views/data-transfer/export-form.php' && $request['key'] === 'Filtros guardados'));
        $check(count($export) === 1 && $export[0]['precision'] === TextIndex::EXACT && $export[0]['group'] === \PiecesPHP\Core\DataTransfer\Import\ImportRunner::LANG_GROUP, 'r10 la vista export-form.php: $engineLang = ImportRunner::LANG_GROUP arriba, exacta', $show($export));
        $check(array_sum($real['coverage']) === $real['universe'] && $real['universe'] > 3000 && array_filter($real['unresolved'], fn(array $item): bool => $item['reason'] === '') === [], "r11 la cobertura suma el universo ({$real['universe']}, del orden de las 4.087 «__(» medidas el 25) y lo no resuelto lleva motivo", $show($real['coverage']));
        $check(is_string(json_encode($real)), 'r12 el resultado se serializa a JSON');
        //R9: con otro grafo, textRequests() rehace R5 con un TokenIndex nuevo (como r4()).
        Atlas::textRequests();
        $r5 = new \ReflectionProperty(Atlas::class, 'r5');
        $r5->setValue(null, ['graph' => new \PiecesPHP\Core\Atlas\CallGraph([]), 'requests' => []]);
        $oldTokens = \WeakReference::create(TokenIndex::get());
        $again = Atlas::textRequests();
        $check($oldTokens->get() !== TokenIndex::get() && ($again['universe'] ?? 0) === $real['universe'], 'r13 DISCRIMINANTE: un grafo nuevo rehace las peticiones con un índice de tokens nuevo (R9)', $show(['universo' => $again['universe'] ?? null]));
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

})->setDescription('El mapa del código, R5 (ADR 0091): las peticiones de texto en PHP (__, lang, Config::i18n, NotificationMessage y envoltorios) con su precisión, sobre un corpus propio y con canarios del árbol fijados por símbolo.')->setEffects([CliActions::EFFECT_FILES])->register();
