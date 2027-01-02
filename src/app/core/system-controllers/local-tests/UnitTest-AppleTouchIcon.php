<?php

//El apple-touch-icon de las vistas públicas (H673): 180×180, fondo blanco opaco y sale del favicon público; no se rehace
//en cada petición. Opciones solo en memoria; trabaja en una carpeta canario propia y las subidas reales quedan EXACTAS.
//@areas src/app/classes/PiecesPHP/Settings/
//@lane alone exige que statics/uploads/settings no cambie, y otras escriben ahí

use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/apple-touch-icon', function ($args) {

    echoTerminal("\e[33m[TEST:AppleTouchIcon] El apple-touch-icon, derivado del favicon público\e[39m");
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

    $brandRelative = SettingsController::SETTINGS_UPLOADS_FOLDER . '/brand';
    $brandFolder = basepath($brandRelative);
    //H760: makeAppleTouchIcon() retira los iconos más viejos que su favicon, sin mirar opciones. Los casos van a una
    //carpeta canario propia; en brand/ solo entran las cabeceras, con un favicon de fecha 1970 que no retira nada real.
    $canaryType = 'zz-apple-canario-' . bin2hex(random_bytes(3));
    $canaryRelative = SettingsController::SETTINGS_UPLOADS_FOLDER . "/{$canaryType}";
    $canaryFolder = basepath($canaryRelative);
    $settingsRoot = basepath(SettingsController::SETTINGS_UPLOADS_FOLDER);
    //Foto de solo lectura de las subidas de Configuración: ruta, tipo, sha1 y mtime (filetype() no sigue enlaces).
    $settingsPhoto = function () use ($settingsRoot): array|string {
        clearstatcache();
        $photo = [];
        $pending = [$settingsRoot];
        while ($pending !== []) {
            $folder = (string) array_pop($pending);
            $names = is_dir($folder) && !is_link($folder) ? scandir($folder) : [];
            if ($names === false) {
                return "no se puede leer: {$folder}";
            }
            foreach (array_diff($names, ['.', '..']) as $name) {
                $path = "{$folder}/{$name}";
                $type = @filetype($path);
                if ($type === false || $type === 'link') {
                    return ($type === false ? 'sin tipo: ' : 'enlace simbólico: ') . $path;
                }
                $hash = $type === 'file' ? @sha1_file($path) : $type;
                $mtime = $type === 'file' ? @filemtime($path) : 0;
                if ($hash === false || $mtime === false) {
                    return "no se puede leer: {$path}";
                }
                $photo[$path] = $type === 'file' ? "file {$hash} {$mtime}" : $type;
                if ($type === 'dir') {
                    $pending[] = $path;
                }
            }
        }
        ksort($photo);
        return $photo;
    };
    $hasMethod = method_exists(SettingsController::class, 'appleTouchIcon');
    if (!$check(function_exists('imagecreatetruecolor') && (is_dir($brandFolder) || SettingsController::makeGroupWritableFolder($brandFolder)) && !PublicSite::isGlobalExcluded('favicon'), 'banco: GD, la carpeta de marca y el favicon sin excluir')) {
        return $balance();
    }
    $photoBefore = $settingsPhoto();
    if (!$check(is_array($photoBefore), 'banco: las subidas de Configuración no tienen enlaces simbólicos ni nada ilegible (foto de solo lectura: ' . (is_array($photoBefore) ? count($photoBefore) : 0) . ' entradas)', is_string($photoBefore) ? $photoBefore : '') || !is_array($photoBefore)) {
        return $balance();
    }
    if (!$check(!file_exists($canaryFolder) && !is_link($canaryFolder) && @mkdir($canaryFolder, 0775), 'banco: la carpeta canario es nueva y propia', $canaryFolder)) {
        return $balance();
    }
    $check($hasMethod, 'banco: existe SettingsController::appleTouchIcon()');
    //Cada llamada es una petición nueva: sin la memoria de la anterior. Sin el método, cada caso cae por su cuenta.
    $request = function (?string $type = null) use ($hasMethod, $canaryType): ?string {
        SettingsController::clearBrandImageCache();
        return $hasMethod ? SettingsController::appleTouchIcon($type ?? $canaryType) : null;
    };

    $icons = function () use ($canaryFolder): array {
        clearstatcache();
        return glob("{$canaryFolder}/apple-touch-icon-*") ?: [];
    };
    $folderMtime = function () use ($canaryFolder): int|false {
        clearstatcache();
        return filemtime($canaryFolder);
    };
    $faviconBefore = get_config('favicon');
    $realFavicon = is_string($faviconBefore) && is_file(basepath($faviconBefore)) ? basepath($faviconBefore) : null;
    $realFaviconHash = $realFavicon !== null ? sha1_file($realFavicon) : null;
    $temporaryRoot = rtrim(sys_get_temp_dir(), '/') . '/zz-apple-touch-icon-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $lockedType = 'zz-apple-locked-' . bin2hex(random_bytes(3));
    $lockedFolder = basepath(SettingsController::SETTINGS_UPLOADS_FOLDER . "/{$lockedType}");
    $bracketType = 'zz-apple-[g]-' . bin2hex(random_bytes(3));
    $outsideType = '../zz-apple-out-' . bin2hex(random_bytes(3));
    $outsideFolder = basepath(SettingsController::SETTINGS_UPLOADS_FOLDER . "/{$outsideType}");
    $bracketFolder = basepath(SettingsController::SETTINGS_UPLOADS_FOLDER . "/{$bracketType}");
    $logFile = rtrim((string) constant('LOG_ERRORS_PATH'), '/\\') . '/error.log.jsonl';
    $logCount = function (string $needle) use ($logFile): int {
        clearstatcache();
        $lines = is_file($logFile) ? (file($logFile) ?: []) : [];
        return count(array_filter($lines, fn (string $line): bool => str_contains($line, $needle)));
    };

    //Un favicon de prueba: 64×64; con $transparent, fondo transparente y un cuadro de color en el centro; si no, todo de color.
    $makeFavicon = function (array $rgb, bool $transparent) use ($canaryRelative): string {
        $relative = $canaryRelative . '/zz-favicon-apple-' . bin2hex(random_bytes(4)) . '.png';
        $image = imagecreatetruecolor(64, 64);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, $transparent ? 127 : 0));
        imagefilledrectangle($image, $transparent ? 16 : 0, $transparent ? 16 : 0, $transparent ? 47 : 63, $transparent ? 47 : 63, (int) imagecolorallocatealpha($image, $rgb[0], $rgb[1], $rgb[2], 0));
        //RETORNO-IGNORADO: lo comprueba el is_file() del caso.
        imagepng($image, basepath($relative));
        return $relative;
    };
    //El color de un píxel: [r, g, b, alfa de GD (0 opaco, 127 transparente)].
    $pixel = function (string $relative, int $x, int $y): array {
        $image = @imagecreatefrompng(basepath($relative));
        if ($image === false) {
            return [];
        }
        $color = imagecolorat($image, $x, $y);
        if ($color === false) {
            return [];
        }
        return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF, ($color >> 24) & 0x7F];
    };
    $white = [255, 255, 255, 0];
    $pattern = '#^' . preg_quote($canaryRelative, '#') . '/apple-touch-icon-[0-9a-f]{10}-[0-9a-f]{10}\.png$#';

    try {
        echoTerminal('[a] Un favicon opaco, todo rojo');
        $red = $makeFavicon([255, 0, 0], false);
        set_config('favicon', $red);
        $a = $request();
        $check(is_string($a) && preg_match($pattern, $a) === 1 && is_file(basepath($a)), 'a1 se genera en las subidas (la carpeta canario), apple-touch-icon-<favicon>-<huella>.png', var_export($a, true));
        $size = is_string($a) ? @getimagesize(basepath($a)) : false;
        $check(is_array($size) && $size[0] === 180 && $size[1] === 180 && $size['mime'] === 'image/png', 'a2 PNG de 180×180', var_export($size, true));
        $corners = is_string($a) ? [$pixel($a, 0, 0), $pixel($a, 179, 0), $pixel($a, 0, 179), $pixel($a, 179, 179)] : [];
        $check($corners === [$white, $white, $white, $white], 'a3 DISCRIMINANTE: las cuatro esquinas son opacas y blancas (iOS pinta de negro lo transparente)', (string) json_encode($corners));
        $margin = is_string($a) ? [$pixel($a, 10, 90), $pixel($a, 90, 90), $pixel($a, 30, 90)] : [];
        $check(($margin[0] ?? null) === $white && ($margin[1] ?? null) === [255, 0, 0, 0] && ($margin[2] ?? null) === [255, 0, 0, 0], 'a4 el favicon, centrado y con margen blanco: blanco a 10 px del borde, rojo en el centro y a 30 px', (string) json_encode($margin));

        echoTerminal('[b] Otro favicon, transparente con un cuadro azul');
        $blue = $makeFavicon([0, 0, 255], true);
        set_config('favicon', $blue);
        $b = $request();
        $check(is_string($b) && preg_match($pattern, $b) === 1 && $b !== $a && is_file(basepath($b)), 'b1 DISCRIMINANTE: al cambiar el favicon cambia el icono', var_export([$a, $b], true));
        $check(is_string($b) && $pixel($b, 90, 90) === [0, 0, 255, 0] && $pixel($b, 40, 40) === $white && $pixel($b, 0, 0) === $white, 'b2 azul en el centro; lo transparente del favicon queda blanco opaco, no negro', is_string($b) ? (string) json_encode([$pixel($b, 90, 90), $pixel($b, 40, 40)]) : '');
        $check(is_string($a) && !is_file(basepath($a)), 'b3 el icono del favicon anterior, más viejo que el nuevo, se retira', var_export($a, true));

        echoTerminal('[c] La segunda petición no escribe');
        $listing = $icons();
        $mtimeBefore = $folderMtime();
        sleep(1);
        $c = $request();
        $check($c === $b && $icons() === $listing && $folderMtime() === $mtimeBefore, 'c1 DISCRIMINANTE: la misma ruta y la carpeta sin tocar (su mtime igual tras 1 s: ni un temporal creado y borrado)', var_export([$mtimeBefore, $folderMtime()], true));
        if (is_string($b)) {
            //RETORNO-IGNORADO: lo comprueban c2 y c3.
            unlink(basepath($b));
        }
        $memorized = $hasMethod ? SettingsController::appleTouchIcon($canaryType) : null;
        $check($memorized === $b && is_string($b) && !is_file(basepath($b)), 'c2 en la misma petición se memoriza: sin otro glob ni otra generación', var_export($memorized, true));
        $c3 = $request();
        $check($c3 === $b && is_string($c3) && is_file(basepath($c3)), 'c3 en la petición siguiente, si falta el archivo, se rehace', var_export($c3, true));

        echoTerminal('[d] Un favicon que no se puede usar');
        $svg = $canaryRelative . '/zz-favicon-apple-' . bin2hex(random_bytes(4)) . '.svg';
        //RETORNO-IGNORADO: sin el archivo, d1 y d4 dan lo mismo; d2 mira la marca.
        file_put_contents(basepath($svg), '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');
        set_config('favicon', $svg);
        $beforeSvg = $icons();
        $logsBefore = $logCount($svg);
        $d1 = $request();
        $afterFirst = $icons();
        $markers = array_values(array_diff($afterFirst, $beforeSvg));
        clearstatcache();
        $markerMtime = isset($markers[0]) ? filemtime($markers[0]) : false;
        sleep(1);
        $d2 = $request();
        clearstatcache();
        $check($d1 === null && $d2 === null, 'd1 con un SVG no hay icono, sin excepción', var_export([$d1, $d2], true));
        $check(count($markers) === 1 && str_ends_with($markers[0], '.failed') && $icons() === $afterFirst && filemtime($markers[0]) === $markerMtime, 'd2 DISCRIMINANTE: una marca, que la petición siguiente no reescribe (su mtime igual tras 1 s)', (string) json_encode([$markers, $markerMtime, isset($markers[0]) ? filemtime($markers[0]) : null]));
        $check($logCount($svg) - $logsBefore === 1, 'd3 y se registra una sola vez', (string) ($logCount($svg) - $logsBefore));
        $check(is_string($b) && is_file(basepath($b)), 'd4 si la generación falla no se retira nada: el icono anterior sigue', var_export($b, true));
        set_config('favicon', $canaryRelative . '/zz-favicon-apple-no-existe.png');
        $check($request() === null, 'd5 con un favicon que no existe, tampoco');
        $withoutIcon = SiteRenderer::faviconTag();
        $check(str_contains($withoutIcon, 'rel="icon"') && !str_contains($withoutIcon, 'apple-touch-icon'), 'd6 sin icono, faviconTag() pinta solo el favicon', $withoutIcon);

        echoTerminal('[s] La subida pasa el favicon NUEVO');
        set_config('favicon', $red);
        $green = $makeFavicon([0, 160, 0], false);
        SettingsController::clearBrandImageCache();
        $hooked = $hasMethod ? SettingsController::makeAppleTouchIcon($green, $canaryType) : null;
        $check(is_string($hooked) && $pixel($hooked, 90, 90) === [0, 160, 0, 0] && get_config('favicon') === $red, 's1 DISCRIMINANTE: makeAppleTouchIcon() con la ruta nueva genera el de esa ruta aunque la opción en memoria siga con la vieja', is_string($hooked) ? (string) json_encode($pixel($hooked, 90, 90)) : var_export($hooked, true));
        $controller = (string) file_get_contents((new \ReflectionClass(SettingsController::class))->getFileName() ?: '');
        $check(str_contains($controller, 'self::makeAppleTouchIcon($relativePath);'), 's2 y la subida del favicon le pasa la ruta que acaba de guardar ($relativePath)');

        echoTerminal('[o] Una petición con la configuración rancia');
        $older = $makeFavicon([128, 0, 128], false);
        //RETORNO-IGNORADO: lo comprueba o1 con el mtime.
        touch(basepath($older), time() - 100);
        $newer = $makeFavicon([0, 128, 128], false);
        set_config('favicon', $newer);
        $newerIcon = $request();
        SettingsController::clearBrandImageCache();
        $olderIcon = $hasMethod ? SettingsController::makeAppleTouchIcon($older, $canaryType) : null;
        clearstatcache();
        $check(is_string($newerIcon) && is_string($olderIcon) && $newerIcon !== $olderIcon && is_file(basepath($newerIcon)) && is_file(basepath($olderIcon)) && filemtime(basepath($older)) < filemtime(basepath($newerIcon)), 'o1 DISCRIMINANTE: generar el icono de un favicon más viejo no borra el del favicon más nuevo', (string) json_encode([$newerIcon, $olderIcon, is_string($newerIcon) && is_file(basepath($newerIcon))]));

        echoTerminal('[x] Un tipo que sale de las subidas');
        $error = '';
        $outside = [];
        try {
            set_config('favicon', $blue);
            $outside[] = $request($outsideType);
            SettingsController::clearBrandImageCache();
            $outside[] = $hasMethod ? SettingsController::makeAppleTouchIcon($blue, $outsideType) : null;
        } catch (\Throwable $t) {
            $error = get_class($t) . ': ' . $t->getMessage();
        }
        $check($error === '' && $outside === [null, null] && !file_exists($outsideFolder), 'x1 DISCRIMINANTE: con «../zz» como tipo, null y nada escrito fuera de las subidas', $error . ' ' . (string) json_encode($outside));

        echoTerminal('[w] Una carpeta sin escritura');
        if (!mkdir($lockedFolder, 0775) || !chmod($lockedFolder, 0555)) {
            $check(false, 'w0 banco: carpeta zz- de solo lectura', $lockedFolder);
        } else {
            set_config('favicon', $blue);
            $lockedLogs = $logCount($lockedFolder);
            $error = '';
            $results = [];
            try {
                $results[] = $request($lockedType);
                $results[] = $request($lockedType);
            } catch (\Throwable $t) {
                $error = get_class($t) . ': ' . $t->getMessage();
            }
            clearstatcache();
            $check($error === '' && $results === [null, null], 'w1 DISCRIMINANTE: sin icono, sin aviso de PHP ni excepción', $error);
            $check((glob("{$lockedFolder}/*") ?: []) === [] && $logCount($lockedFolder) - $lockedLogs === 1, 'w2 nada escrito, y registrado una sola vez en el proceso aunque no quepa la marca', (string) ($logCount($lockedFolder) - $lockedLogs));
        }

        echoTerminal('[t] Los topes, antes de decodificar');
        //Leídos con defined(): sin las constantes, los casos caen por su cuenta en vez de tumbar la suite.
        $maxPixels = defined(SettingsController::class . '::APPLE_TOUCH_ICON_MAX_PIXELS') ? (int) constant(SettingsController::class . '::APPLE_TOUCH_ICON_MAX_PIXELS') : 2048 * 2048;
        $maxBytes = defined(SettingsController::class . '::APPLE_TOUCH_ICON_MAX_BYTES') ? (int) constant(SettingsController::class . '::APPLE_TOUCH_ICON_MAX_BYTES') : 5 * 1024 * 1024;
        //De paleta: 2049×2049 son unos 4 MiB al fabricarlo; un píxel por encima del tope de área.
        $bigRelative = $canaryRelative . '/zz-favicon-apple-big-' . bin2hex(random_bytes(4)) . '.png';
        $big = imagecreate(2049, 2049);
        imagecolorallocate($big, 200, 0, 0);
        //RETORNO-IGNORADO: lo comprueba t1 (sin archivo no hay marca nueva por tope).
        imagepng($big, basepath($bigRelative));
        unset($big);
        $beforeBig = $icons();
        set_config('favicon', $bigRelative);
        $t1 = $request();
        $bigMarkers = array_values(array_diff($icons(), $beforeBig));
        $check(2049 * 2049 > $maxPixels && $t1 === null && count($bigMarkers) === 1 && str_ends_with($bigMarkers[0], '.failed'), 't1 DISCRIMINANTE: un PNG válido de 2049×2049 (más de 2048×2048 px) no se decodifica: null y su marca .failed', (string) json_encode([$t1, $bigMarkers]));
        //Un favicon de 64×64 que pesa más del tope de bytes: GD lo leería (lo que sobra va tras el IEND).
        $heavy = $makeFavicon([0, 0, 255], false);
        //RETORNO-IGNORADO: lo comprueba t2 con el tamaño.
        file_put_contents(basepath($heavy), str_repeat("\0", $maxBytes), \FILE_APPEND);
        $beforeHeavy = $icons();
        set_config('favicon', $heavy);
        $t2 = $request();
        $heavyMarkers = array_values(array_diff($icons(), $beforeHeavy));
        clearstatcache();
        $check((int) filesize(basepath($heavy)) > $maxBytes && $t2 === null && count($heavyMarkers) === 1 && str_ends_with($heavyMarkers[0], '.failed'), 't2 DISCRIMINANTE: un favicon de más de 5 MiB tampoco: null y su marca .failed', (string) json_encode([$t2, $heavyMarkers]));

        echoTerminal('[g] Una ruta con metacaracteres de glob');
        if (!mkdir($bracketFolder, 0775)) {
            $check(false, 'g0 banco: carpeta zz- con «[» en el nombre', $bracketFolder);
        } else {
            set_config('favicon', $blue);
            $g1 = $request($bracketType);
            clearstatcache();
            $bracketMtime = filemtime($bracketFolder);
            sleep(1);
            $g2 = $request($bracketType);
            clearstatcache();
            $check(is_string($g1) && $g1 === $g2 && is_file(basepath($g1)) && filemtime($bracketFolder) === $bracketMtime, 'g1 DISCRIMINANTE: con «[g]» en la ruta se encuentra el icono y la segunda petición no escribe (mtime de la carpeta igual tras 1 s)', (string) json_encode([$g1, $g2, $bracketMtime, filemtime($bracketFolder)]));
        }

        echoTerminal('[e] Las cabeceras');
        //Las cabeceras piden el de brand/: su favicon, de 1970, es más viejo que todo lo real y no retira nada.
        $tagFavicon = $makeFavicon([0, 0, 255], true);
        if (!touch(basepath($tagFavicon), 1)) {
            throw new \RuntimeException("No se pudo fechar {$tagFavicon}: las cabeceras no se piden.");
        }
        set_config('favicon', $tagFavicon);
        $e = $request('brand');
        $tag = SiteRenderer::faviconTag();
        $check(is_string($e) && str_contains($tag, 'rel="icon"') && str_contains($tag, '<link rel="apple-touch-icon" href="' . escape_html(baseurl($e)) . '">'), 'e1 DISCRIMINANTE: faviconTag() pinta el apple-touch-icon con su URL', $tag);
        PublicSite::excludeGlobals('favicon');
        $excluded = SiteRenderer::faviconTag();
        PublicSite::resetGlobals();
        $check($excluded === '' && !PublicSite::isGlobalExcluded('favicon'), 'e2 con el favicon excluido no sale ninguno de los dos', $excluded);
        $header = '';
        $error = '';
        ob_start();
        try {
            include app_basepath('view/layout/header.php');
        } catch (\Throwable $t) {
            $error = $t->getMessage();
        } finally {
            $header = (string) ob_get_clean();
        }
        $check($error === '' && is_string($e) && str_contains($header, 'shortcut icon') && str_contains($header, '<link rel="apple-touch-icon" href="' . escape_html(baseurl($e)) . '">'), 'e3 DISCRIMINANTE: view/layout/header.php pinta el apple-touch-icon', $error !== '' ? $error : mb_substr($header, 0, 300));
        $panel = (string) file_get_contents(app_basepath('view/panel/layout/header.php'));
        $check($panel !== '' && !str_contains($panel, 'apple-touch-icon') && !str_contains($panel, 'appleTouchIcon'), 'e4 la cabecera del panel no lo lleva');

        echoTerminal('[p] El apple-touch-icon del diseñador');
        $site = 'zz-apple-site';
        $view = "{$temporaryRoot}/view/{$site}";
        if (!mkdir("{$view}/pages", 0775, true)) {
            throw new \RuntimeException("No se pudo crear {$view}/pages");
        }
        $designerPage = '<!DOCTYPE html><html><head><title>Apple ZZ</title><link rel="icon" href="zz-designer-fav.png"><link rel="apple-touch-icon" href="zz-designer-touch.png"><link rel="apple-touch-icon-precomposed" href="zz-designer-pre.png"></head><body><p>APPLE-ZZ</p></body></html>';
        if (file_put_contents("{$view}/pages/plain.html", $designerPage) !== strlen($designerPage)) {
            throw new \RuntimeException("No se pudo escribir {$view}/pages/plain.html");
        }
        $renderer = new SiteRenderer($site, $view, "{$temporaryRoot}/cache");
        $render = function (string ...$excludedGlobals) use ($renderer): string {
            SettingsController::clearBrandImageCache();
            PublicSite::resetGlobals();
            if ($excludedGlobals !== []) {
                PublicSite::excludeGlobals(...$excludedGlobals);
            }
            $html = $renderer->renderPage('plain');
            PublicSite::resetGlobals();
            return $html;
        };
        $ours = $render();
        $check(substr_count($ours, 'rel="apple-touch-icon') === 1 && is_string($e) && str_contains($ours, escape_html(baseurl($e))) && !str_contains($ours, 'zz-designer-touch') && !str_contains($ours, 'zz-designer-pre'), 'p1 DISCRIMINANTE: con el nuestro, el del diseñador (y su -precomposed) se quita: una sola etiqueta', (string) json_encode(array_values(array_filter(explode('<', $ours), fn ($piece) => str_contains($piece, 'apple-touch')))));
        set_config('favicon', $svg);
        $withoutOurs = $render();
        $check(str_contains($withoutOurs, 'zz-designer-touch') && str_contains($withoutOurs, 'zz-designer-pre') && substr_count($withoutOurs, 'rel="apple-touch-icon') === 2, 'p2 sin el nuestro (SVG), se conservan los del diseñador', (string) json_encode(array_values(array_filter(explode('<', $withoutOurs), fn ($piece) => str_contains($piece, 'apple-touch')))));
        set_config('favicon', $tagFavicon);
        $excludedRender = $render('favicon');
        $check(str_contains($excludedRender, 'zz-designer-touch') && str_contains($excludedRender, 'zz-designer-fav') && substr_count($excludedRender, 'rel="apple-touch-icon') === 2, 'p3 con el favicon excluido, se conservan los del diseñador');
    } finally {
        PublicSite::resetGlobals();
        set_config('favicon', $faviconBefore);
        SettingsController::clearBrandImageCache();
        //En brand/ solo se retira lo NUEVO de la suite (iconos y marcas de sus favicons zz-); unlink() no sigue un enlace.
        clearstatcache();
        foreach (array_diff(@scandir($brandFolder) ?: [], ['.', '..']) as $name) {
            if (str_starts_with($name, 'apple-touch-icon-') && !array_key_exists("{$brandFolder}/{$name}", $photoBefore)) {
                //RETORNO-IGNORADO: lo comprueba r1.
                unlink("{$brandFolder}/{$name}");
            }
        }
        if (is_dir($canaryFolder) && !is_link($canaryFolder)) {
            foreach (array_diff(@scandir($canaryFolder) ?: [], ['.', '..']) as $name) {
                //RETORNO-IGNORADO: lo comprueba r2.
                unlink("{$canaryFolder}/{$name}");
            }
            //RETORNO-IGNORADO: lo comprueba r2.
            rmdir($canaryFolder);
        }
        if (is_dir($lockedFolder)) {
            //RETORNO-IGNORADO: lo comprueba r2.
            chmod($lockedFolder, 0775);
            foreach (glob("{$lockedFolder}/*") ?: [] as $file) {
                //RETORNO-IGNORADO: lo comprueba r2.
                unlink($file);
            }
            //RETORNO-IGNORADO: lo comprueba r2.
            rmdir($lockedFolder);
        }
        foreach ([$outsideFolder] as $leftover) {
            if (is_dir($leftover)) {
                foreach (scandir($leftover) ?: [] as $name) {
                    if ($name !== '.' && $name !== '..') {
                        //RETORNO-IGNORADO: lo comprueba r2.
                        unlink("{$leftover}/{$name}");
                    }
                }
                //RETORNO-IGNORADO: lo comprueba r2.
                rmdir($leftover);
            }
        }
        if (is_dir($bracketFolder)) {
            foreach (scandir($bracketFolder) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    //RETORNO-IGNORADO: lo comprueba r2.
                    unlink("{$bracketFolder}/{$name}");
                }
            }
            //RETORNO-IGNORADO: lo comprueba r2.
            rmdir($bracketFolder);
        }
        if (is_dir($temporaryRoot)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($temporaryRoot, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $item) {
                //RETORNO-IGNORADO: lo comprueba r2.
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            //RETORNO-IGNORADO: lo comprueba r2.
            rmdir($temporaryRoot);
        }
    }

    echoTerminal('[r] Restaurado');
    $photoAfter = $settingsPhoto();
    $changed = is_array($photoAfter) ? array_keys(array_diff_assoc($photoBefore, $photoAfter) + array_diff_key($photoAfter, $photoBefore)) : [$photoAfter];
    $check(get_config('favicon') === $faviconBefore && $changed === [], 'r1 DISCRIMINANTE: la opción vuelve a su valor y las subidas de Configuración (' . count($photoBefore) . ' entradas) quedan EXACTAS en ruta, tipo, sha1 y mtime: no se borró ni se repuso nada real', implode(', ', $changed));
    $check(!file_exists($canaryFolder) && !file_exists($lockedFolder) && !file_exists($bracketFolder) && !file_exists($outsideFolder) && !file_exists($temporaryRoot), 'r2 las carpetas zz- (el canario, la de solo lectura, la de «[g]» y la de fuera) y el sitio temporal se retiran');
    $check($realFavicon === null || sha1_file($realFavicon) === $realFaviconHash, 'r3 el archivo del favicon real tiene el mismo sha1 que antes', (string) $realFavicon);

    return $balance();
})->setDescription('El apple-touch-icon de las vistas públicas (H673): PNG de 180×180 con fondo blanco opaco y el favicon público centrado con margen, en statics/uploads/settings/brand/ con su huella; cambia con el favicon (también el de la subida, que pasa la ruta nueva), no se reescribe en cada petición (tampoco con «[» en la ruta) ni falla con la carpeta sin escritura, no decodifica un favicon por encima de sus topes, no sale con un SVG ni con el favicon excluido, sustituye el del diseñador solo si hay el nuestro, y lo pintan faviconTag() y view/layout/header.php. Cambia la opción solo en memoria; escribe favicons zz- y sus iconos en carpetas zz- propias de las subidas, en brand/ solo los iconos y marcas de sus favicons zz- (fechados en 1970: no retiran nada real), y un sitio en el temporal; lo retira todo y las subidas quedan exactas.')->setEffects([CliActions::EFFECT_FILES])->register();
