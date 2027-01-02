<?php

//Las capturas del manual: las recetas y cómo se juntan, cuándo una captura no vale, y que bin/capturas-manual no pisa la que
//hay con una mala. Lo último corre en un temporal propio que imita un proyecto, con una terminal y un navegador de mentira.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\ManualCaptures;

CliActions::make('unit-tests:core/manual-captures', function ($args) {

    echoTerminal("\e[33m[TEST:ManualCaptures] Las capturas del manual, cada una con su receta\e[39m");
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

    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $nodo = trim((string) shell_exec('command -v node 2>/dev/null'));
    $temporal = tempnam(sys_get_temp_dir(), 'pcs-capturas-');
    if (!$check($nodo !== '' && is_string($temporal) && unlink($temporal) && mkdir($temporal, 0700), '0a CANARIO: hay node y un temporal propio', $nodo === '' ? 'sin node en el PATH' : '')) {
        return $balance();
    }
    $escribe = function (string $ruta, string $contenido) use ($temporal): bool {
        $archivo = "{$temporal}/{$ruta}";
        return (is_dir(dirname($archivo)) || mkdir(dirname($archivo), 0700, true)) && file_put_contents($archivo, $contenido) !== false;
    };
    $json = fn(mixed $valor): string => (string) json_encode($valor, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    $fallo = function (callable $hace): string {
        try {
            $hace();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        return '';
    };

    try {
        echoTerminal('[a] Las recetas: la del proyecto sustituye entera a la del framework, y una mal escrita no pasa');
        $escribe('recetas/framework/captures.json', $json([
            'admin' => ['route' => 'admin', 'user' => 'root', 'maxHeight' => 2400],
            'users-list' => ['route' => 'users-list', 'user' => 'root'],
        ]));
        $solo = ManualCaptures::recipes("{$temporal}/recetas");
        $check(array_keys($solo) === ['admin', 'users-list'] && $solo['admin']['origin'] === 'framework', 'a0 CANARIO: sin recetas del proyecto salen las del framework', $json($solo));
        $escribe('recetas/proyecto/captures.json', $json([
            'admin' => ['route' => 'admin', 'user' => 'general'],
            'zz-propia' => ['route' => 'admin', 'user' => 'anonymous'],
        ]));
        $juntas = ManualCaptures::recipes("{$temporal}/recetas");
        $check($juntas['admin'] === ['route' => 'admin', 'user' => 'general', 'origin' => 'proyecto'], 'a1 la del proyecto sustituye entera a la del mismo nombre: no hereda maxHeight', $json($juntas['admin']));
        $check(array_keys($juntas) === ['admin', 'users-list', 'zz-propia'] && $juntas['users-list']['origin'] === 'framework', 'a2 añade la suya y deja las demás', $json(array_keys($juntas)));
        $malas = [
            'a3 un campo que no existe' => ['x', ['route' => 'admin', 'user' => 'root', 'hiden' => ['a']], 'hiden'],
            'a4 un nombre que sale de su carpeta' => ['../x', ['route' => 'admin', 'user' => 'root'], 'nombre'],
            'a5 sin usuario' => ['x', ['route' => 'admin'], 'user'],
            'a6 un registro sin su enlace' => ['x', ['route' => 'admin', 'user' => 'root', 'from' => ['route' => 'users-list']], 'from'],
            'a7 un selector que no es una lista' => ['x', ['route' => 'admin', 'user' => 'root', 'click' => '.a'], 'click'],
            'a7b un fillIfPresent que no va de selector a texto' => ['x', ['route' => 'admin', 'user' => 'root', 'fillIfPresent' => ['.a']], 'fillIfPresent'],
        ];
        foreach ($malas as $caso => [$nombre, $receta, $dice]) {
            $escribe('recetas/proyecto/captures.json', $json([$nombre => $receta]));
            $mala = ManualCaptures::resolve([$nombre, 'users-list'], "{$temporal}/recetas");
            $mensaje = (string) ($mala[0]['problem'] ?? '');
            $check(str_contains($mensaje, $dice) && str_contains($mensaje, 'proyecto/captures.json') && ($mala[0]['broken'] ?? false) === true, "{$caso}: es su problema, y dice dónde", $json($mala[0]));
            $check(array_key_exists('problem', $mala[1]) && $mala[1]['problem'] === null, "{$caso}: no impide las demás", $json($mala[1]));
        }
        $escribe('recetas/proyecto/captures.json', $json(['admin' => ['route' => 'admin']]));
        $tapada = ManualCaptures::resolve(['admin'], "{$temporal}/recetas");
        $check(($tapada[0]['broken'] ?? false) === true && $tapada[0]['origin'] === 'proyecto', 'a7c una mal escrita no deja paso a la del framework que quería sustituir', $json($tapada));
        $escribe('recetas/proyecto/captures.json', '{mal');
        $check(str_contains($fallo(fn() => ManualCaptures::recipes("{$temporal}/recetas")), 'JSON'), 'a8 un JSON roto se dice');

        echoTerminal('');
        echoTerminal('[b] Las del framework: una por imagen, sin ningún id escrito y con rutas que existen');
        $recetas = array_filter(ManualCaptures::recipes(), fn(array $r): bool => $r['origin'] === 'framework');
        $imagenes = array_map(fn(string $f): string => basename($f, '.webp'), glob(basepath('app/manual/framework/es/img/*.webp')) ?: []);
        $check(array_filter($recetas, fn(array $r): bool => isset($r['malformed'])) === [], 'b0a ninguna está mal escrita');
        //Campos con datos reales de la instalación: sin su `fill`, saldrían en una imagen que viaja.
        $tapan = [
            'configurations-integrations-mail' => ['#email-host', '#email-user', '#email-name', '#email-test-host'],
            'configurations-integrations-osticket' => ['input[name="url"]', 'input[name="key"]'],
            'configurations-system-security' => ['#security-trusted-proxies'],
        ];
        foreach ($tapan as $nombre => $campos) {
            $sin = array_diff($campos, array_keys(($recetas[$nombre]['fill'] ?? []) + ($recetas[$nombre]['fillIfPresent'] ?? [])));
            $check($sin === [], "b0b {$nombre} tapa sus datos reales", implode(', ', $sin));
        }
        $check(count($imagenes) > 50, 'b0 CANARIO: se ven las imágenes del manual', (string) count($imagenes));
        $check(array_diff($imagenes, array_keys($recetas)) === [], 'b1 cada imagen tiene su receta', implode(', ', array_diff($imagenes, array_keys($recetas))));
        $check(array_diff(array_keys($recetas), $imagenes) === [], 'b2 cada receta tiene su imagen', implode(', ', array_diff(array_keys($recetas), $imagenes)));
        //Un número entre barras o comillas es un id: en otra base, otro registro o ninguno.
        $conId = array_keys(array_filter($recetas, fn(array $r): bool => preg_match('~[/"\'=]\d+[/"\']~', $json([$r['from'] ?? [], $r['click'] ?? [], $r['hide'] ?? []])) === 1));
        $check($conId === [], 'b3 ninguna lleva un id escrito', implode(', ', $conId));
        $rotas = [];
        $resueltas = 0;
        foreach (ManualCaptures::resolve(array_keys($recetas)) as $resuelta) {
            if (str_contains((string) $resuelta['problem'], 'le falta `from`')) {
                $rotas[] = $resuelta['name'];
            }
            if ($resuelta['problem'] !== null) {
                continue;
            }
            $resueltas++;
            if ($resuelta['path'] !== null && preg_match('~' . $resuelta['pattern'] . '~', rtrim($resuelta['path'], '/')) !== 1) {
                $rotas[] = $resuelta['name'] . ' (su dirección no casa con su expresión)';
            }
        }
        $check($resueltas > 20 && $rotas === [], "b4 {$resueltas} se resuelven en esta instalación; las que no, por un módulo apagado", implode(', ', $rotas));
        $check(preg_match('~' . ManualCaptures::pattern('users-form-edit') . '~', 'admin/users/edit/7') === 1 && preg_match('~' . ManualCaptures::pattern('users-form-edit') . '~', 'admin/users/list') === 0, 'b5 la expresión de una ruta con registro casa con cualquiera, y con nada más', (string) ManualCaptures::pattern('users-form-edit'));
        $sinRuta = ManualCaptures::resolve(['zz-no-hay']);
        $check(str_contains((string) $sinRuta[0]['problem'], 'no tiene receta'), 'b6 una que no existe se dice', $json($sinRuta));

        echoTerminal('');
        echoTerminal('[c] Qué captura no vale');
        $buena = ['fallo' => '', 'estado' => 200, 'url' => 'https://zz.localhost/app/admin/x/', 'vacias' => 0, 'consola' => [], 'enVerde' => [], 'rotas' => [], 'fallidas' => [], 'ocultos' => [], 'rellenos' => [], 'captura' => ['escrita' => true]];
        $casos = [
            'c0 CANARIO: una buena no tiene motivos' => [[], null],
            'c1 redirigida al acceso' => [['url' => 'https://zz.localhost/app/users/login/'], 'inicio de sesión'],
            'c2 en otra pantalla' => [['url' => 'https://zz.localhost/app/admin/'], 'otra pantalla'],
            'c3 sin permiso' => [['estado' => 403], '403'],
            'c4 la receta no encontró su enlace' => [['fallo' => 'sin enlace', 'captura' => null], 'sin enlace'],
            'c5 una excepción de JavaScript' => [['consola' => ['EXCEPCIÓN: x is not defined']], 'x is not defined'],
            'c6 un dato real que no se pudo tapar' => [['rellenos' => [['selector' => '#host', 'opcional' => false, 'cuantos' => 0, 'error' => null]]], '#host'],
            'c6b algo que ocultar que no está' => [['ocultos' => [['selector' => '#aviso', 'opcional' => false, 'cuantos' => 0, 'error' => null]]], '#aviso'],
            'c6c CANARIO: lo que puede faltar, puede faltar' => [['ocultos' => [['selector' => '#aviso', 'opcional' => true, 'cuantos' => 0, 'error' => null]], 'rellenos' => [['selector' => '#host', 'opcional' => true, 'cuantos' => 0, 'error' => null]]], null],
            'c6d un selector que no vale, aunque sea opcional' => [['ocultos' => [['selector' => '#[', 'opcional' => true, 'cuantos' => 0, 'error' => 'inválido']]], '#['],
            'c7 datos de prueba o llaves a la vista' => [['captura' => ['escrita' => false]], 'a la vista'],
            'c8 una lista vacía' => [['vacias' => 1], 'vacía'],
            'c9 una petición suya que falla' => [['fallidas' => [['url' => 'https://zz.localhost/app/datos', 'motivo' => 'HTTP 500', 'tipo' => 'xhr']]], 'HTTP 500'],
            'c10 CANARIO: una de otro sitio, o abortada, no cuenta' => [['fallidas' => [['url' => 'https://otro.example/m', 'motivo' => 'HTTP 500', 'tipo' => 'xhr'], ['url' => 'https://zz.localhost/app/datos', 'motivo' => 'net::ERR_ABORTED', 'tipo' => 'xhr']]], null],
            'c11 una imagen rota a la vista' => [['rotas' => [['src' => 'zz.png', 'visible' => true]]], 'zz.png'],
        ];
        $escribe('casos.json', $json(array_map(fn(array $caso): array => array_merge($buena, $caso[0]), array_values($casos))));
        $guion = 'const { motivosDeRechazo } = require(process.argv[1]); const receta = { pattern: "^(?:admin\\\\/x)$", login: "^(?:users\\\\/login)$" };'
            . 'console.log(JSON.stringify(JSON.parse(require("fs").readFileSync(process.argv[2], "utf8")).map((i) => motivosDeRechazo(i, receta, "https://zz.localhost/app/"))))';
        $motivos = json_decode((string) shell_exec(escapeshellarg($nodo) . ' -e ' . escapeshellarg($guion) . ' ' . escapeshellarg("{$proyecto}/bin/tools/navegador/recetas.js") . ' ' . escapeshellarg("{$temporal}/casos.json") . ' 2>&1'), true);
        foreach (array_keys($casos) as $orden => $caso) {
            $dichos = is_array($motivos) ? (array) ($motivos[$orden] ?? ['sin respuesta']) : ['node no respondió'];
            $espera = $casos[$caso][1];
            $check($espera === null ? $dichos === [] : str_contains(implode(' · ', $dichos), $espera), $caso, $json($dichos));
        }

        $textos = [
            'Desde 190.24.5.6, puerto 80.' => 'Desde 203.0.113.10, puerto 80.',
            'IP:10.1.2.3/24' => 'IP:203.0.113.10/24',
            "192.168.1.5\n172.16.0.9" => "203.0.113.10\n203.0.113.10",
            '2800:e2:1a80:95::4 y fe80::a1' => '2001:db8::10 y 2001:db8::10',
            '2800:e2:1a80:95:0:0:0:4' => '2001:db8::10',
            '::ffff:190.24.5.6' => '2001:db8::10',
        ];
        foreach (['Versión 10.87.0', 'v10.87.0.1', 'a las 10:20:30', '31.12.2026', '2026-12-31 10:20', 'Chrome/120.0.0.0', '127.0.0.1 y ::1', '203.0.113.10 y 2001:db8::/32', 'DatabaseMapper::add', 'a :: b', '999.1.1.1', '00:1a:2b:3c:4d:5e'] as $igual) {
            $textos[$igual] = $igual;
        }
        $escribe('textos.json', $json(array_map('strval', array_keys($textos))));
        $guion = 'console.log(JSON.stringify(JSON.parse(require("fs").readFileSync(process.argv[2], "utf8")).map(require(process.argv[1]).tapaIPs)))';
        $tapados = json_decode((string) shell_exec(escapeshellarg($nodo) . ' -e ' . escapeshellarg($guion) . ' ' . escapeshellarg("{$proyecto}/bin/tools/navegador/enmascarado.js") . ' ' . escapeshellarg("{$temporal}/textos.json") . ' 2>&1'), true);
        foreach (array_keys($textos) as $orden => $texto) {
            $queda = is_array($tapados) ? ($tapados[$orden] ?? null) : 'node no respondió';
            $check($queda === $textos[$texto], 'c12 ' . ($textos[$texto] === $texto ? 'CANARIO: se queda «' : 'se tapa la IP de «') . str_replace("\n", ' ', (string) $texto) . '»', $json($queda));
        }

        echoTerminal('');
        echoTerminal('[d] bin/capturas-manual en un proyecto de mentira');
        $webp = fn(int $ancho, string $relleno): string => 'RIFF0000WEBPVP8X' . str_repeat("\0", 8) . substr(pack('V', $ancho - 1), 0, 3) . str_repeat("\0", 3) . $relleno;
        $montado = mkdir("{$temporal}/p/bin", 0700, true) && mkdir("{$temporal}/p/bin/tools/navegador", 0700, true)
            && copy("{$proyecto}/bin/capturas-manual", "{$temporal}/p/bin/capturas-manual")
            && copy("{$proyecto}/bin/tools/navegador/capturas-manual.js", "{$temporal}/p/bin/tools/navegador/capturas-manual.js")
            && $escribe('p/.piecesphp-distribution', '')
            && $escribe('p/node_modules/puppeteer-core/package.json', '{}')
            && $escribe('p/.claude/settings.local.json', $json(['env' => ['PCSPHP_WALK_USER' => 'zz', 'PCSPHP_WALK_PASS' => 'zz']]))
            && $escribe('p/src/app/manual/framework/es/img/buena.webp', 'del framework')
            && $escribe('p/src/app/manual/proyecto/es/img/mala.webp', 'la que había')
            && $escribe('p/src/app/manual/proyecto/es/img/rara.webp', 'la que había');
        $receta = fn(string $nombre, string $usuario): array => ['name' => $nombre, 'route' => $nombre, 'user' => $usuario, 'origin' => 'framework', 'problem' => null, 'path' => "{$nombre}/", 'pattern' => "^{$nombre}$"];
        $todas = ['buena' => $receta('buena', 'root'), 'mala' => $receta('mala', 'root'), 'rara' => $receta('rara', 'root'), 'ajena' => $receta('ajena', 'admin-general')];
        foreach ($todas as $nombre => $una) {
            $montado = $montado && $escribe("p/recetas/{$nombre}.json", 'manual-captures: ' . $json(['captures' => [$una], 'panel' => 'admin/', 'login' => 'users/login/', 'loginPattern' => '^users$', 'seeded' => true]));
        }
        $montado = $montado
            && $escribe('p/recetas/real.json', 'manual-captures: ' . $json(['captures' => [['from' => ['route' => 'zz', 'link' => 'a']] + $todas['buena']], 'panel' => 'admin/', 'login' => 'users/login/', 'loginPattern' => '^users$', 'seeded' => false]))
            && $escribe('p/recetas/juntas.json', 'manual-captures: ' . $json(['captures' => [$todas['buena'], $todas['mala'], $todas['rara']], 'panel' => 'admin/', 'login' => 'users/login/', 'loginPattern' => '^users$', 'seeded' => true]))
            && $escribe('p/bin/cli', "#!/usr/bin/env bash\nD=\"\$(dirname \"\$0\")/..\"\necho \"\$*\" >> \"\$D/cli.log\"\ncase \"\$*\" in\n*captures=buena,mala,rara) cat \"\$D/recetas/juntas.json\" ;;\n*captures=real) cat \"\$D/recetas/real.json\" ;;\nmanual-screens\ captured=*) echo zz-aviso-de-pantallas ;;\n*captures=ajena) cat \"\$D/recetas/ajena.json\" ;;\nmanual-captures*) cat \"\$D/recetas/buena.json\" ;;\nesac\n")
            && $escribe('bueno.webp', $webp(1440, 'nueva')) && $escribe('estrecho.webp', $webp(700, 'nueva'))
            && $escribe('p/bin/navegador', "#!/usr/bin/env bash\nD=\"\$(dirname \"\$0\")/..\"\necho \"\$*\" >> \"\$D/navegador.log\"\nwhile [ \$# -gt 0 ]; do [ \"\$1\" = --capturas ] && C=\"\$2\"; shift; done\n"
                . "cp \"\$D/../bueno.webp\" \"\$C/buena.webp\"; cp \"\$D/../bueno.webp\" \"\$C/mala.webp\"; cp \"\$D/../estrecho.webp\" \"\$C/rara.webp\"\n"
                . "cat > \"\$C/resultado.json\" <<F\n[{\"name\":\"buena\",\"reasons\":[],\"file\":\"\$C/buena.webp\",\"height\":1000,\"hidden\":[]},{\"name\":\"mala\",\"reasons\":[\"zz-motivo\"],\"file\":\"\$C/mala.webp\",\"height\":1000,\"hidden\":[]},{\"name\":\"rara\",\"reasons\":[],\"file\":\"\$C/rara.webp\",\"height\":1000,\"hidden\":[]}]\nF\n");
        foreach (['capturas-manual', 'cli', 'navegador'] as $ejecutable) {
            $montado = $montado && chmod("{$temporal}/p/bin/{$ejecutable}", 0700);
        }
        $corre = function (array $argumentos) use ($temporal): array {
            $salida = [];
            $codigo = 0;
            //RETORNO-IGNORADO: lo que decide es el código de salida y la salida entera, que llegan por referencia.
            exec('env -u PCSPHP_WALK_BASE TMPDIR=' . escapeshellarg("{$temporal}/tmp") . ' ' . escapeshellarg("{$temporal}/p/bin/capturas-manual") . ' ' . implode(' ', array_map('escapeshellarg', $argumentos)) . ' 2>&1', $salida, $codigo);
            return [$codigo, implode("\n", $salida)];
        };
        $lee = fn(string $ruta): string => is_file("{$temporal}/p/{$ruta}") ? (string) file_get_contents("{$temporal}/p/{$ruta}") : '(no está)';
        $comun = ['--base', 'https://zz.localhost/', '--ejecutable', '/bin/sh'];
        if ($check($montado && mkdir("{$temporal}/tmp"), 'd0 CANARIO: el proyecto de mentira queda montado')) {
            [$codigo, $salida] = $corre([]);
            $check($codigo === 0 && str_contains($salida, 'Nada hecho') && $lee('navegador.log') === '(no está)', 'd1 sin nombres lista y no abre el navegador', $salida);
            [$codigo, $salida] = $corre(['buena', '--ejecutable', "{$temporal}/no-hay"]);
            $check($codigo === 2 && str_contains($salida, '--base') && str_contains($salida, 'no-hay') && $lee('navegador.log') === '(no está)', 'd2 dice de una vez todo lo que falta, antes de abrir el navegador', $salida);
            [$codigo, $salida] = $corre([...$comun, 'ajena']);
            $check($codigo === 2 && str_contains($salida, 'PCSPHP_AGENTE_ADMIN_GENERAL_USER') && $lee('navegador.log') === '(no está)', 'd3 sin el usuario de la receta, nombra las variables que faltan', $salida);

            [$codigo, $salida] = $corre([...$comun, 'buena', 'mala', 'rara']);
            $check($lee('src/app/manual/proyecto/es/img/buena.webp') === file_get_contents("{$temporal}/bueno.webp") && $lee('src/app/manual/framework/es/img/buena.webp') === 'del framework', 'd4 la buena va a proyecto/, y framework/ no se toca', $salida);
            $check($lee('src/app/manual/proyecto/es/img/mala.webp') === 'la que había' && str_contains($salida, 'zz-motivo'), 'd5 la mala NO pisa la que había, y dice por qué', $salida);
            $check($lee('src/app/manual/proyecto/es/img/rara.webp') === 'la que había', 'd6 un archivo que no mide lo suyo tampoco', $salida);
            $check($codigo === 1, 'd7 con alguna sin hacer, la salida no es 0', (string) $codigo);
            $check(str_contains($lee('cli.log'), "manual-screens captured=buena\n"), 'd8 solo la buena queda apuntada al día', $lee('cli.log'));
            $check(str_contains($salida, 'zz-aviso-de-pantallas') && !str_contains($salida, 'al día'), 'd8b lo que contesta el control de pantallas se enseña, y el guion no da nada por al día', $salida);
            $check(str_contains($lee('navegador.log'), '--sin-prefijos') && str_contains($lee('navegador.log'), '--ancho 1440') && str_contains($lee('navegador.log'), '--calidad 80'), 'd9 con los prefijos fuera, a 1440 y calidad 80', $lee('navegador.log'));
            $check((glob("{$temporal}/tmp/*") ?: []) === [] && (glob("{$temporal}/p/src/app/manual/proyecto/es/img/.*.nueva") ?: []) === [], 'd10 no queda ningún temporal');
            [$codigo, $salida] = $corre(['--sin-cambio', 'zz-ruta']);
            $check($codigo === 2 && str_contains($salida, '--motivo'), 'd11 --sin-cambio sin motivo no pasa', $salida);
            [$codigo, $salida] = $corre(['--sin-cambio', 'zz-a', 'zz-b', '--motivo', 'solo el texto']);
            $check($codigo === 0 && str_contains($lee('cli.log'), 'manual-screens no-change=zz-a,zz-b reason=solo el texto'), 'd12 --sin-cambio lleva las rutas y el motivo a la terminal', $lee('cli.log'));
            $antes = $lee('cli.log');
            [$codigo, $salida] = $corre(['--sin-cambio', 'zz-a', '--motivo', 'el ancho=100']);
            $check($codigo === 2 && str_contains($salida, '«=»') && $lee('cli.log') === $antes, 'd13 un motivo con «=» se rechaza antes de llamar: la terminal lo cortaría', $salida);
            $veces = substr_count($lee('navegador.log'), "\n");
            [$codigo, $salida] = $corre([...$comun, 'real']);
            $check($codigo === 1 && str_contains($salida, 'seed module=all') && substr_count($lee('navegador.log'), "\n") === $veces, 'd14 sin datos sembrados, la de un registro no se hace y dice cómo sembrar', $salida);
            [$codigo, $salida] = $corre([...$comun, 'real', '--con-datos-reales']);
            $check($codigo === 0 && substr_count($lee('navegador.log'), "\n") === $veces + 1, 'd15 con --con-datos-reales, sí', $salida);
        }
    } finally {
        //RETORNO-IGNORADO: lo comprueba z1, que mira si el temporal sigue ahí.
        exec('rm -rf ' . escapeshellarg($temporal));
    }
    $check(!file_exists($temporal), 'z1 el temporal se retira');

    return $balance();

})->setDescription('Las recetas de las capturas del manual: la del proyecto sustituye a la del framework, una por imagen y con rutas que existen; qué captura no vale; y bin/capturas-manual, en un proyecto de mentira, no pisa la que hay con una mala. Escribe y retira un temporal propio.')->setEffects([CliActions::EFFECT_FILES])->register();
