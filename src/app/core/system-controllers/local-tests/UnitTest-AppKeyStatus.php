<?php

//La marca que deja la web y app-key-status, que la compara (ADR 0104 §5). Llaveros y marcas propios en un temporal: nunca el
//llavero ni la marca de la instalación.
//@areas nucleo

use PiecesPHP\Core\Config;
use PiecesPHP\Core\Crypto\AppKeyring;
use PiecesPHP\Core\Crypto\WebProcessMark;
use PiecesPHP\Terminal\CliActions;
use Terminal\InstallationCommands;
use Terminal\Tasks\AppKeyCommands;

CliActions::make('unit-tests:core/app-key-status', function ($args) {

    echoTerminal("\e[33m[TEST:AppKeyStatus] La web dice qué clave usa y la terminal lo compara\e[39m");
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
    $must = function (bool $done, string $what): void {
        if (!$done) {
            throw new \RuntimeException("no se pudo {$what}");
        }
    };

    $bench = sys_get_temp_dir() . '/zz-app-key-status-' . bin2hex(random_bytes(5));
    $folder = "{$bench}/claves";
    $path = "{$folder}/" . AppKeyring::FILE_NAME;
    $mark = "{$bench}/web-process.json";
    $previousKeyring = AppKeyring::get();
    $now = time();
    $configKeyring = new AppKeyring('zz-clave-de-config', [], AppKeyring::SOURCE_CONFIG);
    $defaultKeyring = new AppKeyring(Config::DEFAULT_APP_KEY, [], AppKeyring::SOURCE_DEFAULT);
    $keyring = (new AppKeyring(AppKeyring::generateKey()))->rotatedTo(AppKeyring::generateKey());

    //La fecha del llavero, dada: la ctime no se puede fijar. La de verdad, en [g].
    $keyringDate = $now - 1000;
    //Lo que haría la web en ese segundo con ese llavero en uso.
    $web = function (AppKeyring $inUse, int $at, ?string $keyringPath) use ($mark, &$keyringDate): bool {
        $before = AppKeyring::swapForTesting($inUse);
        try {
            return Config::note_web_process($mark, $keyringPath, 'fpm-fcgi', $at, $keyringDate);
        } finally {
            //RETORNO-IGNORADO: devuelve el de la prueba, que ya no hace falta.
            AppKeyring::swapForTesting($before);
        }
    };
    //La marca, desde cero, en ese segundo.
    $fresh = function (AppKeyring $inUse, int $at, ?string $keyringPath) use ($mark, $web, $must): void {
        $must(!is_file($mark) || unlink($mark), 'quitar la marca');
        $must($web($inUse, $at, $keyringPath), 'dejar la marca');
    };
    $keyringAt = function (int $at) use (&$keyringDate): void {
        $keyringDate = $at;
    };
    $status = function (AppKeyring $terminal, int $at, ?string $keyringPath, bool $unreadable = false) use ($mark, &$keyringDate): array {
        return AppKeyCommands::status($keyringPath, $terminal, $unreadable, $mark, $at, null, $keyringDate);
    };
    //Con la salida a la vista: es la que se documenta.
    $expect = function (string $name, array $result, string $expected, int $exitCode, string ...$texts) use ($check): void {
        $all = implode("\n", $result['lines']);
        $missing = array_filter($texts, fn(string $text): bool => !str_contains($all, $text));
        $check($result['status'] === $expected && $result['exitCode'] === $exitCode && $missing === [], $name, "{$result['status']} ({$result['exitCode']}); falta " . json_encode(array_values($missing), \JSON_UNESCAPED_UNICODE));
        foreach ($result['lines'] as $line) {
            echoTerminal("      | {$line}");
        }
    };

    try {
        $must(mkdir($bench, 0700) && mkdir($folder, 0700) && $keyring->save($path), 'preparar el banco');
        $keyringAt($now - 1000);

        echoTerminal('[a] La marca: qué dice y cuándo se reescribe');
        $check(!Config::note_web_process($mark, $path) && !is_file($mark), 'a1 la terminal no la escribe');
        $before = AppKeyring::swapForTesting($keyring);
        $builtIn = Config::note_web_process($mark, $path, 'cli-server', $now);
        //RETORNO-IGNORADO: devuelve el de la prueba, que ya no hace falta.
        AppKeyring::swapForTesting($before);
        $check(!$builtIn && !is_file($mark), 'a1b ni un php -S, que corre con el usuario de la terminal');
        $check($web($keyring, $now, $path) && is_file($mark), 'a2 la web, sin marca, la escribe');
        $written = WebProcessMark::read($mark) ?? [];
        $check(($written['uid'] ?? null) === (function_exists('posix_geteuid') ? posix_geteuid() : null) && ($written['keyringExists'] ?? null) === true && ($written['keyringReadable'] ?? null) === true
            && ($written['source'] ?? null) === AppKeyring::SOURCE_KEYRING && ($written['fingerprint'] ?? null) === $keyring->currentFingerprint() && ($written['time'] ?? null) === $now
            && (!function_exists('posix_getpwuid') || is_string($written['user'] ?? null)), 'a3 usuario, grupo, si hay llavero y si se leyó, fuente, huella y fecha', (string) json_encode($written));
        $content = (string) file_get_contents($mark);
        $leaked = array_filter([$keyring->current(), ...array_column($keyring->previous(), 'key')], fn(string $key): bool => str_contains($content, substr($key, 0, 12)) || str_contains($content, substr($key, -12)));
        $check(count($keyring->previous()) === 1 && $leaked === [], 'a4 no lleva ninguna clave, ni la actual ni la anterior, ni en parte');
        $check((fileperms($mark) & 0777) === 0664 && glob("{$bench}/*.tmp") === [], 'a5 queda en 0664 y sin temporales');
        $check(!$web($keyring, $now + 5, $path) && (string) file_get_contents($mark) === $content, 'a6 sin cambios y reciente, no escribe');
        $check(!$web($keyring, $now + WebProcessMark::REFRESH_SECONDS, $path) && $web($keyring, $now + WebProcessMark::REFRESH_SECONDS + 1, $path), 'a7 a las 24 horas justas no; un segundo después, sí');
        $fresh($keyring, $now, $path);
        $check($web($keyring->rotatedTo(AppKeyring::generateKey()), $now + 1, $path), 'a8 si cambia la huella, la reescribe');
        $fresh($keyring, $now, $path);
        $check($web(new AppKeyring($keyring->current(), [], AppKeyring::SOURCE_CONFIG), $now + 1, $path) && (WebProcessMark::read($mark)['keyringReadable'] ?? null) === false, 'a9 si deja de leer el llavero, aunque la huella sea la misma, también');
        $fresh($keyring, $now, $path);
        $keyringAt($now - 1);
        $check(!$web($keyring, $now + 5, $path), 'a10 posterior al llavero por un segundo: no escribe');
        $keyringAt($now);
        $check($web($keyring, $now + 5, $path), 'a11 del mismo segundo que el llavero: la reescribe');
        $fresh($keyring, $now, $path);
        $keyringAt($now + 3);
        $check($web($keyring, $now + 5, $path) && !$web($keyring, $now + 6, $path), 'a12 anterior al llavero: la reescribe una vez, y la siguiente ya no');
        $keyringAt($now - 1000);
        $fresh($keyring, $now + 100, $path);
        $check($web($keyring, $now, $path), 'a13 con una fecha futura, la reescribe');
        $fresh($configKeyring, $now, null);
        $check(!$web($configKeyring, $now + WebProcessMark::REFRESH_WITHOUT_KEYRING_SECONDS, null) && $web($configKeyring, $now + WebProcessMark::REFRESH_WITHOUT_KEYRING_SECONDS + 1, null), 'a14 sin ver llavero: a los 60 segundos justos no; un segundo después, sí');
        foreach (['no es JSON', '{"uid":1}', str_replace($keyring->currentFingerprint(), 'zz-no-hex', $content), $content . str_repeat(' ', WebProcessMark::MAX_BYTES)] as $i => $broken) {
            $must(file_put_contents($mark, $broken) !== false, 'romper la marca');
            $check(WebProcessMark::read($mark) === null && $web($keyring, $now, $path) && WebProcessMark::read($mark) !== null, 'a15.' . ($i + 1) . ' una marca que no se entiende se reescribe');
        }
        $data = (array) json_decode($content, true);
        $must(file_put_contents($mark, (string) json_encode(['user' => "zz\e[2J", 'group' => "zz\nCONFIRMADA"] + $data)) !== false, 'ensuciar la marca');
        $dirty = WebProcessMark::read($mark);
        $check($dirty !== null && $dirty['user'] === null && $dirty['group'] === null, 'a16 un nombre con secuencias de control no llega a la terminal');
        echoTerminal(' ');

        echoTerminal('[b] Lo que no se puede escribir no rompe nada');
        $caught = [];
        set_error_handler(function (int $level, string $message) use (&$caught): bool {
            if ((error_reporting() & $level) !== 0) {
                $caught[] = $message;
            }
            return true;
        });
        $before = AppKeyring::swapForTesting($keyring);
        try {
            $must(mkdir("{$bench}/cerrada", 0555) && mkdir("{$bench}/ocupada") && mkdir("{$bench}/ocupada/web-process.json"), 'preparar las carpetas');
            $closedWritable = is_writable("{$bench}/cerrada");
            $closed = Config::note_web_process("{$bench}/cerrada/web-process.json", $path, 'fpm-fcgi', $now);
            $absent = Config::note_web_process("{$bench}/no-existe/web-process.json", $path, 'fpm-fcgi', $now);
            $busy = Config::note_web_process("{$bench}/ocupada/web-process.json", $path, 'fpm-fcgi', $now);
        } finally {
            restore_error_handler();
            //RETORNO-IGNORADO: devuelve el de la prueba, que ya no hace falta.
            AppKeyring::swapForTesting($before);
        }
        if ($closedWritable) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m b1: este usuario escribe en una carpeta 555 (root).");
        } else {
            $check(!$closed && $caught === [], 'b1 una carpeta sin escritura: false, sin avisos ni excepción', (string) json_encode($caught));
        }
        $check(!$absent && !$busy && $caught === [] && glob("{$bench}/ocupada/*.tmp") === [], 'b2 sin carpeta, o con el sitio ocupado: false, sin avisos y sin dejar el temporal', (string) json_encode($caught));
        echoTerminal(' ');

        echoTerminal('[c] app-key-status: cada resultado');
        $fresh($keyring, $now, $path);
        $expect('c1 CONFIRMADA', $status($keyring, $now + 10, $path), AppKeyCommands::STATUS_CONFIRMED, 0, 'La web lee el llavero');
        $expect('c2 a las 48 horas justas, todavía', $status($keyring, $now + WebProcessMark::TRUST_SECONDS, $path), AppKeyCommands::STATUS_CONFIRMED, 0);
        $expect('c3 SIN CONFIRMAR: más de 48 horas', $status($keyring, $now + WebProcessMark::TRUST_SECONDS + 1, $path), AppKeyCommands::STATUS_UNCONFIRMED, 2, 'más de 48 horas', 'Abra el sitio en el navegador y repita', "la web no puede escribir en {$bench}:");
        $expect('c4 SIN CONFIRMAR: fecha futura', $status($keyring, $now - 1, $path), AppKeyCommands::STATUS_UNCONFIRMED, 2, 'fecha futura');
        $keyringAt($now);
        $expect('c5 SIN CONFIRMAR: del mismo segundo que el llavero', $status($keyring, $now + 10, $path), AppKeyCommands::STATUS_UNCONFIRMED, 2, 'anterior al llavero', 'Espere un minuto', "la web no puede escribir en {$bench}:");
        $keyringAt($now - 1);
        $expect('c6 un segundo después del llavero, CONFIRMADA', $status($keyring, $now + 10, $path), AppKeyCommands::STATUS_CONFIRMED, 0);
        $fresh($defaultKeyring, $now, $path);
        $expect('c7 ILEGIBLE: la web ve el llavero y no lo lee', $status($keyring, $now + 10, $path), AppKeyCommands::STATUS_DIFFERENT, 1, 'ILEGIBLE: la web ve el llavero', 'tiene que poder entrar en');
        $fresh(new AppKeyring($keyring->current(), [], AppKeyring::SOURCE_CONFIG), $now, $path);
        $expect('c8 ILEGIBLE aunque la huella coincida: la web la toma de config.php', $status($keyring, $now + 10, $path), AppKeyCommands::STATUS_DIFFERENT, 1, 'ILEGIBLE');
        $fresh($keyring->rotatedTo(AppKeyring::generateKey()), $now, $path);
        $expect('c9 DISTINTA: la web lee otra clave', $status($keyring, $now + 10, $path), AppKeyCommands::STATUS_DIFFERENT, 1, 'DISTINTA: la web usa otra clave', 'tiene que poder entrar en');
        $fresh($defaultKeyring, $now, null);
        $expect('c10 CLAVE DE RELLENO', $status($defaultKeyring, $now + 10, null), AppKeyCommands::STATUS_PLACEHOLDER, 1, 'generate-app-key');
        $fresh($configKeyring, $now, null);
        $expect('c11 la de config.php, la misma en la web: CONFIRMADA con aviso', $status($configKeyring, $now + 10, null), AppKeyCommands::STATUS_CONFIRMED, 0, 'store-app-key');
        $fresh($defaultKeyring, $now, null);
        $placeholderKeyring = new AppKeyring('TODO:zz', [], AppKeyring::SOURCE_CONFIG);
        $fresh($placeholderKeyring, $now, $path);
        $expect('c11b la web usa la de relleno que trae config.php: lo dice', $status($keyring, $now + 10, $path), AppKeyCommands::STATUS_DIFFERENT, 1, 'usa la clave de config.php, que es la de relleno: es pública (huella');
        $check(!str_contains((string) file_get_contents($mark), 'TODO') && (WebProcessMark::read($mark)['placeholder'] ?? null) === true, 'c11c y la marca dice solo que lo es, sin la clave');
        $expect('c12 la de config.php, y la web con otra: DISTINTA', $status($configKeyring, $now + 10, null), AppKeyCommands::STATUS_DIFFERENT, 1, 'DISTINTA', 'Compruebe que el sitio sirve esta instalación');
        $fresh($keyring, $now, $path);
        $expect('c13 la terminal no lee el llavero: lo dice de ella', $status($configKeyring, $now + 10, $path, true), AppKeyCommands::STATUS_TERMINAL_UNREADABLE, 1, 'no puede leer', 'no de la web');
        $must(file_put_contents($mark, 'zz') !== false, 'romper la marca');
        $expect('c14 SIN CONFIRMAR: la marca no se entiende', $status($keyring, $now + 10, $path), AppKeyCommands::STATUS_UNCONFIRMED, 2, 'no se entiende');
        $must(unlink($mark), 'quitar la marca');
        $expect('c15 SIN CONFIRMAR: sin marca', $status($keyring, $now + 10, $path), AppKeyCommands::STATUS_UNCONFIRMED, 2, 'todavía no ha dejado su marca');
        echoTerminal(' ');

        echoTerminal('[d] La web no puede ENTRAR en la carpeta de claves: el caso entero');
        $must(unlink($path), 'quitar el llavero');
        $check($web($configKeyring, $now, $path), 'd1 la web deja su marca: no hay llavero');
        $must($keyring->save($path), 'crear el llavero');
        $keyringAt($now + 10);
        $must(chmod($folder, 0600), 'cerrar la carpeta');
        clearstatcache();
        if (is_file($path)) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m d2-d5: este usuario entra en una carpeta sin «x» (root).");
        } else {
            $expect('d2 y si quien no puede entrar es la terminal, lo dice de ella', $status($configKeyring, $now + 20, $path), AppKeyCommands::STATUS_TERMINAL_UNREADABLE, 1, 'no puede entrar en');
            $early = $web($configKeyring, $now + 30, $path);
            $must(chmod($folder, 0700), 'abrir la carpeta');
            clearstatcache();
            $expect('d3 creado el llavero, antes del minuto: SIN CONFIRMAR, y dice que espere', $status($keyring, $now + 30, $path), AppKeyCommands::STATUS_UNCONFIRMED, 2, 'Espere un minuto');
            $must(chmod($folder, 0600), 'cerrar la carpeta');
            clearstatcache();
            $late = $web($configKeyring, $now + 61, $path);
            $must(chmod($folder, 0700), 'abrir la carpeta');
            clearstatcache();
            $check(!$early && $late, 'd4 la web no reescribe antes del minuto, y después sí, sin ver el llavero');
            $expect('d5 y entonces la terminal dice ILEGIBLE, sin dar vueltas', $status($keyring, $now + 62, $path), AppKeyCommands::STATUS_DIFFERENT, 1, 'la web no ve el llavero', 'tiene que poder entrar en');
        }
        $must(chmod($folder, 0700), 'abrir la carpeta');
        echoTerminal(' ');

        echoTerminal('[e] Lo que cambia la clave dice cómo comprobarla');
        $must(mkdir("{$bench}/mover", 0700), 'preparar la carpeta');
        $check(in_array(AppKeyCommands::checkWeb(), AppKeyCommands::store("{$bench}/mover/" . AppKeyring::FILE_NAME, $configKeyring), true), 'e1 store-app-key');
        $already = AppKeyCommands::generate($path, $keyring, $keyring->currentFingerprint());
        $check(in_array(AppKeyCommands::checkWeb(), $already, true), 'e2 generate-app-key, tras el arranque que la creó');
        $source = (string) file_get_contents((string) (new \ReflectionClass(AppKeyCommands::class))->getFileName());
        $check(substr_count($source, 'self::checkWeb()') === 4, 'e3 y generate y rotate, que cierran sesiones o piden la base (por su código)');
        $check(str_contains((string) file_get_contents(basepath('app/core/bootstrap.php')), "\nConfig::note_web_process();"), 'e4 el arranque deja la marca');
        echoTerminal(' ');

        echoTerminal('[f] Los textos nombran las órdenes de la instalación: el repositorio entero, o solo el contenido de src/');
        $repository = "{$bench}/proyecto/src";
        $server = "{$bench}/dominio/public_html";
        $foreign = "{$bench}/dominio/bin";
        $must(mkdir("{$bench}/proyecto/bin", 0700, true) && mkdir($repository, 0700) && mkdir($server, 0700, true) && mkdir($foreign, 0700), 'preparar las dos instalaciones');
        foreach (["{$bench}/proyecto/bin/cli", "{$bench}/proyecto/permissions-and-property.sh", "{$foreign}/cli"] as $file) {
            $must(touch($file), "crear {$file}");
        }
        $check(InstallationCommands::action('zz a=1', $repository) === 'bin/cli zz a=1' && InstallationCommands::action('zz', "{$repository}/") === 'bin/cli zz', 'f1 con el repositorio, bin/cli');
        $check(InstallationCommands::action('zz a=1', $server) === "cd {$server} && php8.5 index.php cli zz a=1", 'f2 con solo el contenido de src/, index.php y su carpeta; un bin/cli de al lado no es de esta instalación', InstallationCommands::action('zz a=1', $server));
        $script = "{$bench}/proyecto/permissions-and-property.sh";
        $check(InstallationCommands::action('zz', "{$bench}/con espacio") === "cd '{$bench}/con espacio' && php8.5 index.php cli zz", 'f2b una carpeta con espacios, entre comillas');
        $check(InstallationCommands::actionWithoutPath('zz', $repository) === 'bin/cli zz' && InstallationCommands::actionWithoutPath('zz', $server) === 'php8.5 index.php cli zz' && !str_contains((string) file_get_contents(basepath('app/classes/PiecesPHP/SystemStatus/SystemHealth.php')), 'InstallationCommands::action('), 'f2c la Salud, que se descarga, no lleva la ruta de la instalación');
        $check(InstallationCommands::permissions($repository) === "bash {$script}" && !InstallationCommands::permissionsNeedRoot($repository)
            && InstallationCommands::keysPermissionsScript("{$bench}/proyecto/claves", $repository) === "bash {$script}"
            && InstallationCommands::keysPermissionsScript("{$bench}/proyecto/private/claves", $repository) === "bash {$script}"
            && InstallationCommands::keysPermissionsScript("{$bench}/otra/claves", $repository) === null, 'f3 el guion de la raíz, para las dos carpetas de claves que conoce, y ninguno para otra');
        $package = 'chown -R root:root /root/<carpeta> && chmod -R go-w /root/<carpeta> && bash /root/<carpeta>/permissions-and-property.sh';
        $served = "{$package} {$server}";
        $guide = (string) file_get_contents(basepath('permissions.sh'));
        $check(InstallationCommands::permissions($server) === $served && InstallationCommands::permissionsNeedRoot($server) && InstallationCommands::keysPermissionsScript("{$bench}/dominio/private/claves", $server) === $served
            && str_contains($guide, 'chown -R root:root /root/<carpeta> && chmod -R go-w /root/<carpeta>') && str_contains($guide, 'bash /root/<carpeta>/permissions-and-property.sh'), 'f3b en un servidor, el del paquete de la versión, con la ruta real del sitio: la misma orden que dice el guion', InstallationCommands::permissions($server));
        $served = implode("\n", AppKeyCommands::status("{$bench}/dominio/private/" . AppKeyring::FILE_NAME, $configKeyring, true, $mark, $now, $server)['lines']);
        $check(str_contains($served, 'ejecute, como root, su guion de permisos (<carpeta> es donde lo descomprimió): ' . InstallationCommands::permissions($server) . '. No use el del sitio ni una copia suya') && !str_contains($served, 'install ') && !str_contains($served, 'cp '), 'f3c y app-key-status la dice, sin copiar el guion del sitio', $served);
        $must(rename("{$bench}/proyecto/bin/cli", "{$bench}/proyecto/bin/otra") && rename("{$bench}/proyecto/permissions-and-property.sh", "{$bench}/proyecto/otro.sh"), 'quitar los del repositorio');
        clearstatcache();
        $check(InstallationCommands::action('zz', $repository) === "cd {$repository} && php8.5 index.php cli zz" && InstallationCommands::keysPermissionsScript("{$bench}/proyecto/claves", $repository) === "{$package} {$repository}", 'f4 en una carpeta src/ sin ellos al lado, index.php y el guion del paquete');
        $must(rename("{$bench}/proyecto/bin/otra", "{$bench}/proyecto/bin/cli") && rename("{$bench}/proyecto/otro.sh", "{$bench}/proyecto/permissions-and-property.sh"), 'reponer los del repositorio');
        clearstatcache();
        $check(str_ends_with(AppKeyCommands::checkWeb($repository), 'ejecute bin/cli app-key-status.') && str_ends_with(AppKeyCommands::checkWeb($server), "ejecute cd {$server} && php8.5 index.php cli app-key-status."), 'f5 la línea de generate, store y rotate, en las dos');
        foreach ([[$defaultKeyring, 'generate-app-key'], [$configKeyring, 'store-app-key']] as $i => [$inUse, $action]) {
            $fresh($inUse, $now, null);
            $texts = array_map(fn(string $directory): string => implode("\n", AppKeyCommands::status(null, $inUse, false, $mark, $now + 1, $directory)['lines']), [$repository, $server]);
            $check(str_contains($texts[0], "bin/cli {$action}") && str_contains($texts[1], "cd {$server} && php8.5 index.php cli {$action}") && !str_contains($texts[1], 'bin/cli'), 'f6.' . ($i + 1) . " app-key-status nombra {$action}, en las dos", $texts[1]);
        }
        //El mismo fallo con la carpeta de claves al lado del repositorio, y en un servidor con una que el guion no conoce.
        foreach (['la web' => [$keyring, false, 'El servidor web'], 'la terminal' => [$configKeyring, true, 'La terminal']] as $side => [$inUse, $unreadable, $who]) {
            $texts = [];
            foreach (['proyecto' => $repository, 'dominio' => $server] as $installation => $directory) {
                $place = $installation === 'proyecto' ? "{$bench}/proyecto/claves" : "{$bench}/otra/claves";
                $must(is_dir($place) || mkdir($place, 0700, true), 'preparar las claves');
                $must($keyring->save("{$place}/" . AppKeyring::FILE_NAME), 'crear el llavero');
                clearstatcache();
                $fresh($defaultKeyring, $now, "{$place}/" . AppKeyring::FILE_NAME);
                $result = AppKeyCommands::status("{$place}/" . AppKeyring::FILE_NAME, $inUse, $unreadable, $mark, $now + 1, $directory, $now - 1);
                $texts[$installation] = implode("\n", $result['lines']);
                echoTerminal("      | {$installation}: " . (string) end($result['lines']));
            }
            $place = "{$bench}/otra/claves";
            $check(str_contains($texts['proyecto'], "Ejecute el guion de permisos, con la cuenta dueña del sitio y no como root: bash {$script}. Después,") && !str_contains($texts['proyecto'], '2770'), "f7 si no lee {$side}, con el repositorio, el guion de la raíz", $texts['proyecto']);
            $check(preg_match("/{$who} (\\(usuario \\S+, grupo \\S+\\) )?tiene que poder entrar en/", $texts['dominio']) === 1 && str_contains($texts['dominio'], "entrar en {$place} y leer {$place}/" . AppKeyring::FILE_NAME)
                && str_contains($texts['dominio'], 'siendo su dueño, o por el grupo, con la carpeta en 2770 y el archivo en 0640') && !str_contains($texts['dominio'], '.sh'), "f8 si no lee {$side}, en una carpeta que el guion no conoce, qué tiene que cumplirse, sin nombrar un guion que no lo arregla", $texts['dominio']);
        }
        $nameless = (string) json_encode(['user' => null, 'group' => null] + (array) json_decode((string) file_get_contents($mark), true));
        $must(file_put_contents($mark, $nameless) !== false, 'quitar los nombres');
        $check(str_contains(implode("\n", AppKeyCommands::status("{$bench}/otra/claves/" . AppKeyring::FILE_NAME, $keyring, false, $mark, $now + 1, $server, $now - 1)['lines']), "\nEl servidor web tiene que poder entrar"), 'f9 sin usuario ni grupo en la marca, el servidor web a secas');
        echoTerminal(' ');

        //Los que se le dicen a una persona en un servidor (H824): la orden sale de InstallationCommands, no escrita a mano.
        $spoken = array_map(fn(string $task): string => "app/classes/Terminal/Tasks/{$task}Task.php", ['DbRestore', 'DbUpdate', 'MailDoctor', 'PublicSiteExport', 'PublicSiteImport', 'RepairEscapedText', 'SyncOTPRecords', 'UsersMetaNormalize', 'AppKeyStatus', 'GenerateAppKey', 'StoreAppKey', 'RotateAppKey', 'RetireAppKey', 'SealLegacyData']);
        $spoken[] = 'app/classes/Terminal/Tasks/AppKeyCommands.php';
        foreach (['SystemStatusRoutes.php', 'SystemHealth.php', 'Mappers/MailLogMapper.php', 'lang/en.php'] as $file) {
            $spoken[] = "app/classes/PiecesPHP/SystemStatus/{$file}";
        }
        $handwritten = function (string $code): array {
            $lines = [];
            foreach (\PhpToken::tokenize($code) as $token) {
                if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML]) && preg_match('/bin\/cli |permissions-and-property\.sh|permissions\.sh/', $token->text) === 1) {
                    $lines[] = $token->line;
                }
            }
            return $lines;
        };
        $found = [];
        foreach ($spoken as $file) {
            foreach ($handwritten((string) file_get_contents(basepath($file))) as $line) {
                $found[] = "{$file}:{$line}";
            }
        }
        $check($found === [], 'f10 ningún texto de los que se ven en un servidor escribe a mano bin/cli ni un guion de permisos', implode(', ', $found));
        $check($handwritten("<?php\n//bin/cli zz\n\$a = 'bin/cli zz';\n\$b = \"x {\$a} permissions.sh\";\n") === [3, 4], 'f11 CANARIO: los ve en una cadena y no en un comentario');
        echoTerminal(' ');

        echoTerminal('[g] Un cambio de dueño o de permisos no toca la mtime: la web pierde el llavero y app/cache a la vez');
        $keys = "{$bench}/permisos";
        $lost = "{$keys}/" . AppKeyring::FILE_NAME;
        $cache = "{$bench}/cache";
        $kept = "{$cache}/web-process.json";
        //Las fechas van en segundos: hasta que cambie el segundo, dos hechos no se ordenan.
        $nextSecond = function (): int {
            for ($start = time(); time() === $start;) {
                usleep(20000);
            }
            //La fecha de los archivos va unos milisegundos por detrás de time().
            usleep(50000);
            return time();
        };
        $must(mkdir($keys, 0700) && mkdir($cache, 0700) && $keyring->save($lost) && touch($lost, $now - 5000), 'preparar el llavero y la caché');
        $at = $nextSecond();
        $before = AppKeyring::swapForTesting($keyring);
        $must(Config::note_web_process($kept, $lost, 'fpm-fcgi', $at), 'dejar la marca');
        $expect('g1 con la web bien, CONFIRMADA', AppKeyCommands::status($lost, $keyring, false, $kept, $at), AppKeyCommands::STATUS_CONFIRMED, 0);
        $at = $nextSecond();
        $must(chmod($lost, 0600) && chmod($cache, 0555), 'cambiar los permisos');
        clearstatcache();
        $check(WebProcessMark::keyringTime($lost) >= $at && filemtime($lost) === $now - 5000, 'g2 un chmod del llavero mueve su fecha, y su mtime no');
        AppKeyring::set($defaultKeyring);
        $rewritten = Config::note_web_process($kept, $lost, 'fpm-fcgi', $at + 1);
        //RETORNO-IGNORADO: devuelve el de la prueba, que ya no hace falta.
        AppKeyring::swapForTesting($before);
        if (is_writable($cache)) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m g3-g4: este usuario escribe en una carpeta 555 (root).");
        } else {
            $check(!$rewritten && AppKeyCommands::status($lost, $keyring, false, $kept, $at + 1, null, filemtime($lost) ?: null)['status'] === AppKeyCommands::STATUS_CONFIRMED, 'g3 la web, que ya no lee la clave, no puede corregir su marca: con la mtime sola saldría CONFIRMADA');
            $expect('g4 y con las tres fechas, SIN CONFIRMAR', AppKeyCommands::status($lost, $keyring, false, $kept, $at + 1), AppKeyCommands::STATUS_UNCONFIRMED, 2, 'anterior al llavero', "la web no puede escribir en {$cache}:");
        }
        $must(chmod($cache, 0700), 'abrir la caché');
        $previousTime = WebProcessMark::keyringTime($lost);
        $at = $nextSecond();
        $must(chmod($keys, 0750), 'cambiar la carpeta');
        $check($previousTime !== null && $previousTime < $at && WebProcessMark::keyringTime($lost) >= $at, 'g5 un chmod de la carpeta sola, también');
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        AppKeyring::set($previousKeyring);
        if (is_dir($bench)) {
            shell_exec('chmod -R u+rwX ' . escapeshellarg($bench) . ' && rm -rf ' . escapeshellarg($bench));
        }
        clearstatcache();
        $check(!file_exists($bench) && AppKeyring::get() === $previousKeyring, 'z1 el banco se retiró y la clave en uso es la de antes');
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La marca que deja la web (quién es y la huella de la clave que usa, nunca la clave), cuándo se reescribe, y cada resultado de app-key-status: confirmada, distinta o ilegible, y sin confirmar. Llaveros y marcas propios en un temporal.')->setEffects([CliActions::EFFECT_FILES])->register();
