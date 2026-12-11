<?php

//verify-integrity 80: toda plantilla con su propio <html> lleva los atributos del cargador (H654 (c)). Casos sintéticos en memoria y el árbol de verdad.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\VerifyIntegrityTask;

CliActions::make('unit-tests:core/html-loader-attributes', function ($args) {

    echoTerminal("\e[33m[TEST:html-loader-attributes] Toda plantilla con su propio <html> lleva los atributos del cargador\e[39m");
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
    $comprobar = fn (?array $sources, ?bool $canario = null): array => (new \ReflectionMethod(VerifyIntegrityTask::class, 'checkHtmlLoaderAttributes'))->invoke(null, $sources, $canario);
    $json = fn ($value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    $vista = 'app/view/zz/layout/header.php';

    try {
        echoTerminal('[1] Casos sintéticos');
        $fallos = $comprobar([$vista => "<!DOCTYPE html>\n<html lang=\"<?= escape_html('es'); ?>\">\n<head></head>\n"]);
        $check(count($fallos) === 1 && str_contains($fallos[0], "{$vista}:2") && str_contains($fallos[0], 'sin los atributos del cargador'), '1a una plantilla con <html> sin atributos falla, con su archivo y su línea', $json($fallos));

        $formas = [
            'loaderHtmlAttributes' => "<html lang=\"es\"<?= \\PiecesPHP\\Settings\\Controllers\\SettingsController::loaderHtmlAttributes(); ?>>\n",
            'htmlPreferenceAttributes' => "<html lang=\"es\"<?= \\PiecesPHP\\AdminPanel\\Controllers\\AdminPanelController::htmlPreferenceAttributes(\$x); ?>>\n",
            'SiteRenderer::htmlAttributes' => "<html lang=\"es\" <?php echo \\PiecesPHP\\PublicSite\\SiteRenderer::htmlAttributes(array()); ?>>\n",
            'en varias líneas' => "<html\n    lang=\"es\"\n    <?= SettingsController::loaderHtmlAttributes(); ?>\n>\n",
        ];
        foreach ($formas as $nombre => $codigo) {
            $fallos = $comprobar([$vista => $codigo]);
            $check($fallos === [], "1b con los atributos pasa: {$nombre}", $json($fallos));
        }

        $fallos = $comprobar([$vista => "<html lang=\"es\">\n<body><?= SettingsController::loaderHtmlAttributes(); ?></body>\n"]);
        $check(count($fallos) === 1, '1c la llamada fuera de la etiqueta no cuenta', $json($fallos));
        $fallos = $comprobar([$vista => "<html lang=\"es\"<?php /* loaderHtmlAttributes() */ echo 'htmlPreferenceAttributes('; ?>>\n"]);
        $check(count($fallos) === 1, '1d el nombre en un comentario o en una cadena de PHP dentro de la etiqueta no cuenta', $json($fallos));
        $fallos = $comprobar([$vista => "<html lang=\"es\"<?= Otro::htmlAttributes([]); ?>>\n"]);
        $check(count($fallos) === 1, '1e htmlAttributes( de otra clase que SiteRenderer no cuenta', $json($fallos));

        $marcas = [
            'en la línea' => "<html lang=\"es\"> <?php //@sin-cargador página de mantenimiento sin cargador ?>\n",
            'en la anterior' => "<?php //@sin-cargador el documento lo pinta un servicio externo ?>\n<html lang=\"es\">\n",
            'en un comentario HTML' => "<!-- @sin-cargador vista previa aislada -->\n<html lang=\"es\">\n",
        ];
        foreach ($marcas as $nombre => $codigo) {
            $fallos = $comprobar([$vista => $codigo]);
            $check($fallos === [], "1f con la marca y su motivo pasa: {$nombre}", $json($fallos));
        }
        foreach (["<?php //@sin-cargador ?>\n<html lang=\"es\">\n", "<html lang=\"es\"> <!-- @sin-cargador   -->\n", "<?php /** @sin-cargador */ ?>\n<html lang=\"es\"<?= SettingsController::loaderHtmlAttributes(); ?>>\n"] as $n => $codigo) {
            $fallos = $comprobar([$vista => $codigo]);
            $check(count($fallos) === 1 && str_contains($fallos[0], 'sin motivo'), '1g con la marca sin motivo falla (' . ($n + 1) . '/3; también con los atributos puestos)', $json($fallos));
        }
        $fallos = $comprobar([$vista => "<?php //@sin-cargador lejos\n\n?>\n<html lang=\"es\">\n"]);
        $check(count($fallos) === 1, '1h la marca dos líneas más arriba no exime', $json($fallos));

        //Decidido: solo es etiqueta el HTML literal de la plantilla. Un <html> en un comentario de PHP, en una cadena
        //(como el patrón de brand-previews.php) o en un comentario HTML no se pinta como etiqueta del documento.
        $menciones = "<?php\n//Los atributos de <html> antes de pintar\n/** <html lang> */\n\$patron = '/<html\\b[^>]*>/i';\n?>\n<!-- <html> de ejemplo -->\n<div>html y <htmlx></div>\n";
        $check($comprobar([$vista => $menciones]) === [], '1i un <html> en un comentario o una cadena de PHP, en un comentario HTML o <htmlx> no cuentan');
        $resultado = VerifyIntegrityTask::htmlLoaderProblems($menciones);
        $check($resultado['tags'] === 0, '1i.1 y no se cuentan como etiquetas', $json($resultado));
        $resultado = VerifyIntegrityTask::htmlLoaderProblems("<!--\n<html>\n-->\n<HTML lang=\"es\">\n");
        $check($resultado['tags'] === 1 && count($resultado['problems']) === 1 && $resultado['problems'][0]['line'] === 4, '1j tras cerrar el comentario HTML, la etiqueta (en mayúsculas) sí cuenta, en su línea', $json($resultado));

        $fuera = "<html lang=\"es\">\n";
        $check($comprobar(['app/view/mailing/zz.php' => $fuera, 'app/classes/Zz/Controllers/Zz.php' => $fuera, 'app/view/zz/zz.html' => $fuera]) === [], '1k fuera del universo (mailing/, un controlador, un .html) no se mira');
        $fallos = $comprobar(['app/classes/Zz/Views/zz.php' => $fuera]);
        $check(count($fallos) === 1, '1l un Views/ de app/classes/ sí se mira', $json($fallos));
        $fallos = $comprobar([$vista => "<div></div>\n"], true);
        $check(count($fallos) === 1 && str_contains($fallos[0], 'el instrumento no ve'), '1m CANARIO: sin ninguna etiqueta <html> en el universo, la comprobación dice que no ve', $json($fallos));

        echoTerminal('');
        echoTerminal('[2] El árbol de verdad');
        $fallos = $comprobar(null);
        $check($fallos === [], '2a toda plantilla del framework con su propio <html> lleva los atributos', implode(' · ', $fallos));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('verify-integrity 80: toda plantilla con su propio <html> lleva los atributos del cargador o «@sin-cargador <motivo>»; comentarios y cadenas no cuentan.')->setEffects([CliActions::EFFECT_NONE])->register();
