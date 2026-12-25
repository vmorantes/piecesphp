<?php

//bin/clonar-proyecto: un destino que existe solo si es un git vacío (H698); la marca, la de su etiqueta en piecesphp-dist (H745).
//bin/entregar-al-cliente no entrega navegador, con-marca, guarda-add ni los .mcp.json (H738, H746).
//@areas nucleo

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/clonar-proyecto', function ($args) {

    echoTerminal("\e[33m[TEST:ClonarProyecto] bin/clonar-proyecto: destino nuevo o repositorio vacío, y nada más\e[39m");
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
    $raiz = realpath(basepath('..'));
    //Esta suite solo vive en el repositorio de desarrollo: el guion clona desde una etiqueta de este repositorio.
    if ($raiz === false || !is_file($raiz . '/bin/clonar-proyecto')) {
        //En la distribución el guion no viaja (bin/distribution-exclude.txt): la suite entera no aplica. Aquí, falta y falla.
        if (\Terminal\Distribution::isDistribution()) {
            echoTerminal("   \e[33m" . \Terminal\Distribution::notApplicableLine('clonar-proyecto', ['bin/clonar-proyecto']) . "\e[39m");
            echoTerminal("   \e[33m[OMITIDA]\e[39m toda la suite: prueba bin/clonar-proyecto, que solo vive en el repositorio de desarrollo");
            $balance();
            return ['success' => true, 'message' => '0/0'];
        }
        $check(false, '00 bin/clonar-proyecto existe', (string) $raiz);
        return $balance();
    }
    $correr = function (string $orden): array {
        $salida = [];
        $codigo = 0;
        //RETORNO-IGNORADO: la salida entera llega por $salida; la última línea que devuelve exec() no aporta.
        exec($orden . ' 2>&1', $salida, $codigo);
        return [$codigo, implode("\n", $salida)];
    };
    $git = fn (string $repo, string $argumentos): array => $correr('git -c user.name=zz-suite -c user.email=zz-suite@example.invalid -C ' . escapeshellarg($repo) . ' ' . $argumentos);
    //Una etiqueta fija y anterior al cambio de la marca (H745), si piecesphp-dist la tiene: con last-stable la prueba no cae.
    $dist = dirname($raiz) . '/piecesphp-dist';
    [$sinDesde] = $correr('git -C ' . escapeshellarg($dist) . ' rev-parse --verify -q refs/tags/v10.84.0');
    [$sinHasta] = $correr('git -C ' . escapeshellarg($dist) . ' rev-parse --verify -q refs/tags/v10.85.0');
    $conDist = $sinDesde === 0 && $sinHasta === 0;
    $etiqueta = $conDist ? ' --tag=v10.84.0 --dist=' . escapeshellarg($dist) : '';
    $clonar = fn (string $destino, string $entorno = '', string $nombre = ' --name=ZzSuite'): array => $correr($entorno . escapeshellarg($raiz . '/bin/clonar-proyecto') . ' ' . escapeshellarg($destino) . $nombre . $etiqueta);
    //La foto de una carpeta, .git incluido: ruta => tipo, permisos y contenido. Lo que no cambie aquí, no se tocó.
    $foto = function (string $carpeta): array {
        $foto = [];
        if (!is_dir($carpeta)) {
            return $foto;
        }
        $iterador = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($carpeta, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterador as $ruta => $info) {
            $relativa = substr((string) $ruta, strlen($carpeta) + 1);
            $foto[$relativa] = $info->isLink() ? 'enlace' : ($info->isDir() ? 'dir ' . decoct($info->getPerms() & 0777) : 'archivo ' . decoct($info->getPerms() & 0777) . ' ' . sha1_file((string) $ruta));
        }
        ksort($foto);
        return $foto;
    };
    $carpeta = function (string $ruta): void {
        if (!is_dir($ruta) && !mkdir($ruta, 0700, true)) {
            throw new \RuntimeException("no se pudo crear {$ruta}");
        }
    };
    $escribe = function (string $ruta, string $texto): void {
        if (file_put_contents($ruta, $texto) !== strlen($texto)) {
            throw new \RuntimeException("no se pudo escribir {$ruta}");
        }
    };
    $permisos = function (string $ruta, int $modo): void {
        if (!chmod($ruta, $modo)) {
            throw new \RuntimeException("no se pudieron cambiar los permisos de {$ruta}");
        }
    };
    $restos = fn (string $padre, string $nombre): array => array_values(array_filter(scandir($padre) ?: [], fn (string $n): bool => str_starts_with($n, ".{$nombre}.")));

    $temporal = sys_get_temp_dir() . '/zz-suite-clonar-proyecto-' . getmypid() . '-' . bin2hex(random_bytes(3));
    if (!mkdir($temporal, 0700)) {
        $check(false, '00 la carpeta temporal se crea', $temporal);
        return $balance();
    }
    $bloqueada = null;
    try {
        //Los dos clones buenos corren como desde un gancho de otro repositorio (de juguete), que no puede cambiar en nada.
        $ajeno = "{$temporal}/ajeno";
        $carpeta($ajeno);
        \Terminal\TestRun::createToyRepository($ajeno);
        $escribe("{$ajeno}/zz-ajeno.txt", "zz-suite: .claude\n");
        $git($ajeno, 'add zz-ajeno.txt');
        $git($ajeno, 'commit -q -m zz-ajeno');
        $git($ajeno, 'tag zz-ajeno');
        $conIndice = 'GIT_INDEX_FILE=' . escapeshellarg("{$ajeno}/.git/index") . ' ';
        $conGancho = 'GIT_DIR=' . escapeshellarg("{$ajeno}/.git") . ' ' . $conIndice;
        $ajenoAntes = $foto($ajeno);

        echoTerminal('[1] Un destino que no existe: como siempre, también con el GIT_INDEX_FILE de otro repositorio');
        //Solo el índice: con el GIT_DIR ajeno el guion se para al no ver la etiqueta, y no se vería dónde prepara el clon.
        [$codigo, $salida] = $clonar("{$temporal}/nuevo", $conIndice);
        [, $preparados] = $git("{$temporal}/nuevo", '--no-optional-locks ls-files');
        $cuantos = count(array_filter(explode("\n", $preparados)));
        $check($codigo === 0 && str_contains($salida, "Clon:        {$temporal}/nuevo (rama master, sin commits") && !str_contains($salida, 'Apartado:') && $cuantos > 1000, "1a clona, con {$cuantos} archivos preparados y sin apartar nada", $codigo !== 0 ? $salida : '');
        //El nombre de la cookie, el que PHP va a usar: el de --name, no el de la carpeta. El de la carpeta se ve en 1e.
        $cookie = fn (string $clon): string => preg_match("/^\\\$config\['session_token_name'\] = '([^']*)';/m", (string) @file_get_contents("{$clon}/src/app/config/config.php"), $m) === 1 ? $m[1] : '';
        $check($cookie("{$temporal}/nuevo") === 'Pcs_ZzSuite' && str_contains((string) @file_get_contents("{$temporal}/nuevo/DIFERENCIAS.md"), 'Pcs_ZzSuite'), '1d con --name, la cookie de sesión sale de él, en la configuración y en DIFERENCIAS.md', $cookie("{$temporal}/nuevo"));
        [$codigo, $salidaSinNombre] = $clonar("{$temporal}/zz-sin.nombre", $conIndice, '');
        $check($codigo === 0 && $cookie("{$temporal}/zz-sin.nombre") === 'Pcs_zz_sin_nombre', '1e sin --name, sale de la carpeta', $codigo === 0 ? $cookie("{$temporal}/zz-sin.nombre") : $salidaSinNombre);
        $check($restos($temporal, 'nuevo') === [], '1b no deja montaje ni nada a su lado');
        $check(isset($ajenoAntes['.git/index']) && $foto($ajeno) === $ajenoAntes, '1c el repositorio de ese índice queda igual, byte a byte: HEAD, ramas, etiquetas, índice y configuración');

        echoTerminal('[2] Un repositorio vacío con su PARTIDA.md: pasa');
        $vacio = "{$temporal}/vacio";
        $carpeta("{$vacio}/notas");
        $escribe("{$vacio}/PARTIDA.md", "# Partida\n\nzz-suite: lo que había antes del clon.\n");
        $escribe("{$vacio}/notas/zz-uno.txt", "zz-suite\n");
        $carpeta("{$vacio}/src");
        $escribe("{$vacio}/src/zz-propio.txt", "zz-suite\n");
        $git($vacio, 'init -q -b master');
        $partida = sha1_file("{$vacio}/PARTIDA.md");
        [$codigo, $salida] = $clonar($vacio, $conGancho);
        $apartados = array_values(array_filter($restos($temporal, 'vacio'), fn (string $n): bool => str_contains($n, '.git-anterior.')));
        [, $estado] = $git($vacio, '--no-optional-locks status --porcelain --untracked-files=all -- PARTIDA.md notas src/zz-propio.txt');
        [, $preparadosVacio] = $git($vacio, '--no-optional-locks ls-files');
        [$conHead] = $git($vacio, 'rev-parse --verify -q HEAD');
        $check($codigo === 0 && str_contains($salida, "Clon:        {$vacio} (rama master, sin commits"), '2a clona dentro del repositorio vacío', $codigo !== 0 ? $salida : '');
        $check(sha1_file("{$vacio}/PARTIDA.md") === $partida && is_file("{$vacio}/notas/zz-uno.txt"), '2b PARTIDA.md y notas/ se quedan, byte a byte');
        $lineas = preg_split('/\R/', trim($estado)) ?: [];
        sort($lineas);
        $check($lineas === ['?? PARTIDA.md', '?? notas/zz-uno.txt', '?? src/zz-propio.txt'] && is_file("{$vacio}/src/app/config/config.php"), '2c lo que ya estaba queda SIN preparar, también dentro de una carpeta que el clon comparte (src/)', $estado);
        $check(count(array_filter(explode("\n", $preparadosVacio))) === $cuantos && $conHead !== 0, "2d el índice es el del clon ({$cuantos} archivos) y no hay commit");
        $check(count($apartados) === 1 && is_file("{$temporal}/{$apartados[0]}/HEAD") && str_contains($salida, "Apartado:    el .git vacío que tenía el destino está en {$temporal}/{$apartados[0]}"), '2e el .git anterior se aparta junto al destino (no se borra) y se dice dónde', implode(', ', $apartados));
        $nombrados = preg_match('/^Quedan sin preparar: (.*); no van en el commit único\.$/m', $salida, $m) === 1 ? explode(', ', $m[1]) : [];
        sort($nombrados);
        $check($nombrados === ['PARTIDA.md', 'notas/zz-uno.txt', 'src/zz-propio.txt'], '2f el guion nombra lo que queda sin preparar', $salida);
        $check(str_contains($salida, 'git -C ' . escapeshellarg($vacio) . ' config core.hooksPath') || str_contains($salida, "git -C {$vacio} config core.hooksPath"), '2g imprime las mismas órdenes del final');

        $check($foto($ajeno) === $ajenoAntes, '2h corrió con el GIT_DIR y el GIT_INDEX_FILE de otro repositorio, que queda igual, byte a byte');

        echoTerminal('[3] Lo que no es un repositorio vacío: falla sin tocar nada');
        $casos = [];
        $conCommit = "{$temporal}/con-commit";
        $carpeta($conCommit);
        $git($conCommit, 'init -q -b master');
        $escribe("{$conCommit}/zz.txt", "zz-suite\n");
        $git($conCommit, 'add zz.txt');
        $git($conCommit, 'commit -q -m zz-suite');
        $casos['con-commit'] = [$conCommit, 'tiene commits'];
        $choca = "{$temporal}/choca";
        $carpeta($choca);
        $git($choca, 'init -q -b master');
        $escribe("{$choca}/AGENTS.md", "zz-suite\n");
        $casos['choca'] = [$choca, '«AGENTS.md» choca con un archivo del clon'];
        $sinGit = "{$temporal}/sin-git";
        $carpeta($sinGit);
        $escribe("{$sinGit}/PARTIDA.md", "zz-suite\n");
        $casos['sin-git'] = [$sinGit, 'no tiene un .git propio'];
        $indice = "{$temporal}/indice";
        $carpeta($indice);
        $git($indice, 'init -q -b master');
        $escribe("{$indice}/zz.txt", "zz-suite\n");
        $git($indice, 'add zz.txt');
        $casos['indice'] = [$indice, 'tiene archivos preparados en el índice'];
        $referencias = "{$temporal}/referencias";
        $carpeta($referencias);
        $git($referencias, 'init -q -b master');
        $escribe("{$referencias}/zz.txt", "zz-suite\n");
        [, $objeto] = $git($referencias, 'hash-object -w zz.txt');
        $git($referencias, 'update-ref refs/tags/zz ' . escapeshellarg(trim($objeto)));
        $casos['referencias'] = [$referencias, 'tiene referencias'];
        $padre = "{$temporal}/padre";
        $carpeta("{$padre}/hija/.git");
        $git($padre, 'init -q -b master');
        $casos['hija'] = ["{$padre}/hija", 'no es la raíz de su repositorio'];
        $gitArchivo = "{$temporal}/git-archivo";
        $carpeta($gitArchivo);
        $escribe("{$gitArchivo}/.git", "gitdir: /tmp/zz-no-existe\n");
        $casos['git-archivo'] = [$gitArchivo, 'no tiene un .git propio'];
        foreach ($casos as $nombre => [$destino, $motivo]) {
            $antes = $foto($destino);
            [$codigo, $salida] = $clonar($destino);
            $check($codigo !== 0 && str_contains($salida, $motivo) && $foto($destino) === $antes && $restos($temporal, $nombre) === [], "3-{$nombre} falla diciendo «{$motivo}», el destino queda igual y no deja nada al lado", $codigo === 0 ? 'clonó' : $salida);
        }

        $punto = "{$temporal}/punto";
        $carpeta($punto);
        $git($punto, 'init -q -b master');
        $antes = $foto($punto);
        [$codigo, $salida] = $correr('cd ' . escapeshellarg($punto) . ' && ' . escapeshellarg($raiz . '/bin/clonar-proyecto') . ' . --name=ZzSuite');
        $check($codigo !== 0 && str_contains($salida, 'no «.» ni «..»') && $foto($punto) === $antes, '3-punto «.» como destino falla: el montaje y el .git apartado quedarían dentro', $codigo === 0 ? 'clonó' : $salida);
        $root = function_exists('posix_geteuid') && posix_geteuid() === 0;
        if ($root) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 3-ilegible y 4a: como root los permisos no frenan nada.");
        } else {
            $ilegible = "{$temporal}/ilegible";
            $carpeta("{$ilegible}/privada");
            $git($ilegible, 'init -q -b master');
            $permisos("{$ilegible}/privada", 0300);
            $bloqueada = "{$ilegible}/privada";
            [$codigo, $salida] = $clonar($ilegible);
            $permisos("{$ilegible}/privada", 0700);
            $check($codigo !== 0 && str_contains($salida, 'no se puede leer entero') && is_dir("{$ilegible}/.git") && $restos($temporal, 'ilegible') === [], '3-ilegible una carpeta del destino que no se puede listar: falla antes de tocar nada', $codigo === 0 ? 'clonó' : $salida);
        }

        echoTerminal('[4] El traslado se corta a mitad: se deshace');
        $mitad = "{$temporal}/mitad";
        $carpeta("{$mitad}/src");
        $escribe("{$mitad}/src/zz-propio.txt", "zz-suite\n");
        $escribe("{$mitad}/PARTIDA.md", "zz-suite\n");
        $git($mitad, 'init -q -b master');
        //src/ sin escritura: el clon entra en el destino por orden y se corta al llegar a src/, con lo anterior ya dentro.
        $permisos("{$mitad}/src", 0555);
        $bloqueada = "{$mitad}/src";
        $antes = $foto($mitad);
        [$codigo, $salida] = $root ? [1, 'deshecho: el destino queda como estaba'] : $clonar($mitad);
        $check($root || $codigo !== 0 && str_contains($salida, 'deshecho: el destino queda como estaba') && $foto($mitad) === $antes && $restos($temporal, 'mitad') === [], '4a falla, deshace lo trasladado y devuelve su .git: el destino, igual que antes', $codigo === 0 ? 'clonó' : $salida);

        echoTerminal('[5] bin/entregar-al-cliente deja fuera las herramientas de trabajo (H738)');
        //Un proyecto mínimo y no un clon: un clon recién hecho no se entrega (sus enlaces .mcp.json apuntan a .agents/).
        $origen = "{$temporal}/entrega-origen";
        $carpeta("{$origen}/bin/tools/navegador");
        if (!copy($raiz . '/bin/tools/clonar-proyecto/entregar-al-cliente', "{$origen}/bin/entregar-al-cliente")) {
            throw new \RuntimeException("no se pudo copiar entregar-al-cliente a {$origen}");
        }
        $permisos("{$origen}/bin/entregar-al-cliente", 0755);
        //El testigo lleva rastro: --heredado tiene que listarlo, y la entrega lo exime por su excepción.
        $escribe("{$origen}/bin/entregar-al-cliente.excepciones", "ruta zz-testigo.txt\n");
        $escribe("{$origen}/zz-testigo.txt", "zz-suite: .claude\n");
        $escribe("{$origen}/zz-limpio.txt", "zz-suite\n");
        $escribe("{$origen}/bin/navegador", "#!/bin/bash\n# zz-suite: .claude\n");
        $escribe("{$origen}/bin/tools/navegador/recorrer.js", "// zz-suite: .claude\n");
        $escribe("{$origen}/bin/tools/navegador/marca.js", "// zz-suite\n");
        $escribe("{$origen}/bin/con-marca", "zz-suite\n");
        $escribe("{$origen}/bin/guarda-add", "zz-suite\n");
        $git($origen, 'init -q -b master');
        $git($origen, 'add -A');
        [$codigo] = $git($origen, 'commit -q -m zz-suite');
        $check($codigo === 0, '5-00 el proyecto mínimo tiene su commit');
        [$codigo, $salida] = $correr(escapeshellarg("{$origen}/bin/entregar-al-cliente") . ' --heredado');
        $check($codigo === 0 && str_contains($salida, ' zz-testigo.txt') && !str_contains($salida, 'navegador'), '5a --heredado lista el testigo y no bin/navegador ni bin/tools/navegador/', $salida);
        $entrega = "{$temporal}/entrega";
        [$codigo, $salida] = $correr(escapeshellarg("{$origen}/bin/entregar-al-cliente") . ' ' . escapeshellarg($entrega));
        $fuera = array_values(array_filter(['bin/navegador', 'bin/tools/navegador', 'bin/con-marca', 'bin/guarda-add', 'bin/entregar-al-cliente'], fn (string $r): bool => file_exists("{$entrega}/{$r}")));
        $check($codigo === 0 && is_file("{$entrega}/zz-limpio.txt") && $fuera === [], '5b la entrega lleva lo del proyecto y no bin/navegador, bin/tools/navegador/, bin/con-marca ni bin/guarda-add', $codigo !== 0 ? $salida : 'viajan: ' . implode(', ', $fuera));

        [$codigo, $salida] = $correr($conGancho . escapeshellarg("{$origen}/bin/entregar-al-cliente") . ' --heredado');
        $check($codigo === 0 && str_contains($salida, ' zz-testigo.txt') && !str_contains($salida, 'zz-ajeno'), '5c con el GIT_DIR de otro repositorio, --heredado lee el suyo', $salida);
        [$codigo, $salida] = $correr($conGancho . escapeshellarg("{$origen}/bin/entregar-al-cliente") . ' ' . escapeshellarg("{$entrega}-gancho"));
        [, $cabeza] = $git($origen, 'rev-parse HEAD');
        $marcaEntrega = (string) @file_get_contents("{$entrega}-gancho/ENTREGA.txt");
        $check($codigo === 0 && is_file("{$entrega}-gancho/zz-limpio.txt") && !file_exists("{$entrega}-gancho/zz-ajeno.txt") && str_contains($marcaEntrega, "commit del proyecto: {$cabeza}\n"), '5d y la entrega es la del proyecto, con su commit', "{$salida} · {$marcaEntrega}");
        //Sin commit, --heredado escribe el árbol del índice: tiene que ser en los objetos del suyo.
        $sinCommit = "{$temporal}/entrega-sin-commit";
        $carpeta($sinCommit);
        [$codigo] = $correr('cp -a ' . escapeshellarg("{$origen}/bin") . ' ' . escapeshellarg("{$origen}/zz-testigo.txt") . ' ' . escapeshellarg($sinCommit));
        \Terminal\TestRun::createToyRepository($sinCommit);
        $git($sinCommit, 'add -A');
        [$codigoHeredado, $salida] = $correr('GIT_OBJECT_DIRECTORY=' . escapeshellarg("{$ajeno}/.git/objects") . ' ' . $conIndice . escapeshellarg("{$sinCommit}/bin/entregar-al-cliente") . ' --heredado');
        $check($codigo === 0 && $codigoHeredado === 0 && str_contains($salida, ' zz-testigo.txt'), '5e sin commit, y con el índice y los objetos de otro repositorio, --heredado lee su propio índice', $salida);
        $check($foto($ajeno) === $ajenoAntes, '5f y el otro repositorio queda igual, byte a byte');

        echoTerminal('[6] El clon de [1]: su marca, su entrega y su subida de versión (H745, H746)');
        $nuevo = "{$temporal}/nuevo";
        if (!$conDist) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 6: {$dist} no tiene v10.84.0 y v10.85.0.");
        } else {
            [$codigo, $marcaDist] = $correr('git -C ' . escapeshellarg($dist) . ' show refs/tags/v10.84.0:.piecesphp-distribution');
            $marca = file_get_contents("{$nuevo}/.piecesphp-distribution");
            $check($codigo === 0 && is_string($marca) && trim($marca) === trim($marcaDist), '6a la .piecesphp-distribution del clon es la de v10.84.0 en piecesphp-dist, byte a byte', is_string($marca) ? $marca : 'sin marca');
            [$codigo] = $git($nuevo, 'commit -q -m zz-suite');
            $check($codigo === 0, '6-00 el clon tiene su commit');
            //La verificación de la metodología, en el clon: con lo que el proyecto escriba suyo y con un archivo que nadie clasificó.
            $verificar = fn (): array => $correr('cd ' . escapeshellarg($nuevo) . ' && bash .agents/scripts/verificar.sh');
            [$codigo, $salida] = $verificar();
            $check($codigo === 0 && str_contains($salida, 'ANDAMIAJE OK'), '6d verificar.sh pasa en el clon recién hecho', $salida);
            $indice = (string) file_get_contents("{$nuevo}/.agents/docs/adr/README.md");
            $carpeta("{$nuevo}/.agents/ops");
            $escribe("{$nuevo}/.agents/docs/adr/0001-prueba.md", "# 0001 — Prueba\n\n- **Estado:** Aceptada\n- **Fecha:** 2026-12-24\n\nzz-suite\n");
            $escribe("{$nuevo}/.agents/docs/adr/README.md", rtrim($indice, "\n") . "\n| [0001](0001-prueba.md) | Prueba | Aceptada |\n");
            //verificar.sh pide también que toda carpeta de .agents/ salga en su README.
            $mapa = (string) file_get_contents("{$nuevo}/.agents/README.md");
            $escribe("{$nuevo}/.agents/README.md", rtrim($mapa, "\n") . "\n\n- `ops/`: las herramientas del proyecto.\n");
            $escribe("{$nuevo}/.agents/ops/x.sh", "#!/bin/bash\necho zz-suite\n");
            $git($nuevo, 'add .agents');
            [$codigo, $salida] = $verificar();
            $check($codigo === 0 && str_contains($salida, 'ANDAMIAJE OK'), '6e y con un ADR suyo, y una herramienta en .agents/ops/, cada uno en su índice', $salida);
            //Sin esos dos patrones, el mismo clon.
            $capas = (string) file_get_contents("{$nuevo}/.agents/capas.json");
            $sinPropios = json_decode($capas, true);
            $patrones = $sinPropios['capas']['C']['patrones'] ?? [];
            $sinPropios['capas']['C']['patrones'] = array_values(array_diff($patrones, ['.agents/docs/adr/[0-9]*', '.agents/ops/*']));
            $escribe("{$nuevo}/.agents/capas.json", (string) json_encode($sinPropios, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . "\n");
            [$codigo, $salida] = $correr('cd ' . escapeshellarg($nuevo) . ' && python3 -B .agents/scripts/capas.py');
            $check($codigo !== 0 && count($patrones) - count($sinPropios['capas']['C']['patrones']) === 2 && str_contains($salida, 'sin capa: .agents/ops/x.sh'), '6f DISCRIMINANTE: sin los patrones de lo suyo, cae', $salida);
            $escribe("{$nuevo}/.agents/capas.json", $capas);
            $escribe("{$nuevo}/.agents/zz-suelto.md", "zz-suite\n");
            $git($nuevo, 'add .agents');
            [$codigo, $salida] = $verificar();
            $check($codigo !== 0 && str_contains($salida, 'sin capa: .agents/zz-suelto.md') && !str_contains($salida, 'sin capa: .agents/ops') && !str_contains($salida, 'sin capa: .agents/docs'), '6g y un archivo sin capa de verdad sigue cayendo', $salida);
            [$codigo] = $git($nuevo, 'rm -q -f -r .agents/zz-suelto.md .agents/ops .agents/docs/adr/0001-prueba.md');
            $escribe("{$nuevo}/.agents/docs/adr/README.md", $indice);
            $escribe("{$nuevo}/.agents/README.md", $mapa);
            [$otro] = $git($nuevo, 'add .agents');
            $check($codigo === 0 && $otro === 0, '6h el clon queda como estaba');
            $entregaClon = "{$temporal}/entrega-clon";
            [$codigo, $salida] = $correr(escapeshellarg("{$nuevo}/bin/entregar-al-cliente") . ' ' . escapeshellarg($entregaClon));
            $enlaces = array_values(array_filter(['.mcp.json', '.cursor/mcp.json'], fn (string $r): bool => is_link("{$entregaClon}/{$r}") || file_exists("{$entregaClon}/{$r}")));
            $check($codigo === 0 && !str_contains($salida, 'RASTRO') && $enlaces === [], '6b un clon recién hecho se entrega sin rastro y sin .mcp.json ni .cursor/mcp.json', $codigo !== 0 ? $salida : 'viajan: ' . implode(', ', $enlaces));
            [$codigo, $salida] = $correr('cd ' . escapeshellarg($nuevo) . ' && bin/actualizar-framework v10.85.0 --dist=' . escapeshellarg($dist));
            $check($codigo === 0 && str_contains($salida, 'Conflictos: ninguno.') && str_contains($salida, '.piecesphp-distribution dice: v10.85.0'), '6c bin/actualizar-framework sube el clon de v10.84.0 a v10.85.0 sin conflictos', $salida);
        }
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        if ($bloqueada !== null && is_dir($bloqueada)) {
            $permisos($bloqueada, 0700);
        }
        [$codigo] = $correr('rm -rf ' . escapeshellarg($temporal));
        $check($codigo === 0 && !is_dir($temporal), 'z1 el temporal se borró');
    }

    return $balance();

})->setDescription('bin/clonar-proyecto (H698): un destino nuevo, como siempre; un repositorio git vacío, con su .git apartado y sus archivos sin preparar; con commits, con un archivo que choca o sin git, falla sin tocar nada, y un traslado cortado se deshace. Y la entrega al cliente deja fuera bin/navegador y sus .js (H738), y un clon de v10.84.0 nace con la marca de su etiqueta, se entrega sin rastro y sube a v10.85.0 (H745, H746). Con el GIT_DIR de otro repositorio, ni el clon ni la entrega escriben en él.')->setEffects([CliActions::EFFECT_FILES])->register();
