<?php

//La página pública de problemas de acceso pinta el correo del sitio escapado; la configuración se cambia solo en memoria.
//@areas nucleo

use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Controllers\UserProblemsController;

CliActions::make('unit-tests:core/problems-list-escape', function ($args) {

    echoTerminal("\e[33m[TEST:problems-list-escape] El correo del sitio sale escapado en la página de problemas de acceso\e[39m");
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

    $correo = '<b>zz-prueba-escape</b>@example.com';
    $original = get_config(MailConfig::CONFIG_NAME);
    try {
        $sintetica = new MailConfig;
        $sintetica->user($correo);
        set_config(MailConfig::CONFIG_NAME, $sintetica->toSave());
        $check(MailConfig::getValue('user') === $correo, 'c1 CANARIO: el correo del sitio, en memoria, lleva la etiqueta');
        $html = (string) (new UserProblemsController())->render('usuarios/problems/problems-list', [], false);
        $check($html !== '' && str_contains($html, escape_html($correo)), '1a la página lo muestra escapado', mb_substr($html, 0, 120));
        $check(!str_contains($html, $correo), '1b y nunca como HTML vivo');
    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        set_config(MailConfig::CONFIG_NAME, $original);
    }
    $check(get_config(MailConfig::CONFIG_NAME) === $original, 'z1 la configuración del correo vuelve a la de antes');

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La página pública de problemas de acceso pinta el correo del sitio escapado, en sus dos marcadores; la configuración del correo se cambia solo en memoria.')->setEffects([CliActions::EFFECT_NONE])->register();
