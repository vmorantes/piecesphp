<?php

//Las carpetas que crea la aplicación copian los permisos de la que las contiene (ADR 0104). Trabaja en dos bancos propios,
//uno en el temporal del sistema y otro en app/cache (por su grupo), y los retira.
//@areas nucleo
//@lane alone planta o borra carpetas en src/app mientras otras la recorren

use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Forms\FileUpload;
use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Core\Statics\ServerStatics;
use PiecesPHP\FileManager\Controllers\FileManagerController;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\VerifyIntegrityTask;

CliActions::make('unit-tests:core/inherited-directory', function ($args) {

    echoTerminal("\e[33m[TEST:InheritedDirectory] Las carpetas nacen con los permisos de la que las contiene\e[39m");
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
    $mode = function (string $path): string {
        clearstatcache(true, $path);
        return is_dir($path) || is_file($path) ? sprintf('%o', fileperms($path) & 07777) : 'no existe';
    };
    $must = function (bool $done, string $what): void {
        if (!$done) {
            throw new \RuntimeException("no se pudo {$what}");
        }
    };

    $stamp = bin2hex(random_bytes(5));
    $bench = sys_get_temp_dir() . "/zz-carpetas-{$stamp}";
    $cacheRelative = "app/cache/zz-carpetas-{$stamp}";
    $cacheBench = basepath($cacheRelative);
    //Una contenedora con ese modo exacto.
    $container = function (string $name, int $permissions) use ($bench, $must): string {
        $path = "{$bench}/{$name}";
        $must(mkdir($path, 0700) && chmod($path, $permissions), "preparar {$path}");
        return $path;
    };
    //Lo que devuelve una llamada y los avisos que deja, sin que aborten la prueba.
    /** @return array{0:mixed,1:string[]} */
    $warnings = function (callable $call): array {
        $caught = [];
        set_error_handler(function (int $level, string $message) use (&$caught): bool {
            if ((error_reporting() & $level) !== 0) {
                $caught[] = $message;
            }
            return true;
        });
        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }
        return [$result, $caught];
    };
    $umaskBefore = umask(0022);

    try {
        $must(mkdir($bench, 0700) && mkdir($cacheBench, 0775) && chmod($cacheBench, 02775), 'preparar los bancos');

        echoTerminal('[a] Con umask 022, dos niveles nuevos copian el modo de la contenedora');
        foreach ([[02775, '2775'], [0755, '755'], [02777, '2775'], [0750, '750'], [0700, '700'], [0777, '775']] as $i => [$permissions, $expected]) {
            $base = $container("a{$i}", $permissions);
            $made = InheritedDirectory::create("{$base}/uno/dos");
            $check($made && $mode("{$base}/uno") === $expected && $mode("{$base}/uno/dos") === $expected, sprintf('a%d contenedora %o: los dos en %s', $i + 1, $permissions, $expected), "{$mode("{$base}/uno")} · {$mode("{$base}/uno/dos")}");
        }
        $must(InheritedDirectory::create("{$cacheBench}/uno/dos"), 'crear en el banco de app/cache');
        $check(filegroup("{$cacheBench}/uno/dos") === filegroup($cacheBench), 'a7 con setgid, el grupo es el de la contenedora');
        $check(umask() === 0022, 'a8 la umask del proceso queda como estaba', sprintf('%o', umask()));
        echoTerminal(' ');

        echoTerminal('[b] Sin setgid y con un grupo que no es el del proceso, sin escritura de grupo');
        //app/cache le da su grupo; sin su setgid, lo nuevo nace con el del proceso.
        $foreign = "{$cacheBench}/ajena";
        $must(mkdir($foreign, 0775) && chmod($foreign, 0775), "preparar {$foreign}");
        if (!function_exists('posix_getegid') || filegroup($foreign) === posix_getegid()) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m b1: el grupo de app/cache es el de este proceso, o falta la extensión posix: no hay grupo ajeno con el que probar.");
        } else {
            $check(InheritedDirectory::create("{$foreign}/nueva") && $mode("{$foreign}/nueva") === '755', 'b1 contenedora 775 de otro grupo: 755', $mode("{$foreign}/nueva"));
            $check(FileManagerController::volumeModes($foreign) === ['dirMode' => 0755, 'tmbPathMode' => 0755, 'fileMode' => 0644], 'b2 y elFinder, igual en un volumen así');
        }
        echoTerminal(' ');

        echoTerminal('[c] Lo que ya existe no se toca, y lo que no se puede crear da false');
        $base = $container('c', 0755);
        $must(mkdir("{$base}/existe", 0700) && chmod("{$base}/existe", 02775), 'preparar la existente');
        $check(InheritedDirectory::create("{$base}/existe") && $mode("{$base}/existe") === '2775', 'c1 create() no cambia una existente', $mode("{$base}/existe"));
        [$result, $caught] = $warnings(fn(): bool => make_directory("{$base}/existe"));
        $check($result === true && $caught === [] && $mode("{$base}/existe") === '2775', 'c2 make_directory() tampoco, ni avisa', $mode("{$base}/existe") . ' ' . json_encode($caught));
        $must(file_put_contents("{$base}/archivo", 'zz') !== false, 'escribir el archivo');
        [$result, $caught] = $warnings(fn(): bool => InheritedDirectory::create("{$base}/archivo/uno/dos"));
        $check($result === false && $caught === [] && is_file("{$base}/archivo"), 'c3 un archivo en medio: false, sin avisos', json_encode([$result, $caught]) ?: '');
        $must(symlink("{$base}/no-esta", "{$base}/roto"), 'crear el enlace roto');
        [$result, $caught] = $warnings(fn(): bool => InheritedDirectory::create("{$base}/roto/uno"));
        $check($result === false && $caught === [] && !file_exists("{$base}/no-esta"), 'c4 un enlace roto en medio: false, y no crea su destino');
        $closed = $container('cerrada', 0555);
        if (is_writable($closed)) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m c5-c6: este usuario escribe en una carpeta 555 (root).");
        } else {
            [$result, $caught] = $warnings(fn(): bool => InheritedDirectory::create("{$closed}/uno/dos"));
            $check($result === false && $caught === [] && !file_exists("{$closed}/uno") && umask() === 0022, 'c5 una contenedora sin escritura: false, sin avisos, y la umask como estaba', json_encode([$result, $caught]) ?: '');
            [$result, $caught] = $warnings(fn(): bool => InheritedDirectory::createOrWarn("{$closed}/uno/dos"));
            $check($result === false && count($caught) === 1 && str_starts_with($caught[0], 'mkdir()') && umask() === 0022, 'c6 createOrWarn() deja UN aviso, el de mkdir()', (string) json_encode($caught));
            $duringWarning = null;
            set_error_handler(function () use (&$duringWarning): bool {
                if ((error_reporting() & \E_WARNING) !== 0) {
                    $duringWarning = umask();
                }
                return true;
            });
            try {
                //RETORNO-IGNORADO: interesa la umask que ve el manejador, no el resultado.
                InheritedDirectory::createOrWarn("{$closed}/tres");
            } finally {
                restore_error_handler();
            }
            $check($duringWarning === 0022, 'c6b y el manejador del aviso corre con la umask del proceso', var_export($duringWarning, true));
        }
        $check(InheritedDirectory::create("{$base}/barra/") && $mode("{$base}/barra") === '755', 'c7 con barra final, igual', $mode("{$base}/barra"));
        echoTerminal(' ');

        echoTerminal('[d] Un caso por familia de llamador, en una contenedora 2775');
        $family = $container('d', 02775);
        $source = "{$bench}/origen.txt";
        $must(file_put_contents($source, 'zz') !== false, 'escribir el origen');
        $check(FileUpload::copyFileTo("{$family}/publica/uno", $source, 'zz', 'txt') !== '' && $mode("{$family}/publica/uno") === '2775', 'd1 la subida pública', $mode("{$family}/publica/uno"));
        $check(ProtectedUploads::moveUploadedToPrivate($source, "{$family}/protegida/uno", 'zz', 'txt', true, 'rename', '.zzsufijo') !== '' && $mode("{$family}/protegida/uno") === '2775', 'd2 la subida protegida', $mode("{$family}/protegida/uno"));
        $write = new \ReflectionMethod(ServerStatics::class, 'writeAtomically');
        $written = $write->invoke(null, "{$family}/cache/uno", "{$family}/cache/uno/zz.css", 'a{}');
        $check($written === true && $mode("{$family}/cache/uno") === '2775' && $mode("{$family}/cache/uno/zz.css") === '664', 'd3 la caché de estáticos, y su archivo en 664', "{$mode("{$family}/cache/uno")} · {$mode("{$family}/cache/uno/zz.css")}");
        $check(SettingsController::makeGroupWritableFolder("{$family}/configuracion/uno") && $mode("{$family}/configuracion/uno") === '2775', 'd4 Configuración', $mode("{$family}/configuracion/uno"));
        $check(make_directory("{$family}/util/uno") && $mode("{$family}/util/uno") === '2775', 'd5 make_directory()', $mode("{$family}/util/uno"));
        echoTerminal(' ');

        echoTerminal('[e] El gestor de archivos: su volumen y lo que elFinder crea dentro');
        foreach ([[02775, '2775', '775', '664'], [0755, '755', '755', '644']] as $i => [$permissions, $volumeMode, $insideMode, $fileMode]) {
            $must(mkdir("{$cacheBench}/gestor{$i}", 0700) && chmod("{$cacheBench}/gestor{$i}", $permissions), 'preparar el gestor');
            $roots = FileManagerController::structureOptions([['relativePath' => 'documents']], [], "{$cacheRelative}/gestor{$i}");
            $volume = "{$cacheBench}/gestor{$i}/documents";
            $check($mode($volume) === $volumeMode, "e1 en {$volumeMode}, la carpeta del volumen", $mode($volume));
            $modes = array_map(fn(string $option): string => sprintf('%o', $roots[0][$option] ?? 0), ['dirMode', 'tmbPathMode', 'fileMode']);
            $check($modes === [$insideMode, $insideMode, $fileMode], "e2 en {$volumeMode}, dirMode, tmbPathMode y fileMode", implode(' · ', $modes));
            $manager = new \elFinder(['roots' => $roots]);
            $opened = $manager->exec('open', ['target' => '', 'init' => true, 'tree' => false]);
            $target = is_array($opened['cwd'] ?? null) ? (string) ($opened['cwd']['hash'] ?? '') : '';
            $manager->exec('mkdir', ['target' => $target, 'name' => 'zz-carpeta']);
            $manager->exec('mkfile', ['target' => $target, 'name' => 'zz-nota.txt']);
            $check($mode("{$volume}/zz-carpeta") === $insideMode, "e3 en {$volumeMode}, una carpeta creada desde elFinder", $mode("{$volume}/zz-carpeta") . ' ' . json_encode($opened['error'] ?? null));
            $check($mode("{$volume}/zz-nota.txt") === $fileMode, "e4 en {$volumeMode}, un archivo creado desde elFinder", $mode("{$volume}/zz-nota.txt"));
            $check($mode("{$volume}/.tmb") === $insideMode, "e5 en {$volumeMode}, la carpeta de miniaturas", $mode("{$volume}/.tmb"));
        }
        echoTerminal(' ');

        echoTerminal('[f] La comprobación 86 de verify-integrity, con fuentes propias: ningún mkdir() sin revisar');
        $looseMkdir = new \ReflectionMethod(VerifyIntegrityTask::class, 'checkLooseMkdir');
        $judge = fn(array $sources, array $reviewed = [], bool $canary = false): array => $looseMkdir->invoke(null, $sources, $reviewed, $canary);
        $json = fn(array $failures): string => (string) json_encode($failures, \JSON_UNESCAPED_UNICODE);
        $entry = ['file' => 'app/zz.php', 'count' => 1, 'motive' => 'zz'];
        foreach (['mkdir($a);', '\\mkdir($a);', '@MKDIR ($a);'] as $i => $statement) {
            $new = $judge(['app/zz.php' => "<?php\n{$statement}\n"]);
            $check(count($new) === 1 && str_contains($new[0], 'src/app/zz.php:2') && str_contains($new[0], 'InheritedDirectory::create()'), 'f1.' . ($i + 1) . " «{$statement}» sin revisar falla, con su línea", $json($new));
        }
        $check($judge(['app/zz.php' => "<?php\nclass Zz { function mkdir(\$a) {} function &mkdirRef() {} }\nfunction &mkdir(\$a) {}\n\$a->mkdir(\$b); \$a?->mkdir(\$b); Zz::mkdir(\$b);\n//mkdir(\$a);\n\$c = 'mkdir(1)';\n_mkdir(\$a);\n"]) === [], 'f2 ni métodos, ni definiciones, ni comentarios, ni cadenas');
        $check($judge(['app/zz.php' => "<?php\nmkdir(\$a);\n"], [$entry]) === [], 'f3 revisado, con su cuenta y su motivo, pasa');
        $twice = $judge(['app/zz.php' => "<?php\nmkdir(\$a);\nmkdir(\$b);\n"], [$entry]);
        $check(count($twice) === 1 && str_contains($twice[0], 'aparece 2'), 'f4 uno más en un archivo revisado falla', $json($twice));
        $stale = $judge(['app/zz.php' => "<?php\n"], [$entry]);
        $check(count($stale) === 1 && str_contains($stale[0], 'quita la entrada'), 'f5 una entrada de más falla', $json($stale));
        $unexplained = $judge(['app/zz.php' => "<?php\nmkdir(\$a);\n"], [['motive' => ' '] + $entry]);
        $check(count($unexplained) === 1 && str_contains($unexplained[0], 'no tiene motivo'), 'f6 una entrada sin motivo falla', $json($unexplained));
        $blind = $judge(['app/zz.php' => "<?php\n"], [], true);
        $check(count($blind) === 1 && str_starts_with($blind[0], 'CANARIO') && $judge([VerifyIntegrityTask::MKDIR_OWNER => "<?php\nmkdir(\$a);\n"], [], true) === [], 'f7 CANARIO: sin ver los de InheritedDirectory falla; viéndolos, no los pide revisados', $json($blind));
        //La lista no viaja: en la distribución f8 no aplica.
        if (\Terminal\Distribution::applies('f8', [VerifyIntegrityTask::MKDIR_REVIEWED_RELATIVE_PATH])) {
            $check($looseMkdir->invoke(null) === [], 'f8 el árbol, con su lista, pasa');
        }
        echoTerminal(' ');
        echoTerminal('[g] El registro de errores: sus carpetas, creadas dentro de un error y sin autoload');
        $core = basepath('app/core/psr4/PiecesPHP/Core');
        $handlerFiles = ['Logs/LogFile.php', 'CustomErrorsHandlers/ErrorSeverity.php', 'CustomErrorsHandlers/GenericHandler.php', 'CustomErrorsHandlers/PhpErrorHandler.php'];
        //Un proceso aparte que carga el manejador a mano, como el arranque. Devuelve su código de salida y lo que dijo.
        /** @return array{0:int,1:string} */
        $process = function (string $code, string $umask = '0022', ?string $from = null, string $openBasedir = '', string $memoryCeiling = '-1') use ($bench, $core, $handlerFiles, $must): array {
            $script = "{$bench}/zz-proceso-" . bin2hex(random_bytes(4)) . '.php';
            $source = "<?php\nuse PiecesPHP\\Core\\CustomErrorsHandlers\\GenericHandler;\nuse PiecesPHP\\Core\\CustomErrorsHandlers\\PhpErrorHandler;\n";
            foreach ($handlerFiles as $file) {
                $source .= 'require ' . var_export(($from ?? $core) . '/' . $file, true) . ";\n";
            }
            $source .= "umask({$umask});\n\$listen = function (bool \$isLocal): void { set_error_handler(fn(\$t, \$m, \$f, \$l) => PhpErrorHandler::handle(\$t, \$m, \$f, \$l, \$isLocal)); };\n{$code}\n";
            $must(file_put_contents($script, $source) !== false, "escribir {$script}");
            $opened = proc_open(['timeout', '20', PHP_BINARY, '-d', $memoryCeiling === '-1' ? 'memory_limit=128M' : 'memory_limit=8M', '-d', 'display_errors=1', '-d', 'log_errors=0', '-d', 'date.timezone=' . date_default_timezone_get(), '-d', "open_basedir={$openBasedir}", '-d', "max_memory_limit={$memoryCeiling}", $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($opened)) {
                throw new \RuntimeException('no se pudo abrir el proceso');
            }
            $said = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            return [proc_close($opened), $said];
        };
        $day = date('Ymd');
        $folders = ['', '/olds', '/error-traces', '/error-soft', "/error-soft/{$day}"];
        $modesOf = fn(string $logs): string => implode(' ', array_map(fn(string $folder): string => $mode($logs . $folder), $folders));
        $entries = fn(string $logs): int => substr_count((string) @file_get_contents($logs . '/' . GenericHandler::FILE_ENTRIES), "\n");
        $soft = fn(string $logs): string => "GenericHandler::logSoft(new ErrorException('zz', 0, E_WARNING, 'zz', 1), 'E_WARNING', [], '{$logs}');";
        foreach (['0022', '0002'] as $i => $umask) {
            foreach ([[02770, '2770'], [02775, '2775'], [0755, '755'], [0750, '750']] as [$permissions, $expected]) {
                $base = $container("g1-{$umask}-{$expected}", $permissions);
                [$code, $said] = $process($soft("{$base}/logs"), $umask);
                $check($code === 0 && $said === '' && $entries("{$base}/logs") === 1 && $modesOf("{$base}/logs") === implode(' ', array_fill(0, 5, $expected)), 'g1.' . ($i + 1) . " umask {$umask}, en una carpeta {$expected}, las cinco en {$expected}", $modesOf("{$base}/logs") . " {$said}");
            }
        }
        $must(mkdir("{$cacheBench}/registro", 0700) && chmod("{$cacheBench}/registro", 02770), 'preparar el registro');
        [$code, $said] = $process($soft("{$cacheBench}/registro") . ' ' . $soft("{$cacheBench}/registro"));
        $softDay = "{$cacheBench}/registro/error-soft/{$day}";
        $counters = glob("{$softDay}/*") ?: [];
        $check($code === 0 && $said === '' && $mode($softDay) === '2770' && filegroup($softDay) === filegroup($cacheBench), 'g2 la carpeta del día, en 2770 y con el grupo de la que la contiene', $mode($softDay) . " {$said}");
        $check($entries("{$cacheBench}/registro") === 1 && count($counters) === 1 && $mode($counters[0]) === '664' && filesize($counters[0]) === GenericHandler::SOFT_COUNTER_HEADER + 2, 'g3 y dos avisos iguales: una entrada que cuenta dos, con su contador en 664', $entries("{$cacheBench}/registro") . ' entradas, ' . count($counters) . ' contadores');

        //La clase que crea las carpetas, ausente o estropeada, en una copia del manejador.
        $broken = [
            'no está' => null,
            'no compila' => '<?php class {',
            'lanza' => "<?php\nnamespace PiecesPHP\\Core\\Helpers\\Directories;\nclass InheritedDirectory { static function create(\$p): bool { throw new \\RuntimeException('zz lanza'); } }",
            'avisa y no puede' => "<?php\nnamespace PiecesPHP\\Core\\Helpers\\Directories;\nclass InheritedDirectory { static function create(\$p): bool { trigger_error('zz avisa', E_USER_WARNING); return false; } }",
        ];
        foreach (array_keys($broken) as $i => $case) {
            $copy = $container("g4-{$i}", 02770);
            foreach ([...array_map(dirname(...), $handlerFiles), 'Helpers/Directories'] as $folder) {
                $must(is_dir("{$copy}/Core/{$folder}") || mkdir("{$copy}/Core/{$folder}", 0700, true), 'preparar la copia');
            }
            foreach ($handlerFiles as $file) {
                $must(copy("{$core}/{$file}", "{$copy}/Core/{$file}"), "copiar {$file}");
            }
            $must($broken[$case] === null || file_put_contents("{$copy}/Core/Helpers/Directories/InheritedDirectory.php", $broken[$case]) !== false, 'estropear la clase');
            //Con el manejador puesto, en local (un aviso aborta) y fuera (se anota): solo queda el error, y nada más.
            foreach (['true', 'false'] as $isLocal) {
                $logs = "{$copy}/logs-{$isLocal}";
                [$code, $said] = $process("define('LOG_ERRORS_PATH', '{$logs}'); define('LOG_ERRORS_BACKUP_PATH', '{$logs}/olds'); \$listen({$isLocal}); (new GenericHandler(new RuntimeException('zz grave')))->logging(); echo 'sigue';", '0022', "{$copy}/Core");
                $check($code === 0 && $said === 'sigue' && $entries($logs) === 1 && $mode($logs) === '2755', 'g4.' . ($i + 1) . " la clase {$case} (local: {$isLocal}): el error se anota solo, con la carpeta de siempre", "{$entries($logs)} entradas, {$mode($logs)}, {$said}");
            }
        }

        //Errores de verdad: un aviso con el manejador puesto, y dos muertes que solo se ven al cerrar PHP.
        $base = $container('g5', 02770);
        $constants = fn(string $logs): string => "define('LOG_ERRORS_PATH', '{$logs}'); define('LOG_ERRORS_BACKUP_PATH', '{$logs}/olds');";
        [$code, $said] = $process($constants("{$base}/aviso") . " \$listen(false); echo file_get_contents('/zz/no-esta') === false ? 'sigue' : '';");
        $check($code === 0 && $said === 'sigue' && $entries("{$base}/aviso") === 1 && $modesOf("{$base}/aviso") === '2770 2770 2770 2770 2770', 'g5 un aviso de PHP de verdad', $modesOf("{$base}/aviso") . " {$said}");
        $record = "\$e = error_get_last(); \$m = (string) (\$e['message'] ?? ''); (new GenericHandler(new ErrorException(\$m, 0, 1, 'zz', 1)))->logging(); " . "GenericHandler::logSoft(new ErrorException(\$m, 0, 2, 'zz', 1), 'E_WARNING');";
        //Quien anota desde un cierre suelta antes una reserva suya: sin ella puede no quedar ni para llamar al manejador.
        $atEnd = fn(int $reserve): string => "\$gap = str_repeat('h', {$reserve}); register_shutdown_function(function () { \$GLOBALS['gap'] = null; {$record} });";
        $deaths = [
            'por memoria, de una vez' => ["ini_set('memory_limit', '8M'); \$x = str_repeat('x', 64 * 1024 * 1024);", 'Allowed memory size'],
            //Poco a poco no queda sitio ni para cargar una clase. Con varios tamaños: cada uno deja otro hueco.
            'por memoria, de 90 en 90' => ["ini_set('memory_limit', '8M'); \$x = []; while (true) { \$x[] = str_repeat('x', 90); }", 'Allowed memory size'],
            'por memoria, de 100 en 100' => ["ini_set('memory_limit', '8M'); \$x = []; while (true) { \$x[] = str_repeat('x', 100); }", 'Allowed memory size'],
            'por memoria, de 120 en 120' => ["ini_set('memory_limit', '8M'); \$x = []; while (true) { \$x[] = str_repeat('x', 120); }", 'Allowed memory size'],
            'por memoria, de 300 en 300' => ["ini_set('memory_limit', '8M'); \$x = []; while (true) { \$x[] = str_repeat('x', 300); }", 'Allowed memory size'],
            'por memoria, de 370 en 370' => ["ini_set('memory_limit', '8M'); \$x = []; while (true) { \$x[] = str_repeat('x', 370); }", 'Allowed memory size'],
            'por memoria, de 900 en 900' => ["ini_set('memory_limit', '8M'); \$x = []; while (true) { \$x[] = str_repeat('x', 900); }", 'Allowed memory size'],
            'por un error fatal' => ["eval('class ZzUno {} class ZzUno {}');", 'Cannot redeclare class'],
        ];
        foreach (array_keys($deaths) as $i => $death) {
            $logs = "{$base}/muerte-{$i}";
            [$code, $said] = $process($constants($logs) . " \$listen(false); {$atEnd(65536)} {$deaths[$death][0]}");
            $written = (string) @file_get_contents($logs . '/' . GenericHandler::FILE_ENTRIES);
            $check($code === 255 && substr_count($written, $deaths[$death][1]) === 2 && $entries($logs) === 2 && $modesOf($logs) === '2770 2770 2770 2770 2770', "g6 al morir {$death}, el error se anota y las cinco nacen en 2770", $modesOf($logs) . " {$said}");
        }
        //open_basedir deja fuera el registro: hasta mirar si la carpeta está da un aviso.
        $outside = $container('g7', 02770);
        [$code, $said] = $process($constants("{$outside}/logs") . " \$listen(true); \$h = new GenericHandler(new RuntimeException('zz')); echo 'sigue';", '0022', null, "{$core}:{$base}:{$bench}/zz-proceso");
        $check($code === 0 && $said === 'sigue', 'g7 un registro fuera de open_basedir: su aviso no sale del manejador', "{$code} {$said}");
        //max_memory_limit no deja subir la memoria: con 16 KB libres se anota con la carpeta de siempre, pero no cabe la clase.
        $logs = "{$base}/sin-sitio";
        [$code, $said] = $process($constants($logs) . " {$atEnd(16384)} \$x = []; while (true) { \$x[] = str_repeat('x', 100); }", '0022', null, '', '8M');
        $check($code === 255 && $entries($logs) === 2 && $mode($logs) === '2755', 'g8 al morir sin memoria que subir, no se carga la clase: el error se anota con la carpeta de siempre', "{$entries($logs)} entradas, {$mode($logs)}, {$said}");
        //Se sube lo que max_memory_limit deja, y de verdad: 3 MB más no caben en los 8 de antes.
        $logs = "{$base}/hasta-el-tope";
        [$code, $said] = $process($constants($logs) . " \$x = str_repeat('x', 4 * 1024 * 1024); (new GenericHandler(new RuntimeException('zz')))->logging(); \$y = str_repeat('y', 3 * 1024 * 1024); echo ini_get('memory_limit');", '0022', null, '', '10M');
        $check($code === 0 && $said === '10485760' && $entries($logs) === 1, 'g9 con un máximo de 10 MB, el límite sube hasta ahí y se aplica', "{$code} {$said}");
        //Una carpeta que no se puede crear se intenta en cada error: la memoria sube una vez, no una por intento.
        $logs = "{$base}/bucle";
        $must(mkdir($logs, 0700) && file_put_contents("{$logs}/error-soft", 'zz') !== false, 'preparar el bucle');
        [$code, $said] = $process($constants($logs) . " ini_set('memory_limit', '8M'); \$x = []; for (\$i = 0; \$i < 200; \$i++) { \$x[] = str_repeat('x', 102400); {$soft($logs)} } echo 'sin tope';");
        $check($code === 255 && str_contains($said, 'Allowed memory size') && $entries($logs) > 0, 'g10 un bucle de errores que retiene memoria sigue teniendo tope', "{$code} " . mb_substr($said, 0, 200));
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        umask($umaskBefore);
        foreach (["{$bench}/cerrada"] as $closed) {
            if (is_dir($closed)) {
                //RETORNO-IGNORADO: lo comprueba z1 mirando que no quede nada.
                chmod($closed, 0755);
            }
        }
        foreach ([$bench, $cacheBench] as $path) {
            if (is_dir($path) && str_contains($path, "zz-carpetas-{$stamp}")) {
                shell_exec('rm -rf ' . escapeshellarg($path));
            }
            clearstatcache(true, $path);
        }
        $check(!file_exists($bench) && !file_exists($cacheBench), 'z1 los dos bancos se retiraron');
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Las carpetas que crea la aplicación copian los permisos de la que las contiene, nivel a nivel; una existente no se toca, y el gestor de archivos crea con los de su volumen.')->setEffects([CliActions::EFFECT_FILES])->register();
