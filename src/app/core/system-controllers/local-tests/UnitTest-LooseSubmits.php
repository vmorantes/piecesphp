<?php

//verify-integrity 84: ningún «Guardar» fuera de la barra común del panel. Casos sintéticos en memoria y el árbol de verdad.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\VerifyIntegrityTask;

CliActions::make('unit-tests:core/loose-submits', function ($args) {

    echoTerminal("\e[33m[TEST:loose-submits] Ningún botón de envío fuera de la barra común del panel\e[39m");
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
    $comprobar = fn (?array $sources, ?bool $canario = null): array => (new \ReflectionMethod(VerifyIntegrityTask::class, 'checkLooseSubmits'))->invoke(null, $sources, $canario);
    $problemas = fn (string $codigo): array => VerifyIntegrityTask::looseSubmitProblems($codigo)['problems'];
    $json = fn ($value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    $vista = 'app/classes/Zz/Views/zz.php';
    $marca = '<?php //@envio-' . 'propio';

    try {
        echoTerminal('[1] El envío suelto cae');
        $casos = [
            '<button type="submit">' => "<form>\n<button type=\"submit\">Guardar</button>\n</form>\n",
            '<button TYPE=SUBMIT> sin comillas' => "<form><button class=\"ui button\" TYPE=SUBMIT>Guardar</button></form>\n",
            "<input type='submit'> con comillas simples" => "<form><input type='submit' value='Guardar'></form>\n",
            'type="submit" fuera de todo <form>' => "<div><button type=\"submit\">Guardar</button></div>\n",
            'type="submit" en varias líneas' => "<form>\n<button\n    class=\"ui primary button\"\n    type=\"submit\"\n>Guardar</button>\n</form>\n",
        ];
        foreach ($casos as $nombre => $codigo) {
            $fallos = $problemas($codigo);
            $check(count($fallos) === 1 && str_contains($fallos[0]['problem'], 'form-action-bar.php') && str_contains($fallos[0]['problem'], '@envio-propio <motivo>'), "1a cae {$nombre}", $json($fallos));
        }
        $fallos = $problemas("<form>\n<p></p>\n<button\n type=\"submit\">x</button>\n</form>\n");
        $check(count($fallos) === 1 && $fallos[0]['line'] === 3, '1b la línea es la del < de la etiqueta, no la de su type', $json($fallos));
        $fallos = $comprobar([$vista => "<form>\n<button type=\"submit\">x</button>\n</form>\n"]);
        $check(count($fallos) === 1 && str_starts_with($fallos[0], "{$vista}:2 "), '1c el fallo dice archivo:línea', $json($fallos));

        echoTerminal('');
        echoTerminal('[2] El <button> sin type dentro de un <form>');
        $fallos = $problemas("<form class=\"ui form\">\n<div><button class=\"ui button\" change>Cambiar</button></div>\n</form>\n");
        $check(count($fallos) === 1 && $fallos[0]['line'] === 2 && str_contains($fallos[0]['problem'], 'ponle type="button"'), '2a cae, con su línea y qué hacer', $json($fallos));
        $check($problemas("<div><button class=\"ui button\">Cambiar</button></div>\n") === [], '2b fuera de un <form> no envía nada: no cae');
        $check($problemas("<form></form>\n<button>x</button>\n") === [], '2c tras cerrar el <form>, ya no está dentro');
        $check($problemas("<form><button type=\"button\">a</button><button type=\"reset\">b</button></form>\n") === [], '2d type="button" y type="reset" no caen');
        $check($problemas("<form><button type=\"<?= \$tipo; ?>\">a</button></form>\n") === [], '2e un type que pinta PHP no se adivina: no cae');

        echoTerminal('');
        echoTerminal('[3] Lo que no es un envío suelto');
        $limpios = [
            'con form="…" (el pie de una ventana)' => "<div class=\"actions\"><button type=\"submit\" form=\"zz-form\">Guardar</button></div>\n",
            'con hidden' => "<form><button type=\"submit\" hidden>x</button></form>\n",
            'en un comentario HTML' => "<form><!-- <button type=\"submit\">x</button> --></form>\n",
            'en una cadena o un comentario de PHP' => "<form><?php \$x = '<button type=\"submit\">'; //<button> ?></form>\n",
            'un <input type="hidden"> no es el atributo hidden ni un envío' => "<form><input type=\"hidden\" name=\"a\"></form>\n",
            'con el marcador y su motivo en la línea anterior' => "<form>\n{$marca} lo envía el JS del módulo ?>\n<button type=\"submit\">x</button>\n</form>\n",
        ];
        foreach ($limpios as $nombre => $codigo) {
            $check($problemas($codigo) === [], "3a no cae {$nombre}", $json($problemas($codigo)));
        }
        $fallos = $problemas("<form>\n<button type=\"hidden-x\" class=\"x\" data-type=\"submit\">a</button>\n</form>\n");
        $check($fallos === [], '3b data-type="submit" no es el type', $json($fallos));
        $fallos = $problemas("<form>\n{$marca} ?>\n<button type=\"submit\">x</button>\n</form>\n");
        $check(count($fallos) === 1 && str_contains($fallos[0]['problem'], 'no dice su motivo'), '3c DISCRIMINANTE: el marcador sin motivo cae', $json($fallos));
        $fallos = $problemas("<form>\n{$marca} motivo ?>\n\n<button type=\"submit\">x</button>\n</form>\n");
        $check(count($fallos) === 1, '3d DISCRIMINANTE: el marcador dos líneas antes no vale', $json($fallos));
        $fallos = $problemas("<form>\n<?php //@envio-propiox motivo ?>\n<button type=\"submit\">x</button>\n</form>\n");
        $check(count($fallos) === 1, '3e DISCRIMINANTE: @envio-propiox no es el marcador', $json($fallos));

        echoTerminal('');
        echoTerminal('[4] Universo y excepciones de la regla');
        $suelto = "<form>\n<button type=\"submit\">x</button>\n</form>\n";
        $piezas = (new \ReflectionClassConstant(VerifyIntegrityTask::class, 'LOOSE_SUBMIT_PIECES'))->getValue();
        $zonas = (new \ReflectionClassConstant(VerifyIntegrityTask::class, 'LOOSE_SUBMIT_ZONES'))->getValue();
        $check(count($piezas) === 3 && $comprobar(array_fill_keys($piezas, $suelto)) === [], '4a las tres piezas (barra, ventana, filtros) pueden llevarlo');
        $enZonas = [];
        foreach (array_keys($zonas) as $zona) {
            if (!is_string($zona)) {
                continue;
            }
            $enZonas[str_ends_with($zona, '/') ? $zona . 'zz/zz.php' : $zona] = $suelto;
        }
        $check($comprobar($enZonas) === [], '4b ninguna zona de LOOSE_SUBMIT_ZONES cae', $json($comprobar($enZonas)));
        $sinMotivo = array_filter($zonas, fn ($motivo): bool => !is_string($motivo) || trim($motivo) === '');
        $check($zonas !== [] && $sinMotivo === [], '4c cada zona lleva su motivo', $json(array_keys($sinMotivo)));
        $fallos = $comprobar(['app/classes/PiecesPHP/UserSystem/Views/usuarios/login-zz.php' => $suelto, 'app/view/panel/built-in/content/zz-pieza.php' => $suelto]);
        $check(count($fallos) === 2, '4d DISCRIMINANTE: un archivo que solo empieza como una zona-archivo, y otra pieza del panel, sí caen', $json($fallos));
        $fuera = [
            'app/classes/Zz/Controllers/zz.php' => $suelto,
            'app/view/zzmarca/index.php' => $suelto,
            'app/core/system-controllers/local-tests/UnitTest-Zz.php' => $suelto,
            'app/classes/Zz/Views/zz.html' => $suelto,
            'app/classes/PiecesPHP/PublicSite/kit/Views/zz.php' => $suelto,
        ];
        $check($comprobar($fuera) === [], '4e fuera del universo: lo que no es una vista del panel, un sitio por marcas, las suites, el HTML y el kit', $json($comprobar($fuera)));
        $fallos = $comprobar(['app/view/panel/zz.php' => $suelto, $vista => $suelto]);
        $check(count($fallos) === 2, '4f app/view/panel/ y Views/ de un módulo sí se miran', $json($fallos));
        $fallos = $comprobar([$vista => "<div></div>\n"], true);
        $check(count($fallos) === 1 && str_contains($fallos[0], 'el instrumento no ve'), '4g CANARIO: sin ningún <button> ni <form> en el universo, la comprobación dice que no ve', $json($fallos));

        echoTerminal('');
        echoTerminal('[5] El árbol de verdad');
        $fallos = $comprobar(null);
        $check($fallos === [], '5a ninguna vista del panel envía fuera de la barra común sin decidirlo', implode(' · ', $fallos));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('verify-integrity 84: ningún type="submit" ni <button> sin type dentro de un <form> en las vistas del panel fuera de form-action-bar.php, form-modal.php o filter-actions.php, de las zonas decididas, de form="…", de hidden o del marcador @envio-propio con motivo.')->setEffects([CliActions::EFFECT_NONE])->register();
