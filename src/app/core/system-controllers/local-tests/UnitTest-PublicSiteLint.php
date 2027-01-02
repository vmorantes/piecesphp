<?php

//Lo que dicen CHECK y la importación más allá de las marcas (ADR 0087 y 0099 §4), con el mismo veredicto en las dos
//puertas. Fixtures propios: el diseño sin adaptar no viaja con el kit.
//@areas nucleo

use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteLint;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/lint', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteLint] Lo que avisan CHECK y la importación del sitio del diseñador\e[39m");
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

    $kit = rtrim(str_replace('\\', '/', basepath('')), '/') . '/app/classes/PiecesPHP/PublicSite/kit';
    $checkJs = (string) file_get_contents("{$kit}/pcs/check.js");
    $rules = json_decode((string) file_get_contents("{$kit}/pcs/rules.json"), true);
    if (!$check($checkJs !== '' && is_array($rules) && trim((string) shell_exec('command -v node')) !== '', '00 check.js, rules.json y node')) {
        return $balance();
    }
    $runCheck = function (array $files) use ($checkJs, $rules): array {
        //Por la entrada y no como argumento: con un sitio entero pasa del tope del sistema (128 KB por argumento).
        $script = 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};new Function("module",a.check)(m);process.stdout.write(JSON.stringify(m.exports.run(a.files,a.rules).problems))})';
        $process = proc_open(['node', '-e', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $output = '';
        if (is_resource($process)) {
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y se lanza abajo.
            fwrite($pipes[0], (string) json_encode(['check' => $checkJs, 'files' => $files, 'rules' => $rules], JSON_UNESCAPED_UNICODE));
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y se lanza abajo.
            fclose($pipes[0]);
            $output = (string) stream_get_contents($pipes[1]);
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y se lanza abajo.
            proc_close($process);
        }
        $decoded = json_decode($output, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('check.js no devolvió nada con node');
        }
        return $decoded;
    };
    $jsLint = function (array $inputs, array $paths, array $pages) use ($kit, $rules): ?array {
        //check.js, por su ruta: entero no cabe en un argumento de la orden (128 KB).
        $script = 'const a=JSON.parse(process.argv[1]),m={exports:{}};new Function("module",require("fs").readFileSync(a.check,"utf8"))(m);'
            . 'process.stdout.write(JSON.stringify({urls:m.exports.externalUrls(a.inputs,m.exports.knownHostList(a.rules),a.paths),blocks:m.exports.repeatedBlocks(a.pages)}))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['check' => "{$kit}/pcs/check.js", 'inputs' => $inputs, 'rules' => $rules, 'paths' => $paths, 'pages' => $pages], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
        return is_array($decoded) ? $decoded : null;
    };
    $has = function (array $problems, string $level, string $file, int $line, string $text): bool {
        foreach ($problems as $p) {
            if (($p['level'] ?? '') === $level && ($p['file'] ?? '') === $file && (int) ($p['line'] ?? 0) === $line && str_contains((string) ($p['message'] ?? ''), $text)) {
                return true;
            }
        }
        return false;
    };
    $head = '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body>';

    //─── El diseño sin adaptar (precisión 12, Verificación 3) ──────────────────────────────────────────────────────
    echoTerminal('[1] El diseño sin adaptar');
    $raw = [
        'site/.pcs/pcs.js' => ['text' => ''],
        'site/assets/img/logo.png' => ['text' => 'png'],
        'site/index.html' => ['text' => $head . "\n<header><img src=\"assets/img/logo.png\" alt=\"Logo\"></header>\n<div class=\"btn\">Empezar</div>\n<a href=\"#\">Ver más</a>\n<img src=\"https://www.cliente-zz.com/assets/img/logo.png\" alt=\"\">\n</body></html>"],
        'site/servicios.html' => ['text' => $head . "\n<a href=\"#\">Contacto</a>\n</body></html>"],
    ];
    $rawProblems = $runCheck($raw);
    $check($has($rawProblems, 'aviso', 'site/index.html', 3, 'finge ser un botón') && $has($rawProblems, 'aviso', 'site/index.html', 4, 'href="#"') && $has($rawProblems, 'aviso', 'site/servicios.html', 2, 'href="#"'), 'r1 CHECK sobre el diseño sin adaptar: el <div class="btn"> y los href="#"', (string) json_encode($rawProblems, JSON_UNESCAPED_UNICODE));
    $check($has($rawProblems, 'error', 'site/index.html', 5, 'ruta local disfrazada'), 'r2 y el ERROR de la URL absoluta a un archivo del paquete (…/assets/img/logo.png)');

    //─── 4.4 a: una «İ» no desplaza el cierre de un <script> ───────────────────────────────────────────────────────
    echoTerminal('[2] Una «İ» antes de un <script>');
    $dotted = [
        'site/.pcs/pcs.js' => ['text' => ''],
        'site/i.html' => ['text' => $head . "\n<p>" . str_repeat('İ', 30) . "</p>\n<script>var x = 1</script>\n<img src=\"a.png\">\n</body></html>"],
    ];
    $dottedProblems = $runCheck($dotted);
    $check($has($dottedProblems, 'aviso', 'site/i.html', 4, 'sin alt'), 'i1 la <img> de después del <script> se sigue viendo (sin alt, línea 4)', (string) json_encode($dottedProblems, JSON_UNESCAPED_UNICODE));
    $dottedInputs = [['file' => 'site/i.html', 'text' => $head . "\n<p>" . str_repeat('İ', 30) . "</p>\n<script>var x = 1</script>\n<img src=\"https://cdn.ajeno-zz.com/a.png\" alt=\"\">\n</body></html>", 'kind' => 'html']];
    $dottedJs = $jsLint($dottedInputs, [], []);
    $dottedPhp = SiteLint::externalUrls($dottedInputs, MarkRules::knownHosts(), []);
    $check(is_array($dottedJs) && count($dottedPhp) === 1 && $dottedJs['urls'] === $dottedPhp, 'i2 y la URL de después la ven igual PHP y CHECK', (string) json_encode([$dottedJs['urls'] ?? null, $dottedPhp], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    //─── 4.4 b: comentarios y ruta disfrazada por sufijo ──────────────────────────────────────────────────────────
    echoTerminal('[3] Los comentarios no cuentan; la ruta disfrazada, por el final de la ruta');
    $paths = ['assets/css/site.css', 'assets/img/logo.png', 'assets/js/bootstrap.min.js', 'index.html'];
    $inputs = [
        ['file' => 'site/assets/css/site.css', 'kind' => 'css', 'text' => "/*! Bootstrap (https://getbootstrap-zz.com/) */\n.a{background:url(//cdn.ajeno-zz.com/x.png)}\n/* url(https://comentario-zz.com/y.png) */\n.b{background:url(https://cdn.ajeno-zz.com/img/logo.png)}\n"],
        ['file' => 'site/assets/js/app.js', 'kind' => 'js', 'text' => "// https://comentario-zz.com/a\nconst a = 'https://cdn.ajeno-zz.com/lib/bootstrap.min.js' // https://otro-zz.com\nconst b = \"a // b\"; const d = 'https://cadena-zz.com/z'\n/* https://bloque-zz.com\n   https://bloque-zz.com/2 */\nconst c = 'https://api.ajeno-zz.com/v1'\n"],
    ];
    $urlsJs = $jsLint($inputs, $paths, []);
    $urlsPhp = SiteLint::externalUrls($inputs, MarkRules::knownHosts(), $paths);
    $hosts = array_map(fn (array $u): string => $u['host'] . ':' . $u['line'] . ($u['exact'] ? ':exacta' : ($u['path'] !== '' ? ':nombre' : '')), $urlsPhp);
    $check($hosts === ['cdn.ajeno-zz.com:2', 'cdn.ajeno-zz.com:4:exacta', 'cdn.ajeno-zz.com:2:nombre', 'cadena-zz.com:3', 'api.ajeno-zz.com:6'], 'c1 los comentarios /* */ (CSS y JS) y // (JS, fuera de cadenas) no cuentan, con sus líneas intactas; lo de dentro de una cadena, sí', (string) json_encode($hosts));
    $check(is_array($urlsJs) && $urlsJs['urls'] === $urlsPhp, 'c2 PARIDAD: lo mismo en PHP y en CHECK', (string) json_encode([$urlsJs['urls'] ?? null, $urlsPhp], JSON_UNESCAPED_SLASHES));
    $suffixProblems = $runCheck([
        'site/.pcs/pcs.js' => ['text' => ''],
        'site/assets/img/logo.png' => ['text' => 'png'],
        'site/assets/js/bootstrap.min.js' => ['text' => ''],
        'site/s.html' => ['text' => $head . "\n<img src=\"https://cdn.ajeno-zz.com/img/logo.png\" alt=\"\">\n<script src=\"https://cdn.ajeno-zz.com/lib/bootstrap.min.js\"></script>\n</body></html>"],
    ]);
    $check($has($suffixProblems, 'error', 'site/s.html', 2, 'ruta local disfrazada') && $has($suffixProblems, 'aviso', 'site/s.html', 3, 'Quizá una ruta local disfrazada') && !$has($suffixProblems, 'error', 'site/s.html', 3, 'disfrazada'), 'c3 DISCRIMINANTE: ERROR si coincide el final de la ruta (img/logo.png); si solo el nombre (bootstrap.min.js de un CDN), AVISO', (string) json_encode($suffixProblems, JSON_UNESCAPED_UNICODE));

    $regexInputs = [['file' => 'site/assets/js/r.js', 'kind' => 'js', 'text' => "s = s.replace(/'/g, ''); load('https://cdn.ajeno-zz.com/a.js')\nvar r = /^\\/\\//; load('https://cdn.ajeno-zz.com/b.js')\nvar t = /[/*]/; load(\"https://cdn.ajeno-zz.com/c.js\") /* fin */\nvar d = total / 2; load('https://cdn.ajeno-zz.com/d.js') // comentario\n"]];
    $regexPhp = array_map(fn (array $u): string => $u['url'], SiteLint::externalUrls($regexInputs, MarkRules::knownHosts(), []));
    $regexJs = $jsLint($regexInputs, [], []);
    $check($regexPhp === ['https://cdn.ajeno-zz.com/a.js', 'https://cdn.ajeno-zz.com/b.js', 'https://cdn.ajeno-zz.com/c.js', 'https://cdn.ajeno-zz.com/d.js'] && is_array($regexJs) && array_map(fn (array $u): string => $u['url'], $regexJs['urls']) === $regexPhp, 'c4 una expresión regular literal (con comilla, con // o con /*) no tapa lo que viene después; una división no es una expresión regular (PHP y CHECK)', (string) json_encode([$regexPhp, $regexJs['urls'] ?? null], JSON_UNESCAPED_SLASHES));
    $rootPaths = ['assets/style.css', 'assets/img/hero.jpg', 'index.html'];
    $rootInputs = [['file' => 'site/x.html', 'kind' => 'html', 'text' => "<p>\n<link rel=\"stylesheet\" href=\"https://cdn-zz.net/pkg/style.css\">\n<link rel=\"stylesheet\" href=\"https://cliente-zz.com/assets/style.css\">\n<a href=\"https://partner-zz.org/index.html\">p</a>\n<img src=\"https://x-zz.com/img/hero.jpg\" alt=\"\">\n</p>"]];
    $rootPhp = array_map(fn (array $u): string => $u['line'] . ':' . ($u['exact'] ? 'exacta' : ($u['path'] !== '' ? 'nombre' : '-')), SiteLint::externalUrls($rootInputs, MarkRules::knownHosts(), $rootPaths));
    $rootJs = $jsLint($rootInputs, $rootPaths, []);
    $check($rootPhp === ['2:nombre', '3:exacta', '4:nombre', '5:exacta'] && is_array($rootJs) && $rootJs['urls'] === SiteLint::externalUrls($rootInputs, MarkRules::knownHosts(), $rootPaths), 'c5 exacta solo si coincide al menos una carpeta: «…/style.css» o «…/index.html» de otro dominio es solo el nombre; «…/assets/style.css» y «…/img/hero.jpg», exactas', (string) json_encode([$rootPhp, $rootJs['urls'] ?? null], JSON_UNESCAPED_SLASHES));
    $inlineInputs = [['file' => 'site/y.html', 'kind' => 'html', 'text' => "<style>\n/* url(https://comentario-zz.com/a.png) */\n.a{background:url(//cdn.ajeno-zz.com/s.png)}\n</style>\n<script>\n// 'https://comentario-zz.com/b'\nload('https://api.ajeno-zz.com/c')\n</script>"]];
    $inlinePhp = array_map(fn (array $u): string => $u['host'] . ':' . $u['line'], SiteLint::externalUrls($inlineInputs, MarkRules::knownHosts(), []));
    $inlineJs = $jsLint($inlineInputs, [], []);
    $check($inlinePhp === ['cdn.ajeno-zz.com:3', 'api.ajeno-zz.com:7'] && is_array($inlineJs) && $inlineJs['urls'] === SiteLint::externalUrls($inlineInputs, MarkRules::knownHosts(), []), 'c6 en un <style> en línea, url(//…) cuenta y el comentario no; en un <script> en línea, el // de línea no cuenta (PHP y CHECK)', (string) json_encode([$inlinePhp, $inlineJs['urls'] ?? null], JSON_UNESCAPED_SLASHES));

    //─── 4.4 d: las exclusiones de los bloques y lo oculto en la importación ───────────────────────────────────────
    echoTerminal('[4] Lo que los bloques no cuentan, y lo oculto en la importación');
    $long = str_repeat('Contenido largo que se repite igual en las páginas. ', 8);
    $inPart = [];
    $sameBody = [];
    foreach (['p1', 'p2', 'p3'] as $page) {
        $inPart["site/{$page}.html"] = "<!DOCTYPE html>\n<html><head><title>t</title></head><body>\n<pcs-part name=\"x\"><div class=\"zz\"><p>{$long}</p></div></pcs-part>\n<p>{$page}</p>\n</body></html>";
        $sameBody["site/{$page}.html"] = "<!DOCTYPE html>\n<html><head><title>t</title></head><body>\n<div class=\"zz\"><p>{$long}</p></div>\n</body></html>";
    }
    $inPartJs = $jsLint([], [], $inPart);
    $check(SiteLint::repeatedBlocks($inPart) === [] && is_array($inPartJs) && $inPartJs['blocks'] === [], 'b1 lo que va dentro de <pcs-part> no cuenta como bloque copiado (PHP y CHECK)', (string) json_encode([SiteLint::repeatedBlocks($inPart), $inPartJs['blocks'] ?? null]));
    $bodyBlocks = SiteLint::repeatedBlocks($sameBody);
    $bodyJs = $jsLint([], [], $sameBody);
    $check(count($bodyBlocks) === 1 && $bodyBlocks[0]['line'] === 3 && is_array($bodyJs) && $bodyJs['blocks'] === $bodyBlocks, 'b2 con <html>, <head> y <body> idénticos, el bloque es el <div> (línea 3), no el <html> ni el <body>', (string) json_encode([$bodyBlocks, $bodyJs['blocks'] ?? null]));

    //─── Las imágenes de los datos de ejemplo ───────────────────────────────────────────────────────────────────
    echoTerminal('[4b] Las imágenes que nombra site/data/');
    $imageData = fn (array $images, string $example = '.pcs/example.svg'): array => ['text' => 'window.PCS_DATA = window.PCS_DATA || {}; window.PCS_DATA["zz"] = ' . json_encode(['fields' => ['title' => ['type' => 'text', 'example' => 'assets/no-es-imagen.svg'], 'photo' => ['type' => 'image', 'example' => $example]], 'items' => array_map(fn (?string $image): array => ['title' => 'assets/tampoco.svg'] + ($image === null ? [] : ['photo' => $image]), $images)])];
    $imageProblems = function (array $data, array $more = []) use ($runCheck, $head): array {
        $files = ['site/.pcs/pcs.js' => ['text' => ''], 'site/index.html' => ['text' => $head . '</body></html>'], 'site/assets/img/Foto uno.svg' => ['text' => '<svg/>'], 'site/data/zz.js' => $data];
        return array_values(array_map(fn (array $p): string => "{$p['level']} {$p['file']}: {$p['message']} | {$p['fix']}", array_filter($runCheck($more + $files), fn (array $p): bool => $p['file'] === 'site/data/zz.js')));
    };
    $brokenImage = fn (string $value, string $fix = 'Copia el archivo en esa ruta o pídeselo al equipo del proyecto, que es quien genera esos datos. En el sitio real la imagen la pone el sistema.'): string => "aviso site/data/zz.js: La imagen de ejemplo «{$value}» no existe (recurso «zz», campo «photo»): en la vista previa se verá rota. | {$fix}";
    $imagesGot = $imageProblems($imageData(['assets/img/falta.svg', 'assets/img/falta.svg', './assets/img/otra.svg?v=1', 'assets/img/foto uno.svg']));
    $check($imagesGot === [$brokenImage('assets/img/falta.svg'), $brokenImage('./assets/img/otra.svg?v=1'), $brokenImage('assets/img/foto uno.svg', 'Escribe el nombre tal cual: el archivo se llama «site/assets/img/Foto uno.svg».')], 'd1 un campo imagen que nombra un archivo que no está da un aviso por ruta, con el recurso, el campo y la ruta; un campo de texto, no', (string) json_encode($imagesGot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $imagesFine = $imageProblems($imageData(['assets/img/Foto uno.svg', 'assets/img/Foto%20uno.svg#a', 'https://zz.invalid/a.png', '//zz.invalid/a.png', 'data:image/png;base64,AAAA', '.pcs/example-desk.svg', './.pcs/example.svg', '', ' '], 'assets/sin-usar.svg'));
    $check($imagesFine === [], 'd2 lo que existe, las direcciones absolutas, las data:, lo del lector (.pcs/) y un ejemplo del campo que no se usa, sin aviso', (string) json_encode($imagesFine, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $check($imageProblems($imageData([null], 'assets/ejemplo.svg')) === [$brokenImage('assets/ejemplo.svg')] && $imageProblems($imageData([], 'assets/ejemplo.svg')) === [$brokenImage('assets/ejemplo.svg')], 'd3 a un registro sin la imagen se le pone el ejemplo del campo, y entonces sí se mira');
    $servedManifest = ['pcs.json' => ['text' => (string) json_encode(['name' => 'zz', 'formatVersion' => 1, 'files' => new stdClass(), 'served' => ['statics/uploads/']])]];
    $servedImage = $imageData(['statics/uploads/a.png']);
    $check($imageProblems($servedImage, $servedManifest) === [] && $imageProblems($servedImage) === [$brokenImage('statics/uploads/a.png')], 'd4 lo que sirve el proyecto (served) no viaja: sin aviso, como en el HTML', (string) json_encode($imageProblems($servedImage, $servedManifest), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $kitFiles = ['pcs.json' => ['text' => (string) file_get_contents("{$kit}/example/pcs.json")]];
    foreach (\PiecesPHP\PublicSite\PublicSite::filesIn("{$kit}/example/site") as $relative) {
        $kitFiles["site/{$relative}"] = ['text' => str_ends_with($relative, '.pdf') ? '' : (string) file_get_contents("{$kit}/example/site/{$relative}")];
    }
    $kitImages = fn (array $files): array => array_values(array_filter($runCheck($files), fn (array $p): bool => str_contains($p['message'], 'imagen de ejemplo')));
    $kitBroken = $kitFiles;
    $kitBroken['site/data/publications.js']['text'] = str_replace('.pcs/example-desk.svg', 'assets/falta.svg', $kitBroken['site/data/publications.js']['text']);
    $check($kitImages($kitFiles) === [] && count($kitImages($kitBroken)) === 2, 'd5 el ejemplo del kit, sin la carpeta .pcs/ al lado, no gana avisos; con una ruta rota, uno por campo', (string) json_encode([$kitImages($kitFiles), $kitImages($kitBroken)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    //─── Los datos de ejemplo del kit, atados al registro (por contenido, no por formato) ──────────────────────────
    echoTerminal('[5] El ejemplo del kit y el registro; el aviso de datos estimados, cableado');
    $dataOf = function (string $script): ?array {
        $runner = 'const window={};new Function("window",process.argv[1])(window);process.stdout.write(JSON.stringify(window.PCS_DATA||null))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($runner) . ' ' . escapeshellarg($script) . ' 2>/dev/null'), true);
        return is_array($decoded) ? $decoded : null;
    };
    if (!\Publications\PublicationsRoutes::ENABLE) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m k1: esta instalación tiene Publicaciones apagado (PublicationsRoutes::ENABLE); el registro no tiene el recurso publications.");
    } else {
        $generated = \PiecesPHP\PublicSite\DesignerKit::dataScripts()['data/publications.js'] ?? '';
        $exampleData = $dataOf((string) file_get_contents("{$kit}/example/site/data/publications.js"));
        $registryData = $dataOf($generated);
        $check($exampleData !== null && $exampleData === $registryData, 'k1 el data/publications.js del ejemplo del kit dice lo mismo que genera el registro (si cambian los ejemplos, se regenera)', (string) json_encode([$exampleData, $registryData], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        //El del buscador lleva las páginas del ejemplo: cambia también con ellas.
        $exampleSite = "{$kit}/example/site";
        $searchData = $dataOf((string) @file_get_contents("{$exampleSite}/data/search.js"));
        $searchNow = $dataOf(SiteImporter::generated("{$exampleSite}/parts", $exampleSite, true)['data/search.js'] ?? '');
        $check($searchData !== null && $searchData === $searchNow, 'k1b y su data/search.js, lo que sale hoy de sus páginas (si cambia una, se regenera)', (string) json_encode([$searchData, $searchNow], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    \PiecesPHP\SystemStatus\SystemStatusRoutes::registerCoreAlerts();
    $estimatedAlert = \PiecesPHP\SystemStatus\SystemAlertRegistry::get('public-site-estimated-resources');
    $expectedVersion = \PiecesPHP\SystemStatus\SystemStatusRoutes::estimatedNagVersion(\PiecesPHP\SystemStatus\SystemStatusRoutes::estimatedResourcesInUse(\PiecesPHP\PublicSite\PublicSite::activeSite(), \PiecesPHP\PublicSite\ResourceRegistry::all()));
    $check($estimatedAlert !== null && $estimatedAlert->nagVersion() !== '' && $estimatedAlert->nagVersion() === $expectedVersion, 'k2 el aviso registrado lleva la versión de su lista de recursos (el cableado, no solo la función)', (string) json_encode([$estimatedAlert?->nagVersion(), $expectedVersion]));

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-public-site-lint-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $write = function (string $file, string $content): void {
        if ((!is_dir(dirname($file)) && !mkdir(dirname($file), 0775, true)) || file_put_contents($file, $content) !== strlen($content)) {
            throw new \RuntimeException("no se pudo escribir {$file}");
        }
    };
    try {
        $page = "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script></head>\n<body><p>ZZ</p></body>\n</html>\n";
        $write("{$root}/package/site/index.html", $page);
        $write("{$root}/package/site/.pcs/pcs.js", "/* lector */\n");
        $write("{$root}/package/site/assets/.oculto.js", "const a = 'https://oculto-zz.com/x'\n");
        $write("{$root}/package/site/assets/visible.js", "const a = 'https://visible-zz.com/x'\n");
        $write("{$root}/package/pcs.json", (string) json_encode(['name' => 'zz-lint', 'formatVersion' => 1, 'files' => new stdClass()]));
        $hidden = (string) json_encode((new SiteImporter("{$root}/package", 'zz-lint', "{$root}/view", "{$root}/statics", "{$root}/backups"))->check(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $check(str_contains($hidden, 'visible-zz.com') && !str_contains($hidden, 'oculto-zz.com'), 'h1 la importación no mira lo oculto (HIDDEN_PATTERN): un .oculto.js no da aviso; el visible, sí', $hidden);
    } finally {
        if (is_dir($root)) {
            //RETORNO-IGNORADO: lo comprueba z1.
            SiteImporter::removeTree($root);
        }
    }
    $check(!is_dir($root), 'z1 el temporal propio se borró');

    //─── [6] Lo que el comprobador pasa a dar por error, en las dos puertas (ADR 0099 §4) ────────────────────────────
    echoTerminal('[6] Mayúsculas, archivos que no existen, recursos propios en otro dominio, guiones, peso y lo manejado: el mismo veredicto en la importación y en CHECK.html');
    $checkJs6 = (string) @file_get_contents(basepath('app/classes/PiecesPHP/PublicSite/kit/pcs/check.js'));
    $root6 = rtrim(sys_get_temp_dir(), '/') . '/zz-site-lint6-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==') ?: '';
    $limit = (int) (MarkRules::rules()['imageWarningBytes'] ?? 0);
    //Un paquete con una página; $extra, archivos de más (ruta relativa a site/ => contenido).
    $makePackage6 = function (string $name, string $body, array $extra = []) use ($root6, $png): string {
        $folder = "{$root6}/{$name}";
        SiteImporter::write("{$folder}/site/index.html", "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n");
        SiteImporter::write("{$folder}/site/assets/img/logo.png", $png);
        SiteImporter::write("{$folder}/pcs.json", '{"name":"zz-lint6","formatVersion":2,"files":{}}');
        foreach (\PiecesPHP\PublicSite\DesignerKit::dataScripts() as $relative => $content) {
            SiteImporter::write("{$folder}/site/{$relative}", $content);
        }
        foreach ($extra as $relative => $content) {
            SiteImporter::write("{$folder}/site/{$relative}", $content);
        }
        return $folder;
    };
    $php6 = fn (string $folder): array => (new SiteImporter($folder, 'zz-lint6', "{$root6}/view", "{$root6}/statics", "{$root6}/backups"))->check();
    $js6 = function (string $folder, string $source): ?array {
        $files = [];
        foreach (\PiecesPHP\PublicSite\PublicSite::filesIn("{$folder}/site") as $relative) {
            $path = "{$folder}/site/{$relative}";
            $isText = preg_match('/\.(html?|js|json|css|svg|txt|md|xml)$/i', $relative) === 1;
            $files["site/{$relative}"] = ['text' => $isText ? (string) file_get_contents($path) : '', 'size' => (int) filesize($path)];
        }
        $script = 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};new Function("module",a.check)(m);'
            . 'process.stdout.write(JSON.stringify(m.exports.run(a.files,a.rules).problems))})';
        $process = proc_open('node -e ' . escapeshellarg($script), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fwrite($pipes[0], (string) json_encode(['check' => $source, 'files' => $files, 'rules' => MarkRules::rules()], JSON_UNESCAPED_UNICODE));
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[2]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        proc_close($process);
        $decoded = json_decode($output, true);
        return is_array($decoded) ? $decoded : null;
    };
    //Lo de un caso: nivel, archivo y mensaje, ordenado.
    $lintOf = function (?array $problems, string $needle): array {
        $found = [];
        foreach ($problems ?? [] as $p) {
            if (str_contains($p['file'] . ' ' . $p['message'], $needle)) {
                $found[] = "{$p['level']} {$p['file']} {$p['message']}";
            }
        }
        sort($found);
        return $found;
    };
    $previousResources = \PiecesPHP\PublicSite\ResourceRegistry::swapForTesting(null);
    $previousContract = \PiecesPHP\PublicSite\SiteContract::swapForTesting(null);
    $previousHandled = \PiecesPHP\PublicSite\SiteContract::swapHandledForTesting(null);
    $folders6 = [];
    try {
        \PiecesPHP\PublicSite\ResourceRegistry::register(new \PiecesPHP\PublicSite\ResourceContract('zz-items', ['title' => ['type' => \PiecesPHP\PublicSite\ResourceContract::TYPE_TEXT, 'example' => 'ZZ'], 'url' => ['type' => \PiecesPHP\PublicSite\ResourceContract::TYPE_URL, 'example' => '#']], fn (int $count): array => [], [], fn (int $offset, int $limit, string $query): array => []));
        \PiecesPHP\PublicSite\SiteContract::handleAttributes('data-zz-');
        //Caso => [cuerpo, archivos de más, el texto del problema, el nivel en las dos puertas ('' = ninguno)]
        $cases = [
            'mayusculas' => ['<img src="assets/img/Logo.png" alt="">', [], 'no existe con esas mayúsculas: se llama «assets/img/logo.png»', 'error'],
            'dominio-ajeno' => ['<img src="https://zz.example.org/assets/img/logo.png" alt="">', [], 'Es una ruta local disfrazada', 'error'],
            'no-existe' => ['<img src="assets/img/nada.png" alt="">', [], 'El archivo «assets/img/nada.png» no existe', 'error'],
            'con-campo' => ['<a href="/n/{{title}}">ZZ</a>', [], 'no existe', ''],
            'css-mayusculas' => ['<link rel="stylesheet" href="assets/css/s.css">', ['assets/css/s.css' => "body{background:url(../img/LOGO.png)}\n"], 'se llama «assets/img/logo.png»', 'error'],
            'parte' => ['<pcs-part name="pie"></pcs-part>', ['parts/pie.html' => "<img src=\"img/logo.png\" alt=\"\">\n"], 'en una parte, las rutas se escriben como desde site/', 'error'],
            'ds-store' => ['<p>ZZ</p>', ['assets/.DS_Store' => 'zz'], 'DS_Store', ''],
            'macosx' => ['<p>ZZ</p>', ['__MACOSX/assets/._logo.png' => 'zz', 'assets/Thumbs.db' => 'zz'], 'site/__MACOSX', ''],
            'sh' => ['<p>ZZ</p>', ['assets/js/zz.sh' => "echo zz\n"], 'Este tipo de archivo no se admite', 'error'],
            'bat' => ['<p>ZZ</p>', ['assets/zz.bat' => "echo zz\n"], 'Este tipo de archivo no se admite', 'error'],
            'ps1' => ['<p>ZZ</p>', ['assets/zz.PS1' => "echo zz\n"], 'Este tipo de archivo no se admite', 'error'],
            'fcgi-en-medio' => ['<p>ZZ</p>', ['assets/zz.fcgi.txt' => "zz\n"], 'el servidor podría ejecutarlo', 'error'],
            'fuente-var' => ['<p>ZZ</p>', ['assets/Inter.var.woff2' => 'zz'], 'el servidor no lo serviría y no se vería', 'error'],
            'mapa-de-otra-cosa' => ['<p>ZZ</p>', ['assets/zz.map' => 'zz'], 'el servidor no lo serviría y no se vería', 'error'],
            'mapa-de-css' => ['<p>ZZ</p>', ['assets/zz.css.map' => '{}', 'assets/zz.js.map' => '{}'], 'no se admite', ''],
            'enlaces-anidados' => ["<a href=\"assets/img/logo.png\"><b>\n<a href=\"assets/img/logo.png\"><button type=\"button\">ZZ</button>\n<label>ZZ</label></a></b></a>", [], 'dentro de un enlace', 'aviso'],
            'imagen-grande' => ['<img src="assets/img/grande.png" alt="">', ['assets/img/grande.png' => str_repeat('z', $limit + 1024)], 'Esta imagen pesa', 'aviso'],
            'imagen-ligera' => ['<img src="assets/img/ligera.png" alt="">', ['assets/img/ligera.png' => str_repeat('z', 1024)], 'Esta imagen pesa', ''],
            'enlace-finge' => ['<a href="#">ZZ</a>', [], 'Un enlace finge', 'aviso'],
            'enlace-manejado-kit' => ['<div id="zz-l" data-pcs-list="zz-items"><template><p>{{title}}</p></template></div><a href="#" data-pcs-more="zz-l">ZZ</a>', [], 'Un enlace finge', ''],
            'enlace-manejado-proyecto' => ['<a href="#" data-zz-abrir>ZZ</a><div class="btn" data-zz-menu>ZZ</div>', [], 'finge', ''],
            'blanco-nbsp' => ["<img src=\"assets/img/logo.png\u{00A0}\" alt=\"\">", [], 'no existe', 'error'],
            'mayuscula-no-ascii' => ['<img src="assets/img/ñ.png" alt="">', ['assets/img/Ñ.png' => 'zz'], 'se llama «assets/img/Ñ.png»', 'error'],
            'raiz-enlace' => ['<a href="/">ZZ</a><a href="./">ZZ</a>', [], 'no lleva a la portada del paquete', 'error'],
            'raiz-parte-y-css' => ['<pcs-part name="pie"></pcs-part><link rel="stylesheet" href="assets/css/s.css">', ['parts/pie.html' => "<a href=\"../\">ZZ</a>\n", 'assets/css/s.css' => "body{background:url(../../)}\n"], '«../', 'error'],
            'raiz-otra' => ['<img src="/" alt="">', [], 'apunta a la raíz del sitio, no a un archivo del paquete', 'error'],
            'dentro-de-enlace' => ['<a href="assets/img/logo.png"><button type="button">ZZ</button></a>', [], 'dentro de un enlace', 'aviso'],
            //H763: una lista con {{url}} sin la ficha de su recurso en el paquete, el mismo aviso en las dos.
            'lista-sin-ficha' => ['<div class="zz-l" data-pcs-list="zz-items"><template><a href="{{url}}">{{title}}</a></template></div>', [], 'no trae la ficha', 'aviso'],
            'marca-sin-ficha' => ['<pcs-list resource="zz-items"><template><a href="{{ @url }}">{{title}}</a></template></pcs-list>', [], 'no trae la ficha', 'aviso'],
            'parte-sin-ficha' => ['<pcs-part name="pie"></pcs-part>', ['parts/pie.html' => "<div data-pcs-list=\"zz-items\"><template><a href=\"{{url}}\">{{title}}</a></template></div>\n"], 'no trae la ficha', 'aviso'],
            'lista-con-ficha' => ['<div class="zz-l" data-pcs-list="zz-items"><template><a href="{{url}}">{{title}}</a></template></div>', ['ficha.html' => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><meta name=\"pcs-record\" content=\"zz-items\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script></head>\n<body>\n<article data-pcs-record=\"zz-items\"><template><h1>{{title}}</h1></template></article>\n</body>\n</html>\n"], 'no trae la ficha', ''],
            'lista-sin-enlace' => ['<div class="zz-l" data-pcs-list="zz-items"><template><p>{{title}}</p></template></div>', [], 'no trae la ficha', ''],
        ];
        $check($checkJs6 !== '' && $limit === 307200 && trim((string) shell_exec('node --version 2>/dev/null')) !== '', 'l0 hay check.js, node y el límite de 300 KB en rules.json');
        foreach ($cases as $name => [$body, $extra, $needle, $level]) {
            $folders6[$name] = $makePackage6($name, $body, $extra);
            $fromPhp = $lintOf($php6($folders6[$name]), $needle);
            $fromJs = $lintOf($js6($folders6[$name], $checkJs6), $needle);
            $levels = array_values(array_unique(array_map(fn (string $line): string => explode(' ', $line)[0], $fromPhp)));
            $ok = $fromPhp === $fromJs && ($level === '' ? $fromPhp === [] : $levels === [$level]);
            $check($ok, "l-{$name}: " . ($level === '' ? 'nada' : "«{$level}»") . ' en las dos, con el mismo texto', (string) json_encode(['php' => $fromPhp, 'js' => $fromJs], JSON_UNESCAPED_UNICODE));
        }
        $first = fn (string $name): string => (string) ($folders6[$name] ?? '');
        //El suelo de lo prohibido: con el patrón de rules.json roto, vacío o permisivo, lo ejecutable sigue prohibido.
        $prohibe = fn (string $pattern, string $path): bool => preg_match('~' . str_replace('~', '\\~', $pattern) . '~i', $path) === 1;
        $floors = [];
        foreach (['roto' => ['forbiddenFilesPattern' => '('], 'vacio' => ['forbiddenFilesPattern' => ''], 'sin' => [], 'permisivo' => ['forbiddenFilesPattern' => '^zz$']] as $name => $broken) {
            $pattern = MarkRules::forbiddenFilesPattern($broken);
            $floors[$name] = $prohibe($pattern, 'assets/x.php') && $prohibe($pattern, 'assets/x.PS1') && $prohibe($pattern, 'assets/x.php.txt') && $prohibe($pattern, '.htaccess') && !$prohibe($pattern, 'assets/x.css');
        }
        //Y la guarda que usan la importación y SiteLint falla cerrada con una regla que no se puede evaluar o que corta la
        //expresión: el suelo va aparte.
        $cerrada = [];
        foreach (['sin-cerrar' => '\\.exe\\Q', 'verbo' => '(*COMMIT)\\.exe$', 'catastrofica' => '(a|aa)+$'] as $name => $broken) {
            $cerrada[$name] = MarkRules::isForbiddenPath('assets/x.php', ['forbiddenFilesPattern' => $broken]) && MarkRules::isForbiddenPath('assets/x.phtml', ['forbiddenFilesPattern' => $broken]);
        }
        $check($cerrada === ['sin-cerrar' => true, 'verbo' => true, 'catastrofica' => true], 'l8b isForbiddenPath() falla cerrada: con una regla sin cerrar, con un verbo de PCRE o catastrófica, .php y .phtml siguen prohibidos', (string) json_encode($cerrada));
        $check(!in_array(false, $floors, true) && $prohibe(MarkRules::forbiddenFilesPattern(), 'assets/zz.bat'), 'l8 el suelo de lo prohibido no falla abierto: con el patrón de las reglas roto, vacío, ausente o permisivo, .php, .PS1, .php.txt y .htaccess siguen prohibidos (y un .css no)', (string) json_encode($floors));
        //Cada elemento dentro de un enlace, una vez aunque lo contengan dos: el <a> de dentro, el <button> y el <label>.
        $linkLines = fn (?array $problems): array => array_map(fn (array $p): string => $p['line'] . ' ' . explode(' ', $p['message'])[2], array_values(array_filter($problems ?? [], fn (array $p): bool => str_contains($p['message'], 'dentro de un enlace'))));
        $nestedLinks = [$linkLines($php6($first('enlaces-anidados'))), $linkLines($js6($first('enlaces-anidados'), $checkJs6))];
        $check($nestedLinks === [['6 <a>', '6 <button>', '7 <label>'], ['6 <a>', '6 <button>', '7 <label>']], 'l-enlace-una-vez con un enlace dentro de otro, cada elemento avisa UNA vez, en las dos y en el mismo orden', (string) json_encode($nestedLinks));
        //Canarios: quitar una regla de check.js la hace desaparecer de ese lado (el caso correspondiente caería).
        $withoutLint = str_replace("\t\tlintSite()\n", '', $checkJs6);
        $check($withoutLint !== $checkJs6 && $lintOf($js6($first('mayusculas'), $withoutLint), 'mayúsculas') === [], 'l9a CANARIO: check.js sin lintSite() no ve la mayúscula distinta, y l-mayusculas caería');
        //Cada valor de la raíz da su texto, en las dos puertas: «/» y «./» en la página, «../» en una parte y url(../../) en el CSS.
        $rootLines = $lintOf($php6($first('raiz-enlace')), 'portada');
        $partAndCss = $php6($first('raiz-parte-y-css'));
        $rootOthers = array_merge($lintOf($partAndCss, 'raíz del sitio'), $lintOf($partAndCss, 'portada'));
        sort($rootOthers);
        $check(count($rootLines) === 2 && $rootOthers === ['error site/assets/css/s.css «../../» apunta a la raíz del sitio, no a un archivo del paquete.', 'error site/parts/pie.html El enlace «../» no lleva a la portada del paquete.'], 'l-raiz-cada-valor «/», «./», «../» (parte) y url(../../) (CSS): cada uno con su texto', (string) json_encode([$rootLines, $rootOthers], JSON_UNESCAPED_UNICODE));
        $withoutRoot = str_replace("if (target === '') {", 'if (false) {', $checkJs6);
        $check($withoutRoot !== $checkJs6 && $lintOf($js6($first('raiz-enlace'), $withoutRoot), 'portada') === [] && $lintOf($js6($first('raiz-otra'), $withoutRoot), 'raíz del sitio') === [], 'l9c CANARIO: check.js sin la rama de la raíz da «no existe» en vez de los dos textos de la raíz, y l-raiz-enlace y l-raiz-otra caerían');
        //El aviso de H763 también en la misma línea en las dos puertas.
        $lineOf = fn (?array $problems): array => array_map(fn (array $p): string => "{$p['file']}:{$p['line']}", array_values(array_filter($problems ?? [], fn (array $p): bool => str_contains($p['message'], 'no trae la ficha'))));
        $recordLines = [];
        foreach (['lista-sin-ficha', 'marca-sin-ficha', 'parte-sin-ficha'] as $name) {
            $recordLines[$name] = [$lineOf($php6($first($name))), $lineOf($js6($first($name), $checkJs6))];
        }
        $check(array_filter($recordLines, fn (array $pair): bool => $pair[0] === [] || $pair[0] !== $pair[1]) === [], 'l-ficha-linea el aviso de la lista sin ficha sale en el mismo archivo y la misma línea en las dos', (string) json_encode($recordLines));
        $withoutRecordWarning = str_replace("\t\t\t\t\tcheckListWithoutRecord(path, node)\n", '', $checkJs6);
        $check($withoutRecordWarning !== $checkJs6 && $lintOf($js6($first('lista-sin-ficha'), $withoutRecordWarning), 'no trae la ficha') === [], 'l9d CANARIO: check.js sin checkListWithoutRecord() no da el aviso, y l-lista-sin-ficha caería');
        $withoutHandled = str_replace('var handledHere = isHandled(node, handled || [], keeping || [])', 'var handledHere = false', $checkJs6);
        $check($withoutHandled !== $checkJs6 && $lintOf($js6($first('enlace-manejado-proyecto'), $withoutHandled), 'finge') !== [], 'l9b CANARIO: sin lo manejado, lo que lleva data-zz- fingiría, y l-enlace-manejado-proyecto caería');
    } catch (\Throwable $e) {
        $check(false, 'l9x la sección terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        \PiecesPHP\PublicSite\ResourceRegistry::swapForTesting($previousResources);
        \PiecesPHP\PublicSite\SiteContract::swapForTesting($previousContract);
        \PiecesPHP\PublicSite\SiteContract::swapHandledForTesting($previousHandled);
        $left6 = SiteImporter::removeTree($root6);
        $check($left6 === 0 && !is_dir($root6), 'z2 el temporal de [6] se borró', "{$left6} sin borrar");
    }

    //─── [7] Una lista que enlaza a fichas sin la ficha en el paquete: AVISO, no error (H763) ───────────────────────
    echoTerminal('[7] Una lista con {{url}} sin la página pcs-record de su recurso');
    if (!\Publications\PublicationsRoutes::ENABLE) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m f1-f3: esta instalación tiene Publicaciones apagado (PublicationsRoutes::ENABLE); el registro no tiene el recurso publications.");
    } else {
        $root7 = rtrim(sys_get_temp_dir(), '/') . '/zz-site-lint7-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $previousContract7 = \PiecesPHP\PublicSite\SiteContract::swapForTesting(null);
        $previousHandled7 = \PiecesPHP\PublicSite\SiteContract::swapHandledForTesting(null);
        try {
            $html7 = fn (string $body, string $head = ''): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title>{$head}<script src=\".pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n";
            //Nombre => [la lista de la portada, con ficha]
            $makePackage7 = function (string $name, string $list, bool $withRecord) use ($root7, $html7): string {
                $folder = "{$root7}/{$name}";
                SiteImporter::write("{$folder}/site/index.html", $html7($list));
                if ($withRecord) {
                    SiteImporter::write("{$folder}/site/noticia.html", $html7('<article data-pcs-record="publications"><template><h1>{{title}}</h1></template></article>', '<meta name="pcs-record" content="publications">'));
                }
                SiteImporter::write("{$folder}/pcs.json", '{"name":"zz-lint7","formatVersion":' . MarkRules::formatVersion() . ',"files":{}}');
                foreach (\PiecesPHP\PublicSite\DesignerKit::dataScripts() as $relative => $content) {
                    SiteImporter::write("{$folder}/site/{$relative}", $content);
                }
                return $folder;
            };
            $php7 = fn (string $folder): array => (new SiteImporter($folder, 'zz-lint7', "{$root7}/view", "{$root7}/statics", "{$root7}/backups"))->check();
            $of7 = function (array $problems, string $level, string $needle): array {
                $found = [];
                foreach ($problems as $p) {
                    if ($p['level'] === $level && ($needle === '' || str_contains($p['message'], $needle))) {
                        $found[] = "{$p['file']}:{$p['line']} {$p['message']}";
                    }
                }
                return $found;
            };
            $linked = '<div class="zz-lista" data-pcs-list="publications"><template><a href="{{url}}">{{title}}</a></template></div>';
            $without = $php7($makePackage7('sin-ficha', $linked, false));
            $warnings = $of7($without, 'aviso', 'no trae la ficha');
            $check($warnings === ['site/index.html:5 La lista data-pcs-list="publications" enlaza cada elemento con {{url}}, pero el paquete no trae la ficha de «publications»: el enlace abrirá la página de fábrica del módulo, no una del diseño.'] && $of7($without, 'error', '') === [], 'f1 lista de publications con {{url}} y sin página pcs-record: AVISO con la lista y el recurso, y el check no falla (cero errores)', (string) json_encode($without, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $with = $php7($makePackage7('con-ficha', $linked, true));
            $check($of7($with, 'aviso', 'no trae la ficha') === [] && $of7($with, 'error', '') === [], 'f2 la misma lista con la página pcs-record de publications en el paquete: sin aviso ni errores', (string) json_encode($with, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $plain = $php7($makePackage7('sin-enlace', '<pcs-list resource="publications"><template><p>{{title}}</p></template></pcs-list>', false));
            $check($of7($plain, 'aviso', 'no trae la ficha') === [] && $of7($plain, 'error', '') === [], 'f3 una lista sin {{url}} no enlaza fichas: sin aviso aunque no haya ficha', (string) json_encode($plain, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            $check(false, 'f9x la sección terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        } finally {
            \PiecesPHP\PublicSite\SiteContract::swapForTesting($previousContract7);
            \PiecesPHP\PublicSite\SiteContract::swapHandledForTesting($previousHandled7);
            $left7 = is_dir($root7) ? SiteImporter::removeTree($root7) : 0;
            $check($left7 === 0 && !is_dir($root7), 'z3 el temporal de [7] se borró', "{$left7} sin borrar");
        }
    }

    //─── [8] Lo que sirve el proyecto (served, H750): el mismo veredicto en las dos puertas ──────────────────────
    echoTerminal('[8] Los prefijos servidos: no se exigen en el paquete, y lo que intenta salirse sigue dando «no existe»');
    $root8 = rtrim(sys_get_temp_dir(), '/') . '/zz-site-lint8-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $previousContract8 = \PiecesPHP\PublicSite\SiteContract::swapForTesting(null);
    $previousHandled8 = \PiecesPHP\PublicSite\SiteContract::swapHandledForTesting(null);
    try {
        //Una referencia por línea (de la 5 a la 15) y el CSS; served, o no.
        $links = ['documentos/informe.pdf', '/documentos/sub/b.pdf?v=1#p', 'documentos/%2e%2e/app/x.php', 'documentos/../app/x.php', 'Documentos/x.pdf', 'documentos/', './documentos/x.pdf', 'documentos%2f..%2fapp/x', 'documentos\\..\\app\\x', 'documentos/%2E%2E/app/x', 'otros/x.pdf'];
        $makePackage8 = function (string $name, ?array $served) use ($root8, $links): string {
            $folder = "{$root8}/{$name}";
            $body = implode("\n", array_map(fn (string $href): string => '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '">x</a>', $links));
            SiteImporter::write("{$folder}/site/index.html", "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><link rel=\"stylesheet\" href=\"assets/css/s.css\"><script src=\".pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n");
            SiteImporter::write("{$folder}/site/assets/css/s.css", "body{background:url(../../documentos/fondo.jpg)}\n");
            $manifest = ['name' => 'zz-lint8', 'formatVersion' => MarkRules::formatVersion(), 'files' => new \stdClass()] + ($served === null ? [] : ['served' => $served]);
            SiteImporter::write("{$folder}/pcs.json", (string) json_encode($manifest));
            foreach (\PiecesPHP\PublicSite\DesignerKit::dataScripts() as $relative => $content) {
                SiteImporter::write("{$folder}/site/{$relative}", $content);
            }
            return $folder;
        };
        $php8 = fn (string $folder): array => (new SiteImporter($folder, 'zz-lint8', "{$root8}/view", "{$root8}/statics", "{$root8}/backups"))->check();
        $js8 = function (string $folder, string $source): array {
            $files = ['pcs.json' => ['text' => (string) file_get_contents("{$folder}/pcs.json")]];
            foreach (\PiecesPHP\PublicSite\PublicSite::filesIn("{$folder}/site") as $relative) {
                $files["site/{$relative}"] = ['text' => (string) file_get_contents("{$folder}/site/{$relative}")];
            }
            SiteImporter::write("{$folder}/../check-input.json", (string) json_encode(['check' => $source, 'files' => $files, 'rules' => MarkRules::rules()], JSON_UNESCAPED_UNICODE));
            $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg('const a=JSON.parse(require("fs").readFileSync(process.argv[1],"utf8")),m={exports:{}};new Function("module",a.check)(m);process.stdout.write(JSON.stringify(m.exports.run(a.files,a.rules).problems))') . ' ' . escapeshellarg("{$folder}/../check-input.json") . ' 2>&1'), true);
            return is_array($decoded) ? $decoded : [];
        };
        //Las líneas de la portada con error de referencia, y el error del CSS, de cada puerta.
        $verdict8 = function (array $problems): array {
            $lines = [];
            $css = [];
            foreach ($problems as $p) {
                if ($p['level'] === 'error' && $p['file'] === 'site/index.html' && (str_contains($p['message'], 'no existe') || str_contains($p['message'], 'mayúsculas'))) {
                    $lines[] = (int) $p['line'];
                }
                if ($p['level'] === 'error' && $p['file'] === 'site/assets/css/s.css') {
                    $css[] = $p['message'];
                }
            }
            sort($lines);
            return ['lines' => $lines, 'css' => $css];
        };
        $checkJs8 = (string) file_get_contents("{$kit}/pcs/check.js");
        $served8 = $makePackage8('con-served', ['documentos/']);
        $phpWith = $verdict8($php8($served8));
        $jsWith = $verdict8($js8($served8, $checkJs8));
        //5 y 6 se sirven; de la 7 a la 15, «no existe» (o mayúsculas): codificado, «..», «\», «./», el prefijo solo y otro.
        $expected = ['lines' => range(7, 15), 'css' => ['«../../documentos/fondo.jpg» es un archivo que sirve el proyecto, y una hoja de estilos de assets/ se copia tal cual: desde ahí no llega.']];
        $check($phpWith === $expected && $jsWith === $expected, 's1 con served: lo de documentos/ no se exige (líneas 5 y 6); «%2e%2e», «..», «%2f..%2f», «\..\», «./», mayúsculas, el prefijo solo y otra carpeta, «no existe»; el url() de una hoja de assets/, su error propio; igual en la importación y en CHECK.html', (string) json_encode(['php' => $phpWith, 'js' => $jsWith], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $plain8 = $makePackage8('sin-served', null);
        $phpWithout = $verdict8($php8($plain8));
        $jsWithout = $verdict8($js8($plain8, $checkJs8));
        $check($phpWithout['lines'] === range(5, 15) && $jsWithout === $phpWithout && count($phpWithout['css']) === 1 && str_contains($phpWithout['css'][0], 'no existe'), 's2 DISCRIMINANTE: sin served, las once dan «no existe» y el CSS también, en las dos', (string) json_encode(['php' => $phpWithout, 'js' => $jsWithout], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        //Canario: un check.js que no decodifica deja pasar «%2e%2e» como servido, y s1 caería.
        $noDecode = str_replace(".replace(/%([0-7][0-9a-fA-F])/g, function (all, hex) {\n\t\t\treturn String.fromCharCode(parseInt(hex, 16))\n\t\t})", '', $checkJs8);
        $check($noDecode !== $checkJs8 && !in_array(7, $verdict8($js8($served8, $noDecode))['lines'], true), 's9 CANARIO: check.js sin decodificar en servedPath() da por servido «documentos/%2e%2e/app/x.php» (línea 7), y s1 caería');
    } catch (\Throwable $e) {
        $check(false, 's9x la sección terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        \PiecesPHP\PublicSite\SiteContract::swapForTesting($previousContract8);
        \PiecesPHP\PublicSite\SiteContract::swapHandledForTesting($previousHandled8);
        $left8 = is_dir($root8) ? SiteImporter::removeTree($root8) : 0;
        $check($left8 === 0 && !is_dir($root8), 'z4 el temporal de [8] se borró', "{$left8} sin borrar");
    }

    //─── [8 bis] Un archivo de site/pages/ no se publica, y una página de la raíz que no se vería ──────────────────
    echoTerminal('[8 bis] Un archivo de site/pages/ fuera de src: el mismo error en las dos puertas; y los nombres de página que no se verían, al importar');
    $rootP = rtrim(sys_get_temp_dir(), '/') . '/zz-site-lintp-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $previousContractP = \PiecesPHP\PublicSite\SiteContract::swapForTesting(null);
    $previousHandledP = \PiecesPHP\PublicSite\SiteContract::swapHandledForTesting(null);
    $langByUrl = get_config('lang_by_url');
    try {
        $phpP = fn (): array => (new SiteImporter("{$rootP}/p", 'zz-lintp', "{$rootP}/view", "{$rootP}/statics", "{$rootP}/backups"))->check();
        SiteImporter::write("{$rootP}/p/pcs.json", '{"name":"zz-lintp","formatVersion":' . MarkRules::formatVersion() . ',"files":{}}');
        SiteImporter::write("{$rootP}/p/site/assets/s.css", "/* url(../pages/temas/f0.jpg) */\nbody{background:url(../pages/temas/f1.jpg)}\np{background:url('b.png')}\n");
        SiteImporter::write("{$rootP}/p/site/assets/b.png", $png);
        for ($i = 0; $i <= 9; $i++) {
            SiteImporter::write("{$rootP}/p/site/pages/temas/f{$i}.jpg", 'zz');
        }
        $htmlP = fn (string $body): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title></head>\n<body>\n{$body}\n</body>\n</html>\n";
        //Desde la raíz, lo mismo con su ruta; un <iframe> a otra página no cuenta.
        SiteImporter::write("{$rootP}/p/site/index.html", $htmlP('<img srcset="pages/temas/f2.jpg 2x" src="assets/b.png" alt=""><video poster="pages/temas/f3.jpg"></video><p style="background:url(pages/temas/f4.jpg)">x</p><iframe data-src="pages/temas/otra.html" title="ZZ"></iframe><img src="pages/temas/f8.jpg" alt="">'));
        SiteImporter::write("{$rootP}/p/site/pages/temas/otra.html", $htmlP('<p>ZZ</p>'));
        SiteImporter::write("{$rootP}/p/site/pages/temas/riego.html", $htmlP(implode("\n", [
            '<img srcset="../../assets/b.png 1x, f2.jpg 2x" src="../../assets/b.png" alt="">',
            '<video poster="./f3.jpg"></video>',
            '<p style="background:url(\'../temas/f4.jpg\')">x</p>',
            '<style>/* url(f0.jpg) */ p{background:url(f5.jpg)} i{background:url(../../assets/b.png)}</style>',
            '<img data-src="f6.jpg" data-srcset="f7.jpg 1x" src="../../assets/b.png" alt="">',
            '<img src="f8.jpg" srcset="f8.jpg 1x, f8.jpg 2x" alt="">',
            '<iframe data-src="otra.html" title="ZZ"></iframe>',
            '<img srcset="no-esta.jpg 1x, {{foto}} 2x" src="../../assets/b.png" alt="">',
            '<img data-pcs-image="logo" srcset="f9.jpg 2x" src="f9.jpg" alt="">',
        ])));
        $inPages = function (?array $problems): array {
            $found = [];
            foreach ($problems ?? [] as $p) {
                if ($p['level'] === 'error' && str_contains($p['message'], 'está en site/pages/, y de ahí solo') && $p['fix'] === 'Muévelo a site/assets/ y cambia la ruta.') {
                    $found[] = "{$p['file']}:{$p['line']} " . explode('»', explode('«', $p['message'])[1])[0];
                }
            }
            sort($found);
            return $found;
        };
        $riego = 'site/pages/temas/riego.html';
        $wanted = ['site/assets/s.css:2 ../pages/temas/f1.jpg', 'site/index.html:5 pages/temas/f2.jpg', 'site/index.html:5 pages/temas/f3.jpg', 'site/index.html:5 pages/temas/f4.jpg', 'site/index.html:5 pages/temas/f8.jpg', "{$riego}:10 f8.jpg", "{$riego}:5 f2.jpg", "{$riego}:6 ./f3.jpg", "{$riego}:7 ../temas/f4.jpg", "{$riego}:8 f5.jpg", "{$riego}:9 f6.jpg", "{$riego}:9 f7.jpg"];
        $gotPhp = $inPages($phpP());
        $gotJs = $inPages($js6("{$rootP}/p", $checkJs6));
        $check($gotPhp === $wanted && $gotJs === $wanted, 'p1 srcset, poster, data-src, y las url() de style, de <style> y de una hoja de assets/: el error de src, en las dos puertas; también desde la raíz; no lo comentado, una página ni lo que pone una marca', (string) json_encode(['php' => $gotPhp, 'js' => $gotJs], JSON_UNESCAPED_SLASHES));
        $withoutInPages = str_replace("\t\t\t\t\t\tinPages(SITE + path, node, base)\n", '', $checkJs6);
        $check($withoutInPages !== $checkJs6 && count($inPages($js6("{$rootP}/p", $withoutInPages))) === 3, 'p1b CANARIO: check.js sin inPages() solo ve el src y la hoja, y p1 caería');

        //60.000 direcciones en un srcset: se cuentan las búsquedas con indexOf en la lista, que la recorren entera.
        $many = implode(',', array_map(fn (int $n): string => "g{$n}.jpg", range(1, 60000)));
        $input = "{$rootP}/muchas.json";
        SiteImporter::write($input, (string) json_encode(['check' => $checkJs6, 'files' => ['site/index.html' => ['text' => $htmlP('')], 'site/pages/temas/riego.html' => ['text' => $htmlP("<img src=\"../../assets/b.png\" srcset=\"{$many}\" alt=\"\">")]], 'rules' => MarkRules::rules()], JSON_UNESCAPED_UNICODE));
        $scans = trim((string) shell_exec('node -e ' . escapeshellarg('const a=JSON.parse(require("fs").readFileSync(process.argv[1],"utf8")),m={exports:{}},i=Array.prototype.indexOf;let n=0;Array.prototype.indexOf=function(){if(this.length>1000)n++;return i.apply(this,arguments)};new Function("module",a.check)(m);m.exports.run(a.files,a.rules);process.stdout.write("n="+n)') . ' ' . escapeshellarg($input) . ' 2>&1'));
        $check($scans === 'n=0', 'p1c un srcset con 60.000 direcciones no se busca a sí mismo por cada una en CHECK.html', mb_substr($scans, 0, 300));

        \PiecesPHP\Core\Config::set_config('lang_by_url', true);
        $default = \PiecesPHP\Core\Config::get_default_lang();
        $others = array_values(array_diff(\PiecesPHP\Core\Config::get_allowed_langs(), [$default]));
        foreach (array_merge([$default], $others, PublicSite::SERVED_RESERVED, ['zz-normal']) as $name) {
            SiteImporter::write("{$rootP}/p/site/{$name}.html", $htmlP("<p>{$name}</p>"));
        }
        $hiddenPages = function (?array $problems, string $level): array {
            $found = [];
            foreach ($problems ?? [] as $p) {
                if ($p['level'] === $level && str_contains($p['message'], 'no se verá en ')) {
                    $found[] = basename($p['file'], '.html');
                }
            }
            sort($found);
            return $found;
        };
        $wantedHidden = array_merge($others, PublicSite::SERVED_RESERVED);
        sort($wantedHidden);
        $problemsP = $phpP();
        $check($hiddenPages($problemsP, 'aviso') === $wantedHidden && $hiddenPages($problemsP, 'error') === [] && $hiddenPages($js6("{$rootP}/p", $checkJs6), 'aviso') === [], 'p2 una página de la raíz con el nombre de otro idioma del sitio o de una carpeta de la aplicación: aviso al importar, y nada en CHECK.html; la del idioma principal, sin aviso', (string) json_encode([$hiddenPages($problemsP, 'aviso'), $wantedHidden]));
        SiteImporter::write("{$rootP}/p/site/app.html", str_replace('</title>', '</title><meta name="pcs-record" content="zz-items">', $htmlP('<p>ficha</p>')));
        $check($hiddenPages($phpP(), 'aviso') === array_values(array_diff($wantedHidden, ['app'])), 'p2b una ficha no se sirve en la dirección de su nombre: sin aviso');
        SiteImporter::write("{$rootP}/p/site/app.html", $htmlP('<p>app</p>'));
        \PiecesPHP\Core\Config::set_config('lang_by_url', false);
        $check($hiddenPages($phpP(), 'aviso') === array_values(array_diff($wantedHidden, $others)), 'p3 sin el idioma en la dirección, la que se llama como un idioma se ve: sin aviso');
    } catch (\Throwable $e) {
        $check(false, 'p9x la sección terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        \PiecesPHP\Core\Config::set_config('lang_by_url', $langByUrl);
        \PiecesPHP\PublicSite\SiteContract::swapForTesting($previousContractP);
        \PiecesPHP\PublicSite\SiteContract::swapHandledForTesting($previousHandledP);
        $leftP = is_dir($rootP) ? SiteImporter::removeTree($rootP) : 0;
        $check($leftP === 0 && !is_dir($rootP), 'z5 el temporal de [8 bis] se borró', "{$leftP} sin borrar");
    }
    $check(PublicSite::servedPrefixes(["documentos/\n", 'documentos/']) === ['documentos/'], 's10 un prefijo servido con un salto de línea al final no vale');

    //─── [9] Lo que statics/.htaccess niega no se importa ────────────────────────────────────────────────────────────
    echoTerminal('[9] Todo lo que niega statics/.htaccess, MarkRules lo rechaza');
    //Los nombres de archivo que niega un .htaccess, sacados de sus propias expresiones: cada palabra, al final, a mitad y sola.
    $deniedNames = function (string $htaccess): array {
        $names = [];
        $silent = [];
        //RETORNO-IGNORADO: sin coincidencias, la prueba cae abajo.
        preg_match_all('~<FilesMatch "([^"]+)">(.*?)</FilesMatch>~s', $htaccess, $blocks, PREG_SET_ORDER);
        foreach ($blocks as [, $pattern, $body]) {
            if (!str_contains($body, 'Require all denied')) {
                continue;
            }
            //RETORNO-IGNORADO: sin coincidencias, la prueba cae abajo.
            preg_match_all('/[a-z0-9_~-]+/i', (string) preg_replace('/\(\?i\)|\[[^\]]*\]|\\\\/', ' ', $pattern), $words);
            $found = [];
            foreach (array_unique($words[0]) as $word) {
                foreach ([$word, ...array_map(fn (int $digit): string => $word . $digit, range(0, 9)), strtoupper($word)] as $form) {
                    foreach (["zz.{$form}", "zz.{$form}.txt", "zz.css.{$form}", "zz.js.{$form}", "zz.js.{$form}.txt", $form, ".{$form}", "{$form}.ini", ".{$form}.ini"] as $name) {
                        if (preg_match('~' . str_replace('~', '\~', $pattern) . '~', $name) === 1) {
                            $found[$name] = true;
                        }
                    }
                }
            }
            if ($found === []) {
                $silent[] = $pattern;
            }
            $names += $found;
        }
        return ['names' => array_map(strval(...), array_keys($names)), 'silent' => $silent, 'blocks' => count($blocks)];
    };
    $admitted = fn (string $htaccess): array => array_values(array_filter($deniedNames($htaccess)['names'], fn (string $name): bool => !MarkRules::isForbiddenPath("assets/{$name}") || MarkRules::forbiddenFileProblem("assets/{$name}") === null));
    $htaccess = (string) file_get_contents(basepath('statics/.htaccess'));
    $denied = $deniedNames($htaccess);
    $check($denied['silent'] === [] && count($denied['names']) > 60 && array_diff(['zz.php', 'zz.php7.txt', 'zz.var', 'zz.var.txt', 'zz.map', 'zz.js.map.txt', 'zz.inc', 'zz.php~', 'php.ini', '.user.ini'], $denied['names']) === [], 'h2 los nombres salen de todos los bloques que niegan algo', (string) json_encode($denied, JSON_UNESCAPED_SLASHES));
    $check($admitted($htaccess) === [], 'h3 MarkRules rechaza todo lo que niega statics/.htaccess', (string) json_encode($admitted($htaccess)));
    $check($admitted(str_replace('|asis|', '|asis|zzz|', $htaccess)) === ['zz.zzz', 'zz.zzz.txt', 'zz.css.zzz', 'zz.js.zzz', 'zz.js.zzz.txt', '.zzz', '.zzz.ini', 'zz.ZZZ', 'zz.ZZZ.txt', 'zz.css.ZZZ', 'zz.js.ZZZ', 'zz.js.ZZZ.txt', '.ZZZ', '.ZZZ.ini'], 'h4 DISCRIMINANTE: con una extensión más en el .htaccess, h3 cae', (string) json_encode($admitted(str_replace('|asis|', '|asis|zzz|', $htaccess))));
    $more = ['zz.php12', 'zz.php56.txt', 'zz.phtm', 'zz.fcgi.txt', 'Inter.var.woff2', 'zz.asis.txt', 'zz.php_', 'zz.php~', 'zz.php-dist', 'zz.INC', 'php.ini'];
    $fine = ['zz.css.map', 'zz.js.map', 'zz.min.js.map', 'Inter-var.woff2', 'zz.include', 'zz.inc.txt', 'variable.css', 'zz.mapa.css', 'zz-php.css', 'phpinfo.css'];
    $check(array_filter($more, fn (string $name): bool => !MarkRules::isForbiddenPath("assets/{$name}")) === [] && array_filter($fine, fn (string $name): bool => MarkRules::isForbiddenPath("assets/{$name}")) === [], 'h5 y los nombres de más que se piden; los mapas de CSS y JS y los que solo se parecen, no');
    //Sin las reglas, el suelo solo; y los textos: ejecutable si se ejecutaría, y si solo se niega, que no se vería.
    $floorOnly = array_filter([...$denied['names'], ...$more], fn (string $name): bool => !MarkRules::isForbiddenPath("assets/{$name}", []));
    $textOf = fn (string $name): string => (string) (MarkRules::forbiddenFileProblem("assets/{$name}")['message'] ?? '');
    $check($floorOnly === [] && str_contains($textOf('zz.php'), 'podría ejecutarlo') && str_contains($textOf('zz.map.php'), 'podría ejecutarlo') && str_contains($textOf('Inter.var.woff2'), 'no se vería') && str_contains((string) (MarkRules::forbiddenFileProblem('assets/Inter.var.woff2')['fix'] ?? ''), '«Inter-var.woff2»') && $textOf('zz.css') === '', 'h6 el suelo lo cubre todo sin las reglas, y cada uno con su texto', (string) json_encode(array_values($floorOnly)));
    $forbiddenPhp = [];
    $forbiddenFiles = ['site/index.html' => ['text' => $head . '</body></html>']];
    foreach (array_unique([...$denied['names'], ...$more, ...$fine]) as $name) {
        $problem = $name[0] === '.' ? null : MarkRules::forbiddenFileProblem("assets/{$name}");
        if ($problem !== null) {
            $forbiddenPhp["site/assets/{$name}"] = "{$problem['message']} {$problem['fix']}";
        }
        $forbiddenFiles["site/assets/{$name}"] = ['text' => ''];
    }
    $forbiddenJs = array_column(array_map(fn (array $p): array => [$p['file'], "{$p['message']} {$p['fix']}"], array_filter($runCheck($forbiddenFiles), fn (array $p): bool => str_contains($p['message'], 'no se admite'))), 1, 0);
    ksort($forbiddenPhp);
    ksort($forbiddenJs);
    $check(count($forbiddenPhp) > 60 && $forbiddenPhp === $forbiddenJs, 'h7 PARIDAD: los mismos nombres y los mismos textos en CHECK', (string) json_encode([array_diff_assoc($forbiddenPhp, $forbiddenJs), array_diff_assoc($forbiddenJs, $forbiddenPhp)], JSON_UNESCAPED_UNICODE));

    //─── [10] El tope de una página y lo que gasta la comprobación ───────────────────────────────────────────────────
    echoTerminal('[10] Una página de más de 2 MB no se mira, y el gasto crece con la página, no con su cuadrado');
    $limitBytes = (int) MarkRules::rules()['pageMaxBytes'];
    $sizes = ['index.html' => $limitBytes, 'parts/menu.html' => $limitBytes + 1, 'otra/ZZ.HTM' => $limitBytes + 1, 'assets/doc.Html' => $limitBytes + 1, 'assets/video.mp4' => $limitBytes * 9, '.pcs/x.html' => $limitBytes * 9];
    $bigPhp = MarkRules::oversizedPages($sizes);
    $bigText = 'Esta página pasa de 2 MB.';
    $check($limitBytes === 2097152 && array_column($bigPhp, 'file') === ['site/assets/doc.Html', 'site/otra/ZZ.HTM', 'site/parts/menu.html'] && array_unique(array_column($bigPhp, 'message')) === [$bigText] && array_unique(array_column($bigPhp, 'level')) === ['error'], 't1 .html y .htm en cualquier carpeta y sin distinguir mayúsculas; justo 2 MB, un vídeo y lo oculto, no', (string) json_encode($bigPhp, JSON_UNESCAPED_UNICODE));
    $bigFiles = [];
    foreach ($sizes as $path => $size) {
        $bigFiles["site/{$path}"] = ['text' => '<img src="no-esta.png">', 'size' => $size];
    }
    $bigJs = $runCheck($bigFiles);
    $check($bigJs === $bigPhp, 't2 PARIDAD: lo mismo en CHECK, que tampoco mira nada más', (string) json_encode($bigJs, JSON_UNESCAPED_UNICODE));
    $bigFiles = array_map(fn (array $file): array => ['size' => min($file['size'], $limitBytes)] + $file, $bigFiles);
    $check(!str_contains((string) json_encode($runCheck($bigFiles), JSON_UNESCAPED_UNICODE), $bigText) && $has($runCheck($bigFiles), 'error', 'site/index.html', 1, 'no-esta.png'), 't3 y con 2 MB justos se comprueba como siempre');

    $spending = [
        'página normal de 1 MB' => str_repeat("<p>texto <b>x</b>\n</p>\n", 45000),
        'enlaces sin cerrar' => str_repeat('<a href="#x">x ', 4000),
        'campos anidados' => str_repeat('<div class="field">', 4000) . 'x' . str_repeat('</div>', 4000),
        'anidado hondo' => str_repeat("<b>\n", 40000) . 'x' . str_repeat('</b>', 40000),
        'cierres sin pareja' => str_repeat('<b>', 20000) . str_repeat('</i>', 20000),
        'formularios sin cerrar' => str_repeat('<form action="/x">', 20000),
        'estilos' => str_repeat('<style></style>', 20000),
        'etiquetas sin cerrar' => str_repeat('<a ', 300000),
        'comillas sin cerrar' => str_repeat('<a x=" ', 200000),
        'plantillas' => str_repeat('<template>', 20000),
        'noscript' => str_repeat('<noscript>', 20000),
        'dibujos con título' => str_repeat('<svg>', 20000) . str_repeat('<title>x</title>', 20000),
    ];
    $slow = [];
    foreach ($spending as $name => $body) {
        $started = hrtime(true);
        $spentProblems = count(SiteLint::problems(['index.html' => ['text' => $head . $body, 'size' => strlen($head . $body)]]));
        $php = (hrtime(true) - $started) / 1e9;
        $started = hrtime(true);
        try {
            $runCheck(['site/index.html' => ['text' => $head . $body]]);
            $js = (hrtime(true) - $started) / 1e9;
        } catch (\RuntimeException) {
            //check.js agotó la pila o la memoria.
            $js = INF;
        }
        if ($php > 4 || $js > 6 || $spentProblems > 20001) {
            $slow[$name] = [round($php, 1), (string) round($js, 1), $spentProblems];
        }
    }
    $cssStarted = hrtime(true);
    $cssProblems = SiteLint::problems(['assets/a.css' => ['text' => str_repeat('url(', 100000) . "url('b.png')", 'size' => 1]]);
    $check($slow === [] && count($cssProblems) === 1 && (hrtime(true) - $cssStarted) / 1e9 < 4, 't4 ' . count($spending) . ' páginas hechas para gastar y una hoja de url() sin cerrar: cada una, en segundos, en las dos puertas (antes, minutos o la pila agotada)', (string) json_encode([$slow, count($cssProblems)], JSON_UNESCAPED_UNICODE));

    return $balance();

})->setDescription('Lo que dicen CHECK y la importación más allá de las marcas: el diseño sin adaptar, la «İ», los comentarios, la ruta disfrazada, las exclusiones de los bloques, y mayúsculas, archivos que no existen, guiones, peso de las imágenes y lo manejado, con el mismo veredicto en PHP y en check.js')->setEffects([CliActions::EFFECT_FILES])->register();
