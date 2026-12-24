<?php

//verify-integrity 83: ningún control nativo de fecha y ningún <input type="file"> suelto donde el tema tiene el componente. Casos sintéticos en memoria y el árbol de verdad.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\VerifyIntegrityTask;

CliActions::make('unit-tests:core/native-inputs', function ($args) {

    echoTerminal("\e[33m[TEST:native-inputs] Ningún control nativo de fecha ni de archivo donde el tema tiene el suyo\e[39m");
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
    $comprobar = fn (?array $sources, ?bool $canario = null): array => (new \ReflectionMethod(VerifyIntegrityTask::class, 'checkNativeInputs'))->invoke(null, $sources, $canario);
    $problemas = fn (string $codigo, bool $archivoPermitido = false): array => VerifyIntegrityTask::nativeInputProblems($codigo, $archivoPermitido)['problems'];
    $json = fn ($value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    $vista = 'app/classes/Zz/Views/zz.php';

    try {
        echoTerminal('[1] Fechas');
        $casos = [
            'type="date"' => "<div class=\"field\">\n<input type=\"date\" name=\"a\">\n</div>\n",
            'type="DATETIME-LOCAL"' => "<input name=\"a\" TYPE=\"DATETIME-LOCAL\">\n",
            'type=time sin comillas' => "<input type=time name=a>\n",
            "type='month' con comillas simples" => "<input type='month'>\n",
            'type="week" en varias líneas' => "<input\n    name=\"a\"\n    type=\"week\"\n>\n",
        ];
        foreach ($casos as $nombre => $codigo) {
            $fallos = $problemas($codigo);
            $check(count($fallos) === 1 && str_contains($fallos[0]['problem'], 'date-field.php o el atributo calendar-js'), "1a cae {$nombre}", $json($fallos));
        }
        $fallos = $comprobar([$vista => "<p></p>\n<input type=\"date\">\n"]);
        $check(count($fallos) === 1 && str_starts_with($fallos[0], "{$vista}:2 "), '1b el fallo dice archivo:línea', $json($fallos));
        $check($problemas("<input type=\"date\">\n", true) !== [], '1c la pieza o la excepción del de archivo no eximen el de fecha');

        $limpios = [
            'type="text"' => "<input type=\"text\" name=\"a\">\n",
            'calendar-type="date" con un type="text" dentro' => "<div class=\"field\" calendar-js calendar-type=\"date\"><input type=\"text\"></div>\n",
            'data-type="date" en el input' => "<input data-type=\"date\" type=\"text\">\n",
            'un <input type="date"> en un comentario HTML' => "<!-- <input type=\"date\"> -->\n",
            'un <input type="date"> en una cadena o un comentario de PHP' => "<?php \$x = '<input type=\"date\">'; //<input type=\"time\"> ?>\n",
            'un type="date" fuera de un <input>' => "<button type=\"date\">x</button>\n",
        ];
        foreach ($limpios as $nombre => $codigo) {
            $check($problemas($codigo) === [], "1d no cae {$nombre}", $json($problemas($codigo)));
        }

        echoTerminal('');
        echoTerminal('[2] Archivos');
        $fallos = $problemas("<div class=\"field\">\n<input type=\"file\" name=\"a\">\n</div>\n");
        $check(count($fallos) === 1 && $fallos[0]['line'] === 2 && str_contains($fallos[0]['problem'], 'suelto'), '2a cae un type="file" suelto, en su línea', $json($fallos));
        $dentro = [
            'class="attach-placeholder"' => "<div class=\"attach-placeholder tall\">\n<label>x</label>\n<input type=\"file\">\n</div>\n",
            'data-dynamic-attachment con PHP en el valor' => "<div data-dynamic-attachment=\"<?= \$id; ?>\"><div><input type=\"file\" accept=\"image/*\"></div></div>\n",
            'dentro de un <template>' => "<template attach>\n<div class=\"attach-placeholder\" data-dynamic-attachment=\"{ID}\">\n<input type=\"file\" id=\"{ID}\">\n</div>\n</template>\n",
        ];
        foreach ($dentro as $nombre => $codigo) {
            $check($problemas($codigo) === [], "2b no cae dentro de {$nombre}", $json($problemas($codigo)));
        }
        $fallos = $problemas("<div class=\"attach-placeholder\"></div>\n<input type=\"file\">\n");
        $check(count($fallos) === 1, '2c tras cerrar el contenedor, el siguiente vuelve a estar suelto', $json($fallos));
        $fallos = $problemas("<div class=\"attach-placeholder-x\"><input type=\"file\"></div>\n");
        $check(count($fallos) === 1, '2d attach-placeholder-x no es el contenedor', $json($fallos));
        $check($problemas("<input type=\"file\">\n", true) === [], '2e en una pieza o en una excepción, el de archivo vale');
        $suelto = "<input type=\"file\">\n";
        $check($comprobar(['app/view/panel/built-in/content/zz-pieza.php' => $suelto]) === [], '2f una pieza del panel puede llevarlo');
        $excepciones = (new \ReflectionClassConstant(VerifyIntegrityTask::class, 'NATIVE_INPUTS_FILE_EXCEPTIONS'))->getValue();
        $exento = (string) array_key_first($excepciones);
        $check($comprobar([$exento => $suelto]) === [], "2g un archivo de la lista de excepciones puede llevarlo ({$exento})");
        $sinMotivo = array_filter($excepciones, fn ($motivo): bool => !is_string($motivo) || trim($motivo) === '');
        $check($excepciones !== [] && $sinMotivo === [], '2h cada excepción lleva su motivo', $json(array_keys($sinMotivo)));

        echoTerminal('');
        echoTerminal('[3] Universo');
        $fuera = "<input type=\"date\">\n";
        $check($comprobar(['app/core/system-controllers/local-tests/UnitTest-Zz.php' => $fuera, 'app/classes/PiecesPHP/PublicSite/kit/zz.html' => $fuera, 'app/view/zz.js' => $fuera]) === [], '3a las suites, el kit y lo que no es PHP ni HTML no se miran');
        $check($comprobar(['app/view/zzmarca/pcs.json' => '{}', 'app/view/zzmarca/index.php' => $fuera]) === [], '3b un sitio por marcas no se mira');
        $fallos = $comprobar(['app/view/zz.html' => $fuera, 'app/core/system-views/zz.php' => $fuera]);
        $check(count($fallos) === 2, '3c un .html y una vista del núcleo sí se miran', $json($fallos));
        $fallos = $comprobar([$vista => "<div></div>\n"], true);
        $check(count($fallos) === 1 && str_contains($fallos[0], 'el instrumento no ve'), '3d CANARIO: sin ningún <input> en el universo, la comprobación dice que no ve', $json($fallos));

        echoTerminal('');
        echoTerminal('[4] El árbol de verdad');
        $fallos = $comprobar(null);
        $check($fallos === [], '4a ninguna vista del árbol pinta un control nativo de fecha ni un <input type="file"> suelto', implode(' · ', $fallos));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('verify-integrity 83: ningún <input> nativo de fecha y ningún type="file" fuera de una pieza, de attach-placeholder/data-dynamic-attachment o de la lista de excepciones.')->setEffects([CliActions::EFFECT_NONE])->register();
