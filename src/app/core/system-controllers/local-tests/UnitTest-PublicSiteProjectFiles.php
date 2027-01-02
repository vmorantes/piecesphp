<?php

//Los dos guiones y la guía de cada proyecto (SiteProjectFiles): se escriben los tres o ninguno, lo cambiado a mano no se
//pisa, los guiones se corren de verdad contra un bin/cli falso, y las órdenes de git de la guía, en un repositorio de juguete.
//@areas nucleo

use PiecesPHP\PublicSite\CheckLimits;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\Repository;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteProjectFiles;
use PiecesPHP\PublicSite\TraceScanner;
use PiecesPHP\Terminal\CliActions;
use Terminal\Distribution;
use Terminal\Tasks\PublicSiteImportTask;
use Terminal\Tasks\PublicSiteProjectFilesTask;
use Terminal\TestRun;

CliActions::make('unit-tests:public-site/project-files', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteProjectFiles] Los guiones y la guía del diseño de cada proyecto\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
        return $condition;
    };
    $dump = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    //RETORNO-IGNORADO: los nombres quitados no se usan.
    TestRun::dropGitEnvironment();
    $temp = rtrim((string) realpath(sys_get_temp_dir()), '/') . '/zz-project-files-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-guia';
    [$compile, $package, $guide] = [SiteProjectFiles::COMPILE_SCRIPT, SiteProjectFiles::PACKAGE_SCRIPT, SiteProjectFiles::GUIDE_FILE];
    $all = [$compile, $package, $guide];
    $project = function (string $name) use ($temp): string {
        $root = "{$temp}/{$name}";
        SiteImporter::write("{$root}/" . Distribution::MARK_FILE, "etiqueta: v0.0.1\n");
        return $root;
    };
    $read = fn (string $file): string => is_file($file) ? (string) file_get_contents($file) : '(no está)';
    //Todo lo que hay bajo una carpeta, con sus bytes y su modo: también delata un temporal olvidado.
    $footprint = function (string $directory): array {
        $entries = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $item) {
            if ($item instanceof \SplFileInfo && !str_contains($item->getPathname(), '/.git/')) {
                clearstatcache(true, $item->getPathname());
                $entries[$item->getPathname()] = $item->isLink() ? 'enlace' : ($item->isDir() ? 'carpeta' : decoct($item->getPerms() & 0777) . ' ' . hash_file('sha256', $item->getPathname()));
            }
        }
        ksort($entries, \SORT_STRING);
        return $entries;
    };
    //Un guion como lo habría dejado otra versión: otro texto, con su huella bien puesta.
    $signScript = function (string $text): string {
        $hash = hash('sha256', (string) preg_replace('/^# Huella: .*$/m', '', $text));
        return (string) preg_replace('/^# Huella: .*$/m', "# Huella: {$hash}", $text);
    };
    $run = function (array $command, string $directory, array $environment = []): array {
        $process = proc_open(array_map(strval(...), array_values($command)), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, array_merge(getenv(), $environment));
        if (!is_resource($process)) {
            return ['code' => -1, 'output' => 'no se pudo lanzar'];
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        //RETORNO-IGNORADO: cerrar la lectura no cambia lo leído.
        fclose($pipes[1]);
        //RETORNO-IGNORADO: lo mismo con los errores.
        fclose($pipes[2]);
        return ['code' => proc_close($process), 'output' => $output];
    };

    $entries = fn (string $directory): array => array_values(array_diff(scandir($directory) ?: [], ['.', '..']));

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
    try {
        echoTerminal('[1/7] Escribir los tres, y otra vez');
        $a = $project('a');
        $check(SiteProjectFiles::status($a, $site) === array_fill_keys($all, 'missing'), 'a1 sin ninguno, los tres faltan', $dump(SiteProjectFiles::status($a, $site)));
        $first = SiteProjectFiles::write($a, $site);
        $check($first === ['ok' => true, 'written' => $all, 'problems' => []] && is_executable("{$a}/{$compile}") && is_executable("{$a}/{$package}") && !is_executable("{$a}/{$guide}"), 'a2 los escribe, y los guiones se pueden ejecutar', $dump($first));
        $before = $footprint($a);
        $texts = $read("{$a}/{$compile}") . $read("{$a}/{$package}") . $read("{$a}/{$guide}");
        $check(!str_contains($texts, '{{') && !str_contains($texts, "\r") && str_contains($read("{$a}/{$compile}"), "public-site-update site={$site} ") && str_contains($read("{$a}/{$package}"), "public-site-export site={$site} from=files/design/adaptado committed=yes zip=yes ")
            && str_contains($read("{$a}/{$guide}"), "src/app/view/{$site}/") && !str_contains($texts, $temp), 'a3 con el nombre del sitio, saltos LF y sin ninguna ruta de esta máquina');
        $second = SiteProjectFiles::write($a, $site);
        $check($second['ok'] && $second['written'] === [] && $footprint($a) === $before, 'a4 la segunda vez no cambia ni un byte, y no queda ningún temporal', $dump($second));
        $check(SiteProjectFiles::status($a, $site) === array_fill_keys($all, 'ok') && array_unique(SiteProjectFiles::status($a)) === [$compile => 'ok'], 'a5 los tres están al día, también cuando no se sabe qué sitio es', $dump(SiteProjectFiles::status($a)));
        $check(array_unique(SiteProjectFiles::status($a, 'zz-otro')) === [$compile => 'outdated'], 'a6 con otro nombre de sitio, los tres quedaron viejos', $dump(SiteProjectFiles::status($a, 'zz-otro')));
        echoTerminal(' ');

        echoTerminal('[2/7] Un guion: lo viejo se rehace y lo cambiado a mano no se pisa');
        $good = $read("{$a}/{$compile}");
        //El modo con el que nació, que depende de la umask: es el que tiene que quedar.
        $born = (int) fileperms("{$a}/{$compile}") & 0777;
        $old = $signScript(str_replace('# Recibe un diseño', '# (de antes) Recibe un diseño', $good));
        $states = [
            'b1 de una versión anterior del framework: viejo, y se rehace' => [$old, $born, 'outdated'],
            'b2 cambiado a mano: no se pisa' => [str_replace('exec bin/cli', 'echo propio; exec bin/cli', $good), $born, 'edited'],
            'b3 el de una versión anterior, cambiado a mano: no se pisa' => [str_replace('exec bin/cli', 'echo propio; exec bin/cli', $old), $born, 'edited'],
            'b4 un guion ajeno con ese nombre, sin huella: no se pisa' => ["#!/bin/bash\necho propio\n", $born, 'edited'],
            'b5 con saltos CRLF: no es una edición, y se rehace' => [str_replace("\n", "\r\n", $good), $born, 'outdated'],
            'b6 sin permiso de ejecución: se rehace' => [$good, $born & 0666, 'outdated'],
        ];
        foreach ($states as $name => [$content, $mode, $expected]) {
            SiteImporter::write("{$a}/{$compile}", $content);
            //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
            chmod("{$a}/{$compile}", $mode);
            //RETORNO-IGNORADO: preparación: el otro guion falta, para ver que tampoco se escribe.
            unlink("{$a}/{$package}");
            clearstatcache();
            $status = SiteProjectFiles::status($a, $site);
            $beforeCase = $footprint($a);
            $result = SiteProjectFiles::write($a, $site);
            $isRight = $expected === 'edited'
                ? !$result['ok'] && $result['written'] === [] && count($result['problems']) === 1 && $result['problems'][0]['file'] === $compile && str_contains($result['problems'][0]['fix'], 'No se ha escrito ninguno') && $footprint($a) === $beforeCase
                : $result['written'] === [$compile, $package] && $footprint($a) === $before;
            $check($status[$compile] === $expected && $status[$package] === 'missing' && $isRight, $name, $dump([$status, $result]));
            SiteImporter::write("{$a}/{$compile}", $good);
            //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso siguiente lo delata.
            chmod("{$a}/{$compile}", $born);
            clearstatcache();
            $restored = SiteProjectFiles::write($a, $site);
            if (!$restored['ok'] || $footprint($a) !== $before) {
                $check(false, "{$name}: el caso deja el proyecto como estaba", $dump($restored));
            }
        }
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        rename("{$a}/{$compile}", "{$a}/bin/otro") && symlink('otro', "{$a}/{$compile}");
        $linked = SiteProjectFiles::write($a, $site);
        $check(SiteProjectFiles::status($a, $site)[$compile] === 'edited' && !$linked['ok'] && is_link("{$a}/{$compile}"), 'b7 un enlace con ese nombre no se sustituye', $dump($linked));
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso siguiente lo delata.
        unlink("{$a}/{$compile}") && rename("{$a}/bin/otro", "{$a}/{$compile}");
        echoTerminal(' ');

        echoTerminal('[3/7] La guía: la parte generada se rehace y lo de fuera no cambia');
        $guideText = $read("{$a}/{$guide}");
        [$beginLine] = explode("\n", $guideText);
        $endLine = '<!-- guia-generada:fin -->';
        $check(str_starts_with($beginLine, '<!-- guia-generada:inicio · PiecesPHP ' . APP_VERSION . ' · huella ') && substr_count($guideText, $endLine) === 1 && str_contains((string) strstr($guideText, $endLine), 'Lo propio de este proyecto'), 'c1 las marcas llevan la versión y la huella, y detrás queda el sitio del proyecto', $beginLine);
        //La misma guía con otro texto generado y su huella: la que habría dejado una versión anterior.
        $oldBody = "# Guía de antes\n\nTexto viejo.\n";
        $oldGuide = fn (string $eol, string $head, string $tail): string => $head . str_replace("\n", $eol, '<!-- guia-generada:inicio · PiecesPHP v1.0.0 · huella ' . hash('sha256', $oldBody) . " -->\n{$oldBody}{$endLine}\n") . $tail;
        $inner = substr($guideText, strlen($beginLine) + 1, (int) strpos($guideText, $endLine) - strlen($beginLine) - 1);
        foreach (['c2 con LF' => "\n", 'c3 con CRLF' => "\r\n"] as $name => $eol) {
            $head = "\xEF\xBB\xBFMío, antes.{$eol}{$eol}";
            $tail = "{$eol}## Lo mío{$eol}Con \t espacios   {$eol}y sin salto final";
            SiteImporter::write("{$a}/{$guide}", $oldGuide($eol, $head, $tail));
            $state = SiteProjectFiles::status($a, $site)[$guide];
            $result = SiteProjectFiles::write($a, $site);
            $now = $read("{$a}/{$guide}");
            $again = SiteProjectFiles::write($a, $site);
            $check($state === 'outdated' && $result['written'] === [$guide] && $now === $head . str_replace("\n", $eol, "{$beginLine}\n{$inner}{$endLine}\n") . $tail && $again['written'] === [] && $read("{$a}/{$guide}") === $now,
                "{$name}: la vieja se rehace con sus mismos saltos, lo de fuera queda byte a byte, y otra vez no cambia nada", $dump([$state, $result, $again]));
        }
        SiteImporter::write("{$a}/{$guide}", "\xEF\xBB\xBF" . $oldGuide("\n", '', ''));
        $result = SiteProjectFiles::write($a, $site);
        $check($result['written'] === [$guide] && $read("{$a}/{$guide}") === "\xEF\xBB\xBF{$beginLine}\n{$inner}{$endLine}\n", 'c4 con la marca de orden de bytes delante, se conserva', $dump($result));
        $otherVersion = str_replace('PiecesPHP ' . APP_VERSION . ' ', 'PiecesPHP v1.0.0 ', $guideText);
        SiteImporter::write("{$a}/{$guide}", $otherVersion);
        $result = SiteProjectFiles::write($a, $site);
        $check($result['ok'] && $result['written'] === [] && $read("{$a}/{$guide}") === $otherVersion, 'c5 si el texto es el mismo, otra versión en la marca no la da por vieja', $dump($result));
        $broken = [
            'c6 sin marcas' => str_replace([$beginLine, $endLine], '', $guideText),
            'c7 sin la de cierre' => str_replace($endLine, '', $guideText),
            'c8 con las marcas repetidas' => $guideText . $guideText,
            'c9 con las marcas al revés' => "{$endLine}\n{$inner}{$beginLine}\n",
            'c10 con la huella estropeada' => str_replace('· huella ', '· huella zz', $guideText),
            'c11 con la marca de cierre a mitad de línea' => str_replace($endLine, "algo {$endLine}", $guideText),
            'c12 con la parte generada cambiada a mano' => str_replace('## 1. La idea', '## 1. MI idea', $guideText),
        ];
        //RETORNO-IGNORADO: preparación: un guion falta, para ver que tampoco se escribe.
        unlink("{$a}/{$package}");
        foreach ($broken as $name => $content) {
            SiteImporter::write("{$a}/{$guide}", $content);
            $result = SiteProjectFiles::write($a, $site);
            $reason = str_starts_with($name, 'c12') ? 'se cambió a mano' : 'Las marcas de la parte generada';
            $check(SiteProjectFiles::status($a, $site)[$guide] === 'edited' && !$result['ok'] && str_contains($result['problems'][0]['message'], $reason) && $result['problems'][0]['file'] === $guide && $read("{$a}/{$guide}") === $content && !is_file("{$a}/{$package}"), "{$name}: se para y no escribe ninguno", $dump($result));
        }
        echoTerminal(' ');

        echoTerminal('[4/7] Los tres o ninguno');
        $b = $project('b');
        SiteImporter::write("{$b}/{$compile}", $old);
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        chmod("{$b}/{$compile}", 0750);
        clearstatcache();
        $beforeB = $footprint($b);
        foreach ([2, 3] as $failsAt) {
            $calls = 0;
            $result = SiteProjectFiles::write($b, $site, function (string $from, string $to) use (&$calls, $failsAt): bool {
                return ++$calls !== $failsAt && rename($from, $to);
            });
            $check(!$result['ok'] && $result['written'] === [] && $calls === $failsAt && $footprint($b) === $beforeB, 'd' . ($failsAt - 1) . " si falla al poner el {$failsAt}.º, lo anterior vuelve con su modo, y no quedan ni carpetas ni temporales", $dump([$result, array_diff_assoc($footprint($b), $beforeB)]));
        }
        SiteImporter::ensureDirectory("{$b}/files/design");
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        chmod("{$b}/files/design", 0555);
        $beforeB = $footprint($b);
        if (is_writable("{$b}/files/design")) {
            echoTerminal('  d3 omitida: el usuario escribe aunque no haya permiso');
        } else {
            $result = SiteProjectFiles::write($b, $site);
            $check(!$result['ok'] && str_contains($result['problems'][0]['message'], 'files/design') && $footprint($b) === $beforeB, 'd3 una carpeta sin permiso: no escribe ninguno y dice cuál', $dump($result));
        }
        //RETORNO-IGNORADO: limpieza: lo que quede lo cuenta z1.
        chmod("{$b}/files/design", 0755);
        //Una carpeta que es un enlace: lo escrito acabaría en otro sitio, quizá en otro proyecto.
        foreach (['d4' => 'bin', 'd5' => 'files/design', 'd6' => 'files'] as $case => $linkedDirectory) {
            $l = $project("enlace-{$case}");
            $outside = "{$temp}/fuera-{$case}";
            SiteImporter::ensureDirectory("{$outside}/design");
            SiteImporter::ensureDirectory(dirname("{$l}/{$linkedDirectory}"));
            //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
            symlink($outside, "{$l}/{$linkedDirectory}");
            [$beforeL, $beforeOutside] = [$footprint($l), $footprint($outside)];
            $result = SiteProjectFiles::write($l, $site);
            $state = SiteProjectFiles::status($l, $site)[$linkedDirectory === 'bin' ? $compile : $guide];
            $check(is_link("{$l}/{$linkedDirectory}") && !$result['ok'] && count($result['problems']) === 1 && $result['problems'][0]['file'] === "{$linkedDirectory}/" && str_contains($result['problems'][0]['message'], 'Es un enlace') && $state === 'edited' && $footprint($l) === $beforeL && $footprint($outside) === $beforeOutside,
                "{$case} si {$linkedDirectory}/ es un enlace, se para, lo dice una vez y no escribe ni dentro ni fuera", $dump([$result, $state]));
        }
        $l = $project('raiz-de-verdad');
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        symlink($l, "{$temp}/raiz-enlazada");
        $check(SiteProjectFiles::write("{$temp}/raiz-enlazada", $site)['ok'] && is_file("{$l}/{$guide}"), 'd7 DISCRIMINANTE: llegar al proyecto por un enlace no es eso, y se escriben');
        echoTerminal(' ');

        echoTerminal('[5/7] Los guiones, corridos de verdad con un bin/cli falso');
        $strange = "un proyecto con 'comillas' y ñ";
        $c = $project($strange);
        $fakeCli = "#!/bin/bash\npwd > \"\$ZZ_OUT\"\nprintf '%s\\0' \"\$@\" >> \"\$ZZ_OUT\"\nprintf %s \"\$PCSPHP_PUBLIC_SITE_SCRIPT\" > \"\$ZZ_OUT-guion\"\nexit \"\${ZZ_EXIT:-0}\"\n";
        SiteImporter::write("{$c}/bin/cli", $fakeCli);
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        chmod("{$c}/bin/cli", 0755);
        $check(SiteProjectFiles::write($c, $site)['ok'], 'e0 los tres se escriben en una carpeta con espacios, comillas y ñ');
        $from = "{$temp}/desde aquí";
        SiteImporter::write("{$from}/la entrega «ñ».zip", 'zz');
        SiteImporter::write("{$from}/it's.zip", 'zz');
        $script = function (string $path, array $arguments, string $directory, array $environment = []) use ($run, $temp): array {
            $out = "{$temp}/argumentos";
            if (is_file($out)) {
                //RETORNO-IGNORADO: si no se borra, el caso lee lo de antes y falla.
                unlink($out);
            }
            $result = $run([$path, ...$arguments], $directory, ['ZZ_OUT' => $out, 'HOME' => "{$temp}/casa"] + $environment);
            $lines = is_file($out) ? explode("\n", (string) file_get_contents($out), 2) : ['', null];
            return $result + ['cwd' => $lines[0], 'args' => $lines[1] === null ? null : explode("\0", rtrim($lines[1], "\0"))];
        };
        $update = fn (string ...$rest): array => ['public-site-update', "site={$site}", ...$rest];
        $export = fn (string ...$rest): array => ['public-site-export', "site={$site}", 'from=files/design/adaptado', 'committed=yes', 'zip=yes', ...$rest];
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        symlink("{$c}/{$compile}", "{$from}/recibir");
        $calls = [
            'e1 una ruta relativa se entiende desde quien la escribe, con espacios y tildes' => ["{$c}/{$compile}", ['la entrega «ñ».zip'], $update("package={$from}/la entrega «ñ».zip")],
            'e2 una relativa con «..» y una comilla' => ["{$c}/{$compile}", ["../desde aquí/it's.zip"], $update("package={$from}/../desde aquí/it's.zip")],
            'e3 una absoluta no cambia' => ["{$c}/{$compile}", ['/x/y z.zip'], $update('package=/x/y z.zip')],
            'e4 los demás parámetros van detrás, y no son una ruta' => ["{$c}/{$compile}", ['a.zip', 'check=yes', 'remove-pages=yes'], $update("package={$from}/a.zip", 'check=yes', 'remove-pages=yes')],
            'e5 también delante de la ruta' => ["{$c}/{$compile}", ['check=yes', 'a.zip'], $update('check=yes', "package={$from}/a.zip")],
            'e6 «~/» entre comillas es la carpeta personal' => ["{$c}/{$compile}", ['~/a b.zip'], $update("package={$temp}/casa/a b.zip")],
            'e7 con package= delante, lo mismo' => ["{$c}/{$compile}", ['package=a.zip'], $update("package={$from}/a.zip")],
            'e8 llamado por un enlace' => ["{$from}/recibir", ['a.zip'], $update("package={$from}/a.zip")],
            'e9 empaquetar, sin nada más' => ["{$c}/{$package}", [], $export()],
            'e10 empaquetar en otro sitio, con ruta relativa y force=yes' => ["{$c}/{$package}", ['destination=una nueva', 'force=yes'], $export("destination={$from}/una nueva", 'force=yes')],
        ];
        foreach ($calls as $name => [$path, $arguments, $expected]) {
            $result = $script($path, $arguments, $from);
            $check($result['code'] === 0 && $result['args'] === $expected && $result['cwd'] === $c, $name, $dump($result));
        }
        foreach ([$compile => ['a.zip'], $package => []] as $path => $arguments) {
            $result = $script("{$c}/{$path}", $arguments, $from, ['ZZ_EXIT' => '7']);
            $check($result['code'] === 7 && $result['args'] !== null, "e11 {$path} sale con el código de la orden", $dump($result));
            $check($read("{$temp}/argumentos-guion") === $path, "e11b y le dice a la orden que la lanzó {$path}", $read("{$temp}/argumentos-guion"));
        }
        $result = $script($compile, ['a.zip'], $c);
        $check($result['args'] === $update("package={$c}/a.zip"), 'e12 y desde la raíz del proyecto, escrito bin/…, igual', $dump($result));
        //Con el bin/cli de verdad: en una carpeta con espacios tiene que llegar a src/, y de ahí a index.php.
        $d = $project('otro proyecto con espacios');
        SiteImporter::copyFile(Distribution::root() . '/bin/cli', "{$d}/bin/cli");
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        chmod("{$d}/bin/cli", 0755);
        SiteImporter::write("{$d}/src/index.php", "<?php\nfile_put_contents((string) getenv('ZZ_OUT'), getcwd() . \"\\n\" . implode(\"\\0\", array_slice(\$argv, 1)) . \"\\0\");\nexit(5);\n");
        $writtenD = SiteProjectFiles::write($d, $site);
        foreach ([$compile => [['la entrega «ñ».zip', 'check=yes'], $update("package={$from}/la entrega «ñ».zip", 'check=yes')], $package => [[], $export()]] as $path => [$arguments, $expected]) {
            $result = $script("{$d}/{$path}", $arguments, $from, ['PCSPHP_PHP_BIN' => \PHP_BINARY]);
            $check($writtenD['ok'] && $result['code'] === 5 && $result['cwd'] === "{$d}/src" && $result['args'] === ['cli', '--local', ...$expected], "e17 {$path} con el bin/cli de verdad, en un proyecto con espacios en su ruta", $dump($result));
        }
        SiteImporter::write("{$from}/a=b.zip", 'zz');
        $refused = [
            'e13 sin ruta: dice cómo se usa' => [$compile, ['check=yes'], 'Uso: bin/public-site-compile'],
            'e14 con dos rutas (espacios sin comillas): pide comillas' => [$compile, ['mi', 'entrega.zip'], 'entre comillas'],
            'e15 una ruta con «=», que la orden cortaría: lo dice' => [$compile, ['a=b.zip'], 'no puede llevar el signo «=»'],
            'e16 empaquetar con algo que no se entiende: no lo calla' => [$package, ['/x/y'], 'no se entiende'],
        ];
        foreach ($refused as $name => [$path, $arguments, $text]) {
            $result = $script("{$c}/{$path}", $arguments, $from);
            $check($result['code'] === 1 && $result['args'] === null && str_contains($result['output'], $text), $name, $dump($result));
        }
        echoTerminal(' ');

        echoTerminal('[6/7] La guía: sin rastro, sus órdenes de git funcionan, y la orden que la escribe');
        $scan = TraceScanner::scan($c, []);
        $check($scan['clean'] && count($scan['files']) === 0 && TraceScanner::scan(SiteProjectFiles::TEMPLATES_DIRECTORY, [])['clean'], 'f1 ni un hallazgo de rastro en los guiones, la guía y sus plantillas', $scan['output']);
        $guideText = $read("{$c}/{$guide}");
        //RETORNO-IGNORADO: sin bloques, f2 falla.
        preg_match_all('/^( *)```bash\n(.*?)^\1```$/ms', $guideText, $blocks);
        $commands = array_values(array_unique(array_map('trim', $blocks[2])));
        $design = "files/design/adaptado src/app/view/{$site} src/statics/{$site}";
        $gitLines = array_filter(explode("\n", implode("\n", $commands)), fn (string $line): bool => str_contains($line, 'git '));
        $outside = array_filter($gitLines, fn (string $line): bool => preg_match('/^\s*git (status --short|add|commit -m "[^"]+"|stash push [^-].*|stash push --include-untracked -m "[^"]+"|log -10 --date=short --format="%h  %ad  %s"|restore --source=CODIGO) -- (' . preg_quote($design, '/') . '|files\/design\/PROJECT\.md)$/', $line) !== 1 && trim($line) !== 'git stash pop');
        $check(count($gitLines) >= 9 && $outside === [], 'f2 cada orden de git de la guía nombra solo las carpetas del diseño (o PROJECT.md)', $dump(array_values($outside)));
        $find = function (string $needle) use ($commands): string {
            $found = array_values(array_filter($commands, fn (string $command): bool => str_contains($command, $needle)));
            if (count($found) !== 1) {
                throw new \RuntimeException("la guía tiene " . count($found) . " bloque(s) con «{$needle}»");
            }
            return $found[0];
        };
        $guideRun = fn (string $command): array => $run(['bash', '-c', $command], $c, ['ZZ_OUT' => "{$temp}/argumentos"]);
        $git = fn (string ...$arguments): string => (string) Repository::run($c, $arguments);

        //El nombre de la opción de los ganchos, por partes: este archivo viaja en la entrega al cliente, que busca ese rastro.
        //El sitio del juguete: la importación de verdad, y la copia de adaptado/ al lado.
        TestRun::createToyRepository($c);
        foreach (['user.name' => 'ZZ', 'user.email' => 'zz@example.org', 'commit.gpgsign' => 'false', 'core.hooks' . 'Path' => '/dev/null'] as $key => $value) {
            if (Repository::run($c, ['config', '--local', $key, $value]) === null) {
                throw new \RuntimeException("no se pudo preparar {$key} en el repositorio de prueba");
            }
        }
        SiteImporter::write("{$c}/.gitignore", "src/app/backups/\n");
        SiteImporter::write("{$c}/files/design/PROJECT.md", "## Pendientes conocidos\n\nNinguno\n");
        SiteImporter::write("{$c}/src/otro.txt", "uno\n");
        $receive = function (string $folder) use ($c, $site): array {
            $result = (new SiteImporter($folder, $site, "{$c}/src/app/view", "{$c}/src/statics", "{$c}/src/app/backups/public-site"))->import(true);
            if ($result['ok'] && realpath($folder) !== realpath("{$c}/files/design/adaptado")) {
                if (is_dir("{$c}/files/design/adaptado") && SiteImporter::removeTree("{$c}/files/design/adaptado") !== 0) {
                    throw new \RuntimeException('no se pudo quitar el adaptado de prueba');
                }
                foreach (PublicSite::filesIn($folder) as $relative) {
                    SiteImporter::copyFile("{$folder}/{$relative}", "{$c}/files/design/adaptado/{$relative}");
                }
                //Como la orden de recibir: la copia lleva siempre el pcs.json del sitio colocado.
                SiteImporter::copyFile("{$c}/src/app/view/{$site}/pcs.json", "{$c}/files/design/adaptado/pcs.json");
            }
            return $result;
        };
        $delivery = function (string $name, array $pages, string $css) use ($temp, $site): string {
            $folder = "{$temp}/{$name}";
            foreach ($pages as $page => $text) {
                SiteImporter::write("{$folder}/site/{$page}.html", "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script></head>\n<body>\n<p>{$text}</p>\n</body>\n</html>\n");
            }
            SiteImporter::write("{$folder}/site/parts/pie.html", "<p>{$name}</p>\n");
            SiteImporter::write("{$folder}/site/assets/css/zz.css", $css);
            SiteImporter::write("{$folder}/pcs.json", '{"name":"' . $site . '","formatVersion":' . MarkRules::formatVersion() . ',"files":{}}');
            return $folder;
        };
        //De los permisos, solo si se ejecuta: es lo único que git guarda, y al colocar los demás salen de la carpeta.
        $kept = fn (string $kind): string => (string) preg_replace_callback('/^[0-7]+(?= )/', fn (array $mode): string => (octdec($mode[0]) & 0111) !== 0 ? 'x' : '-', $kind);
        $designFootprint = fn (): array => array_map($kept, array_filter($footprint($c), fn (string $kind, string $path): bool => $kind !== 'carpeta' && (str_contains($path, '/adaptado/') || str_contains($path, "/{$site}/")) && !str_contains($path, '/backups/'), \ARRAY_FILTER_USE_BOTH));
        $status = $find('git status --short');
        $commit = $find('git commit -m "feat(design)');
        $aside = $find('git stash push');
        $goBack = $find('git restore');

        $result = $receive($delivery('v1', ['index' => 'uno', 'vieja' => 'se irá'], "p{color:red}\n"));
        $check($result['ok'], 'g0 la primera entrega se coloca', $dump($result['problems']));
        if (Repository::run($c, ['add', '--', '.gitignore', 'src/otro.txt', 'bin', 'files/design/LEEME.md', 'files/design/PROJECT.md', Distribution::MARK_FILE]) === null || Repository::run($c, ['commit', '-q', '-m', 'inicio']) === null) {
            throw new \RuntimeException('no se pudo hacer el primer commit de prueba');
        }
        //Algo del proyecto a medias, preparado y sin preparar: ninguna orden de la guía lo puede tocar.
        SiteImporter::write("{$c}/src/otro.txt", "dos\n");
        SiteImporter::write("{$c}/src/preparado.txt", "zz\n");
        if (Repository::run($c, ['add', '--', 'src/preparado.txt']) === null) {
            throw new \RuntimeException('no se pudo preparar el archivo de prueba');
        }
        $foreign = " M src/otro.txt\nA  src/preparado.txt\n";
        $sorted = function (string $text): array {
            $lines = array_filter(explode("\n", $text));
            sort($lines);
            return $lines;
        };
        $foreignIntact = fn (): bool => $sorted($git('status', '--porcelain', '--untracked-files=all')) === $sorted($foreign);

        $seen = $guideRun($status);
        $done = $guideRun($commit);
        $check(str_contains($seen['output'], '?? files/design/adaptado/') && $done['code'] === 0 && $guideRun($status)['output'] === '' && $foreignIntact(), 'g1 mirar y commitear: entra el diseño entero, también lo nuevo, y nada más (ni lo que ya estaba preparado)', $dump([$seen, $done, $git('status', '--porcelain')]));
        $v1 = $designFootprint();
        $v1Commit = trim($git('rev-parse', '--short', 'HEAD'));

        $result = $receive($delivery('v2', ['index' => 'dos', 'nueva' => 'recién llegada'], "p{color:blue}\n"));
        $v2 = $designFootprint();
        $stashed = $guideRun($aside);
        $check($result['ok'] && $v2 !== $v1 && $stashed['code'] === 0 && $designFootprint() === $v1 && $foreignIntact(), 'g2 volver atrás sin commitear: vuelve cada archivo, sale la página nueva, vuelve la quitada, y lo demás no se toca', $dump([$stashed, $git('status', '--porcelain')]));
        $popped = $guideRun($find('git stash pop'));
        $check($popped['code'] === 0 && $designFootprint() === $v2 && $foreignIntact() === false, 'g3 y git stash pop lo devuelve entero', $dump($popped));
        $done = $guideRun($commit);
        $check($done['code'] === 0 && $foreignIntact(), 'g4 la segunda entrega se commitea, también la página quitada', $dump([$done, $git('status', '--porcelain')]));

        $log = $guideRun($find('git log'));
        $nothing = $guideRun($aside);
        $restored = $guideRun(str_replace('CODIGO', $v1Commit, $goBack));
        $check(count(array_filter(explode("\n", $log['output']))) === 2 && preg_match('/^' . $v1Commit . '  \d{4}-\d{2}-\d{2}  feat\(design\): /m', $log['output']) === 1 && $nothing['code'] === 0 && $restored['code'] === 0 && $designFootprint() === $v1, 'g5 volver atrás ya commiteado: el registro enseña las dos entregas con su código, su fecha y su mensaje, apartar sin nada no molesta, y la de antes vuelve entera', $dump([$log, $nothing, $restored]));
        $done = $guideRun(str_replace('feat(design): entrega del diseñador', 'fix(design): vuelve al diseño anterior', $commit));
        $check($done['code'] === 0 && $foreignIntact() && $guideRun($status)['output'] === '' && trim($git('log', '--format=%s', '-1')) === 'fix(design): vuelve al diseño anterior', 'g6 y se commitea, sin perder la historia', $dump($done));

        //El respaldo: lo de antes no estaba en git (alguien cambió el sitio a mano y no lo commiteó).
        SiteImporter::write("{$c}/src/app/view/{$site}/pages/index.html", str_replace('uno', 'sin commitear', $read("{$c}/src/app/view/{$site}/pages/index.html")));
        $result = $receive("{$temp}/v2");
        $check($guideRun($aside)['code'] === 0 && is_string($result['backup']), 'g7 una importación encima de lo no commiteado deja su respaldo', $dump($result));
        $listed = $guideRun($find('ls -1 src/app/backups'));
        $names = array_values(array_filter(explode("\n", $listed['output'])));
        $restored = $guideRun(str_replace('NOMBRE', basename((string) $result['backup']), $find('RESPALDO=')));
        $arguments = explode("\0", rtrim(explode("\n", $read("{$temp}/argumentos"), 2)[1] ?? '', "\0"));
        $returned = substr($arguments[2] ?? '', strlen('package='));
        $check(in_array(basename((string) $result['backup']), $names, true) && $restored['code'] === 0 && $arguments[0] === 'public-site-update' && is_file("{$returned}/site/index.html"), 'g8 las órdenes del respaldo arman una entrega y se la dan al guion', $dump([$listed, $restored, $arguments]));
        $received = $receive($returned);
        $check($received['ok'] && str_contains($read("{$c}/src/app/view/{$site}/pages/index.html"), 'sin commitear') && is_file("{$c}/src/app/view/{$site}/pages/vieja.html") && !is_file("{$c}/src/app/view/{$site}/pages/nueva.html") && $read("{$c}/src/statics/{$site}/css/zz.css") === "p{color:red}\n" && $read("{$c}/src/app/view/{$site}/parts/pie.html") === "<p>v1</p>\n", 'g9 y esa entrega se importa y deja el sitio como en el respaldo', $dump($received['problems']));
        if (str_starts_with($returned, sys_get_temp_dir() . '/tmp.')) {
            $check(SiteImporter::removeTree($returned) === 0, 'g10 el temporal de esas órdenes se borró');
        }
        SiteImporter::write("{$c}/files/design/PROJECT.md", "## Pendientes conocidos\n\nUno\n");
        $done = $guideRun($find('PROJECT.md al día'));
        $check($done['code'] === 0 && trim($git('show', '--format=', '--name-only', 'HEAD')) === 'files/design/PROJECT.md', 'g11 PROJECT.md se commitea solo', $dump($done));

        //La orden entera, con su raíz por parámetro.
        $task = function (string $root, string $site, ?string $active) use ($footprint): array {
            $before = $footprint($root);
            ob_start();
            $code = PublicSiteProjectFilesTask::run($root, $site, $active);
            //RETORNO-IGNORADO: echoTerminal escribe en STDOUT: aquí no hay salida que mirar.
            ob_end_clean();
            return ['code' => $code, 'touched' => $footprint($root) !== $before];
        };
        //La misma carpeta en los tres casos: solo cambian la marca y el repositorio, así que ningún otro motivo la para.
        $framework = "{$temp}/framework";
        SiteImporter::write("{$framework}/files/design/adaptado/pcs.json", '{"name":"' . $site . '"}');
        SiteImporter::write("{$framework}/" . Distribution::MARK_FILE, "etiqueta: v0.0.1\n");
        $check($task($framework, $site, null) === ['code' => 1, 'touched' => false], 'h1 sin repositorio de git se para y no crea nada');
        TestRun::createToyRepository($framework);
        if (Repository::run($framework, ['-c', 'user.name=ZZ', '-c', 'user.email=zz@example.org', '-c', 'commit.gpgsign=false', '-c', 'core.hooks' . 'Path=/dev/null', 'commit', '-q', '--allow-empty', '-m', 'inicio']) === null) {
            throw new \RuntimeException('no se pudo hacer el commit de prueba');
        }
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        unlink("{$framework}/" . Distribution::MARK_FILE);
        clearstatcache();
        $check(SiteProjectFiles::isFramework($framework) && $task($framework, $site, null) === ['code' => 1, 'touched' => false], 'h2 en el repositorio del framework, sin la marca de un proyecto, tampoco');
        SiteImporter::write("{$framework}/" . Distribution::MARK_FILE, "etiqueta: v0.0.1\n");
        $check($task($framework, $site, null) === ['code' => 0, 'touched' => true], 'h2b DISCRIMINANTE: esa misma carpeta, con la marca y el repositorio, sí los recibe');
        $check($task($c, 'zz-no-existe', $site) === ['code' => 1, 'touched' => false], 'h3 con el nombre de un sitio que no hay, también');
        $adapted = "{$c}/files/design/adaptado/pcs.json";
        $check(SiteProjectFiles::resolveSite($c, 'zz-activo') === 'zz-activo' && SiteProjectFiles::resolveSite($c, null) === $site, 'h4 sin site=, manda el activo y, si no hay, el de adaptado/');
        $check($task($c, '', null) === ['code' => 0, 'touched' => false] && $task($c, $site, null) === ['code' => 0, 'touched' => false], 'h5 con todo al día, sale bien y no toca nada');
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        unlink("{$c}/{$guide}") && unlink("{$c}/{$package}");
        $check($task($c, '', null) === ['code' => 0, 'touched' => true] && $read("{$c}/{$guide}") === $guideText && is_executable("{$c}/{$package}"), 'h6 y si faltan, los escribe iguales');
        $names = ['{"name":"../fuera"}', '{"name":["x"]}', 'no es json', '{}'];
        $resolved = [];
        foreach ($names as $content) {
            SiteImporter::write($adapted, $content);
            $resolved[] = SiteProjectFiles::resolveSite($c, null);
        }
        $check($resolved === [null, null, null, null] && $task($c, '', null) === ['code' => 1, 'touched' => false], 'h7 un pcs.json que no vale no da nombre: la orden se para', $dump($resolved));
        if (SiteProjectFiles::isFramework(Distribution::root())) {
            $check(array_filter($all, fn (string $file): bool => file_exists(Distribution::root() . "/{$file}")) === [], 'h8 en el repositorio del framework no hay ninguno de los tres');
        }
        echoTerminal(' ');

        echoTerminal('[7/7] Las órdenes: los argumentos, su «Uso:» y los topes de la importación');
        $order = fn (string $line, string $launchedBy = ''): array => $run(['bash', '-c', "bin/cli {$line}"], Distribution::root(), [SiteProjectFiles::SCRIPT_ENVIRONMENT => $launchedBy]);
        //Todas llevan algo que las para antes de empezar: corren de verdad en esta instalación.
        $orders = [
            'i1 recibir, desde la terminal' => ['public-site-update package=zz check=si', '', '«check=si» no vale', ['Uso: bin/cli public-site-update package='], ['bin/public-site-compile']],
            'i2 recibir, desde el guion' => ['public-site-update package=zz chek=yes', $compile, '«chek=yes» no es un argumento', ['Uso: bin/public-site-compile <zip o carpeta>'], ['bin/cli']],
            'i3 empaquetar, desde la terminal' => ['public-site-export site=zz zip=si', '', '«zip=si» no vale', ['Uso: bin/cli public-site-export'], ['bin/public-site-package']],
            'i4 empaquetar, desde el guion' => ['public-site-export site=zz forze=yes', $package, '«forze=yes» no es un argumento', ['Uso: bin/public-site-package [destination='], ['bin/cli']],
            'i5 importar' => ['public-site-import folder=zz site=zz check=si', '', '«check=si» no vale', ['No se ha tocado nada', 'Uso: bin/cli public-site-import folder='], []],
            'i6 importar sin nada' => ['public-site-import', '', 'faltan parámetros. Uso: bin/cli public-site-import folder=', [], []],
            'i7 escribir los guiones' => ['public-site-project-files sit=zz', '', '«sit=zz» no es un argumento', ['No se ha escrito nada', 'Uso: bin/cli public-site-project-files [site=<nombre>]'], []],
        ];
        foreach ($orders as $name => [$line, $launchedBy, $says, $with, $without]) {
            $result = $order($line, $launchedBy);
            $isRight = $result['code'] === 1 && str_contains($result['output'], $says);
            foreach ($with as $text) {
                $isRight = $isRight && str_contains($result['output'], $text);
            }
            foreach ($without as $text) {
                $isRight = $isRight && !str_contains($result['output'], $text);
            }
            $check($isRight, "{$name}: se para, dice qué sobra y cómo se escribe", $dump($result));
        }
        $check(SiteProjectFiles::receiveCommand($c, 'files/design/adaptado') === 'bin/public-site-compile files/design/adaptado' && SiteProjectFiles::receiveCommand($framework . '-no', "it's a.zip") === "bin/cli public-site-update package='it'\\''s a.zip'", 'i8 la orden de recibir se puede pegar, también con espacios y comillas en la ruta');

        //La importación por su orden: comprobar corre con los topes puestos y colocar, sin ellos.
        $limitsNow = fn (): array => [ini_get('memory_limit'), ini_get('max_execution_time')];
        $outsideLimits = $limitsNow();
        $spy = new class($limitsNow) implements \Stringable {
            public array $seen = [];
            public function __construct(private \Closure $limits)
            {
            }
            public function __toString(): string
            {
                $this->seen[] = ($this->limits)();
                return 'zz-espía';
            }
        };
        $placing = [];
        SiteImporter::midwayForTesting(function () use (&$placing, $limitsNow): void {
            $placing[] = $limitsNow();
        });
        $e = "{$temp}/importar";
        $import = fn (array $arguments, string $folder): int => PublicSiteImportTask::launch(['folder' => $folder, 'site' => $site] + $arguments, new SiteImporter($folder, $site, "{$e}/view", "{$e}/statics", "{$e}/backups", "{$e}/antes", "{$e}/cache"));
        SiteImporter::ensureDirectory($e);
        $good = $delivery('orden', ['index' => 'uno', 'otra' => 'dos'], "p{color:red}\n");
        $withError = $delivery('orden-mala', ['index' => '<pcs-part name="no-esta"></pcs-part>'], "p{color:red}\n");
        $check($import(['check' => 'si'], $good) === 1 && $import(['remove-page' => 'yes'], $good) === 1 && $entries($e) === [], 'j1 con un argumento mal escrito no coloca nada');
        $check($import(['check' => 'yes', 'contract' => 'yes'], $good) === 0 && $import([], $withError) === 1 && $entries($e) === [] && $placing === [] && $limitsNow() === $outsideLimits, 'j2 comprobar y una carpeta con errores no colocan nada, y los topes vuelven a los de antes', $dump([$entries($e), $placing]));
        SiteContract::swapForTesting([['type' => SiteContract::TYPE_TEXT, 'target' => 'index', 'text' => 'zz-no-está', 'message' => $spy, 'level' => 'aviso']]);
        $code = $import([], $good);
        SiteContract::swapForTesting(null);
        [$topMemory, $outsideMemory] = [ini_parse_quantity(CheckLimits::MEMORY), ini_parse_quantity((string) $outsideLimits[0])];
        $isLimited = isset($spy->seen[0]) && ini_parse_quantity($spy->seen[0][0]) === ($outsideMemory > 0 ? min($topMemory, $outsideMemory) : $topMemory) && (int) $spy->seen[0][1] > 0 && (int) $spy->seen[0][1] <= CheckLimits::SECONDS;
        $check($code === 0 && is_file("{$e}/view/{$site}/pages/otra.html") && $isLimited && $placing === [[$outsideLimits[0], '0']] && $limitsNow() === $outsideLimits, 'j3 comprueba con los topes, los quita antes de colocar y al terminar quedan los de antes', $dump([$spy->seen, $placing, $outsideLimits, $limitsNow()]));
        $less = $delivery('orden-menos', ['index' => 'uno'], "p{color:red}\n");
        $check($import([], $less) === 1 && is_file("{$e}/view/{$site}/pages/otra.html") && $import(['remove-pages' => 'yes'], $less) === 0 && !file_exists("{$e}/view/{$site}/pages/otra.html"), 'j4 una página que se perdería sigue parando, y remove-pages=yes la quita');
        SiteImporter::midwayForTesting(null);
        //Los avisos que enseña la orden son los de la importación sola: los mismos, en su orden y sin repetir.
        SiteContract::swapForTesting(array_map(fn (string $text): array => ['type' => SiteContract::TYPE_TEXT, 'target' => 'index', 'text' => $text, 'message' => "zz {$text}", 'level' => 'aviso'], ['zz-a', 'zz-b']));
        $messages = [];
        foreach (['sola', 'orden'] as $way) {
            $w = "{$e}/{$way}";
            SiteImporter::ensureDirectory($w);
            $importer = new SiteImporter($good, $site, "{$w}/view", "{$w}/statics", "{$w}/backups", "{$w}/antes", "{$w}/cache");
            $result = $way === 'sola' ? $importer->import() : (new \ReflectionMethod(PublicSiteImportTask::class, 'runImport'))->invoke(null, $importer, $good, false, false);
            $messages[$way] = $result['problems'];
        }
        SiteContract::swapForTesting(null);
        $check(count($messages['sola']) >= 2 && $messages['orden'] === $messages['sola'], 'j6 los avisos no se repiten ni cambian de orden', $dump($messages));
        //La salida de la orden: cada aviso, una vez, aunque se compruebe dos veces.
        $result = $order('public-site-import folder=' . escapeshellarg("{$temp}/no-existe") . ' site=zz-no-existe');
        $check($result['code'] === 1 && substr_count($result['output'], 'No encuentro la carpeta site/') === 1 && str_contains($result['output'], '1 error(es): no se ha tocado nada.'), 'j5 un error sale una sola vez', $dump($result));
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        SiteImporter::midwayForTesting(null);
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract[0]);
        SiteContract::swapFilesForTesting($previousContract[1]);
        SiteContract::swapHandledForTesting($previousContract[2]);
        $left = SiteImporter::removeTree($temp);
        $check($left === 0 && !is_dir($temp), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Los guiones y la guía del diseño de cada proyecto: los tres o ninguno, lo cambiado a mano no se pisa, los guiones corridos de verdad y las órdenes de git de la guía en un repositorio de juguete')->setEffects([CliActions::EFFECT_FILES])->register();
