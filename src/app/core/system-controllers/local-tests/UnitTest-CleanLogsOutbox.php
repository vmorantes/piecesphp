<?php

//`clean-logs` vacía también el buzón en disco del correo retenido: cada .eml lleva el cuerpo en claro.
//Se prueba sobre un directorio temporal: el buzón real y los logs reales no se tocan.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\CleanLogsTask;

CliActions::make('unit-tests:core/clean-logs-outbox', function ($args) {

    echoTerminal("\e[33m[TEST:CleanLogsOutbox] clean-logs vacía el buzón en disco\e[39m");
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

    $temporal = sys_get_temp_dir() . '/zz-buzon-' . bin2hex(random_bytes(4));

    try {
        //RETORNO-IGNORADO: si no se creara, a0 lo diría.
        @mkdir($temporal, 0775, true);
        foreach (['0a1b2c3d', '1a1b2c3d', '2a1b2c3d'] as $nombre) {
            //RETORNO-IGNORADO: a0 cuenta lo que hay.
            @file_put_contents("{$temporal}/2026-12-24_10-00-00_{$nombre}.eml", "Subject: zz\r\n\r\nzz cuerpo\r\n");
        }
        //RETORNO-IGNORADO: a0 cuenta lo que hay.
        @file_put_contents("{$temporal}/.htaccess", "Require all denied\n");
        $check(count((array) glob("{$temporal}/*.eml")) === 3 && is_file("{$temporal}/.htaccess"), 'a0 CANARIO: tres .eml y un archivo que no lo es, sembrados');

        echoTerminal('[a] El vaciado');
        $borrados = CleanLogsTask::emptyOutbox($temporal);
        $check($borrados === 3, 'a1 borra los tres .eml y lo dice', (string) $borrados);
        $check(count((array) glob("{$temporal}/*.eml")) === 0, 'a2 no queda ninguno');
        $check(is_dir($temporal) && is_file("{$temporal}/.htaccess"), 'a3 y deja el directorio y lo que no es un .eml');
        $check(CleanLogsTask::emptyOutbox($temporal) === 0, 'a4 vacío, borra cero y no falla');

        //─── b · Que main() lo use ──────────────────────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[b] clean-logs lo vacía, y main() lo llama sobre la carpeta real');
        $registros = "{$temporal}/registros";
        $buzon = \PiecesPHP\Core\Email\MailDelivery::outboxDirectory($registros);
        //RETORNO-IGNORADO: si no se crea, b1 falla.
        @mkdir($buzon, 0775, true);
        //RETORNO-IGNORADO: si no se crea, b1 falla.
        @file_put_contents("{$buzon}/2026-12-24_10-00-00_0a1b2c3d.eml", 'zz');
        $dicho = implode("\n", CleanLogsTask::cleanDirectory($registros, "{$registros}/idiomas"));
        $check(is_dir($buzon) && glob("{$buzon}/*.eml") === [] && str_contains($dicho, 'mail-outbox vaciado (1 .eml)'), 'b1 vacía el buzón de esa carpeta y dice cuántos .eml retiró', $dicho);
        $fuente = (string) file_get_contents((string) (new \ReflectionClass(CleanLogsTask::class))->getFileName());
        $main = (string) strstr($fuente, 'public static function main(');
        $check(str_contains($main, "\$baseLogsDirectory = basepath('app/logs');") && str_contains($main, 'self::cleanDirectory($baseLogsDirectory,'), 'b2 main() lo hace sobre app/logs');
    } catch (\Throwable $e) {
        $check(false, 'la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        foreach ([...(array) glob("{$temporal}/registros/*"), "{$temporal}/registros"] as $sobrante) {
            //RETORNO-IGNORADO: lo comprueba z1.
            is_dir((string) $sobrante) ? @rmdir((string) $sobrante) : @unlink((string) $sobrante);
        }
        foreach (array_merge((array) glob("{$temporal}/*"), ["{$temporal}/.htaccess"]) as $sobrante) {
            //RETORNO-IGNORADO: lo comprueba z1.
            @unlink((string) $sobrante);
        }
        //RETORNO-IGNORADO: lo comprueba z1.
        @rmdir($temporal);
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        $check(!is_dir($temporal), 'z1 el directorio temporal se retira');
    }

    return $balance();

})->setDescription('clean-logs vacía el buzón en disco del correo retenido: borra los .eml y dice cuántos, y deja el directorio y lo que no es un .eml. Sobre un directorio temporal: el buzón real no se toca.')->setEffects([CliActions::EFFECT_FILES])->register();
