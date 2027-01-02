<?php

//H727: el sello de los estáticos se reescribe aunque sea de otro dueño, y si su carpeta no lo admite la limpieza avisa y
//sigue. Borra la caché regenerable como clean-cache (sin los enlaces de server-delegated); el sello real no se toca.
//@areas nucleo
//@lane alone borra cachés compartidas y exige que el sello de los estáticos no cambie

use PiecesPHP\Core\Routing\RequestRouteFactory;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/statics-stamp-writable', function ($args) {

    echoTerminal("\e[33m[TEST:StaticsStampWritable] el sello de los estáticos sin permiso avisa y la limpieza sigue\e[39m");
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
    $mode = function (string $file): string {
        clearstatcache(true, $file);
        return is_file($file) ? substr(sprintf('%o', (int) fileperms($file)), -3) : 'no existe';
    };

    $root = sys_get_temp_dir() . '/zz-statics-stamp-' . bin2hex(random_bytes(6));
    $realFile = static_files_cache_stamp_file();
    $realSha = is_file($realFile) ? (string) sha1_file($realFile) : '';
    $realStamp = get_config('cacheStamp');
    $previousOverride = null;
    try {
        $must(mkdir($root, 0700), "crear {$root}");
        $lockedDir = "{$root}/carpeta-sin-escritura";
        $must(mkdir($lockedDir, 0700), "crear {$lockedDir}");
        $readOnly = "{$lockedDir}/sello.txt";
        $must(file_put_contents($readOnly, 'zz-sello-de-antes') !== false, "escribir {$readOnly}");
        $must(chmod($lockedDir, 0555), "dejar {$lockedDir} sin escritura");
        $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

        echoTerminal('[1] El ayudante: con la carpeta sin escritura no escribe ni lanza, y lo dice');
        $previousOverride = static_files_cache_stamp_file($readOnly);
        if ($isRoot) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 1a-1c: como root, el modo de solo lectura no impide escribir.");
        } else {
            $stamp = static_files_cache_stamp(true, $written);
            $check($written === false, '1a sin permiso, $written sale false', var_export($written, true));
            $check(file_get_contents($readOnly) === 'zz-sello-de-antes', '1b el archivo queda como estaba');
            $check(is_string($stamp) && strlen($stamp) === 40 && get_config('cacheStamp') === $stamp, '1c el sello nuevo vale en memoria para esta petición', (string) $stamp);
        }
        $fresh = "{$root}/nuevo.txt";
        static_files_cache_stamp_file($fresh);
        $oldUmask = umask(0022);
        try {
            static_files_cache_stamp(true, $writtenFresh);
        } finally {
            umask($oldUmask);
        }
        $check($writtenFresh === true && $mode($fresh) === '664', '1d uno nuevo nace con escritura de grupo (664) aunque el umask del proceso sea 022', $mode($fresh));
        $foreign = "{$root}/de-otro.txt";
        $must(file_put_contents($foreign, 'zz-sello-de-otro') !== false, "escribir {$foreign}");
        $must(chmod($foreign, 0444), "dejar {$foreign} en solo lectura");
        static_files_cache_stamp_file($foreign);
        static_files_cache_stamp(true, $writtenForeign);
        $check($writtenForeign === true && file_get_contents($foreign) !== 'zz-sello-de-otro' && $mode($foreign) === '664', '1e uno que ya existe sin escritura (el de otro dueño) se reemplaza en una carpeta que la admite, y queda en 664', var_export($writtenForeign, true) . ' ' . $mode($foreign));
        $check(glob("{$root}/*.tmp") === [], '1f no quedan temporales del reemplazo', implode(', ', glob("{$root}/*.tmp") ?: []));
        echoTerminal(' ');

        echoTerminal('[2] La limpieza de clean-cache, con la carpeta del sello sin escritura: avisa y sigue');
        static_files_cache_stamp_file($readOnly);
        if ($isRoot) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 2a-2c: como root, el modo de solo lectura no impide escribir.");
        } else {
            $response = (new SettingsController())->recreateStaticCacheStamp(RequestRouteFactory::createFromGlobals(), new ResponseRoute(), [], false);
            $json = json_decode($response->getLastWriteBodyData(), true);
            $values = is_array($json) ? (array) ($json['values'] ?? []) : [];
            $check(is_array($json) && ($json['success'] ?? null) === true, '2a la limpieza termina con éxito, sin el mensaje genérico', (string) json_encode($json['message'] ?? null));
            $check(($values['staticsStampRenewed'] ?? null) === false && ($values['staticsStampFile'] ?? null) === $readOnly, '2b dice que el sello no se renovó, y cuál', (string) json_encode([$values['staticsStampRenewed'] ?? null, $values['staticsStampFile'] ?? null]));
            $check(array_key_exists('webpCachePurged', $values) && array_key_exists('geoThumbnailsSwept', $values) && array_key_exists('Rendimiento', $values), '2c lo que viene después del sello se hizo (WebP, miniaturas, rendimiento)', implode(', ', array_keys($values)));
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        static_files_cache_stamp_file($previousOverride ?? '');
        set_config('cacheStamp', $realStamp);
        if (is_dir($root)) {
            shell_exec('chmod -R u+w ' . escapeshellarg($root) . ' && rm -rf ' . escapeshellarg($root));
        }
        $check(!file_exists($root), 'z1 el temporal se borró', $root);
        $check(static_files_cache_stamp_file() === $realFile && (is_file($realFile) ? (string) sha1_file($realFile) : '') === $realSha, 'z2 el sello real sigue en su sitio y sin tocar');
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El sello de los estáticos: sin permiso para reescribirlo, clean-cache avisa y sigue; nace con escritura de grupo.')->setEffects([CliActions::EFFECT_FILES])->register();
