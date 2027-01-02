<?php

//bin/censo-scss --trinquete (H163): falla si una cifra del censo SUBE sobre la línea base, o BAJA sin rehacerla, y no escribe nada.
//Compara contra COPIAS de la línea base en un temporal propio (--base=): nunca altera la versionada.
//@areas nucleo
//@lane alone cuenta todas las .scss del árbol y compila el CSS

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/scss-census-ratchet', function ($args) {

    echoTerminal("\e[33m[TEST:ScssCensusRatchet] El censo de SCSS no puede crecer sobre su línea base ni bajar sin rehacerla\e[39m");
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

    $raiz = realpath(basepath('..'));
    if ($raiz === false) {
        $check(false, '00 la raíz del repositorio existe');
        return $balance();
    }
    $base = "{$raiz}/files/dev/scss-census-baseline.json";
    $censo = "{$raiz}/files/dev/scss-census.json";
    //El sha1 no basta: el censo reescrito sale idéntico byte a byte. La fecha de modificación delata la escritura.
    $huellas = function () use ($base, $censo): array {
        clearstatcache();
        return array_map(fn (string $f): string => is_file($f) ? sha1_file($f) . '@' . filemtime($f) : '-', [$base, $censo]);
    };
    $antes = $huellas();
    $original = json_decode((string) @file_get_contents($base), true);
    if (!$check(is_array($original) && is_array($original['cifras'] ?? null) && is_int($original['cifras']['SOBRESCRITURA'] ?? null), '00 la línea base existe y trae sus cifras', $base)) {
        return $balance();
    }
    $correr = function (string $argumentos) use ($raiz): array {
        $salida = [];
        $codigo = 0;
        //RETORNO-IGNORADO: la salida entera llega por $salida; la última línea que devuelve exec() no aporta.
        exec('cd ' . escapeshellarg($raiz) . ' && bin/censo-scss ' . $argumentos . ' 2>&1', $salida, $codigo);
        $veredicto = '';
        foreach ($salida as $linea) {
            if (str_starts_with($linea, 'TRINQUETE')) {
                $veredicto = $linea;
            }
        }
        return [$codigo, $veredicto];
    };
    //Lanza varias medidas a la vez, con un tope de concurrentes. Cada salida va a su archivo, no a una tubería: con varias
    //tuberías leídas en serie, una que se llena bloquea a su proceso. Devuelve [código, veredicto, salida entera] por clave.
    $correrALaVez = function (array $trabajos, int $tope) use ($raiz, &$temporal): array {
        $resultados = [];
        $pendientes = [];
        foreach ($trabajos as $clave => $argumentos) {
            if ($argumentos === null) {
                $resultados[$clave] = [-1, 'sin copia de la línea base: no se midió', ''];
            } else {
                $pendientes[$clave] = $argumentos;
            }
        }
        $vivos = [];
        while ($pendientes !== [] || $vivos !== []) {
            while ($pendientes !== [] && count($vivos) < $tope) {
                $clave = array_key_first($pendientes);
                $argumentos = $pendientes[$clave];
                unset($pendientes[$clave]);
                $salidaArchivo = "{$temporal}/salida-{$clave}.txt";
                $proceso = proc_open('cd ' . escapeshellarg($raiz) . ' && exec bin/censo-scss ' . $argumentos . ' 2>&1', [0 => ['file', '/dev/null', 'r'], 1 => ['file', $salidaArchivo, 'w']], $tuberias);
                if ($proceso === false) {
                    $resultados[$clave] = [-1, 'proc_open falló: no se midió', ''];
                    continue;
                }
                $vivos[$clave] = [$proceso, $salidaArchivo];
            }
            foreach ($vivos as $clave => [$proceso, $salidaArchivo]) {
                $estado = proc_get_status($proceso);
                if ($estado['running']) {
                    continue;
                }
                //El código de salida solo lo da la PRIMERA consulta que ve el proceso terminado; proc_close() daría -1.
                $codigo = $estado['exitcode'];
                //RETORNO-IGNORADO: el código ya salió de proc_get_status(); aquí solo se libera el proceso.
                proc_close($proceso);
                $salida = (string) @file_get_contents($salidaArchivo);
                //RETORNO-IGNORADO: limpieza de la salida temporal; el finally comprueba que el temporal queda vacío.
                @unlink($salidaArchivo);
                $veredicto = '';
                foreach (explode("\n", $salida) as $linea) {
                    if (str_starts_with($linea, 'TRINQUETE')) {
                        $veredicto = $linea;
                    }
                }
                $resultados[$clave] = [$codigo, $veredicto, $salida];
                unset($vivos[$clave]);
            }
            if ($vivos !== []) {
                usleep(100000);
            }
        }
        return $resultados;
    };
    $temporal = sprintf('%s/censo-scss-prueba-%s', sys_get_temp_dir(), bin2hex(random_bytes(6)));
    $copia = "{$temporal}/scss-census-baseline.json";
    $escribirCopia = function (array $cifras) use ($original, $copia): bool {
        $datos = $original;
        $datos['cifras'] = $cifras;
        $json = (string) json_encode($datos, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE);
        return file_put_contents($copia, $json) === strlen($json);
    };
    //Un sitio importado (src/app/view/<sitio>/pcs.json según git) deja sus estáticos fuera: una parcial suya no suma líneas.
    //En el repositorio real (el censo mide su universo entero contra la línea base): nombre propio de la corrida y se borra en finally.
    $sitio = 'zz-prueba-censo-scss-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $vistaSitio = "{$raiz}/src/app/view/{$sitio}";
    $estaticosSitio = "{$raiz}/src/statics/{$sitio}";
    $parcialSitio = "{$estaticosSitio}/_zz.scss";

    //Las copias propias de cada medida a la vez: el finally las borra aunque algo lance a mitad.
    $copias = [];
    //Solo por nombre, y rmdir: lo que no puso esta prueba se queda, y la carpeta con ello.
    $retirarSitio = function (string $vista, string $estaticos): bool {
        $bien = true;
        foreach (["{$estaticos}/_zz.scss", "{$vista}/pcs.json"] as $archivo) {
            if (is_file($archivo) && !is_link($archivo)) {
                $bien = @unlink($archivo) && $bien;
            }
        }
        foreach ([$estaticos, $vista] as $directorio) {
            if (is_dir($directorio) && !is_link($directorio)) {
                $bien = @rmdir($directorio) && $bien;
            }
        }
        return $bien;
    };
    //Lo que dejó una corrida que mataron: con el nombre exacto y de un proceso que ya no existe. Uno vivo es otra suite a la vez.
    $retirarMuertos = function (string $src) use ($retirarSitio): array {
        $retirados = [];
        foreach (['app/view', 'statics'] as $carpeta) {
            foreach (is_dir("{$src}/{$carpeta}") ? (scandir("{$src}/{$carpeta}") ?: []) : [] as $nombre) {
                if (preg_match('/^zz-prueba-censo-scss-([1-9][0-9]*)-[0-9a-f]{6}$/D', $nombre, $partes) !== 1 || isset($retirados[$nombre])) {
                    continue;
                }
                //Sin la extensión posix no se sabe si vive: no se toca. EPERM (1) es que existe y es de otro usuario.
                $muerto = function_exists('posix_kill') && !posix_kill((int) $partes[1], 0) && posix_get_last_error() === 3;
                if ($muerto) {
                    $retirados[$nombre] = $retirarSitio("{$src}/app/view/{$nombre}", "{$src}/statics/{$nombre}");
                }
            }
        }
        return $retirados;
    };
    $limpiar = function () use ($temporal, $copia, &$copias, $retirarSitio, $vistaSitio, $estaticosSitio): bool {
        clearstatcache();
        //Primero lo que está en src/: si el temporal se resiste, eso ya no queda.
        $limpio = $retirarSitio($vistaSitio, $estaticosSitio);
        foreach ([$copia, "{$temporal}/prueba.scss", ...$copias, ...(glob("{$temporal}/salida-*.txt") ?: [])] as $archivo) {
            if (is_file($archivo)) {
                $limpio = unlink($archivo) && $limpio;
            }
        }
        if (is_dir($temporal)) {
            $limpio = @rmdir($temporal) && $limpio;
        }
        return $limpio;
    };
    //Cortada con Ctrl+C, un tope de tiempo o un error fatal, el finally no corre: la salida del proceso, sí.
    register_shutdown_function($limpiar);
    $senales = function_exists('pcntl_signal') ? [\SIGINT, \SIGTERM, \SIGHUP] : [];
    $asincronas = $senales !== [] && pcntl_async_signals(true);
    foreach ($senales as $senal) {
        //RETORNO-IGNORADO: sin manejador, el corte lo recoge la corrida siguiente.
        pcntl_signal($senal, function (int $recibida): void {
            exit(128 + $recibida);
        });
    }

    try {
        foreach ($retirarMuertos("{$raiz}/src") as $nombre => $bien) {
            echoTerminal("   Resto de una corrida cortada: {$nombre}, " . ($bien ? 'retirado' : 'NO se pudo retirar entero: míralo a mano'));
        }
        $check(mkdir($temporal, 0700), '00 el temporal propio se pudo crear', $temporal);
        //La primera compila (gulp sass-all): las demás miden el mismo CSS.
        [$codigo, $veredicto] = $correr('--trinquete');
        //Solo «igual» pasa: una bajada sin rehacer la línea base también rompe (se rehace en el commit que baja).
        $igual = fn (int $codigo, string $veredicto): bool => $codigo === 0 && str_contains($veredicto, 'igual que la línea base');
        $check($igual($codigo, $veredicto), 'a1 con la línea base de verdad, igual', "rc {$codigo} · {$veredicto}");

        //A la vez solo las que no escriben (--trinquete vuelve antes de escribir), cada una con su copia, y NUNCA más de 4 (OOM
        //del 19). k1/k2 mutan src/: van después, en serie, o la parcial del sitio entraría en el universo de estas.
        $trabajos = [];
        $copiaDe = function (string $clave, array $cifras) use ($escribirCopia, $copia, $temporal, &$copias): ?string {
            $propia = "{$temporal}/base-{$clave}.json";
            $copias[] = $propia;
            if (!$escribirCopia($cifras) || !rename($copia, $propia)) {
                return null;
            }
            return $propia;
        };
        $trabajos['b1'] = $copiaDe('b1', $original['cifras']);
        $check($trabajos['b1'] !== null, 'b0 una copia idéntica de la línea base');

        //DISCRIMINANTE: una cifra de la línea base por debajo de lo medido es «el censo crece».
        $menor = $original['cifras'];
        $menor['SOBRESCRITURA']--;
        $trabajos['c1'] = $copiaDe('c1', $menor);
        $check($trabajos['c1'] !== null, 'c0 una copia con SOBRESCRITURA una por debajo');

        $mayor = $original['cifras'];
        $mayor['lines_total']++;
        $trabajos['d1'] = $copiaDe('d1', $mayor);
        $check($trabajos['d1'] !== null, 'd0 una copia con lines_total una por encima');

        //El CSS compilado vivo (JNY): las reglas distintas que llegan al navegador, también las marcadas.
        $distintasMenor = $original['cifras'];
        $distintasMenor['rules_distinct']--;
        $trabajos['j1'] = $copiaDe('j1', $distintasMenor);
        $check($trabajos['j1'] !== null, 'j0 una copia con rules_distinct una por debajo');

        //El total con lo marcado (A5): meter CSS en un bloque en desuso lo sube aunque lines_total no se mueva.
        $totalMenor = $original['cifras'];
        $totalMenor['lines_con_desuso']--;
        $trabajos['i1'] = $copiaDe('i1', $totalMenor);
        $check($trabajos['i1'] !== null, 'i0 una copia con lines_con_desuso una por debajo');

        $reglasMenor = $original['cifras'];
        $reglasMenor['dead_rules_con_desuso']--;
        $trabajos['i3'] = $copiaDe('i3', $reglasMenor);
        $check($trabajos['i3'] !== null, 'i2 una copia con dead_rules_con_desuso una por debajo');

        $incompleta = $original['cifras'];
        unset($incompleta['dead_rules']);
        $trabajos['e1'] = $copiaDe('e1', $incompleta);
        $check($trabajos['e1'] !== null, 'e0 una copia sin dead_rules');

        //Contra una copia con todas las cifras muy por encima: la salida de «baja» las nombra todas, también lines_total,
        //se mueva o no contra la línea base de verdad.
        $techo = array_map(fn ($cifra): int => 999999999, $original['cifras']);
        $trabajos['h00'] = $copiaDe('h00', $techo);
        $check($trabajos['h00'] !== null, 'h00 una copia con todas las cifras muy por encima');

        //El universo de h1 se cuenta en el MISMO estado del árbol en que mide h00: antes de que k0 cree el sitio de prueba.
        $todas = [];
        //RETORNO-IGNORADO: la lista llega por $todas.
        exec('cd ' . escapeshellarg($raiz) . " && git --no-optional-locks ls-files --cached --others --exclude-standard -- '*.scss'", $todas);
        $manifiestos = [];
        //RETORNO-IGNORADO: la lista llega por $manifiestos; los estáticos de un sitio importado tampoco son del universo (bin/censo-scss).
        exec('cd ' . escapeshellarg($raiz) . " && git --no-optional-locks ls-files --cached --others --exclude-standard -- 'src/app/view/*/pcs.json'", $manifiestos);
        $fuera = ['files/design/'];
        foreach ($manifiestos as $manifiesto) {
            $tramos = explode('/', $manifiesto);
            if (count($tramos) === 5) {
                $fuera[] = "src/statics/{$tramos[3]}/";
            }
        }
        $lineasUniverso = 0;
        foreach (array_filter($todas, fn (string $archivo): bool => array_filter($fuera, fn (string $f): bool => str_starts_with($archivo, $f)) === []) as $archivo) {
            //Como Python al iterar el archivo: cada salto, más la última línea si no acaba en salto.
            $contenido = (string) file_get_contents("{$raiz}/{$archivo}");
            $lineasUniverso += substr_count($contenido, "\n") + ($contenido !== '' && !str_ends_with($contenido, "\n") ? 1 : 0);
        }

        $resultados = $correrALaVez(array_map(fn (?string $c): ?string => $c === null ? null : '--sin-compilar --trinquete --base=' . escapeshellarg($c), $trabajos), 4);

        [$codigo, $veredicto] = $resultados['b1'];
        $check($igual($codigo, $veredicto), 'b1 contra la copia idéntica, igual', "rc {$codigo} · {$veredicto}");

        [$codigo, $veredicto] = $resultados['c1'];
        $check($codigo === 1 && str_contains($veredicto, 'TRINQUETE ROTO') && str_contains($veredicto, 'SOBRESCRITURA'), 'c1 DISCRIMINANTE: el censo crece sobre la copia, sale con 1 y nombra la cifra', "rc {$codigo} · {$veredicto}");

        [$codigo, $veredicto] = $resultados['d1'];
        $check($codigo === 1 && str_contains($veredicto, 'TRINQUETE ROTO') && str_contains($veredicto, 'baja sin rehacer la línea base') && str_contains($veredicto, 'lines_total'), 'd1 DISCRIMINANTE: si el censo baja sin rehacer la línea base, sale con 1 y nombra la cifra', "rc {$codigo} · {$veredicto}");

        [$codigo, $veredicto] = $resultados['j1'];
        $check($codigo === 1 && str_contains($veredicto, 'rules_distinct'), 'j1 DISCRIMINANTE: las reglas distintas del CSS compilado también son trinquete', "rc {$codigo} · {$veredicto}");

        [$codigo, $veredicto] = $resultados['i1'];
        $check($codigo === 1 && str_contains($veredicto, 'lines_con_desuso'), 'i1 DISCRIMINANTE: el total con lo marcado también es trinquete', "rc {$codigo} · {$veredicto}");

        [$codigo, $veredicto] = $resultados['i3'];
        $check($codigo === 1 && str_contains($veredicto, 'dead_rules_con_desuso'), 'i3 DISCRIMINANTE: el total de reglas que no pueden casar también es trinquete', "rc {$codigo} · {$veredicto}");

        [$codigo, $veredicto] = $resultados['e1'];
        $check($codigo === 1 && str_contains($veredicto, 'SIN LÍNEA BASE NO HAY TRINQUETE'), 'e1 sin una cifra en la línea base no hay trinquete: sale con 1', "rc {$codigo} · {$veredicto}");

        $texto = $resultados['h00'][2];
        $enDesuso = preg_match('/en desuso \(fuera del trinquete\): (\d+) reglas \((\d+) que no pueden casar\), (\d+) líneas/u', $texto, $d) === 1 ? [(int) $d[1], (int) $d[2], (int) $d[3]] : null;
        $lineasTrinquete = preg_match('/lines_total \d+ → (\d+)/u', $texto, $l) === 1 ? (int) $l[1] : null;
        $check($enDesuso !== null && $enDesuso[2] > 0 && $enDesuso[0] > 0, 'h0 imprime lo que queda en desuso, aparte', mb_substr($texto, -300));
        $check($enDesuso !== null && $lineasTrinquete !== null && $lineasTrinquete + $enDesuso[2] === $lineasUniverso, 'h1 DISCRIMINANTE: lines_total del trinquete + las en desuso = las de todo el universo (lo marcado no cuenta)', "trinquete {$lineasTrinquete} + en desuso " . ($enDesuso[2] ?? '?') . " · universo {$lineasUniverso}");

        $scssSitio = ".zz-sitio {\n    color: red;\n}\n";
        $bancoSitio = mkdir($vistaSitio, 0775, true) && mkdir($estaticosSitio, 0775, true) && file_put_contents("{$vistaSitio}/pcs.json", "{}\n") !== false
            && file_put_contents($parcialSitio, $scssSitio) === strlen($scssSitio);
        $check($bancoSitio, 'k0 un sitio importado (pcs.json sin preparar) con una parcial .scss en src/statics/<sitio>/');
        [$codigo, $veredicto] = $correr('--sin-compilar --trinquete');
        $check($bancoSitio && $igual($codigo, $veredicto), 'k1 los estáticos de un sitio importado no entran en el universo: igual que la línea base', "rc {$codigo} · {$veredicto}");
        $sinManifiesto = $bancoSitio && unlink("{$vistaSitio}/pcs.json");
        [$codigo, $veredicto] = $correr('--sin-compilar --trinquete');
        //Exacto: h1 ya no ve un .scss sin seguimiento (se mide antes de k0), así que la cuenta de uno la vigila aquí.
        $subeLineas = preg_match('/lines_total (\d+) → (\d+)/u', $veredicto, $k2) === 1 ? (int) $k2[2] - (int) $k2[1] : null;
        $check($sinManifiesto && $codigo === 1 && $subeLineas === substr_count($scssSitio, "\n"), 'k2 CANARIO: sin pcs.json la misma parcial sí cuenta y lines_total sube exactamente sus líneas', "rc {$codigo} · sube " . var_export($subeLineas, true) . " · {$veredicto}");

        //Lo marcado @en-desuso: la marca, los comentarios que la siguen y el bloque de debajo, con lo anidado; nada más.
        $prueba = "{$temporal}/prueba.scss";
        $scssPrueba = ".viva {\n    color: red;\n}\n// @en-desuso 11.0.0: prueba\n.vieja {\n    .hija {\n        color: blue;\n    }\n}\n.otra {\n    color: green;\n}\n";
        $check(file_put_contents($prueba, $scssPrueba) === strlen($scssPrueba), 'g0 un .scss con una regla marcada entre dos sin marcar');
        $salida = [];
        //RETORNO-IGNORADO: la salida llega por $salida.
        exec('cd ' . escapeshellarg($raiz) . ' && bin/censo-scss --en-desuso=' . escapeshellarg($prueba) . ' 2>&1', $salida);
        $marcadas = json_decode((string) end($salida), true);
        $check($marcadas === [4, 5, 6, 7, 8, 9], 'g1 marca la línea de la marca y su bloque entero (4-9), y no .viva ni .otra', json_encode($marcadas) ?: '');
        //Las formas que cortaban el bloque o se tragaban lo de después (revisión de JNW): cada una, su .scss y lo esperado.
        $casos = [
            'g2 una interpolación #{} en el selector no corta el bloque' => ["// @en-desuso\n.#{\$x}.button,\na.#{\$x}.button {\n    color: red;\n    .h { x: 1; }\n}\n.viva { c: 1; }\n", [1, 2, 3, 4, 5, 6]],
            'g3 un url(//…) no se come el cierre ni lo de después' => ["// @en-desuso\n.a { background: url(//cdn/x.png); }\n.viva { c: 1; }\n.otra { c: 2; }\n", [1, 2]],
            'g4 una llave dentro de una cadena no cuenta' => ["// @en-desuso\n.a {\n    content: '}';\n    b: 1;\n}\n.viva { c: 1; }\n", [1, 2, 3, 4, 5]],
            'g5 una marca dentro de un docblock no marca la regla de debajo' => ["/*\n * @en-desuso\n */\n.viva { c: 1; }\n", []],
            'g6 una marca justo antes del cierre de su padre no se come lo de fuera' => [".p {\n    // @en-desuso\n}\n.siguiente { c: 1; }\n", [2]],
            'g7 un selector * tras la marca es código, no comentario' => ["// @en-desuso\n* {\n    box-sizing: border-box;\n}\n.viva { c: 1; }\n", [1, 2, 3, 4]],
            'g8 una marca al final del archivo no inventa líneas' => [".x { c: 1; }\n// @en-desuso\n\n", [2, 3]],
        ];
        foreach ($casos as $nombre => [$contenido, $esperado]) {
            $escrito = file_put_contents($prueba, $contenido) === strlen($contenido);
            $salida = [];
            //RETORNO-IGNORADO: la salida llega por $salida.
            exec('cd ' . escapeshellarg($raiz) . ' && bin/censo-scss --en-desuso=' . escapeshellarg($prueba) . ' 2>&1', $salida);
            $obtenido = json_decode((string) end($salida), true);
            $check($escrito && $obtenido === $esperado, $nombre, json_encode($obtenido) ?: '');
        }

        //Lo que deja una corrida muerta, en un árbol de mentira: el número de un proceso que ya acabó, y el de este, que vive.
        $acabado = proc_open(['true'], [], $sinTuberias);
        $pidMuerto = is_resource($acabado) ? (int) proc_get_status($acabado)['pid'] : 0;
        if (is_resource($acabado)) {
            //RETORNO-IGNORADO: solo se espera a que acabe.
            proc_close($acabado);
        }
        $arbol = "{$temporal}/arbol";
        [$muerto, $aMedias, $ajeno, $vivo, $parecido] = ["zz-prueba-censo-scss-{$pidMuerto}-aaaaaa", "zz-prueba-censo-scss-{$pidMuerto}-bbbbbb", "zz-prueba-censo-scss-{$pidMuerto}-cccccc", 'zz-prueba-censo-scss-' . getmypid() . '-dddddd', "zz-prueba-censo-scss-{$pidMuerto}-eeeeee-x"];
        $puestas = ["app/view/{$muerto}", "statics/{$muerto}", "app/view/{$aMedias}", "statics/{$ajeno}", "app/view/{$vivo}", "statics/{$vivo}", "app/view/{$parecido}", 'app/view/zz-otra'];
        $archivos = ["app/view/{$muerto}/pcs.json", "statics/{$muerto}/_zz.scss", "statics/{$ajeno}/_zz.scss", "statics/{$ajeno}/mio.txt", "app/view/{$vivo}/pcs.json", "statics/{$vivo}/_zz.scss", "app/view/{$parecido}/pcs.json"];
        $puesto = $pidMuerto > 0;
        foreach ($puestas as $carpeta) {
            $puesto = mkdir("{$arbol}/{$carpeta}", 0700, true) && $puesto;
        }
        foreach ($archivos as $archivo) {
            $puesto = file_put_contents("{$arbol}/{$archivo}", "zz\n") === 3 && $puesto;
        }
        $retirados = $retirarMuertos($arbol);
        clearstatcache();
        $quedan = array_values(array_filter([...$puestas, ...$archivos], fn (string $ruta): bool => file_exists("{$arbol}/{$ruta}")));
        $esperados = ["statics/{$ajeno}", "app/view/{$vivo}", "statics/{$vivo}", "app/view/{$parecido}", 'app/view/zz-otra', "statics/{$ajeno}/mio.txt", "app/view/{$vivo}/pcs.json", "statics/{$vivo}/_zz.scss", "app/view/{$parecido}/pcs.json"];
        $check($puesto && $retirados == [$muerto => true, $aMedias => true, $ajeno => false] && $quedan === $esperados, 'm1 retira lo de una corrida muerta, también a medias; no lo de una viva, ni otro nombre, ni un archivo que no puso', json_encode([$retirados, $quedan], \JSON_UNESCAPED_SLASHES) ?: '');
        $recogido = true;
        foreach (array_reverse([...$puestas, ...$archivos]) as $ruta) {
            $entera = "{$arbol}/{$ruta}";
            $recogido = (is_file($entera) ? unlink($entera) : (!is_dir($entera) || rmdir($entera))) && $recogido;
        }
        foreach (['app/view', 'app', 'statics', ''] as $carpeta) {
            $recogido = rmdir(rtrim("{$arbol}/{$carpeta}", '/')) && $recogido;
        }
        $check($recogido, 'm2 el árbol de mentira se borró');

    } finally {
        $limpio = $limpiar();
        foreach ($senales as $senal) {
            //RETORNO-IGNORADO: la suite ya limpió.
            pcntl_signal($senal, \SIG_DFL);
        }
        if ($senales !== []) {
            //RETORNO-IGNORADO: el valor de antes ya se guardó al ponerlo.
            pcntl_async_signals($asincronas);
        }
    }
    $check($huellas() === $antes, 'z1 ni la línea base ni el censo versionados cambiaron (sha1 y fecha): --trinquete no escribe');
    [$codigo, $veredicto] = $correr('--sin-compilar --trinquete --guardar-base');
    $check($codigo === 2 && $huellas() === $antes, 'z3 --guardar-base con --trinquete se rechaza y no escribe nada', "rc {$codigo}");
    clearstatcache();
    $check($limpio && !is_dir($temporal) && !file_exists($vistaSitio) && !file_exists($estaticosSitio), 'z2 el temporal propio y el sitio de prueba se borraron');

    return $balance();

})->setDescription('bin/censo-scss --trinquete: falla si una cifra del censo de SCSS sube sobre la línea base o baja sin rehacerla, y no escribe nada')->setEffects([CliActions::EFFECT_FILES])->register();
