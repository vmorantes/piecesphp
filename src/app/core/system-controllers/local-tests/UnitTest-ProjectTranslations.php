<?php

//Las traducciones de proyecto en PHP (ADR 0094): se cargan solo de app/lang/project-translations/ y solo archivos regulares;
//un .php de la carpeta que escribe la web no se ejecuta, y se lista con la orden de moverlo. En un temporal propio.
//@areas nucleo

use PiecesPHP\Core\Config;
use PiecesPHP\LocalizationSystem\Util\ProjectTranslations;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\SystemStatus\SystemHealth;
use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\VerifyIntegrityTask;

CliActions::make('unit-tests:core/project-translations', function ($args) {

    echoTerminal("\e[33m[TEST:ProjectTranslations] Las traducciones de proyecto en PHP, fuera de la carpeta que escribe la web\e[39m");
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

    $root = sys_get_temp_dir() . '/zz-project-translations-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $write = function (string $file, string $content): void {
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0700, true)) {
            throw new \RuntimeException('No se pudo crear ' . dirname($file));
        }
        if (file_put_contents($file, $content) === false) {
            throw new \RuntimeException("No se pudo escribir {$file}");
        }
    };
    $lang = Config::get_allowed_langs()[0] ?? 'es';
    //Cada archivo que no debe cargarse deja una marca si se ejecuta: así «no se cargó» se mide, no se supone.
    $marked = fn(string $mark, string $key): string => "<?php\nfile_put_contents(" . var_export("{$root}/{$mark}", true) . ", '1');\nreturn [" . var_export($key, true) . " => 'zz-valor'];\n";

    try {
        $project = "{$root}/" . ProjectTranslations::DIRECTORY . "/{$lang}";
        $legacy = "{$root}/" . ProjectTranslations::LEGACY_DIRECTORY . "/{$lang}";
        $write("{$project}/zzgrupo.php", "<?php\nreturn ['zz-clave-nueva' => 'zz-traducida'];\n");
        $write("{$root}/fuera/zzenlazado.php", $marked('zz-marca-enlace', 'zz-clave-enlace'));
        if (!symlink("{$root}/fuera/zzenlazado.php", "{$project}/zzenlace.php")) {
            throw new \RuntimeException('No se pudo crear el enlace');
        }
        $write("{$legacy}/zzviejo.php", $marked('zz-marca-vieja', 'zz-clave-vieja'));
        $write("{$root}/" . ProjectTranslations::DIRECTORY . '/zz-idioma-que-no-existe/zzotro.php', $marked('zz-marca-idioma', 'zz-clave-idioma'));

        //──── a) El cargador ─────────────────────────────────────────────────────────────────────
        echoTerminal('[a] El cargador');
        $loaded = ProjectTranslations::load($root);
        $check($loaded === ["{$lang}/zzgrupo.php"] && lang('zzgrupo', 'zz-clave-nueva', $lang) === 'zz-traducida', 'a1 carga el .php regular de la carpeta nueva, con su grupo', (string) json_encode($loaded));
        $check(!is_file("{$root}/zz-marca-enlace"), 'a2 un enlace simbólico en la carpeta nueva no se incluye: lo que apunta no llega a ejecutarse');
        $check(!is_file("{$root}/zz-marca-vieja"), 'a3 un .php de la carpeta que escribe la web no se incluye');
        $check(!is_file("{$root}/zz-marca-idioma"), 'a4 una carpeta que no es un idioma admitido no se lee');

        //──── b) El aviso de la carpeta vieja ────────────────────────────────────────────────────
        echoTerminal('[b] El aviso de los .php que quedan en la carpeta vieja');
        $legacyFiles = ProjectTranslations::legacyFiles($root);
        $relative = ProjectTranslations::LEGACY_DIRECTORY . "/{$lang}/zzviejo.php";
        $message = ProjectTranslations::legacyMessage($relative);
        $check($legacyFiles === [$relative], 'b1 legacyFiles() lista el .php que quedó en la carpeta vieja', (string) json_encode($legacyFiles));
        $check(str_contains($message, $relative) && str_contains($message, ProjectTranslations::DIRECTORY . "/{$lang}/zzviejo.php"), 'b2 el aviso dice cuál y adónde moverlo', $message);
        $check(ProjectTranslations::legacyFiles("{$root}/no-existe") === [], 'b3 sin la carpeta vieja, nada que avisar');
        //En esta instalación no queda ninguno: la Salud lo da por bueno.
        $healthRow = array_values(array_filter(SystemHealth::rows(), fn(array $row): bool => $row['key'] === 'security-legacy-translations'));
        $check(count($healthRow) === 1 && $healthRow[0]['state'] === SystemHealth::STATE_OK && ProjectTranslations::legacyFiles() === [], 'b4 la Salud de la instalación tiene su fila, y aquí no queda ninguno', (string) json_encode($healthRow, JSON_UNESCAPED_UNICODE));
        $check(isset(SystemHealth::explanations()['security-legacy-translations']), 'b5 y la fila tiene su explicación');

        //──── c) La comprobación 77 de verify-integrity, con fuentes propias ─────────────────────
        echoTerminal('[c] Ningún include carga código de una carpeta que escribe la web');
        $writableIncludes = new \ReflectionMethod(VerifyIntegrityTask::class, 'checkWritableIncludes');
        $judge = fn(array $sources, array $reviewed = []): array => $writableIncludes->invoke(null, $sources, $reviewed, ['app/cache', 'statics/uploads']);
        $literal = $judge(['zz/a.php' => "<?php\ninclude basepath('app/cache/zz.php');\n"]);
        $check(count($literal) === 1 && str_contains($literal[0], 'nombra app/cache'), 'c1 un include con un literal de una carpeta escribible falla', (string) json_encode($literal, JSON_UNESCAPED_UNICODE));
        $check($judge(['zz/b.php' => "<?php\nrequire __DIR__ . '/../config/zz.php';\ninclude app_basepath('view/zz.php');\n"]) === [], 'c2 los que solo llevan literales fuera de ellas pasan solos');
        $dynamic = $judge(['zz/c.php' => "<?php\ninclude \$zz;\n"]);
        $check(count($dynamic) === 1 && str_contains($dynamic[0], 'no se puede juzgar'), 'c3 uno con variable y sin revisar falla', (string) json_encode($dynamic, JSON_UNESCAPED_UNICODE));
        $entry = ['file' => 'zz/c.php', 'expression' => '$zz', 'count' => 1, 'kind' => 'fuera', 'motive' => 'zz'];
        $check($judge(['zz/c.php' => "<?php\ninclude \$zz;\n"], [$entry]) === [], 'c4 revisado, con su cuenta, pasa');
        $twice = $judge(['zz/c.php' => "<?php\ninclude \$zz;\ninclude \$zz;\n"], [$entry]);
        $check(count($twice) === 1 && str_contains($twice[0], 'aparece 2'), 'c5 uno más con la misma expresión falla hasta ajustar la cuenta', (string) json_encode($twice, JSON_UNESCAPED_UNICODE));
        $stale = $judge(['zz/d.php' => "<?php\n"], [$entry]);
        $check(count($stale) === 1 && str_contains($stale[0], 'ya no existe'), 'c6 una entrada que ya no casa falla', (string) json_encode($stale, JSON_UNESCAPED_UNICODE));
        $exception = ['file' => 'zz/a.php', 'expression' => "basepath('app/cache/zz.php')", 'count' => 1, 'kind' => 'excepcion', 'motive' => 'zz'];
        $check($judge(['zz/a.php' => "<?php\ninclude basepath('app/cache/zz.php');\n"], [$exception]) === [], 'c7 una excepción declarada, con su motivo, pasa');
        //Una llamada con espacio de nombres, una constante o eval no son literales: van a revisión aunque no lleven variable.
        foreach (["include \\Zz\\ruta() . '.php';", 'include \\ZZ_RUTA;', "include eval('return 1;');"] as $index => $statement) {
            $hidden = $judge(['zz/e.php' => "<?php\n{$statement}\n"]);
            $check(count($hidden) === 1 && str_contains($hidden[0], 'no se puede juzgar'), 'c8.' . ($index + 1) . " «{$statement}» se trata como dinámico", (string) json_encode($hidden, JSON_UNESCAPED_UNICODE));
        }
        $check($judge(['zz/f.php' => "<?php\ninclude dirname(__DIR__, 2) . '/zz.php';\n"]) === [], 'c9 dirname(__DIR__, 2) con un literal sigue siendo solo literales');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Las traducciones de proyecto en PHP (ADR 0094): solo se cargan de app/lang/project-translations/, sin enlaces simbólicos ni idiomas que no existen; un .php de la carpeta que escribe la web no se ejecuta y la Salud lo lista con la orden de moverlo.')->setEffects([CliActions::EFFECT_FILES])->register();
