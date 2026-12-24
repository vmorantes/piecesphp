<?php

//Apache no ejecuta ni sirve scripts fuera del index.php de la raíz, ni la configuración de PHP, ni vendor/. Pide por HTTP
//a la instalación servida; crea una carpeta temporal propia bajo statics/ y la retira. Y las cabeceras de seguridad, una sola vez.
//@areas nucleo

use PiecesPHP\Mcp\Controllers\McpExternalController;
use PiecesPHP\Mcp\McpRoutes;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/htaccess-scripts', function ($args) {

    echoTerminal("\e[33m[TEST:HtaccessScripts] solo el index.php de la raíz ejecuta PHP\e[39m");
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

    //`base_url` en el terminal es `http://localhost`: la base sale de PCSPHP_WALK_BASE o de la matriz de permisos.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    if ($base === '') {
        $matrixPath = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/files/dev/permissions-matrix.json';
        if (is_file($matrixPath)) {
            $matrix = json_decode((string) file_get_contents($matrixPath), true);
            $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
        }
    }
    $base = rtrim($base, '/');
    $check($base !== '', 'c1 hay una base con la que pedir', 'ni PCSPHP_WALK_BASE ni files/dev/permissions-matrix.json');
    if ($base === '') {
        return ['success' => false, 'message' => "{$passed}/" . ($passed + $failed)];
    }

    /** @return array{status:int,body:string} */
    $get = function (string $path) use ($base): array {
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($handle);
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };

    $folderName = 'zz-htaccess-' . bin2hex(random_bytes(6));
    $folder = basepath("statics/{$folderName}");
    $marker = 'zz-ejecutado-' . bin2hex(random_bytes(4));
    try {
        if (!mkdir($folder, 0775)) {
            throw new \RuntimeException("no se pudo crear {$folder}");
        }
        $files = [
            'index.php' => "<?php echo '{$marker}';\n",
            'x.phar' => "<?php echo '{$marker}';\n",
            'x.php.jpg' => "<?php echo '{$marker}';\n",
            'x.PHP5' => "<?php echo '{$marker}';\n",
            '.user.ini' => "auto_prepend_file=zz\n",
            'k.var' => "{$marker}\n",
            'l.var.jpg' => "{$marker}\n",
            'p.pl' => "{$marker}\n",
            'w.php_' => "<?php echo '{$marker}';\n",
            'n.php~' => "<?php echo '{$marker}';\n",
            'o.php-dist' => "<?php echo '{$marker}';\n",
            'm.inc' => "<?php echo '{$marker}';\n",
            'q.map' => "{$marker}\n",
            'r.map.txt' => "{$marker}\n",
            'x.js.map.txt' => "{$marker}\n",
            'x.css.map' => "{}\n",
            'x.js.map' => "{}\n",
            'x.css' => "body{}\n",
        ];
        foreach ($files as $name => $content) {
            if (file_put_contents("{$folder}/{$name}", $content) === false) {
                throw new \RuntimeException("no se pudo escribir {$name}");
            }
        }

        echoTerminal('[1] Bajo statics/: los scripts y la configuración de PHP se niegan; lo estático se sirve');
        foreach (['index.php', 'x.phar', 'x.php.jpg', 'x.PHP5', '.user.ini', 'k.var', 'l.var.jpg', 'p.pl', 'w.php_', 'n.php~', 'o.php-dist', 'm.inc', 'q.map', 'r.map.txt', 'x.js.map.txt'] as $i => $name) {
            $answer = $get("/statics/{$folderName}/{$name}");
            $check($answer['status'] === 403 && !str_contains($answer['body'], $marker), '1' . chr(97 + $i) . " {$name}: 403, ni se ejecuta ni se sirve", (string) $answer['status']);
        }
        $css = $get("/statics/{$folderName}/x.css");
        $check($css['status'] === 200, '1z un .css de la misma carpeta se sirve (200)', (string) $css['status']);
        foreach (['x.css.map', 'x.js.map'] as $name) {
            $map = $get("/statics/{$folderName}/{$name}");
            $check($map['status'] === 200, "1y {$name}: los mapas de fuentes de CSS y JS se sirven (200)", (string) $map['status']);
        }
        echoTerminal(' ');

        echoTerminal('[2] Fuera de statics/: vendor/ y el index.php de otra carpeta se niegan; la raíz responde');
        //Estos dos se servían o se ejecutaban antes; app/ y los .php ya los negaba otra regla.
        $vendor = $get('/vendor/composer/installed.json');
        $check($vendor['status'] === 403, '2a un archivo de vendor/ que no es PHP (composer/installed.json): 403', (string) $vendor['status']);
        $nested = $get('/vendor/piecesphp/html/demo/index.php');
        $check($nested['status'] === 403, '2b el index.php de otra carpeta (vendor/piecesphp/html/demo/index.php): 403', (string) $nested['status']);
        $root = $get('/');
        $check(in_array($root['status'], [200, 301, 302, 303], true), '2c la raíz (index.php de src/) responde', (string) $root['status']);
        echoTerminal(' ');

        echoTerminal('[3] Las cabeceras de seguridad: el .htaccess solo pone la que la respuesta no trae');
        $seguridad = ['X-Frame-Options', 'X-Content-Type-Options', 'X-XSS-Protection', 'Strict-Transport-Security', 'Content-Security-Policy'];
        $htaccess = (string) file_get_contents(basepath('.htaccess'));
        foreach ($seguridad as $nombre) {
            $lineas = preg_match_all('/^[ \t]*Header\b.*\b' . preg_quote($nombre, '/') . '(?![\w-]).*$/mi', $htaccess, $encontradas) > 0 ? $encontradas[0] : [];
            $check(count($lineas) === 1 && str_ends_with(rtrim($lineas[0]), '"expr=-z %{resp:' . $nombre . '}"'), "3a {$nombre}: una línea, condicionada a que no venga ya", implode(' / ', array_map('trim', $lineas)));
        }
        $cabeceras = function (string $path) use ($base): array {
            $handle = \Terminal\TestRun::curlInit();
            $recibidas = [];
            \Terminal\TestRun::curlSetoptArray($handle, [
                CURLOPT_URL => $base . $path,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HEADERFUNCTION => function ($handle, string $linea) use (&$recibidas): int {
                    $partes = explode(':', $linea, 2);
                    if (count($partes) === 2) {
                        $recibidas[mb_strtolower(trim($partes[0]))][] = trim($partes[1]);
                    }
                    return strlen($linea);
                },
            ]);
            curl_exec($handle);
            $recibidas['http'] = [(string) curl_getinfo($handle, CURLINFO_RESPONSE_CODE)];
            return $recibidas;
        };
        //HSTS va en un <If> que excluye el Host «localhost» a secas; con puerto, sí sale.
        $conHsts = parse_url($base, \PHP_URL_HOST) !== 'localhost' || parse_url($base, \PHP_URL_PORT) !== null;
        foreach (['/' => 'la portada', "/statics/{$folderName}/x.css" => 'un estático'] as $path => $que) {
            $recibidas = $cabeceras($path);
            foreach ($seguridad as $nombre) {
                $veces = count($recibidas[mb_strtolower($nombre)] ?? []);
                $esperadas = $nombre === 'Strict-Transport-Security' && !$conHsts ? 0 : 1;
                $check($veces === $esperadas, "3b {$que}: {$nombre}, {$esperadas} vez", "{$veces} veces");
            }
        }
        if (!McpRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 3c: esta instalación tiene el módulo MCP apagado (McpRoutes::ENABLE), y su página de subida es la que pone las suyas.");
        } else {
            $url = (string) get_route(McpExternalController::ROUTE_NAME_UPLOAD_PAGE, [], true);
            $path = '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
            $prefijo = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
            $recibidas = $cabeceras($prefijo !== '' && str_starts_with($path, $prefijo . '/') ? substr($path, strlen($prefijo)) : $path);
            $propias = ['X-Frame-Options' => 'DENY', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => McpExternalController::UPLOAD_PAGE_CSP];
            foreach ($propias as $nombre => $valor) {
                $valores = $recibidas[mb_strtolower($nombre)] ?? [];
                $check($valores === [$valor], "3c la página de subida del MCP: {$nombre}, una vez y la suya", 'HTTP ' . implode('', $recibidas['http'] ?? []) . ' ' . json_encode($valores));
            }
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        if (is_dir($folder)) {
            shell_exec('rm -rf ' . escapeshellarg($folder));
        }
        $check(!file_exists($folder), 'z1 la carpeta temporal de statics/ se retiró', $folder);
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Los .htaccess: solo el index.php de la raíz ejecuta PHP; los scripts de cualquier extensión, la configuración de PHP y vendor/ se niegan. Y las cabeceras de seguridad del .htaccess salen una vez, sin repetir las que puso la aplicación.')->setEffects([CliActions::EFFECT_FILES])->register();
