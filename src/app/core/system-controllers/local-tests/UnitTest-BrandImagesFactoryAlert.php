<?php

//El aviso de las imágenes de marca que siguen siendo las de fábrica (H654 b); opciones solo en memoria, imágenes zz- retiradas.
//@areas src/app/classes/PiecesPHP/Settings/
//@areas src/app/classes/PiecesPHP/SystemStatus/

use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Settings\SettingsRoutes;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;

CliActions::make('unit-tests:core/brand-images-factory', function ($args) {

    echoTerminal("\e[33m[TEST:BrandImagesFactory] El aviso de las imágenes de marca que siguen siendo las de fábrica\e[39m");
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
    $alerta = SystemAlertRegistry::get(SettingsRoutes::ALERT_BRAND_IMAGES_FACTORY);
    if ($alerta === null) {
        $check(false, 'banco: el aviso brand-images-factory está registrado');
        return $balance();
    }
    $check(true, 'banco: el aviso brand-images-factory está registrado');

    //Las opciones que se tocan, solo en memoria: se reponen al acabar.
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
        //Sin subir: mailing_logo() pinta la de fábrica.
        'mailingLogo' => '',
        'open_graph_image' => 'statics/images/open_graph.jpg',
    ];
    $poner = function (array $valores): void {
        foreach ($valores as $nombre => $valor) {
            set_config($nombre, $valor);
        }
        SettingsController::clearBrandImageCache();
    };
    $deFabrica = function () use ($poner, $fabrica): void {
        $poner($fabrica + array_fill_keys(array_values(SettingsController::LOADER_LAYERS_ENABLED), '1'));
    };

    //Una imagen propia: un PNG pequeño con el prefijo zz- en las subidas de Configuración.
    $carpeta = basepath(SettingsController::SETTINGS_UPLOADS_FOLDER . '/brand');
    $escritas = [];
    $propia = function (string $nombre) use (&$escritas): string {
        $relativa = SettingsController::SETTINGS_UPLOADS_FOLDER . '/brand/zz-marca-fabrica-' . $nombre . '-' . bin2hex(random_bytes(3)) . '.png';
        $imagen = imagecreatetruecolor(8, 8);
        //RETORNO-IGNORADO: lo comprueba el is_file() de abajo.
        imagepng($imagen, basepath($relativa));
        $escritas[] = basepath($relativa);
        return is_file(basepath($relativa)) ? $relativa : '';
    };

    try {
        if (!$check(is_dir($carpeta) && is_writable($carpeta), 'banco: las subidas de marca existen y se pueden escribir', $carpeta)) {
            return $balance();
        }

        //─── f · De fábrica ─────────────────────────────────────────────────────────────────────────
        echoTerminal('[f] De fábrica');
        $deFabrica();
        $lista = SettingsController::visibleFactoryBrandImages();
        $check(array_keys($lista) === array_keys($fabrica), 'f1 DISCRIMINANTE: de fábrica, la lista trae las once, en orden', implode(',', array_keys($lista)));
        $check(($lista['logo'] ?? null) === 'statics/images/logo.png' && ($lista['mailingLogo'] ?? null) === 'statics/images/mailing-logo.png', 'f2 con su ruta: el logo, y el de los correos sin subir es el de fábrica de mailing_logo()', (string) json_encode($lista));
        $check(SystemAlertRegistry::isActive($alerta), 'f3 DISCRIMINANTE: el aviso está activo');
        $check($alerta->audience() === SettingsController::ROLES_LOGOS_FAVICONS && $alerta->showAsNag() && $alerta->isDismissible() && $alerta->fixRoute() === 'configurations-appearance-brand-images', 'f4 audiencia ROLES_LOGOS_FAVICONS, flotante, ocultable y con el arreglo en Imágenes de marca');
        $tipos = UserTypes::codes();
        $veQuien = [];
        foreach ($tipos as $tipo) {
            if (in_array($alerta, SystemAlertRegistry::visibleFor((int) $tipo), true)) {
                $veQuien[] = (int) $tipo;
            }
        }
        sort($veQuien);
        $esperados = [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL];
        sort($esperados);
        $oculto = SystemAlertRegistry::isHidden($alerta->key());
        $check(!$oculto && $veQuien === $esperados && count($tipos) > 2, 'f5 DISCRIMINANTE: lo ven root y administración general, y ningún otro tipo', ($oculto ? 'oculto en la base local; ' : '') . 'lo ven: ' . implode(',', $veQuien) . ' de ' . implode(',', $tipos));
        $mensaje = $alerta->message();
        $check(str_contains($mensaje, '11') && str_contains($mensaje, __(SettingsController::LANG_GROUP, 'el logo')) && str_contains($mensaje, __(SettingsController::LANG_GROUP, 'el favicon del panel')), 'f6 el mensaje dice cuántas y cuáles, con nombres de persona', $mensaje);
        $nombreRedes = SettingsController::factoryBrandImageNames()['open_graph_image'];
        $check(str_contains($mensaje, $nombreRedes) && str_contains($nombreRedes, __(SettingsController::LANG_GROUP, 'Identidad y SEO')), 'f6b DISCRIMINANTE: la imagen para redes dice que se cambia en Identidad y SEO, no en Imágenes de marca', $nombreRedes);
        $versionFabrica = $alerta->nagVersion();
        $check($versionFabrica === md5(implode(',', array_keys($fabrica))), 'f7 la versión del aviso es el md5 de la lista de claves', $versionFabrica);

        //─── c · La caché de los sha1 ───────────────────────────────────────────────────────────────
        echoTerminal('[c] Las dos comprobaciones de fábrica no comparten clave en la caché');
        SettingsController::clearBrandImageCache();
        //La de las opciones, preguntada por una clave que no es suya, apunta «no es de fábrica» para el logo de fábrica.
        $porOpcion = new \ReflectionMethod(SettingsController::class, 'isFactoryBrandImageByOption');
        $porOpcion->invoke(null, 'logo', $fabrica['logo']);
        $check(SettingsController::isFactoryBrandImage('logo'), 'c1 DISCRIMINANTE: lo apuntado por isFactoryBrandImageByOption() no cambia lo que responde isFactoryBrandImage()');
        SettingsController::clearBrandImageCache();

        //─── l · Un logo propio ─────────────────────────────────────────────────────────────────────
        echoTerminal('[l] Un logo propio subido');
        $logoPropio = $propia('logo');
        $poner(['logo' => $logoPropio]);
        $lista = SettingsController::visibleFactoryBrandImages();
        $check($logoPropio !== '' && !array_key_exists('logo', $lista) && array_key_exists('favicon', $lista), 'l1 DISCRIMINANTE: con un logo propio, el logo sale de la lista y el resto sigue', implode(',', array_keys($lista)));
        $check($alerta->nagVersion() !== $versionFabrica && !str_contains($alerta->message(), __(SettingsController::LANG_GROUP, 'el logo') . ','), 'l2 la versión cambia con la lista (el aviso cerrado vuelve a salir) y el mensaje ya no nombra el logo', $alerta->message());

        //─── p · Banderas vacías y capas apagadas ───────────────────────────────────────────────────
        echoTerminal('[p] Las banderas vacías y las capas del cargador apagadas no cuentan');
        $deFabrica();
        $poner(['partners' => '']);
        $lista = SettingsController::visibleFactoryBrandImages();
        $check(!array_key_exists('partners', $lista) && array_key_exists('partnersVertical', $lista), 'p1 DISCRIMINANTE: la bandera horizontal vacía no cuenta; la vertical, sí', implode(',', array_keys($lista)));
        $poner([SettingsController::LOADER_LAYERS_ENABLED['animation'] => '0']);
        $lista = SettingsController::visibleFactoryBrandImages();
        $check(!array_key_exists('loaderAnimation', $lista) && array_key_exists('loaderLogo', $lista), 'p2 DISCRIMINANTE: con la capa de la animación apagada, su imagen no cuenta; el logo del cargador, sí', implode(',', array_keys($lista)));
        $poner([SettingsController::LOADER_LAYERS_ENABLED['screen'] => '0']);
        $lista = SettingsController::visibleFactoryBrandImages();
        $check(!array_key_exists('loaderScreen', $lista) && !array_key_exists('loaderScreenMobile', $lista), 'p3 la capa de la pantalla apaga las dos: la de móvil sigue a la de escritorio', implode(',', array_keys($lista)));

        //─── o · Favicon y logo de los correos ──────────────────────────────────────────────────────
        echoTerminal('[o] El favicon y el logo de los correos');
        $deFabrica();
        $faviconPropio = $propia('favicon');
        $poner(['favicon' => $faviconPropio]);
        $lista = SettingsController::visibleFactoryBrandImages();
        $check($faviconPropio !== '' && !array_key_exists('favicon', $lista) && array_key_exists('favicon-back', $lista), 'o1 DISCRIMINANTE: un favicon propio sale; el del panel, de fábrica, sigue', implode(',', array_keys($lista)));
        $check(array_key_exists('mailingLogo', $lista), 'o2 DISCRIMINANTE: el logo de los correos sin subir cuenta (el de fábrica)');
        $correoPropio = $propia('correo');
        $poner(['mailingLogo' => $correoPropio]);
        $check($correoPropio !== '' && !array_key_exists('mailingLogo', SettingsController::visibleFactoryBrandImages()), 'o3 y subido, sale');

        //─── t · El tamaño antes que el sha1 (H668 2) ───────────────────────────────────────────────
        echoTerminal('[t] Se descarta por tamaño sin leer el archivo; el mismo tamaño no basta');
        $tamanos = SettingsController::FACTORY_BRAND_IMAGE_BYTES;
        $sinTamano = [];
        foreach (SettingsController::FACTORY_BRAND_IMAGES + SettingsController::FACTORY_BRAND_IMAGES_BY_OPTION as $hashes) {
            $sinTamano = array_merge($sinTamano, array_diff((array) $hashes, array_keys($tamanos)));
        }
        $enDisco = [];
        foreach ($fabrica as $nombre => $ruta) {
            $archivo = $ruta !== '' ? basepath($ruta) : basepath('statics/images/mailing-logo.png');
            $hash = is_file($archivo) ? sha1_file($archivo) : false;
            if ($hash !== false && ($tamanos[$hash] ?? null) !== filesize($archivo)) {
                $enDisco[] = $nombre;
            }
        }
        $check($sinTamano === [] && $enDisco === [], 't1 cada sha1 de fábrica tiene su tamaño, y el de los archivos de hoy casa', implode(',', $sinTamano) . ' ' . implode(',', $enDisco));
        $deFabrica();
        $mismoTamano = SettingsController::SETTINGS_UPLOADS_FOLDER . '/brand/zz-marca-fabrica-mismo-tamano-' . bin2hex(random_bytes(3)) . '.png';
        $contenido = (string) file_get_contents(basepath($fabrica['logo']));
        $contenido[strlen($contenido) - 1] = chr(ord($contenido[strlen($contenido) - 1]) ^ 1);
        $escritas[] = basepath($mismoTamano);
        $escrito = file_put_contents(basepath($mismoTamano), $contenido) === filesize(basepath($fabrica['logo']));
        $poner(['logo' => $mismoTamano]);
        $check($escrito && !SettingsController::isFactoryBrandImage('logo') && !array_key_exists('logo', SettingsController::visibleFactoryBrandImages()), 't2 DISCRIMINANTE: el mismo tamaño que el logo de fábrica con otro contenido no es de fábrica');
        //Disperso: no ocupa disco, pero sha1_file() lo lee entero.
        $grande = SettingsController::SETTINGS_UPLOADS_FOLDER . '/brand/zz-marca-fabrica-grande-' . bin2hex(random_bytes(3)) . '.png';
        $escritas[] = basepath($grande);
        $manejador = fopen(basepath($grande), 'w');
        $creado = $manejador !== false && ftruncate($manejador, 64 * 1024 * 1024) && fclose($manejador);
        $poner(['logo' => $grande]);
        $inicio = hrtime(true);
        $esFabrica = SettingsController::isFactoryBrandImage('logo');
        $conTamano = hrtime(true) - $inicio;
        $inicio = hrtime(true);
        //RETORNO-IGNORADO: solo se mide cuánto tarda leerlo entero.
        sha1_file(basepath($grande));
        $leyendo = hrtime(true) - $inicio;
        $check($creado && !$esFabrica && $conTamano * 10 < $leyendo, 't3 DISCRIMINANTE: una imagen de 64 MB no se lee para saber que no es de fábrica', sprintf('%.2f ms frente a %.2f ms de leerla', $conTamano / 1e6, $leyendo / 1e6));

        //─── x · Fuera del sitio (H668 3) ───────────────────────────────────────────────────────────
        echoTerminal('[x] Una ruta que sale del sitio no cuenta');
        $fuera = sys_get_temp_dir() . '/zz-marca-fabrica-fuera-' . bin2hex(random_bytes(3)) . '.png';
        $escritas[] = $fuera;
        $copiado = copy(basepath($fabrica['logo']), $fuera);
        $raiz = (string) realpath(basepath());
        $saliendo = str_repeat('../', substr_count(trim($raiz, '/'), '/') + 1) . ltrim((string) realpath($fuera), '/');
        $poner(['logo' => $saliendo, 'favicon' => $saliendo]);
        $lista = SettingsController::visibleFactoryBrandImages();
        $check($copiado && is_file(basepath($saliendo)) && !SettingsController::isFactoryBrandImage('logo') && !array_key_exists('logo', $lista) && !array_key_exists('favicon', $lista), 'x1 DISCRIMINANTE: el logo de fábrica copiado fuera del sitio, por «..», no cuenta como de fábrica (ni el favicon)', $saliendo);
        $check(!array_key_exists('logo', SettingsController::brandImagesInFactoryFolder()), 'x2 ni como propia');

        //─── n · Todo propio ────────────────────────────────────────────────────────────────────────
        echoTerminal('[n] Todo propio');
        $todoPropio = [];
        foreach (array_keys($fabrica) as $nombre) {
            $todoPropio[$nombre] = $propia($nombre);
        }
        $poner($todoPropio);
        $check(SettingsController::visibleFactoryBrandImages() === [] && !SystemAlertRegistry::isActive($alerta) && SettingsController::factoryBrandImagesMessage([]) === '', 'n1 DISCRIMINANTE: con todas propias, la lista está vacía y el aviso no está activo', implode(',', array_keys(SettingsController::visibleFactoryBrandImages())));
    } finally {
        foreach ($antes as $nombre => $valor) {
            set_config($nombre, $valor === false ? null : $valor);
        }
        SettingsController::clearBrandImageCache();
        foreach ($escritas as $archivo) {
            if (is_file($archivo)) {
                //RETORNO-IGNORADO: lo comprueba r1.
                unlink($archivo);
            }
        }
    }

    echoTerminal('[r] Restaurado');
    $repuestas = array_filter($antes, fn ($valor, string $nombre): bool => get_config($nombre) !== $valor, \ARRAY_FILTER_USE_BOTH);
    $quedan = array_filter($escritas, 'is_file');
    $check($repuestas === [] && $quedan === [], 'r1 las opciones vuelven a su valor y no queda ninguna imagen zz-', implode(',', array_keys($repuestas)) . ' ' . implode(',', $quedan));

    return $balance();
})->setDescription('El aviso «la marca de PiecesPHP sigue a la vista» (H654 b): las imágenes de marca visibles que siguen siendo las de fábrica, por sha1 (el logo, las banderas no vacías, las del cargador con su capa encendida, los favicons, el logo de los correos y la imagen para redes), el aviso activo solo para root y administración general, y su versión con la lista. Cambia las opciones solo en memoria; escribe imágenes zz- en las subidas de Configuración y las retira.')->setEffects([CliActions::EFFECT_FILES])->register();
