<?php

//El aviso de la imagen propia guardada en statics/images/ (H394); opciones solo en memoria, imágenes zz- retiradas.
//@areas src/app/classes/PiecesPHP/Settings/
//@areas src/app/classes/PiecesPHP/SystemStatus/

use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Settings\SettingsRoutes;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;

CliActions::make('unit-tests:core/brand-images-factory-folder', function ($args) {

    echoTerminal("\e[33m[TEST:BrandImagesFactoryFolder] El aviso de la imagen de marca propia guardada en statics/images/\e[39m");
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

    //Idempotente: en el terminal las rutas de la configuración pueden no haber registrado todavía su aviso.
    SettingsRoutes::registerAlerts();
    $alerta = SystemAlertRegistry::get(SettingsRoutes::ALERT_BRAND_IMAGES_IN_FACTORY_FOLDER);
    if ($alerta === null) {
        $check(false, 'banco: el aviso brand-images-in-factory-folder está registrado');
        return $balance();
    }
    $check(true, 'banco: el aviso brand-images-in-factory-folder está registrado');

    $opciones = ['logo', 'partners', 'partnersVertical', 'loaderAnimation', 'loaderLogo', 'loaderScreen', 'loaderScreenMobile', 'favicon', 'favicon-back', 'mailingLogo', 'open_graph_image'];
    $opciones = array_merge($opciones, array_values(SettingsController::LOADER_LAYERS_ENABLED));
    $antes = [];
    foreach ($opciones as $nombre) {
        $antes[$nombre] = get_config($nombre);
    }
    $fabrica = [
        'logo' => 'statics/images/logo.png',
        'partners' => 'statics/images/partners.png',
        'partnersVertical' => 'statics/images/partners-vertical.png',
        'loaderAnimation' => SettingsController::FACTORY_BRAND_IMAGE_DEFAULTS['loaderAnimation'],
        'loaderLogo' => SettingsController::FACTORY_BRAND_IMAGE_DEFAULTS['loaderLogo'],
        'loaderScreen' => SettingsController::FACTORY_BRAND_IMAGE_DEFAULTS['loaderScreen'],
        'loaderScreenMobile' => SettingsController::FACTORY_BRAND_IMAGE_DEFAULTS['loaderScreenMobile'],
        'favicon' => 'statics/images/favicon.png',
        'favicon-back' => 'statics/images/favicon-back.png',
        'mailingLogo' => '',
        'open_graph_image' => 'statics/images/open_graph.jpg',
    ];
    $poner = function (array $valores): void {
        foreach ($valores as $nombre => $valor) {
            set_config($nombre, $valor);
        }
        SettingsController::clearBrandImageCache();
    };

    //Los archivos de fábrica de statics/images/: ninguno puede cambiar ni desaparecer.
    $huellas = function (): array {
        $resultado = [];
        foreach (glob(basepath('statics/images') . '/*') ?: [] as $archivo) {
            if (is_file($archivo) && !str_starts_with(basename($archivo), 'zz-')) {
                $resultado[$archivo] = sha1_file($archivo);
            }
        }
        return $resultado;
    };
    $huellasAntes = $huellas();

    $escritas = [];
    $propia = function (string $carpeta, string $nombre) use (&$escritas): string {
        $relativa = "{$carpeta}/zz-marca-carpeta-{$nombre}-" . bin2hex(random_bytes(3)) . '.png';
        if (is_file(basepath($relativa))) {
            return '';
        }
        $imagen = imagecreatetruecolor(8, 8);
        //RETORNO-IGNORADO: lo comprueba el is_file() de abajo.
        imagepng($imagen, basepath($relativa));
        $escritas[] = basepath($relativa);
        return is_file(basepath($relativa)) ? $relativa : '';
    };

    try {
        //─── f · De fábrica ─────────────────────────────────────────────────────────────────────────
        echoTerminal('[f] Todo de fábrica');
        $poner($fabrica + array_fill_keys(array_values(SettingsController::LOADER_LAYERS_ENABLED), '1'));
        $check(SettingsController::brandImagesInFactoryFolder() === [] && !SystemAlertRegistry::isActive($alerta), 'f1 DISCRIMINANTE: con las de fábrica en statics/images/, el aviso no está activo', implode(',', array_keys(SettingsController::brandImagesInFactoryFolder())));
        $check($alerta->audience() === SettingsController::ROLES_LOGOS_FAVICONS && $alerta->showAsNag() && $alerta->isDismissible() && $alerta->severity() === 'warning' && $alerta->fixRoute() === 'configurations-appearance-brand-images', 'f2 warning, ROLES_LOGOS_FAVICONS, flotante, ocultable y con el arreglo en Imágenes de marca');

        //─── i · Una propia en statics/images/ ──────────────────────────────────────────────────────
        echoTerminal('[i] Un logo propio guardado en statics/images/');
        $enFabrica = $propia('statics/images', 'logo');
        $poner(['logo' => $enFabrica]);
        $lista = SettingsController::brandImagesInFactoryFolder();
        $check($enFabrica !== '' && $lista === ['logo' => $enFabrica] && SystemAlertRegistry::isActive($alerta), 'i1 DISCRIMINANTE: el logo propio en statics/images/ activa el aviso, y solo él', (string) json_encode($lista));
        $mensaje = $alerta->message();
        $nombres = SettingsController::factoryBrandImageNames();
        $check(str_contains($mensaje, '«' . $nombres['logo'] . '»') && str_contains($mensaje, 'statics/images/'), 'i2 DISCRIMINANTE: el mensaje nombra la imagen con el mismo nombre que el otro aviso, y la carpeta', $mensaje);
        $veQuien = [];
        foreach (UserTypes::codes() as $tipo) {
            if (in_array($alerta, SystemAlertRegistry::visibleFor((int) $tipo), true)) {
                $veQuien[] = (int) $tipo;
            }
        }
        sort($veQuien);
        $esperados = [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL];
        sort($esperados);
        $check($veQuien === $esperados, 'i3 lo ven root y administración general, y ningún otro tipo', implode(',', $veQuien));
        $faviconEnFabrica = $propia('statics/images', 'favicon');
        $poner(['favicon' => $faviconEnFabrica]);
        $check(array_keys(SettingsController::brandImagesInFactoryFolder()) === ['logo', 'favicon'] && str_contains($alerta->message(), '«' . $nombres['favicon'] . '»') && str_starts_with($alerta->message(), 'Tus imágenes'), 'i4 con dos, las dos, en plural', $alerta->message());
        $poner(['favicon' => $fabrica['favicon'], 'logo' => $fabrica['logo'], 'open_graph_image' => $propia('statics/images', 'redes')]);
        $check(array_keys(SettingsController::brandImagesInFactoryFolder()) === ['open_graph_image'] && str_contains($alerta->message(), __(SettingsController::LANG_GROUP, 'Identidad y SEO')), 'i4b DISCRIMINANTE: la imagen para redes dice que se cambia en Identidad y SEO', $alerta->message());
        $poner(['open_graph_image' => $fabrica['open_graph_image']]);
        //Una capa apagada no borra la imagen ni la libra de la actualización: cuenta igual.
        $poner(['favicon' => $fabrica['favicon'], 'logo' => $fabrica['logo'], 'loaderAnimation' => $enFabrica, SettingsController::LOADER_LAYERS_ENABLED['animation'] => '0']);
        $check(array_keys(SettingsController::brandImagesInFactoryFolder()) === ['loaderAnimation'], 'i5 la animación propia en statics/images/ cuenta aunque su capa esté apagada');

        //─── u · La subida ──────────────────────────────────────────────────────────────────────────
        echoTerminal('[u] Subida a statics/uploads/');
        $poner($fabrica + [SettingsController::LOADER_LAYERS_ENABLED['animation'] => '1']);
        $subida = $propia(SettingsController::SETTINGS_UPLOADS_FOLDER . '/brand', 'logo');
        $poner(['logo' => $subida]);
        $check($subida !== '' && SettingsController::brandImagesInFactoryFolder() === [] && !SystemAlertRegistry::isActive($alerta), 'u1 DISCRIMINANTE: el mismo logo propio, en las subidas, no activa el aviso', implode(',', array_keys(SettingsController::brandImagesInFactoryFolder())));

        //─── h · Las versiones anteriores de fábrica (H668 1) ───────────────────────────────────────
        echoTerminal('[h] Una versión anterior de fábrica, sacada de git, en statics/images/');
        $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        //[imagen, commit, archivo de entonces]: los sha1 que FACTORY_BRAND_IMAGES no tenía antes de H668.
        $anteriores = [
            ['logo', 'b849f74c8de410a515c3b51ce908a31c4aa68967', 'logo.png'],
            ['logo', 'e6ce838f406a91cbd9815e9086b71331908c71c4', 'logo.png'],
            ['loaderLogo', '0cd7ffc7f5b16e84d185dee27f141b85075b0d55', 'loader-logo.png'],
            ['partners', '481ee14829b8ea5729dcea1a13300366370be169', 'partners.png'],
            ['partnersVertical', '481ee14829b8ea5729dcea1a13300366370be169', 'partners-vertical.png'],
            ['loaderAnimation', '0cd7ffc7f5b16e84d185dee27f141b85075b0d55', 'loader-animation.gif'],
        ];
        $poner($fabrica + array_fill_keys(array_values(SettingsController::LOADER_LAYERS_ENABLED), '1'));
        foreach ($anteriores as [$imagen, $commit, $archivo]) {
            $relativa = "statics/images/zz-marca-anterior-{$imagen}-" . bin2hex(random_bytes(3)) . '.' . pathinfo($archivo, \PATHINFO_EXTENSION);
            $escritas[] = basepath($relativa);
            $git = proc_open(['git', '--no-optional-locks', '-C', $proyecto, 'show', "{$commit}:src/statics/images/{$archivo}"], [1 => ['file', basepath($relativa), 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias);
            $sacado = is_resource($git) && proc_close($git) === 0 && is_file(basepath($relativa)) && filesize(basepath($relativa)) > 0;
            if (!$sacado && \Terminal\Distribution::isDistribution()) {
                echoTerminal("   \e[33m" . \Terminal\Distribution::NOT_APPLICABLE . " h1 {$imagen}: pide la historia de git del framework, que un clon no guarda\e[39m");
                continue;
            }
            $poner([$imagen => $relativa]);
            $enCarpeta = SettingsController::brandImagesInFactoryFolder();
            $visibles = SettingsController::visibleFactoryBrandImages();
            $check($sacado && !array_key_exists($imagen, $enCarpeta) && ($visibles[$imagen] ?? null) === $relativa, "h1 DISCRIMINANTE: {$imagen} de {$archivo} en " . substr($commit, 0, 9) . ' no es «propia» y cuenta como de fábrica', $sacado ? (string) json_encode([$enCarpeta, $visibles[$imagen] ?? null]) : 'no se pudo sacar de git');
            $poner([$imagen => $fabrica[$imagen]]);
        }

        //─── x · Fuera del sitio (H668 3) ───────────────────────────────────────────────────────────
        echoTerminal('[x] Un enlace en statics/images/ a una imagen propia fuera del sitio');
        $fuera = sys_get_temp_dir() . '/zz-marca-carpeta-fuera-' . bin2hex(random_bytes(3)) . '.png';
        $imagenFuera = imagecreatetruecolor(8, 8);
        //RETORNO-IGNORADO: lo comprueba el is_file() del caso.
        imagepng($imagenFuera, $fuera);
        $enlace = 'statics/images/zz-marca-carpeta-enlace-' . bin2hex(random_bytes(3)) . '.png';
        //Sin basepath(): con el enlace hecho, su realpath() da el destino. El enlace va antes que su destino.
        $escritas[] = basepath('statics/images') . '/' . basename($enlace);
        $escritas[] = $fuera;
        $enlazado = is_file($fuera) && symlink($fuera, $escritas[count($escritas) - 2]);
        $poner(['logo' => $enlace]);
        $check($enlazado && !array_key_exists('logo', SettingsController::brandImagesInFactoryFolder()) && !array_key_exists('logo', SettingsController::visibleFactoryBrandImages()), 'x1 fuera del sitio no cuenta ni como propia ni como de fábrica', (string) json_encode(SettingsController::brandImagesInFactoryFolder()));
    } finally {
        foreach ($antes as $nombre => $valor) {
            set_config($nombre, $valor === false ? null : $valor);
        }
        SettingsController::clearBrandImageCache();
        foreach ($escritas as $archivo) {
            if (is_file($archivo) || is_link($archivo)) {
                //RETORNO-IGNORADO: lo comprueba r1.
                unlink($archivo);
            }
        }
    }

    echoTerminal('[r] Restaurado');
    $sinReponer = array_filter($antes, fn ($valor, string $nombre): bool => get_config($nombre) !== $valor, \ARRAY_FILTER_USE_BOTH);
    $quedan = array_filter($escritas, fn (string $archivo): bool => is_file($archivo) || is_link($archivo));
    $check($sinReponer === [] && $quedan === [], 'r1 las opciones vuelven a su valor y no queda ninguna imagen zz-', implode(',', array_keys($sinReponer)) . ' ' . implode(',', $quedan));
    $check($huellas() === $huellasAntes && count($huellasAntes) > 0, 'r2 los archivos de statics/images/ tienen el mismo sha1 que antes (' . count($huellasAntes) . ')');

    return $balance();
})->setDescription('El aviso de la imagen de marca propia guardada en statics/images/ (H394): activo con una propia ahí, no con la de fábrica ni con la subida a statics/uploads/; cuenta aunque su capa esté apagada. Cambia las opciones solo en memoria; escribe imágenes zz- en statics/images/ y en las subidas, y las retira.')->setEffects([CliActions::EFFECT_FILES])->register();
