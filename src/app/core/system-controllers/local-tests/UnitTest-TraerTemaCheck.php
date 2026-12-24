<?php

//bin/traer-tema --check (H258): decide por lo que registra ORIGEN.json, no por el árbol vivo del tema, que solo avisa.
//Sobre una copia de la carpeta del tema en un temporal propio, que se retira al terminar.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/traer-tema-check', function ($args) {

    echoTerminal("\e[33m[TEST:TraerTemaCheck] traer-tema --check contra ORIGEN.json\e[39m");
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

    \Terminal\TestRun::dropGitEnvironment();
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $herramienta = "{$proyecto}/bin/traer-tema";
    $real = "{$proyecto}/src/statics/plugins/fomantic-piecesphp";
    if (!$check(is_file($herramienta) && is_file("{$real}/ORIGEN.json"), 'banco: la herramienta y la carpeta del tema con su ORIGEN.json')) {
        return $balance();
    }

    $temporal = rtrim(sys_get_temp_dir(), '/') . '/zz-traer-tema-' . bin2hex(random_bytes(4));
    //Copia la carpeta entera: la suite nunca toca la real.
    $copiar = function (string $desde, string $hasta) use (&$copiar): void {
        if (!mkdir($hasta, 0775, true)) {
            throw new \RuntimeException("No se pudo crear {$hasta}.");
        }
        foreach (scandir($desde) ?: [] as $nombre) {
            if ($nombre === '.' || $nombre === '..') {
                continue;
            }
            if (is_dir("{$desde}/{$nombre}")) {
                $copiar("{$desde}/{$nombre}", "{$hasta}/{$nombre}");
            } elseif (!copy("{$desde}/{$nombre}", "{$hasta}/{$nombre}")) {
                throw new \RuntimeException("No se pudo copiar {$nombre}.");
            }
        }
    };
    $borrar = function (string $ruta) use (&$borrar): void {
        if (is_dir($ruta) && !is_link($ruta)) {
            foreach (scandir($ruta) ?: [] as $nombre) {
                if ($nombre !== '.' && $nombre !== '..') {
                    $borrar("{$ruta}/{$nombre}");
                }
            }
            //RETORNO-IGNORADO: lo comprueba z1, que mira que no quede nada.
            rmdir($ruta);
        } elseif (file_exists($ruta)) {
            //RETORNO-IGNORADO: lo comprueba z1, que mira que no quede nada.
            unlink($ruta);
        }
    };
    $correr = function (array $entorno, string $opcion = ' --check') use ($herramienta): array {
        $prefijo = '';
        foreach ($entorno as $variable => $valor) {
            $prefijo .= $variable . '=' . escapeshellarg($valor) . ' ';
        }
        $salida = [];
        $codigo = 0;
        //RETORNO-IGNORADO: lo que se mira es $salida entera y $codigo.
        exec($prefijo . escapeshellarg($herramienta) . $opcion . ' 2>&1', $salida, $codigo);
        return ['codigo' => $codigo, 'texto' => implode("\n", $salida)];
    };

    try {
        $copiar($real, $temporal);
        $registro = json_decode((string) file_get_contents("{$temporal}/ORIGEN.json"), true);
        $copiado = is_array($registro) ? (string) ($registro['commit'] ?? '') : '';

        $r = $correr(['PCSPHP_TEMA_DESTINO' => $temporal, 'PCSPHP_TEMA_REPO' => "{$temporal}/zz-sin-origen"]);
        $check($r['codigo'] === 0 && str_contains($r['texto'], 'la carpeta es la que registra ORIGEN.json') && !str_contains($r['texto'], 'el origen está en'),
            't1 CANARIO: la copia intacta pasa, también sin el repositorio del tema', $r['texto']);

        //El repositorio del tema, el que la herramienta usa por omisión: sin copiar aquí la ruta.
        $repoTema = preg_match("/^REPO = os\\.environ\\.get\\('PCSPHP_TEMA_REPO', '([^']+)'\\)\$/m", (string) file_get_contents($herramienta), $hallada) === 1 ? $hallada[1] : '';
        $check($repoTema !== '', 't1b la herramienta dice su repositorio por omisión');
        $vivo = trim((string) shell_exec('git -C ' . escapeshellarg($repoTema) . ' --no-optional-locks rev-parse --short HEAD 2>/dev/null'));
        //El mismo criterio que bin/traer-tema para avisar del origen: archivos distintos por sha1, más lo que sobra o falta.
        //Un HEAD distinto que no recompiló dist-temas no trae nada distinto, y entonces no hay aviso.
        $distintos = function (string $copia) use ($repoTema): int {
            $origen = "{$repoTema}/dist-temas/piecesphp";
            $mapa = [];
            if (is_dir($origen)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($origen, \FilesystemIterator::SKIP_DOTS)) as $archivo) {
                    if (str_contains((string) $archivo->getFilename(), '.rtl.')) {
                        continue;
                    }
                    $mapa[substr((string) $archivo->getPathname(), strlen($origen) + 1)] = (string) $archivo->getPathname();
                }
            }
            $mapa['LICENSE.md'] = "{$repoTema}/LICENSE.md";
            $hay = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($copia, \FilesystemIterator::SKIP_DOTS)) as $archivo) {
                $relativa = substr((string) $archivo->getPathname(), strlen($copia) + 1);
                if ($relativa !== 'ORIGEN.json') {
                    $hay[$relativa] = true;
                }
            }
            $cuenta = 0;
            foreach ($mapa as $relativa => $absoluta) {
                if (!isset($hay[$relativa]) || !is_file($absoluta) || sha1_file($absoluta) !== sha1_file("{$copia}/{$relativa}")) {
                    $cuenta++;
                }
            }
            return $cuenta + count(array_diff_key($hay, $mapa));
        };
        $r = $correr(['PCSPHP_TEMA_DESTINO' => $temporal]);
        $diferencias = is_dir($repoTema) ? $distintos($temporal) : 0;
        $avisoOrigen = str_contains($r['texto'], "el origen está en {$vivo}") && str_contains($r['texto'], "lo copiado es {$copiado}");
        if ($diferencias > 0) {
            $check($r['codigo'] === 0 && $avisoOrigen, "t2 DISCRIMINANTE: con {$diferencias} archivo(s) distintos en el origen, solo avisa del origen y pasa", $r['texto']);
        } else {
            $check($r['codigo'] === 0 && !str_contains($r['texto'], 'el origen está en'), 't2 DISCRIMINANTE: sin archivos distintos en el origen (aunque su HEAD sea otro), pasa sin avisar del origen', $r['texto']);
        }

        $tocado = "{$temporal}/semantic.min.css";
        if (file_put_contents($tocado, "\n/* zz-cambio */", FILE_APPEND) === false) {
            throw new \RuntimeException('No se pudo cambiar la copia.');
        }
        $r = $correr(['PCSPHP_TEMA_DESTINO' => $temporal, 'PCSPHP_TEMA_REPO' => "{$temporal}/zz-sin-origen"]);
        $check($r['codigo'] === 1 && str_contains($r['texto'], 'NO coincide con ORIGEN.json'), 't3 DISCRIMINANTE: un archivo cambiado hace FALLAR la comprobación', $r['texto']);

        if (!unlink("{$temporal}/ORIGEN.json")) {
            throw new \RuntimeException('No se pudo quitar ORIGEN.json de la copia.');
        }
        $r = $correr(['PCSPHP_TEMA_DESTINO' => $temporal, 'PCSPHP_TEMA_REPO' => "{$temporal}/zz-sin-origen"]);
        $check($r['codigo'] === 1 && str_contains($r['texto'], 'NO se puede comprobar'), 't4 sin ORIGEN.json, falla en vez de dar por buena la carpeta', $r['texto']);

        //t5 (P440): traer desde un origen de prueba con dos archivos de derecha a izquierda; ninguno llega al destino.
        $origenRtl = "{$temporal}/zz-origen-rtl";
        $destinoRtl = "{$temporal}/zz-destino-rtl";
        $piezas = [
            'LICENSE.md' => 'zz-licencia',
            'dist-temas/piecesphp/semantic.min.css' => '/* zz-css */',
            'dist-temas/piecesphp/semantic.min.js' => '/* zz-js */',
            'dist-temas/piecesphp/x.rtl.css' => '/* zz-rtl */',
            'dist-temas/piecesphp/components/y.min.css' => '/* zz-componente */',
            'dist-temas/piecesphp/components/y.rtl.min.css' => '/* zz-componente-rtl */',
        ];
        foreach ($piezas as $relativa => $contenido) {
            $ruta = "{$origenRtl}/{$relativa}";
            if ((!is_dir(dirname($ruta)) && !mkdir(dirname($ruta), 0775, true)) || file_put_contents($ruta, $contenido) === false) {
                throw new \RuntimeException("No se pudo escribir {$relativa} en el origen de prueba.");
            }
        }
        $r = $correr(['PCSPHP_TEMA_DESTINO' => $destinoRtl, 'PCSPHP_TEMA_REPO' => $origenRtl], '');
        $registroRtl = is_file("{$destinoRtl}/ORIGEN.json") ? json_decode((string) file_get_contents("{$destinoRtl}/ORIGEN.json"), true) : null;
        $check(
            $r['codigo'] === 0
                && is_file("{$destinoRtl}/semantic.min.css") && is_file("{$destinoRtl}/components/y.min.css")
                && !file_exists("{$destinoRtl}/x.rtl.css") && !file_exists("{$destinoRtl}/components/y.rtl.min.css")
                && is_array($registroRtl) && ($registroRtl['excluidos_rtl'] ?? null) === 2 && ($registroRtl['archivos'] ?? null) === 4
                && str_contains($r['texto'], '2 excluido(s) por derecha a izquierda'),
            't5 DISCRIMINANTE: los *.rtl.* del origen no se traen y ORIGEN.json los cuenta en excluidos_rtl (2)',
            $r['texto']
        );
        //El mismo origen de prueba: --check compara con el mapa sin los *.rtl.*, sin depender del repositorio real del tema.
        $r = $correr(['PCSPHP_TEMA_DESTINO' => $destinoRtl, 'PCSPHP_TEMA_REPO' => $origenRtl]);
        $check($r['codigo'] === 0 && !str_contains($r['texto'], 'el origen está en'), 't5b --check sobre ese destino pasa sin avisar de archivos distintos en el origen', $r['texto']);

        //t6: el origen es un repositorio y se hereda el git de otro; ROOT y ORIGEN.json no pueden salir del heredado.
        $git = function (string $repositorio, string $argumentos): string {
            $salida = [];
            $codigo = 0;
            //RETORNO-IGNORADO: lo que se mira es $salida entera y $codigo.
            exec('git -c user.name=zz-suite -c user.email=zz-suite@example.invalid -C ' . escapeshellarg($repositorio) . " {$argumentos} 2>&1", $salida, $codigo);
            if ($codigo !== 0) {
                throw new \RuntimeException("git {$argumentos}: " . implode(' ', $salida));
            }
            return implode("\n", $salida);
        };
        $ajeno = "{$temporal}/zz-ajeno";
        if (!mkdir($ajeno, 0775) || file_put_contents("{$ajeno}/zz.txt", 'zz') === false) {
            throw new \RuntimeException('No se pudo crear el repositorio ajeno.');
        }
        foreach ([$origenRtl => '-- LICENSE.md dist-temas', $ajeno => '-- zz.txt'] as $repositorio => $rutas) {
            \Terminal\TestRun::createToyRepository($repositorio);
            $git($repositorio, "add {$rutas}");
            $git($repositorio, 'commit -q -m ' . basename($repositorio));
        }
        $foto = fn (): string => $git($ajeno, 'rev-parse HEAD') . $git($ajeno, 'for-each-ref') . $git($ajeno, 'ls-files -s') . sha1_file("{$ajeno}/.git/config") . sha1_file("{$ajeno}/.git/index") . implode(',', scandir($ajeno) ?: []);
        $antes = $foto();
        $heredado = ['PCSPHP_TEMA_REPO' => $origenRtl, 'GIT_DIR' => "{$ajeno}/.git", 'GIT_INDEX_FILE' => "{$ajeno}/.git/index"];
        $r = $correr(['PCSPHP_TEMA_DESTINO' => $destinoRtl] + $heredado, '');
        $registroRtl = json_decode((string) @file_get_contents("{$destinoRtl}/ORIGEN.json"), true);
        $suyo = $git($origenRtl, 'rev-parse --short HEAD');
        $check(
            $r['codigo'] === 0 && is_array($registroRtl) && ($registroRtl['commit'] ?? null) === $suyo && ($registroRtl['sin_commitear'] ?? null) === 0 && $suyo !== $git($ajeno, 'rev-parse --short HEAD'),
            't6 DISCRIMINANTE: con el GIT_DIR y el GIT_INDEX_FILE de otro repositorio, ORIGEN.json lleva el commit del tema',
            $r['texto']
        );
        //Sin PCSPHP_TEMA_DESTINO y con --check, que no escribe: la carpeta que mira es la de este repositorio, no la del ajeno.
        $r = $correr($heredado + ['GIT_WORK_TREE' => $ajeno]);
        $check($r['codigo'] === 0 && str_contains($r['texto'], "commit {$copiado},"), 't6b con el GIT_WORK_TREE de otro repositorio, la carpeta es la de este', $r['texto']);
        $check($foto() === $antes, 't6c el otro repositorio queda igual: HEAD, referencias, índice, configuración y carpeta');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        $borrar($temporal);
        $check(!file_exists($temporal), 'z1 no queda la copia temporal');
    }

    return $balance();

})->setDescription('bin/traer-tema --check (H258): pasa con la carpeta que registra ORIGEN.json aunque el tema haya avanzado (solo avisa), falla con un archivo cambiado o sin ORIGEN.json; con el GIT_DIR de otro repositorio, lee el del tema. Sobre una copia en un temporal propio, que retira.')->setEffects([CliActions::EFFECT_FILES])->register();
