<?php

//H705 y H710: los bloques «modos ejecutables», «raíz del guion» y «carpeta de claves» de los dos guiones de permisos. Se
//corren SOLO esos bloques, en temporales propios y con un sudo falso: los guiones enteros hacen chown con sudo.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/permissions-script', function ($args) {

    echoTerminal("\e[33m[TEST:PermissionsScript] los guiones de permisos resuelven su carpeta y devuelven el bit de ejecución a lo que git tiene como ejecutable\e[39m");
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

    $script = (string) @file_get_contents(basepath('permissions.sh'));
    $rootScript = (string) @file_get_contents(dirname(basepath('permissions.sh'), 2) . '/permissions-and-property.sh');
    $extract = function (string $text, string $marker): string {
        $quoted = preg_quote($marker, '/');
        return preg_match("/^# >>> {$quoted}\n.*?^# <<< {$quoted}$/ms", str_replace("\r\n", "\n", $text), $match) === 1 ? $match[0] : '';
    };
    $block = $extract($script, 'modos ejecutables');
    $root = sys_get_temp_dir() . '/zz-permissions-script-' . getmypid();
    $mode = function (string $file, int $digits = 3): string {
        clearstatcache(true, $file);
        return file_exists($file) ? substr(sprintf('%o', (int) fileperms($file)), -$digits) : 'no existe';
    };
    //El bloque, con $SRC_DIR en la carpeta de la prueba y después del chmod 644 general que hace el guion.
    $blockOk = $block !== '' && !str_contains($block, 'chown') && !str_contains($block, 'sudo');
    $runBlock = function (string $directory) use ($block, $blockOk): string {
        if (!$blockOk) {
            return 'no se ejecuta: el bloque no pasó 1a';
        }
        $command = 'SRC_DIR=' . escapeshellarg($directory) . "\ncd \"\$SRC_DIR\" || exit 9\nfind . -path ./.git -prune -o -type f -exec chmod 644 {} \\;\n" . $block . "\n";
        return (string) shell_exec('bash -c ' . escapeshellarg($command) . ' 2>&1');
    };
    $write = function (string $file, string $content): void {
        $folder = dirname($file);
        if (!is_dir($folder) && !mkdir($folder, 0775, true)) {
            throw new \RuntimeException("no se pudo crear {$folder}");
        }
        if (file_put_contents($file, $content) === false) {
            throw new \RuntimeException("no se pudo escribir {$file}");
        }
    };
    $must = function (bool $done, string $what): void {
        if (!$done) {
            throw new \RuntimeException("no se pudo {$what}");
        }
    };
    $removeTree = function (string $directory): void {
        if (is_dir($directory)) {
            shell_exec('rm -rf ' . escapeshellarg($directory));
        }
    };

    try {
        echoTerminal('[1] El bloque existe y es lo único que se ejecuta');
        $blockAt = strpos($script, '# >>> modos ejecutables');
        $chmodAt = strpos($script, 'find . -type f -exec chmod 644');
        $check($blockAt !== false && $chmodAt !== false && $blockAt > $chmodAt, '1c el bloque va DESPUÉS del chmod 644 general: antes, el chmod lo desharía');
        $check($blockOk, '1a permissions.sh trae el bloque entre «# >>> modos ejecutables» y «# <<< modos ejecutables», sin chown ni sudo', $block);
        $check(str_contains($script, '(755 para directorios, 644 para archivos y 755 para lo que git tiene como ejecutable)') && !str_contains($script, '775 para directorios y 664 para archivos'), '1b el aviso de los permisos generales dice lo que hace (755 y 644, no 775 y 664)');
        $check(str_contains($rootScript, '(755 para directorios, 644 para archivos y 755 para lo que git tiene como ejecutable)'), '1d el aviso de permissions-and-property.sh dice lo mismo');
        echoTerminal(' ');

        echoTerminal('[2] Con git: lo que el índice tiene como 100755 vuelve a 755; lo demás sigue en 644');
        $repo = "{$root}/repo";
        $write("{$repo}/permissions.sh", "#!/bin/bash\n");
        $write("{$repo}/sub/run.sh", "#!/bin/bash\n");
        $write("{$repo}/sub/data.txt", "zz\n");
        $write("{$repo}/sin-versionar.sh", "#!/bin/bash\n");
        shell_exec('cd ' . escapeshellarg($repo) . ' && git init -q . && git add permissions.sh sub/run.sh sub/data.txt && git update-index --chmod=+x permissions.sh sub/run.sh && git update-index --chmod=-x sub/data.txt 2>&1');
        $index = (string) shell_exec('git -C ' . escapeshellarg($repo) . ' ls-files -s 2>&1');
        $check(str_contains($index, "100755 ") && str_contains($index, "100644 "), '2a el repositorio de la prueba tiene un 100755 y un 100644 en el índice', $index);
        $output = $runBlock($repo);
        $check($mode("{$repo}/sub/run.sh") === '755' && $mode("{$repo}/permissions.sh") === '755', '2b los 100755 (también el propio guion) vuelven a 755 tras el chmod 644 general', $mode("{$repo}/sub/run.sh") . ' ' . $mode("{$repo}/permissions.sh") . ' · ' . $output);
        $check($mode("{$repo}/sub/data.txt") === '644' && $mode("{$repo}/sin-versionar.sh") === '644', '2c el 100644 y lo que git no versiona siguen en 644', $mode("{$repo}/sub/data.txt") . ' ' . $mode("{$repo}/sin-versionar.sh"));
        $outside = "{$root}/fuera.sh";
        $write($outside, "#!/bin/bash\n");
        $must(chmod($outside, 0644), 'cambiar el modo de ' . $outside);
        $write("{$repo}/sub/enlace.sh", "#!/bin/bash\n");
        shell_exec('cd ' . escapeshellarg($repo) . ' && git add sub/enlace.sh && git update-index --chmod=+x sub/enlace.sh && rm sub/enlace.sh && ln -s ' . escapeshellarg($outside) . ' sub/enlace.sh 2>&1');
        $output = $runBlock($repo);
        $check(is_link("{$repo}/sub/enlace.sh") && $mode($outside) === '644', '2d un 100755 que en disco es un enlace a fuera de src/ no se toca: su destino sigue en 644', $mode($outside) . ' · ' . $output);
        echoTerminal(' ');

        echoTerminal('[3] Sin git: al menos el propio guion queda en 755');
        $plain = "{$root}/sin-git";
        $write("{$plain}/permissions.sh", "#!/bin/bash\n");
        $write("{$plain}/otro.sh", "#!/bin/bash\n");
        $output = $runBlock($plain);
        $check($mode("{$plain}/permissions.sh") === '755' && $mode("{$plain}/otro.sh") === '644', '3a fuera de un repositorio, permissions.sh en 755 y lo demás en 644', $mode("{$plain}/permissions.sh") . ' ' . $mode("{$plain}/otro.sh") . ' · ' . $output);
        $outer = "{$root}/repo-que-no-lo-versiona";
        $write("{$outer}/src/permissions.sh", "#!/bin/bash\n");
        $write("{$outer}/otro.txt", "zz\n");
        shell_exec('cd ' . escapeshellarg($outer) . ' && git init -q . && git add otro.txt 2>&1');
        $output = $runBlock("{$outer}/src");
        $check($mode("{$outer}/src/permissions.sh") === '755', '3b dentro de un repositorio que no lo versiona (un zip desplegado en una carpeta con git), permissions.sh también en 755', $mode("{$outer}/src/permissions.sh") . ' · ' . $output);
        echoTerminal(' ');

        echoTerminal('[4] La raíz del guion: solo sigue en la carpeta de un proyecto, la llamen como la llamen');
        $caller = "{$root}/otra";
        $write("{$caller}/.zz", "zz\n");
        $guard = '';
        foreach (explode("\n", str_replace("\r\n", "\n", $script)) as $line) {
            if (str_starts_with($line, 'if [ -z "${BASH_VERSION:-}" ]')) {
                $guard = $line;
                break;
            }
        }
        $scripts = [
            'src/permissions.sh' => ['permissions.sh', 'app/config/writable-dirs.txt', $script],
            'permissions-and-property.sh' => ['permissions-and-property.sh', 'src/app/config/writable-dirs.txt', $rootScript],
        ];
        //Copia el guion de prueba con la forma de un proyecto: el bloque, un echo de la carpeta y un centinela detrás.
        $layout = function (string $folder, string $scriptName, string $marker, string $body, bool $project = true) use ($write): string {
            if ($project) {
                $write("{$folder}/{$marker}", "zz\n");
            }
            $write("{$folder}/{$scriptName}", "#!/bin/bash\n{$body}\necho \"SCRIPT_DIR=[\$SCRIPT_DIR] PWD=[\$PWD]\"\necho zz-centinela\n");
            return "{$folder}/{$scriptName}";
        };
        $run = fn (string $command, string $from): string => (string) shell_exec('cd ' . escapeshellarg($from) . ' && ' . $command . ' 2>&1; echo "salida=$?"');
        $stopped = fn (string $output): bool => str_contains($output, 'salida=1') && !str_contains($output, 'zz-centinela');
        foreach ($scripts as $name => [$scriptName, $marker, $text]) {
            $rootBlock = $extract($text, 'raíz del guion');
            $orders = (string) preg_replace('/^\s*#.*$/m', '', $rootBlock);
            $safe = $rootBlock !== '' && !str_contains($orders, 'chown') && !str_contains($orders, 'chmod');
            $check($safe, "4a {$name} trae el bloque «raíz del guion», sin chown ni chmod fuera de los comentarios", $rootBlock);
            $guardAt = $guard === '' ? false : strpos($text, $guard);
            $before = $guardAt === false ? 'x' : (string) preg_replace('/^(#.*|\s*)$/m', '', substr($text, 0, $guardAt));
            $check($guardAt !== false && trim($before) === '' && strpos($text, '# >>> raíz del guion') > $guardAt, "4e {$name}: la primera orden, antes del bloque, es la guarda de bash", $guard);
            if (!$safe) {
                continue;
            }
            $body = "{$guard}\n{$rootBlock}";
            $case = "{$root}/c-" . md5($name);
            $spaced = "{$case}/con espacio/src";
            $copy = $layout($spaced, $scriptName, $marker, $body);
            $expected = (string) realpath($spaced);
            $output = $run('bash ' . escapeshellarg($copy), $caller);
            $check(str_contains($output, "SCRIPT_DIR=[{$expected}] PWD=[{$expected}]") && str_contains($output, 'salida=0'), "4b {$name}: con un espacio en la ruta, la carpeta del guion y no la del que llama", $output);
            $output = $run('sh ' . escapeshellarg($copy), $caller);
            $check($stopped($output) && str_contains($output, 'con bash'), "4f {$name}: con sh, sale con 1 sin seguir", $output);
            $output = $run('bash < ' . escapeshellarg($copy), $caller);
            $check($stopped($output), "4g {$name}: por la entrada estándar (bash < guion), sale con 1 sin seguir", $output);
            $output = $run('bash -c "$(cat ' . escapeshellarg($copy) . ')"', $caller);
            $check($stopped($output), "4h {$name}: con bash -c, sale con 1 sin seguir", $output);
            $link = "{$case}/enlaces/{$scriptName}";
            $write("{$case}/enlaces/.zz", "zz\n");
            $must(symlink($copy, $link), 'crear el enlace ' . $link);
            $output = $run('bash ' . escapeshellarg($link), $caller);
            $check(str_contains($output, "SCRIPT_DIR=[{$expected}]") && str_contains($output, 'salida=0'), "4i {$name}: por un enlace al guion, la carpeta real del guion", $output);
            $dashed = "{$case}/-raro";
            $layout($dashed, $scriptName, $marker, $body);
            $output = $run('bash -- ' . escapeshellarg("-raro/{$scriptName}"), $case);
            $check(str_contains($output, 'SCRIPT_DIR=[' . (string) realpath($dashed) . ']') && str_contains($output, 'salida=0'), "4j {$name}: una carpeta que empieza por «-», resuelta", $output);
            $foreign = "{$case}/no-es-proyecto";
            $foreignCopy = $layout($foreign, $scriptName, $marker, $body, false);
            $output = $run('bash ' . escapeshellarg($foreignCopy), $caller);
            $check($stopped($output) && str_contains($output, 'no es la carpeta de un proyecto PiecesPHP'), "4k {$name}: sin {$marker} al lado, sale con 1 sin seguir", $output);
            $gone = "{$case}/borrada/src";
            $goneCopy = $layout($gone, $scriptName, $marker, "{$guard}\nrm -rf -- \"\$(dirname \"\${BASH_SOURCE[0]}\")\"\n{$rootBlock}");
            $output = $run('bash ' . escapeshellarg($goneCopy), $caller);
            $check($stopped($output), "4c {$name}: si la carpeta desaparece, sale con 1 sin seguir", $output);
            //Sin la comprobación en positivo, 4k tiene que dejar de parar, o 4k no distingue nada.
            $withoutCheck = (string) preg_replace('/^if ! \{.*?^fi\n/ms', '', $rootBlock, 1);
            $layout($foreign, $scriptName, $marker, "{$guard}\n{$withoutCheck}", false);
            $output = $run('bash ' . escapeshellarg($foreignCopy), $caller);
            $check($withoutCheck !== $rootBlock && str_contains($output, 'zz-centinela'), "4l {$name}: DISCRIMINANTE, sin la comprobación en positivo la copia ajena sigue adelante", $output);
        }
        //La forma anterior a H710: con ella el caso del espacio tiene que fallar, o 4b no distingue nada.
        $oldSpaced = "{$root}/vieja/con espacio/src";
        $oldCopy = $layout($oldSpaced, 'permissions.sh', 'app/config/writable-dirs.txt', "SCRIPT_DIR=\$(cd \$(dirname \"\${BASH_SOURCE[0]}\") && pwd)\ncd \"\$SCRIPT_DIR\"");
        $output = $run('bash ' . escapeshellarg($oldCopy), $caller);
        $check(!str_contains($output, 'SCRIPT_DIR=[' . (string) realpath($oldSpaced) . ']') && str_contains($output, 'zz-centinela'), '4d la línea vieja, en la misma ruta, no encuentra la carpeta y sigue adelante (la prueba distingue)', $output);
        echoTerminal(' ');

        echoTerminal('[5] Los dos guiones hacen lo mismo con los modos ejecutables');
        $rootModes = $extract($rootScript, 'modos ejecutables');
        $check($block !== '' && $rootModes === $block, '5a el bloque «modos ejecutables» es idéntico byte a byte en src/permissions.sh y permissions-and-property.sh');
        $rootBlockAt = strpos($rootScript, '# >>> modos ejecutables');
        $rootChmodAt = strpos($rootScript, 'find . -type f -exec chmod 644');
        $check($rootBlockAt !== false && $rootChmodAt !== false && $rootBlockAt > $rootChmodAt, '5b en permissions-and-property.sh el bloque también va DESPUÉS del chmod 644 general');
        echoTerminal(' ');

        echoTerminal('[6] La carpeta de claves no sigue enlaces (con un sudo falso que solo ejecuta)');
        $keysBlock = $extract($rootScript, 'carpeta de claves');
        $keysOrders = (string) preg_replace('/^\s*#.*$/m', '', $keysBlock);
        $keysOk = $keysBlock !== '' && str_contains($keysOrders, 'chown -h') && !str_contains($keysOrders, 'sudo chmod') && !str_contains($keysOrders, 'chown -R');
        $check($keysOk, '6a permissions-and-property.sh trae el bloque «carpeta de claves», con chown -h, sin sudo chmod ni chown -R', $keysBlock);
        if ($keysOk) {
            $fakeBin = "{$root}/sudo-falso";
            $write("{$fakeBin}/sudo", "#!/bin/bash\nexec \"\$@\"\n");
            $must(chmod("{$fakeBin}/sudo", 0755), 'cambiar el modo de ' . "{$fakeBin}/sudo");
            $runKeys = function (string $keys, string $project) use ($fakeBin): string {
                $command = 'PATH=' . escapeshellarg($fakeBin) . ":\$PATH\nSCRIPT_DIR=" . escapeshellarg($project) . "\nUSER_OWNER=\$(id -un)\nGROUP_OWNER=\$(id -gn)\n" . $keys . "\necho \"KEYS_FAILED=[\${KEYS_FAILED:-}]\"\n";
                return (string) shell_exec('bash -c ' . escapeshellarg($command) . ' 2>&1');
            };
            $target = "{$root}/objetivo.txt";
            $write($target, "zz-secreto\n");
            $must(chmod($target, 0600), 'cambiar el modo de ' . $target);
            $targetSha = (string) sha1_file($target);
            $linked = "{$root}/llavero-enlace";
            $write("{$linked}/secure-keys/.zz", "zz\n");
            $must(symlink($target, "{$linked}/secure-keys/app-key.json"), 'crear el enlace ' . "{$linked}/secure-keys/app-key.json");
            $output = $runKeys($keysBlock, $linked);
            $check(sha1_file($target) === $targetSha && $mode($target) === '600' && str_contains($output, 'enlace simbólico') && str_contains($output, 'KEYS_FAILED=[1]'), '6b app-key.json como enlace: su destino queda con el mismo sha1 y el mismo modo, con error', $mode($target) . ' · ' . $output);
            $targetDir = "{$root}/carpeta-objetivo";
            $write("{$targetDir}/.zz", "zz\n");
            $must(chmod($targetDir, 0755), 'cambiar el modo de ' . $targetDir);
            $linkedDir = "{$root}/llavero-carpeta-enlace";
            $write("{$linkedDir}/.zz", "zz\n");
            $must(symlink($targetDir, "{$linkedDir}/secure-keys"), 'crear el enlace ' . "{$linkedDir}/secure-keys");
            $output = $runKeys($keysBlock, $linkedDir);
            $check($mode($targetDir) === '755' && str_contains($output, 'KEYS_FAILED=[1]'), '6c la carpeta de claves como enlace: su destino no cambia, con error', $mode($targetDir) . ' · ' . $output);
            $plainKeys = "{$root}/llavero-normal";
            $write("{$plainKeys}/secure-keys/app-key.json", "{}\n");
            $must(chmod("{$plainKeys}/secure-keys/app-key.json", 0600), 'cambiar el modo de ' . "{$plainKeys}/secure-keys/app-key.json");
            $must(chmod("{$plainKeys}/secure-keys", 0755), 'cambiar el modo de ' . "{$plainKeys}/secure-keys");
            $output = $runKeys($keysBlock, $plainKeys);
            $check($mode("{$plainKeys}/secure-keys", 4) === '2770' && $mode("{$plainKeys}/secure-keys/app-key.json") === '640' && str_contains($output, 'KEYS_FAILED=[]'), '6d sin enlaces: la carpeta en 2770 y app-key.json en 0640, sin error', $mode("{$plainKeys}/secure-keys", 4) . ' ' . $mode("{$plainKeys}/secure-keys/app-key.json") . ' · ' . $output);
            //Dos barreras: sin la rama de los enlaces 6b cae por el aviso y el find -P aún guarda el destino; con el chmod
            //de antes, el destino cambia de modo. Así 6b distingue las dos.
            $withoutLinks = (string) preg_replace('/^if \[ -L "\$KEYS_DIR" \].*?^elif /ms', 'if ', $keysBlock, 1);
            $output = $runKeys($withoutLinks, $linked);
            $check($withoutLinks !== $keysBlock && !str_contains($output, 'KEYS_FAILED=[1]') && !str_contains($output, 'enlace simbólico'), '6e DISCRIMINANTE: sin la rama de los enlaces, el caso del enlace ya no da error', $output);
            $check($mode($target) === '600' && sha1_file($target) === $targetSha, '6f sin esa rama, el find -P sigue sin tocar el destino del enlace', $mode($target));
            $oldChmods = (string) preg_replace('/find -P (\S+) -maxdepth 0 -type [df] -exec chmod (\d+) \{\} \+/', 'chmod $2 $1', $withoutLinks);
            $output = $runKeys($oldChmods, $linked);
            $check($oldChmods !== $withoutLinks && $mode($target) === '640', '6g DISCRIMINANTE: con el chmod de antes, que sigue enlaces, el destino pasa a 0640', $mode($target) . ' · ' . $output);
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        $removeTree($root);
        $check(!file_exists($root), 'z1 el temporal se borró', $root);
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Los guiones de permisos: solo actúan sobre la carpeta de un proyecto, la carpeta de claves no sigue enlaces y devuelven el 755 a lo que git versiona como ejecutable, sin correr los guiones enteros.')->setEffects([CliActions::EFFECT_NONE])->register();
