<?php

//Las pantallas cambiadas son contenidos sustituidos en memoria: no toca ninguna vista ni el estado guardado.
//@areas src/app/classes/Terminal/ src/app/core/psr4/PiecesPHP/Core/Atlas/ src/app/classes/MySpace/
//@requires-module Publications\PublicationsRoutes
//@lane alone planta o borra carpetas en src/app mientras otras la recorren

use PiecesPHP\Terminal\CliActions;
use Terminal\ManualScreens;
use Terminal\Tasks\ManualScreensTask;
use Terminal\Tasks\VerifyIntegrityTask;

$cliTaskName = 'unit-tests';
$cliTaskFlag = 'core/manual-screens';
$cliTaskDescription = 'Una pantalla del manual que cambia queda pendiente y cada una de las tres salidas la pone al día; un comentario, un espacio o el tema no la mueven; en un proyecto solo avisa; y la fecha de un capítulo cambia solo con su texto';

//echoTerminal() escribe en STDOUT, fuera del alcance de ob_start(): un filtro lo recoge.
class ManualScreensOutputCatcher extends \php_user_filter
{
    public static string $text = '';

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            self::$text .= $bucket->data;
            $consumed += $bucket->datalen;
        }
        return \PSFS_FEED_ME;
    }
}

CliActions::make("{$cliTaskName}:{$cliTaskFlag}", function ($args) {

    echoTerminal('[TEST:ManualScreens] Iniciando suite...', true, "\r\n", '33');
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, ?string $detail = null) use (&$passed, &$failed) {
        $condition ? $passed++ : $failed++;
        echoTerminal($condition ? "   \e[32m[PASÓ]\e[39m {$name}" : "   \e[31m[FALLÓ]\e[39m {$name}");
        if ($detail !== null) {
            echoTerminal("      - {$detail}");
        }
        return $condition;
    };

    $registered = stream_filter_register('zz.manual-screens', ManualScreensOutputCatcher::class);
    $caught = function (mixed $catcher): string {
        if (is_resource($catcher)) {
            stream_filter_remove($catcher);
        }
        $text = ManualScreensOutputCatcher::$text;
        ManualScreensOutputCatcher::$text = '';
        return $text;
    };

    //──── 1. La huella ──────────────────────────────────────────────────────────────────────
    echoTerminal('[1/5] La huella de una pantalla');
    $route = 'publications-admin-list';
    $base = ManualScreens::measure();
    $files = $base['screens'][$route]['files'] ?? [];
    $of = fn(string $extension): string => array_values(array_filter($files, fn(string $file): bool => str_ends_with($file, $extension)))[0] ?? '';
    [$view, $script, $style] = [$of('.php'), $of('/list.js'), $of('.scss')];
    if (!$check($view !== '' && $script !== '' && $style !== '', "h0 CANARIO: «{$route}» está vigilada y mira una vista, un JS y la fuente de un CSS de su módulo", implode(', ', $files))) {
        return ['success' => false, 'message' => 'Sin la pantalla de referencia la suite no puede mirar nada.'];
    }
    $code = fn(string $file): string => (string) file_get_contents(basepath($file));
    $moved = function (array $replacements) use ($base): array {
        $now = ManualScreens::measure($replacements)['screens'];
        return array_keys(array_filter($now, fn(array $screen, string $name): bool => $screen['screen'] !== $base['screens'][$name]['screen'], \ARRAY_FILTER_USE_BOTH));
    };
    $check($moved([]) === [], 'h1 dos medidas seguidas dan la misma huella');
    $commented = [
        $view => "<?php /* zz */ ?>\n" . preg_replace('/^/m', '   ', $code($view)) . "\n<!-- zz -->\n<?php //zz ?>\n",
        $script => "/* zz */ //zz\n" . preg_replace('/^/m', "\t", $code($script)) . "\n//zz",
        $style => "//zz\n" . $code($style) . "\n/* zz */\n",
    ];
    $check($moved($commented) === [], 'h2 comentarios y sangría nuevos en la vista, el JS y el SCSS no la mueven', json_encode($moved($commented)) ?: '');
    $check($moved([$view => $code($view) . '<p>zz</p>']) === [$route], 'h3 DISCRIMINANTE: un párrafo nuevo en su vista mueve esa pantalla y ninguna otra');
    $check(in_array($route, $moved([$script => $code($script) . "\nlet zz = 1"]), true), 'h4 DISCRIMINANTE: una línea nueva en su JS la mueve');
    $shared = $moved([$style => $code($style) . "\n.zz { color: red; }"]);
    $check(in_array($route, $shared, true) && count($shared) > 1, 'h5 el SCSS que comparten varias pantallas las mueve todas', implode(', ', $shared));
    $all = array_unique(array_merge(...array_column($base['screens'], 'files')));
    $global = array_filter($all, fn(string $file): bool => str_starts_with($file, 'app/view/') || str_starts_with($file, 'statics/') || str_ends_with($file, '.css') && is_file(basepath(str_replace(['/Statics/css/', '.css'], ['/Statics/sass/', '.scss'], $file))));
    $check($global === [], 'h6 DISCRIMINANTE: ninguna mira el marco común, el tema ni un CSS que tenga su fuente', count($all) . ' archivo(s) vigilados');
    $check(array_intersect_key($base['screens'], $base['unwatched']) === [] && count($base['screens']) + count($base['unwatched']) === count(ManualScreens::chapters())
        && !in_array('', $base['unwatched'], true), 'h7 toda ruta de un capítulo está vigilada o sale sin vigilar con su motivo', count($base['screens']) . ' y ' . count($base['unwatched']));

    //Lo que parece un comentario y no lo es: si se quitara, un cambio ahí no se vería.
    $keeps = [
        'js' => ['a("http://zz")', "a('/* zz */')", 'a(`//zz ${b("}")} /*`)', 'a.replace(/\/\/zz/g, "")', 'a.replace(/[/*]zz/, b)', "return /'zz/.test(a)", 'if (a) /[/*]/.test(zz)', "if (a) /b\/*c/.test(d)\nzz()", 'if (a) /[//]zz/.test(b)'],
        'css' => ['a{background:url(//zz.test/b.png)}', 'a{content:"/* zz */"}', 'a{b:url(https://zz)}'],
        'php' => ['<a href="//zz">a</a>', '<?php $a = "//zz"; ?>', '<script>a("//zz")</script>', "<?php echo <<<'X'\n  # zz\n  X; ?>"],
    ];
    $lost = [];
    foreach ($keeps as $extension => $samples) {
        foreach ($samples as $sample) {
            if (!str_contains(ManualScreens::normalize("a.{$extension}", $sample), 'zz')) {
                $lost[] = $sample;
            }
        }
    }
    $check($lost === [], 'h8 DISCRIMINANTE: `//` y `/*` dentro de una cadena, una plantilla, una expresión regular o una dirección se quedan', implode(' · ', $lost));
    $drops = ['js' => ['a = b / c //zz', "a(/x/)/*zz*/", "a = 'x' //'zz", 'a(`${b}`) //zz'], 'css' => ['a{b:c}//zz', 'a{b:url(c)}/*zz*/'], 'php' => ["<script>\n//zz\na()</script>", '<style>/*zz*/a{}</style>', "<?php\n#zz\n\$a = 1; ?>", '<!-- <b>zz</b> -->']];
    $left = [];
    foreach ($drops as $extension => $samples) {
        foreach ($samples as $sample) {
            if (str_contains(ManualScreens::normalize("a.{$extension}", $sample), 'zz')) {
                $left[] = $sample;
            }
        }
    }
    $check($left === [], 'h9 los comentarios de verdad se van, también los de un <script> y un <style>', implode(' · ', $left));
    $check(ManualScreens::normalize('a.js', 'return a') !== ManualScreens::normalize('a.js', 'returna') && ManualScreens::normalize('a.js', "a( b ,\n\tc )") === ManualScreens::normalize('a.js', 'a(b,c)'),
        'h10 el espacio que separa palabras cuenta; el de formato, no');
    $apart = ['scss' => [['a{& :hover{b:c}}', 'a{&:hover{b:c}}'], ['.a :not(.b){c:d}', '.a:not(.b){c:d}'], ['.a .b{c:d}', '.a.b{c:d}'], ['.a [b]{c:d}', '.a[b]{c:d}'], ['.a #b{c:d}', '.a#b{c:d}'], ['a *{b:c}', 'a*{b:c}'], ['a{b:calc(1px - 2px)}', 'a{b:calc(1px -2px)}']], 'js' => [['a - -b', 'a--b'], ['a + +b', 'a++b']]];
    $alike = ['scss' => [["a{\n  b: c;\n}", 'a{b:c;}'], ['a , b > c { d: e }', 'a,b>c{d:e}'], ['a /* zz */ b{c:d}', 'a b{c:d}']], 'js' => [['a /* zz */ + b', 'a+b'], ['return /* zz */ a', 'return a'], ['(a) / b / c', '(a)/b/c']]];
    $wrong = [];
    foreach ([[$apart, false], [$alike, true]] as [$pairs, $same]) {
        foreach ($pairs as $extension => $list) {
            foreach ($list as [$one, $other]) {
                if ((ManualScreens::normalize("a.{$extension}", $one) === ManualScreens::normalize("a.{$extension}", $other)) !== $same) {
                    $wrong[] = "{$one} | {$other}";
                }
            }
        }
    }
    $check($wrong === [], 'h11 DISCRIMINANTE: un espacio que cambia el selector o la cuenta, cuenta; el de formato y el comentario, no', implode(' · ', $wrong));
    echoTerminal(' ');

    //──── 2. Las tres salidas ────────────────────────────────────────────────────────────────
    echoTerminal('[2/5] Pendiente, y las tres salidas');
    $screens = $base['screens'];
    $names = array_map('strval', array_keys($screens));
    $state = ManualScreens::stamp($screens, $names, ManualScreens::BY_FIRST);
    $clean = ['pending' => [], 'unrecorded' => []];
    $check(ManualScreens::compare($screens, $state) === $clean, 's1 recién apuntadas, ninguna pendiente');
    $changed = ManualScreens::measure([$view => $code($view) . '<p>zz</p>'])['screens'];
    $check(ManualScreens::compare($changed, $state) === ['pending' => [$route], 'unrecorded' => []], 's2 DISCRIMINANTE: su vista cambia y queda pendiente, ella sola');
    foreach ([ManualScreens::BY_CAPTURE, ManualScreens::BY_NO_CHANGE] as $by) {
        $after = ManualScreens::stamp($changed, [$route], $by, $by === ManualScreens::BY_NO_CHANGE ? 'zz' : null) + $state;
        $again = ManualScreens::measure([$view => $code($view) . '<p>zz2</p>'])['screens'];
        $check(ManualScreens::compare($changed, $after) === $clean && ManualScreens::compare($again, $after)['pending'] === [$route], "s3 «{$by}» la pone al día, y el cambio siguiente vuelve a avisar");
    }
    $chapter = $screens[$route]['chapter'];
    $rewritten = array_map(fn(array $screen): array => $screen['chapter'] === $chapter ? ['text' => 'zz'] + $screen : $screen, $changed);
    $status = ManualScreens::compare($rewritten, $state);
    $check($status['pending'] === [] && in_array($route, $status['unrecorded'], true), 's4 tocar su capítulo la saca de pendientes y pide apuntarlo');
    $after = ManualScreens::stamp($rewritten, $status['unrecorded'], ManualScreens::BY_CHAPTER) + $state;
    $later = ['screen' => 'zz'] + $rewritten[$route];
    $check(ManualScreens::compare($rewritten, $after) === $clean && ManualScreens::compare([$route => $later] + $rewritten, $after)['pending'] === [$route],
        's5 DISCRIMINANTE: apuntado, el cambio siguiente vuelve a avisar (sin apuntarlo, pasaría por visto)');

    $renamed = [$route => ['chapter' => 'zz-otro-nombre'] + $changed[$route]] + $changed;
    $check(ManualScreens::compare($renamed, $state) === ['pending' => [$route], 'unrecorded' => []], 's8 DISCRIMINANTE: renombrar el capítulo con el mismo texto no tapa que la pantalla cambió');
    $check(ManualScreens::compare([$route => ['chapter' => 'zz-otro-nombre'] + $screens[$route]] + $screens, $state) === ['pending' => [], 'unrecorded' => [$route]], 's9 y si no cambió, solo pide apuntar el nombre');

    $mine = ManualScreens::stamp([$route => $later], [$route], ManualScreens::BY_NO_CHANGE, 'zz');
    $own = ManualScreens::stamp([$route => $later], [$route], ManualScreens::BY_CAPTURE);
    $check(ManualScreens::merge($screens, $state, $mine)[$route] === $state[$route], 's6 una actualización que trae la pantalla y su apunte vale más que un «sin cambio visible» viejo del proyecto');
    $check(ManualScreens::compare($screens, ManualScreens::merge($screens, $state, $own))['pending'] === [$route], 's7 la captura propia de un proyecto no la tapa el apunte del framework');
    $updated = [$route => ['text' => 'zz-texto-nuevo'] + $changed[$route]] + $changed;
    $shipped = ManualScreens::stamp($updated, $names, ManualScreens::BY_CAPTURE);
    $oldOwn = ManualScreens::stamp($screens, [$route], ManualScreens::BY_CAPTURE);
    $check(ManualScreens::compare($updated, ManualScreens::merge($updated, $shipped, $oldOwn)) === ['pending' => [$route], 'unrecorded' => []],
        's10 DISCRIMINANTE: con captura propia, una actualización que trae pantalla y texto nuevos la deja pendiente, no «sin apuntar»');
    echoTerminal(' ');

    //──── 3. verify-integrity ───────────────────────────────────────────────────────────────
    echoTerminal('[3/5] La comprobación 91');
    $run = function (array $now, array $saved, bool $distribution) use ($base): array {
        $method = new \ReflectionMethod(VerifyIntegrityTask::class, 'checkManualScreens');
        return (array) $method->invoke(null, ['screens' => $now, 'unwatched' => $base['unwatched']], $saved, $distribution);
    };
    $check($run($screens, $state, false) === [], 'v1 al día, no falla');
    $failures = implode(' ', $run($changed, $state, false));
    $check(str_contains($failures, $route) && str_contains($failures, $chapter) && str_contains($failures, 'bin/capturas-manual') && str_contains($failures, 'bin/manual') && str_contains($failures, '--sin-cambio'),
        'v2 DISCRIMINANTE: en el framework, una pendiente falla con su capítulo y las tres salidas', $failures);
    $check(count($run($rewritten, $state, false)) === 1, 'v3 un capítulo tocado sin apuntar también falla');
    $catcher = stream_filter_append(STDOUT, 'zz.manual-screens', STREAM_FILTER_WRITE);
    $asProject = $run($changed, $state, true);
    $notice = $caught($catcher);
    $check($asProject === [] && str_contains($notice, 'AVISO') && str_contains($notice, $route) && str_contains($notice, '--sin-cambio'), 'v4 DISCRIMINANTE: en un proyecto, lo mismo no falla y el aviso SALE', trim($notice));
    $check($run($screens, [], false) !== [] && $run([], $state, false) !== [], 'v5 sin nada guardado o sin nada que mirar, falla: no da por bueno lo que no miró');
    echoTerminal(' ');

    //──── 4. La orden, escribiendo de verdad en una raíz temporal ────────────────────────────
    echoTerminal('[4/5] Lo que escribe la orden, en una raíz temporal');
    $sandbox = sys_get_temp_dir() . '/zz-manual-screens-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $testRoot = new \ReflectionProperty(ManualScreens::class, 'testRoot');
    $testProject = new \ReflectionProperty(ManualScreens::class, 'testProject');
    $order = function (string $name, mixed ...$arguments) use ($caught): array {
        $catcher = stream_filter_append(STDOUT, 'zz.manual-screens', STREAM_FILTER_WRITE);
        $problem = (new \ReflectionMethod(ManualScreensTask::class, $name))->invoke(null, ...$arguments);
        return [$problem, $caught($catcher)];
    };
    $own = "{$sandbox}/" . ManualScreens::FRAMEWORK_FILE;
    $theirs = "{$sandbox}/" . ManualScreens::PROJECT_FILE;
    $saved = function (string $file, string $name): ?array {
        $read = json_decode((string) @file_get_contents($file), true);
        return is_array($read) ? ($read['screens'][$name] ?? null) : null;
    };
    $pendingNow = fn(array $now): array => ManualScreens::compare($now, ManualScreens::state($now));
    try {
        $made = mkdir(dirname($own), 0775, true) && mkdir(dirname($theirs), 0775, true);
        $testRoot->setValue(null, $sandbox);
        $testProject->setValue(null, false);
        $check($registered && $made && ManualScreens::root() === $sandbox && ManualScreens::broken() === null, 'w0 CANARIO: escribe en la raíz temporal, y un archivo ausente no es uno roto');

        [$problem] = $order('chapters', $screens, $names, []);
        $check(is_string($problem) && !file_exists($own), 'w1 sin nada guardado, chapters= se niega y no crea el archivo');
        $fresh = ManualScreens::record($screens, $names, ManualScreens::BY_FIRST);
        $check($fresh && $pendingNow($screens) === $clean && count((array) glob(dirname($own) . '/*')) === 1, 'w2 record() deja todas al día y ningún temporal');
        $recorded = (string) file_get_contents($own);

        $two = [$route => ['zz-una', 'zz-otra'], 'users-list' => ['zz-lista']];
        [$problem, $output] = $order('captured', $changed, $two, ['zz-una', 'zz-lista'], [$route]);
        $check($problem === null && $pendingNow($changed)['pending'] === [$route] && str_contains($output, 'zz-otra') && str_contains($output, 'no-change=') && ($saved($own, 'users-list')['by'] ?? '') === ManualScreens::BY_CAPTURE,
            'w3 DISCRIMINANTE: con una sola de sus dos capturas sigue pendiente y dice la que falta; la otra ruta sí se apunta', trim($output));
        [$problem] = $order('captured', $changed, $two, ['zz-una', 'zz-otra'], [$route]);
        $check($problem === null && $pendingNow($changed) === $clean && ($saved($own, $route)['by'] ?? '') === ManualScreens::BY_CAPTURE, 'w4 con las dos en la misma orden queda al día');
        $written = file_put_contents($own, $recorded) !== false;
        $order('captured', $screens, $two, ['zz-una'], []);
        $check($written && ($saved($own, $route)['by'] ?? '') === ManualScreens::BY_CAPTURE, 'w5 si no estaba pendiente, una sola basta');
        $before = (string) file_get_contents($own);
        [$problem] = $order('captured', $screens, $two, ['zz-lista', 'zz-no-existe'], []);
        $check(is_string($problem) && file_get_contents($own) === $before, 'w6 una captura sin receta: se niega y no escribe ninguna');

        $now = ['screens' => $changed, 'unwatched' => []];
        [$problem] = $order('noChange', $now, [$route], [], [$route], '');
        $check(is_string($problem) && file_get_contents($own) === $before, 'w7 DISCRIMINANTE: no-change= sin motivo se niega y no escribe');
        [$problem] = $order('noChange', $now, [$route], [], [$route, 'users-list'], 'zz motivo');
        $check($problem === null && $pendingNow($changed) === $clean && ($saved($own, $route)['reason'] ?? '') === 'zz motivo' && ($saved($own, 'users-list')['by'] ?? '') !== ManualScreens::BY_NO_CHANGE,
            'w8 con motivo la pone al día y lo guarda; la que no estaba pendiente, ni se toca');

        $text = array_map(fn(array $screen): array => $screen['chapter'] === $chapter ? ['text' => 'zz-nuevo'] + $screen : $screen, $screens);
        $unrecorded = $pendingNow($text)['unrecorded'];
        [$problem, $output] = $order('chapters', $text, $unrecorded, ManualScreens::state($text));
        $check($problem === null && $pendingNow($text) === $clean && ($saved($own, $route)['by'] ?? '') === ManualScreens::BY_CHAPTER && str_contains($output, 'habían cambiado') && str_contains($output, $route),
            'w9 chapters= apunta las del capítulo tocado y nombra la que además había cambiado', trim($output));

        //Una pantalla que se vigilaba y el mapa deja de resolver.
        $gone = array_diff_key($screens, [$route => true]);
        $unwatched = [$route => 'zz el mapa no la resuelve'];
        $guard = fn(array $reasons): array => (array) (new \ReflectionMethod(VerifyIntegrityTask::class, 'checkManualScreens'))->invoke(null, ['screens' => $gone, 'unwatched' => $reasons], null, false);
        $written = ManualScreens::record($screens, $names, ManualScreens::BY_FIRST);
        $state2 = ManualScreens::state($gone);
        $failure = implode(' ', $guard($unwatched));
        $check($written && ManualScreens::lost($unwatched, $state2) === [$route] && str_contains($failure, $route) && str_contains($failure, 'dejado de vigilarse'), 'l1 DISCRIMINANTE: dejar de vigilarse una guardada hace fallar la 91', $failure);
        $check($guard([$route => ManualScreens::NOT_REGISTERED]) === [], 'l2 si es que su módulo está apagado, no');
        $catcher = stream_filter_append(STDOUT, 'zz.manual-screens', STREAM_FILTER_WRITE);
        (new \ReflectionMethod(ManualScreensTask::class, 'printList'))->invoke(null, ['screens' => $gone, 'unwatched' => $unwatched], $clean, [$route], $state2, []);
        $list = $caught($catcher);
        $half = array_keys(array_filter($gone, fn(array $screen): bool => $screen['unresolved'] !== []));
        $check(str_contains($list, "{$route}  ·  DEJÓ DE VIGILARSE") && $half !== [] && str_contains($list, 'no resuelve: ' . count($half)) && str_contains($list, implode(', ', $half)), 'l3 la lista la nombra, y dice cuántas y cuáles se vigilan a medias');
        [$problem, $output] = $order('noChange', ['screens' => $gone, 'unwatched' => $unwatched], [], [$route], [$route], 'zz motivo');
        $check($problem === null && $saved($own, $route) === null && str_contains($output, 'YA NO SE VIGILAN') && $guard($unwatched) === [] && $saved($own, 'users-list') !== null, 'l4 no-change= borra su apunte y lo dice; los demás se quedan', trim($output));
        $written = ManualScreens::record($screens, $names, ManualScreens::BY_FIRST);
        $testProject->setValue(null, true);
        [$problem] = $order('noChange', ['screens' => $gone, 'unwatched' => $unwatched], [], [$route], [$route], 'zz motivo');
        $check($written && $problem === null && $saved($own, $route) !== null && $guard($unwatched) === [] && ManualScreens::compare($screens, ManualScreens::state($screens)) === $clean,
            'l5 en un proyecto se tapa en su archivo, sin tocar el del framework; si vuelve a verse como estaba, vuelve a vigilarse');
        $testProject->setValue(null, false);

        //Un conflicto de git no es un archivo ausente.
        $conflict = "<<<<<<< HEAD\n{$recorded}=======\n{$recorded}>>>>>>> otra\n";
        $results = [];
        foreach ([$conflict, '', '{"format":1,"screens":{"a":"b"}}', '{"format":99,"screens":{}}'] as $content) {
            $written = file_put_contents($own, $content) !== false;
            $results[] = $written && is_string(ManualScreens::broken()) && !ManualScreens::record($screens, $names, ManualScreens::BY_FIRST) && !ManualScreens::forget([$route], 'zz')
                && str_contains(implode(' ', $guard([])), 'no se entiende') && file_get_contents($own) === $content;
        }
        $check($results === [true, true, true, true], 'c1 DISCRIMINANTE: un archivo que no se entiende se dice, hace fallar la 91 y queda intacto', json_encode($results) ?: '');
        $written = unlink($own) && file_put_contents($theirs, $conflict) !== false;
        $catcher = stream_filter_append(STDOUT, 'zz.manual-screens', STREAM_FILTER_WRITE);
        $silent = (array) (new \ReflectionMethod(VerifyIntegrityTask::class, 'checkManualScreens'))->invoke(null, $base, null, true);
        $notice = $caught($catcher);
        $check($written && $silent === [] && str_contains($notice, 'AVISO') && str_contains($notice, 'no se entiende'), 'c2 el del proyecto también, y allí es un aviso que sale');
        $written = unlink($theirs);

        //La raíz temporal no es un repositorio: git no puede decir nada.
        [$problem] = $order('first', $screens);
        $check($written && $problem === null && $pendingNow($screens) === $clean, 'p1 sin archivo, first= lo crea aunque git no responda');
        $before = (string) file_get_contents($own);
        [$problem] = $order('first', $changed);
        $check(is_string($problem) && str_contains($problem, 'git no puede decir') && file_get_contents($own) === $before, 'p2 DISCRIMINANTE: con el archivo y sin respuesta de git, se niega', (string) $problem);
    } finally {
        $testRoot->setValue(null, null);
        $testProject->setValue(null, null);
        $left = 0;
        if (is_dir($sandbox) && str_contains($sandbox, '/zz-manual-screens-')) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sandbox, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                if ($item instanceof \SplFileInfo) {
                    $left += ($item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname())) ? 0 : 1;
                }
            }
            $left += rmdir($sandbox) ? 0 : 1;
        }
        $check($left === 0 && !is_dir($sandbox) && ManualScreens::root() !== $sandbox, 'w10 la raíz temporal se borró y la orden vuelve a la suya');
    }
    echoTerminal(' ');

    //──── 5. Las órdenes que no escriben, y la fecha de un capítulo ───────────────────────────────
    echoTerminal('[5/5] La orden se niega cuando debe, y la fecha de un capítulo');
    $root = dirname(rtrim(basepath(), '/'));
    $process = function (array $command, array $environment = []): array {
        $handle = proc_open(array_values($command), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), $environment));
        if (!is_resource($handle)) {
            return [-1, ''];
        }
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        return [proc_close($handle), $output];
    };
    $stateFiles = fn(): array => array_map(fn(string $file): string => is_file("{$root}/{$file}") ? (string) sha1_file("{$root}/{$file}") : '', [ManualScreens::FRAMEWORK_FILE, ManualScreens::PROJECT_FILE]);
    $before = $stateFiles();
    [$status, $output] = $process(["{$root}/bin/cli", 'manual-screens', "no-change={$route}"]);
    $check($status === 1 && str_contains($output, 'falta reason='), 'o1 «sin cambio visible» sin motivo se niega', trim($output));
    $ran = exec('git -C ' . escapeshellarg($root) . ' cat-file -e ' . escapeshellarg('HEAD:' . ManualScreens::FRAMEWORK_FILE) . ' 2>/dev/null', $ignored, $committed);
    if ($ran !== false && $committed === 0) {
        [$status, $output] = $process(["{$root}/bin/cli", 'manual-screens', 'first=yes']);
        $check($status === 1 && str_contains($output, 'solo para la primera vez'), 'o2 DISCRIMINANTE: first=yes se niega con lo guardado en git: no da por buenas las pendientes');
    } else {
        echoTerminal("   \e[33m[OMITIDA]\e[39m o2: " . ManualScreens::FRAMEWORK_FILE . ' no está en ningún commit todavía.');
    }
    $check($stateFiles() === $before, 'o3 ninguna de esas órdenes escribió nada');

    $folder = basepath('app/cache/zz-manual-screens-' . getmypid() . '-' . bin2hex(random_bytes(3)));
    $source = "{$folder}/fuentes/framework/es/zz-10-prueba.md";
    $index = "{$folder}/vistas/index.php";
    $generate = fn(string ...$options): array => $process(["{$root}/bin/manual", ...$options], ['PCSPHP_MANUAL_FUENTES' => "{$folder}/fuentes", 'PCSPHP_MANUAL_VISTAS' => "{$folder}/vistas", 'PCSPHP_MANUAL_IMAGENES' => "{$folder}/imagenes"]);
    $date = function () use ($index): string {
        return preg_match("/'fecha' => '([^']+)'/", (string) @file_get_contents($index), $match) === 1 ? $match[1] : '';
    };
    $text = fn(string $routes, string $body): string => "---\ntitulo: zz\nrutas: {$routes}\n---\n# zz\n\n{$body}\n";
    try {
        $written = [mkdir(dirname($source), 0775, true)];
        $written[] = file_put_contents($source, $text('todos', 'Un texto de prueba.'));
        [$status, $output] = $generate();
        $check($status === 0 && $date() === date('Y-m-d'), 'f1 un capítulo nuevo lleva la fecha de hoy', trim($output));
        $written[] = file_put_contents($index, str_replace(date('Y-m-d'), '2001-02-03', (string) file_get_contents($index)));
        [$status, $output] = $generate('--check');
        $check($status === 0, 'f2 DISCRIMINANTE: con el mismo texto, `--check` da por buena la fecha que había, sin mirar git', trim($output));
        $written[] = file_put_contents($source, $text("[{$route}]", "Un texto\nde   prueba."));
        $generate();
        $check($date() === '2001-02-03', 'f3 cambiar sus rutas o los cortes de línea no cambia la fecha');
        $written[] = file_put_contents($source, $text("[{$route}]", 'Otro texto de prueba.'));
        $generate();
        $check($date() === date('Y-m-d'), 'f4 DISCRIMINANTE: cambiar el texto, sí');
        $check(!in_array(false, $written, true), 'f5 CANARIO: cada fuente sintética se escribió');
    } finally {
        $left = 0;
        if (is_dir($folder) && str_contains($folder, '/app/cache/zz-manual-screens-')) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                if ($item instanceof \SplFileInfo) {
                    $left += ($item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname())) ? 0 : 1;
                }
            }
            $left += rmdir($folder) ? 0 : 1;
        }
        $check($left === 0 && !is_dir($folder), 'z1 lo sintético se borró');
    }
    echoTerminal(' ');

    //──── Balance ───────────────────────────────────────────────────────────────────────
    echoTerminal(str_repeat('=', 80));
    echoTerminal(" BALANCE FINAL: {$passed}/" . ($passed + $failed) . " PASADAS ");
    echoTerminal(str_repeat('=', 80));
    echoTerminal('');
    echoTerminal('[TEST:ManualScreens] Suite finalizada.', true, "\r\n", $failed === 0 ? '32' : '31');
    echoTerminal('');

    return [
        'success' => $failed === 0,
        'message' => $failed === 0
            ? "Una pantalla del manual que cambia no pasa sin que nadie la mire ({$passed} comprobaciones)."
            : "{$failed} comprobaciones fallaron.",
    ];

})->setDescription($cliTaskDescription)->setEffects([CliActions::EFFECT_FILES])->register();
