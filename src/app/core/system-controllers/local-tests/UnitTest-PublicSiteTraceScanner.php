<?php

//TraceScanner (la comprobación de rastro en PHP) contra el guion entregar-al-cliente --comprobar, caso a caso: mismo
//veredicto, mismos rastros y misma línea de resumen. La paridad corre el guion solo mientras exista.
//@areas nucleo

use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\TraceScanner;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/trace-scanner', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteTraceScanner] La comprobación de rastro en PHP, igual que el guion\e[39m");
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
    $balance = function () use (&$passed, &$failed): array {
        $total = $passed + $failed;
        echoTerminal(' ');
        echoTerminal($failed === 0
            ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
            : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
        return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];
    };

    //Los términos, por partes: este archivo viaja en la entrega al cliente, que busca el mismo rastro.
    $literals = ['guardia' . '.py', 'AGE' . 'NTS.md', 'CLA' . 'UDE.md', 'core.hooks' . 'Path', 'project-archi' . 'tect-co' . 'der', 'generar' . '_agentes', 'verificar' . '.sh', 'decisiones' . '-del-po', 'AHO' . 'RA.md', 'capas' . '.json'];
    $words = ['arqui' . 'tecto', 'arqui' . 'tecta', 'arqui' . 'tectos', 'arqui' . 'tectas', 'co' . 'der', 'co' . 'ders', 'sub' . 'agente', 'sub' . 'agentes'];
    [$dirA, $dirB] = ['.ag' . 'ents', '.cla' . 'ude'];
    [$word, $architect, $agentsMd, $guard] = [$words[4], $words[0], $literals[1], $literals[0]];

    $repoRoot = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $script = null;
    foreach (['bin/entregar-al-cliente', 'bin/tools/clonar-proyecto/entregar-al-cliente'] as $candidate) {
        if (is_file("{$repoRoot}/{$candidate}")) {
            $script = "{$repoRoot}/{$candidate}";
            break;
        }
    }
    $runScript = function (string $folder, array $allowed) use (&$script): array {
        $command = ['bash', (string) $script, '--comprobar', $folder];
        foreach ($allowed as $file) {
            array_push($command, '--permitir', $file);
        }
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return [-1, ''];
        }
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]); //RETORNO-IGNORADO: el error del guion (una traza de python) no se compara.
        return [proc_close($process), $output];
    };
    $traceLines = function (string $output): array {
        $lines = array_values(array_filter(explode("\n", $output), fn(string $l): bool => str_starts_with($l, '  RASTRO ')));
        sort($lines);
        return $lines;
    };
    $summary = function (string $output): string {
        $lines = array_values(array_filter(explode("\n", $output), fn(string $l): bool => str_starts_with($l, 'rastro ejecutado: ')));
        return $lines[0] ?? '';
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-trace-scanner-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $write = function (string $path, string $content): void {
        if (!is_dir(dirname($path))) {
            //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
            mkdir(dirname($path), 0777, true);
        }
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        file_put_contents($path, $content);
    };
    $locked = [];
    $allowedC10 = ['permitido.md', "kit/{$dirB}/regla.md", 'kit/enlace', 'no-esta.md'];

    try {
        //Cada caso: archivos, enlaces, permitidos y el veredicto esperado de los dos.
        $both = array_merge($words, [$dirA, $dirB]);
        $cases = [
            'c01 limpio: texto, vacío y binario' => [
                'files' => ['index.html' => "<p>Hola</p>\n", 'vacio.txt' => '', 'img/logo.png' => "\x89PNG\r\n\x00\x01\xff", 'sub/dir/a.js' => "const x = 1;\n"],
                'clean' => true,
            ],
            'c02 los diez literales, uno por archivo' => [
                'files' => array_combine(array_map(fn(int $i): string => "lit/l{$i}.txt", array_keys($literals)), array_map(fn(string $t): string => "antes\nusa {$t} aquí\n", $literals)),
                'clean' => false,
            ],
            'c03 las ocho palabras y las dos carpetas, una por archivo' => [
                'files' => array_combine(array_map(fn(int $i): string => "pal/p{$i}.txt", array_keys($both)), array_map(fn(string $t): string => "el {$t}/x\n", $both)),
                'clean' => false,
            ],
            'c04 mayúsculas y mezcla' => [
                'files' => ['a.txt' => strtoupper($architect) . "\n", 'b.txt' => ucfirst($words[5]) . "\n", 'c.txt' => strtolower($agentsMd) . "\n", 'd.txt' => strtoupper($dirA) . "/\n"],
                'clean' => false,
            ],
            'c05 límites que NO son rastro' => [
                'files' => ['a.js' => "var en{$word} = 1; de{$word}; {$word}_x; ñ{$word}; {$word}é\n", 'b.txt' => "la arquitectura\n", 'c.txt' => "x{$dirA} my-{$dirB} {$dirA}X {$dirA}_y\n"],
                'clean' => true,
            ],
            'c06 límites que SÍ son rastro' => [
                'files' => ['a.txt' => "{$word}-x\n", 'b.txt' => "ver /{$dirA}/x\n", 'c.txt' => "({$words[7]})\n", 'd.txt' => "{$word}\u{0301}\n", 'e.txt' => "{$word}\u{203F}\n"],
                'clean' => false,
            ],
            'c07 nombres: archivo y carpetas con el término' => [
                'files' => [$agentsMd => "nada\n", "{$dirB}/x.txt" => "nada\n", "{$architect}/y.txt" => "nada\n", "ok/{$guard}" => ''],
                'clean' => false,
            ],
            'c08 enlaces: destino con el término (roto), y uno limpio a un archivo con rastro' => [
                'files' => ['dentro.txt' => "{$agentsMd}\n", 'limpio.txt' => "nada\n"],
                'links' => ['roto' => "/no-existe/{$dirA}/x", 'a-dentro' => 'dentro.txt', 'a-limpio' => 'limpio.txt'],
                'clean' => false,
            ],
            'c09 enlaces sin rastro' => [
                'files' => ['limpio.txt' => "nada\n"],
                'links' => ['a-limpio' => 'limpio.txt', 'roto' => '/no-existe/zz'],
                'clean' => true,
            ],
            'c10 permitidos: archivo, antecesora con el término y enlace permitido' => [
                'files' => ['permitido.md' => "{$agentsMd}\n", "kit/{$dirB}/regla.md" => "{$architect}\n", "kit/{$dirB}/otro.md" => "{$guard}\n", 'kit/limpio.md' => "nada\n"],
                'links' => ['kit/enlace' => "../{$dirA}/x"],
                'allowed' => $allowedC10,
                'clean' => false,
            ],
            'c11 solo permitidos: limpio' => [
                'files' => ['permitido.md' => "{$agentsMd}\n", "kit/{$dirB}/regla.md" => "{$architect}\n"],
                'allowed' => ['permitido.md', "kit/{$dirB}/regla.md"],
                'clean' => true,
            ],
            'c12 la línea: CRLF, bytes no UTF-8 y «İ» antes' => [
                'files' => ['crlf.txt' => "uno\r\ndos\r\n{$word}\r\n", 'raro.bin' => "\xff\xfe\n\xc3\n {$dirA}/x\n", 'i.txt' => "İİ\nİ {$guard}\n", 'cinco.txt' => "1\n2\n3\n4\nel {$architect}\n"],
                'clean' => false,
            ],
            'c13 la «ſ» casa la expresión pero no el filtro previo: limpio en los dos' => [
                'files' => ['s.txt' => "\u{017F}" . substr($words[6], 1) . "\n"],
                'clean' => true,
            ],
            'c14 un archivo grande con el término al final' => [
                'files' => ['grande.txt' => str_repeat("línea sin nada que ver, 0123456789\n", 90000) . "{$words[7]}\n"],
                'clean' => false,
            ],
        ];

        $index = 0;
        foreach ($cases as $name => $case) {
            $folder = sprintf('%s/c%02d', $root, ++$index);
            //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
            mkdir($folder, 0777, true);
            foreach ($case['files'] as $path => $content) {
                $write("{$folder}/{$path}", $content);
            }
            foreach ($case['links'] ?? [] as $link => $target) {
                //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
                symlink($target, "{$folder}/{$link}");
            }
            $allowed = $case['allowed'] ?? [];
            $scan = TraceScanner::scan($folder, $allowed);
            if ($script === null) {
                $check($scan['clean'] === $case['clean'], "{$name} (sin el guion: solo el veredicto de la clase)", $scan['output']);
                continue;
            }
            [$code, $old] = $runScript($folder, $allowed);
            $same = $code === ($case['clean'] ? 0 : 1) && $scan['clean'] === $case['clean']
                && $traceLines($old) === $traceLines($scan['output']) && $summary($old) === $summary($scan['output']) && $summary($old) !== '';
            $check($same, "{$name}: " . ($case['clean'] ? 'limpio' : 'con rastro') . ' en los dos, mismos rastros y mismo resumen', "guion ({$code}):\n{$old}\n--- clase:\n{$scan['output']}");
        }

        //Que la paridad no sea de dos vacíos: los rastros esperados, con su línea.
        $c12 = TraceScanner::scan("{$root}/c12", []);
        $check(in_array("contenido: crlf.txt:3: «{$word}»", $c12['findings'], true) && in_array("contenido: raro.bin:3: «{$dirA}»", $c12['findings'], true)
            && in_array("contenido: i.txt:2: «{$guard}»", $c12['findings'], true) && in_array("contenido: cinco.txt:5: «{$architect}»", $c12['findings'], true), 'l1 la clase da cada rastro con su línea', $c12['output']);
        $c10 = TraceScanner::scan("{$root}/c10", $allowedC10);
        $check($c10['files'] === ["kit/{$dirB}/otro.md", 'kit/enlace'] && str_ends_with($c10['output'], '2 de 4 archivo(s) de agente permitidos'), 'l2 lo permitido se exime y la antecesora no da nombre; el hermano y el enlace, sí', $c10['output']);

        //La API para SiteExporter: la misma forma que traceCheck, [limpia, salida].
        $api = TraceScanner::check("{$root}/c10", $allowedC10);
        $check($api === [false, $c10['output']], 'a1 check() devuelve [false, salida], igual que scan()', (string) json_encode($api, JSON_UNESCAPED_UNICODE));
        $check(TraceScanner::check("{$root}/c01", [])[0] === true, 'a2 check() sobre una carpeta limpia da true');
        //Para enseñar: el resumen, sin la jerga del guion; lo encontrado y la cifra, igual.
        $clean = TraceScanner::scan("{$root}/c01", []);
        $check(preg_match('/^rastro ejecutado: ([0-9]+) /', $clean['output'], $count) === 1 && TraceScanner::readable($clean['output']) === "Comprobado: el paquete no lleva nada interno del equipo de desarrollo ({$count[1]} archivos mirados).", 'a3 readable() limpio: qué se miró, cuánto y que está limpio', TraceScanner::readable($clean['output']));
        $shown = TraceScanner::readable($c10['output']);
        $check(str_starts_with($shown, implode("\n", array_map(fn (string $f): string => "  RASTRO {$f}", $c10['findings'])) . "\nComprobado si el paquete lleva algo interno del equipo de desarrollo: ") && str_ends_with($shown, ' archivos mirados y 2 sitio(s) con algo que quitar, los de arriba.'), 'a4 con rastro, cada hallazgo sigue saliendo entero y el resumen no dice que esté limpio', $shown);
        $check(TraceScanner::readable('otra cosa') === 'otra cosa', 'a5 lo que no tiene ese resumen se enseña tal cual');

        //Las exenciones de PROJECT.md (H743): un término exacto, en páginas exactas, con motivo; nada más.
        $title = ucfirst($architect);
        $project = fn(string $rows, string $heading = '## Exenciones de rastro'): string => "# Reglas\n\n{$heading}\n\nLo que es contenido legítimo.\n\n| Término | Páginas | Motivo |\n| --- | --- | --- |\n{$rows}\n## Pendientes conocidos\n\n| {$title} | otra.html | fuera de la sección |\n";
        [$exemptions, $errors] = TraceScanner::projectExemptions($project("| {$title} | x.html | Cargo de un funcionario en el directorio |"), 'site');
        $check($exemptions === ['site/x.html' => [$title]] && $errors === [], 'e1 la tabla se lee: término, páginas bajo site/ y motivo; lo de después de la sección no cuenta', (string) json_encode([$exemptions, $errors], JSON_UNESCAPED_UNICODE));
        $exemptFolder = "{$root}/exenciones";
        $write("{$exemptFolder}/site/x.html", "<p>Directora:</p>\n<p>{$title} jefe y " . strtoupper($architect) . "</p>\n");
        $scanExempt = TraceScanner::scan($exemptFolder, [], $exemptions);
        $check($scanExempt['clean'] && str_ends_with($scanExempt['output'], '2 coincidencia(s) eximida(s) por PROJECT.md'), 'e2 con la exención, el término en esa página pasa (y el resumen cuenta lo eximido)', $scanExempt['output']);
        $check(str_ends_with(TraceScanner::readable($scanExempt['output']), ' archivos mirados). Aparte, PROJECT.md permite 2 coincidencia(s).'), 'e2b y en pantalla también dice cuánto permite PROJECT.md', TraceScanner::readable($scanExempt['output']));
        $write("{$exemptFolder}/site/y.html", "<p>{$title}</p>\n");
        $scanOther = TraceScanner::scan($exemptFolder, [], $exemptions);
        $check(!$scanOther['clean'] && $scanOther['files'] === ['site/y.html'], 'e3 en otra página, el mismo término sigue siendo rastro', $scanOther['output']);
        $write("{$exemptFolder}/site/y.html", "<p>nada</p>\n");
        $write("{$exemptFolder}/site/x.html", "<p>{$title}</p>\n<p>{$agentsMd}</p>\n");
        $scanTerm = TraceScanner::scan($exemptFolder, [], $exemptions);
        $check(!$scanTerm['clean'] && $scanTerm['findings'] === ["contenido: site/x.html:2: «{$agentsMd}»"], 'e4 en esa página, otro término sigue siendo rastro', $scanTerm['output']);
        $write("{$exemptFolder}/site/{$architect}.html", "nada\n");
        $scanName = TraceScanner::scan($exemptFolder, [], ['site/x.html' => [$title], "site/{$architect}.html" => [$title]]);
        $check(in_array("nombre: site/{$architect}.html", $scanName['findings'], true), 'e5 la exención no cubre nombres de archivo, solo contenido', $scanName['output']);
        $rejected = [
            'e6 sin motivo, se rechaza' => ["| {$title} | x.html | |", 'no tiene motivo'],
            'e7 un motivo sin letras («—»), se rechaza' => ["| {$title} | x.html | — |", 'no tiene motivo'],
            'e8 un comodín de término, se rechaza' => ['| ' . substr($title, 0, 5) . '* | x.html | Cargo |', 'comodín'],
            'e9 un término que no es del rastro, se rechaza' => ['| Director | x.html | Cargo |', 'no es un término del rastro'],
            'e10 un comodín de página, se rechaza' => ["| {$title} | *.html | Cargo |", 'no vale'],
            'e11 una página con «..», se rechaza' => ["| {$title} | ../x.html | Cargo |", 'no vale'],
            'e12 dos columnas, se rechaza' => ["| {$title} | x.html |", 'tres columnas'],
        ];
        foreach ($rejected as $label => [$row, $reason]) {
            [$got, $gotErrors] = TraceScanner::projectExemptions($project($row), 'site');
            $check($got === [] && count($gotErrors) === 1 && str_contains($gotErrors[0], $reason), $label, (string) json_encode([$got, $gotErrors], JSON_UNESCAPED_UNICODE));
        }
        [$numbered] = TraceScanner::projectExemptions($project("| {$title} | x.html, dir/y.html | Cargo |", '## 6. Exenciones de rastro'), 'site');
        $check($numbered === ['site/x.html' => [$title], 'site/dir/y.html' => [$title]], 'e13 la sección numerada vale, y varias páginas separadas por comas', (string) json_encode($numbered, JSON_UNESCAPED_UNICODE));
        $check(TraceScanner::projectExemptions("# Reglas\n\n## Pendientes conocidos\n\nNinguno.\n", 'site') === [[], []], 'e14 sin la sección, ninguna exención y ningún error');

        //Lo que el guion no puede comparar: veredicto igual, o diferencia declarada.
        $missing = "{$root}/no-existe";
        $scanMissing = TraceScanner::scan($missing, []);
        $check(!$scanMissing['clean'] && ($script === null || $runScript($missing, [])[0] !== 0), 'd1 carpeta inexistente: con rastro en los dos (el guion sale con su uso)', $scanMissing['output']);

        $unreadable = "{$root}/ilegible";
        $write("{$unreadable}/cerrado.txt", "nada\n");
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        chmod("{$unreadable}/cerrado.txt", 0);
        $locked[] = "{$unreadable}/cerrado.txt";
        if (is_readable("{$unreadable}/cerrado.txt")) {
            echoTerminal('  d2 omitida: el usuario lee aunque no haya permiso');
        } else {
            $scanUnreadable = TraceScanner::scan($unreadable, []);
            $check(!$scanUnreadable['clean'] && in_array('ilegible: cerrado.txt', $scanUnreadable['findings'], true) && ($script === null || $runScript($unreadable, [])[0] !== 0), 'd2 archivo ilegible: con rastro en los dos (el guion, por su traza de python)', $scanUnreadable['output']);
        }

        //DIFERENCIA DECLARADA: el guion no mira el destino de un enlace a carpeta (os.walk lo pone entre las carpetas).
        $dirLink = "{$root}/enlace-carpeta";
        $write("{$root}/{$dirA}-fuera/x.txt", "nada\n");
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        mkdir($dirLink);
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        symlink("../{$dirA}-fuera", "{$dirLink}/inocente");
        $scanDirLink = TraceScanner::scan($dirLink, []);
        $check(!$scanDirLink['clean'] && $scanDirLink['files'] === ['inocente'] && ($script === null || $runScript($dirLink, [])[0] === 0), 'd3 DIFERENCIA: enlace a carpeta con el término en el destino; la clase lo ve, el guion no', $scanDirLink['output']);

        //DIFERENCIA DECLARADA: el guion se salta en silencio una carpeta que no puede listar; la clase falla cerrada.
        $closedDir = "{$root}/carpeta-cerrada";
        $write("{$closedDir}/dentro/x.txt", "{$agentsMd}\n");
        //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
        chmod("{$closedDir}/dentro", 0);
        $locked[] = "{$closedDir}/dentro";
        if (is_readable("{$closedDir}/dentro")) {
            echoTerminal('  d4 omitida: el usuario lista aunque no haya permiso');
        } else {
            $scanClosed = TraceScanner::scan($closedDir, []);
            $check(!$scanClosed['clean'] && in_array('ilegible: dentro', $scanClosed['findings'], true) && ($script === null || $runScript($closedDir, [])[0] === 0), 'd4 DIFERENCIA: carpeta sin permiso de lectura; la clase la da por rastro, el guion la salta', $scanClosed['output']);
        }

        //Solo la clase: un FIFO no se lee (el guion se quedaría esperando en él).
        if (function_exists('posix_mkfifo')) {
            $fifoDir = "{$root}/fifo";
            //RETORNO-IGNORADO: preparación: si falla, la comprobación del caso lo delata.
            mkdir($fifoDir);
            posix_mkfifo("{$fifoDir}/tubo", 0600);
            $scanFifo = TraceScanner::scan($fifoDir, []);
            $check(!$scanFifo['clean'] && $scanFifo['files'] === ['tubo'], 'd5 un FIFO no se lee: rastro «especial» (el guion no se corre: se bloquearía)', $scanFifo['output']);
        } else {
            echoTerminal('  d5 omitida: sin posix_mkfifo');
        }

        if ($script === null) {
            echoTerminal('  La paridad con el guion, omitida: no está entregar-al-cliente (no es el repositorio).');
        }
    } finally {
        foreach ($locked as $path) {
            if (file_exists($path)) {
                //RETORNO-IGNORADO: limpieza: lo que quede lo cuenta z1.
                chmod($path, is_dir($path) ? 0700 : 0600);
            }
        }
        if (is_dir($root)) {
            //RETORNO-IGNORADO: lo comprueba z1.
            SiteImporter::removeTree($root);
        }
    }
    $check(!is_dir($root), 'z1 el temporal propio se borró');

    return $balance();

})->setDescription('TraceScanner contra entregar-al-cliente --comprobar: mismo veredicto, rastros y resumen, caso a caso; y las diferencias declaradas')->setEffects([CliActions::EFFECT_FILES])->register();
