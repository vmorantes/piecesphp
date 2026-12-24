<?php

//La pieza de fecha y hora, pintada de verdad: el calendario del tema y nunca un control nativo, lo que recibe escapado y
//el valor en el formato que lee el servidor. No escribe en ningún sitio.
//@areas nucleo

use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/date-field', function ($args) {

    echoTerminal('[TEST:DateField] Iniciando suite...', true, "\r\n", '33');
    echoTerminal('');

    $passed = 0;
    $failed = 0;

    $check = function (bool $condition, string $name, ?string $detail = null) use (&$passed, &$failed) {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}");
            if ($detail !== null) {
                echoTerminal("      - {$detail}");
            }
        }
        return $condition;
    };

    $pintar = fn (array $datos): string => (string) (new BaseController())->render('panel/built-in/content/date-field', $datos, false);
    //Con un analizador y nunca por texto: render() reformatea el HTML que devuelve.
    $leer = function (string $html): \DOMXPath {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        return new \DOMXPath($dom);
    };
    //El atributo type de un input; calendar-type="date" es el del calendario y no cuenta.
    $atributo = function (\DOMXPath $x, string $consulta, string $nombre): string {
        $nodo = $x->query($consulta)?->item(0);
        return $nodo instanceof \DOMElement ? $nodo->getAttribute($nombre) : '';
    };
    $nativo = '/<input\b[^>]*(?<![\w:-])type\s*=\s*["\']?(date|datetime-local|time|month|week)\b/i';

    echoTerminal('[1/3] El calendario del tema');
    $momento = new \DateTimeImmutable('2026-03-07 15:04:00');
    $html = $pintar(['id' => 'zz-fecha', 'inputName' => 'zzDate', 'label' => 'Fecha', 'value' => $momento, 'required' => true]);
    $x = $leer($html);
    $campo = $x->query('//div[@calendar-js]')?->item(0);
    $input = $x->query('//div[@calendar-js]/input')?->item(0);
    $check($campo instanceof \DOMElement && $campo->getAttribute('calendar-type') === 'date' && str_contains($campo->getAttribute('class'), 'field') && str_contains($campo->getAttribute('class'), 'required'), 'c1 un .field required con calendar-js y calendar-type="date"', mb_substr($html, 0, 300));
    $check($input instanceof \DOMElement && $input->getAttribute('type') === 'text' && $input->getAttribute('name') === 'zzDate' && $input->getAttribute('id') === 'zz-fecha' && $input->hasAttribute('required') && $input->getAttribute('autocomplete') === 'off', 'c2 dentro, el input de texto que espera Fomantic, con su name, id y required');
    $check($x->query('//label[@for="zz-fecha"]')?->length === 1, 'c3 la etiqueta enlazada al input');
    $formatos = ['date' => ['07-03-2026', 'd-m-Y'], 'datetime' => ['07-03-2026 03:04 PM', 'd-m-Y h:i A'], 'time' => ['3:04 PM', 'g:i A']];
    foreach ($formatos as $tipo => [$esperado, $formato]) {
        $valor = $atributo($leer($pintar(['inputName' => 'x', 'type' => $tipo, 'value' => $momento])), '//input', 'value');
        $leido = \DateTime::createFromFormat($formato, $valor);
        $check($valor === $esperado && $leido instanceof \DateTime && $leido->format($tipo === 'time' ? 'H:i' : ($tipo === 'date' ? 'Y-m-d' : 'Y-m-d H:i')) === $momento->format($tipo === 'time' ? 'H:i' : ($tipo === 'date' ? 'Y-m-d' : 'Y-m-d H:i')), "c4 {$tipo}: el valor como lo escribe calendar-js ({$esperado}) y el servidor lo lee con «{$formato}»", $valor);
    }
    $check(Validator::isDate('07-03-2026', 'd-m-Y') && Validator::isDate('07-03-2026 03:04 PM', 'd-m-Y h:i A'), 'c5 y Validator::isDate() lo acepta, como en PublicationsController');
    $check($atributo($leer($pintar(['inputName' => 'x'])), '//input', 'value') === '' && $leer($pintar(['inputName' => 'x']))->query('//input[@value]')?->length === 1, 'c6 sin valor, vacío');
    $check($leer($pintar(['inputName' => 'x', 'type' => 'month']))->query('//div[@calendar-type="date"]')?->length === 1, 'c7 un tipo que no es date, datetime ni time cae en date');
    echoTerminal(' ');

    echoTerminal('[2/3] Nunca el control nativo, ni desde fuera');
    $colado = $pintar(['inputName' => 'x', 'attributes' => ['type' => 'date', 'TYPE' => 'datetime-local', 'name' => 'otro', 'value' => 'zz', 'data-zz' => 'si']]);
    $xc = $leer($colado);
    $check(preg_match($nativo, $colado) !== 1 && preg_match($nativo, $html) !== 1, 'n1 DISCRIMINANTE: ningún type="date|datetime-local|time|month|week" en la salida, aunque llegue en attributes', $colado);
    $check($xc->query('//input[@name="x" and @type="text" and @data-zz="si"]')?->length === 1 && $xc->query('//input[@name="otro"]')?->length === 0, 'n2 los atributos que pinta la pieza no se cambian desde fuera; los demás, sí');
    echoTerminal(' ');

    echoTerminal('[3/3] Lo que recibe, escapado');
    $comillas = '"><script>zzMarca(1)</script>';
    $sucio = $pintar(['id' => "zz{$comillas}", 'inputName' => "campo{$comillas}", 'label' => "Fecha {$comillas}", 'placeholder' => "Elige {$comillas}"]);
    $xs = $leer($sucio);
    $entrada = $xs->query('//input')?->item(0);
    $check($xs->query('//script')?->length === 0, 'e1 DISCRIMINANTE: nada crea una etiqueta');
    $check($entrada instanceof \DOMElement && $entrada->getAttribute('name') === "campo{$comillas}" && $entrada->getAttribute('id') === "zz{$comillas}" && $entrada->getAttribute('placeholder') === "Elige {$comillas}", 'e2 name, id y placeholder, enteros dentro de su atributo');
    $etiqueta = $xs->query('//label')?->item(0);
    $check($etiqueta instanceof \DOMElement && $etiqueta->textContent === "Fecha {$comillas}", 'e3 la etiqueta, como texto');
    $check($leer($pintar(['inputName' => 'x', 'label' => '']))->query('//label')?->length === 0, 'e4 sin etiqueta, sin <label>: la pone el .field que la envuelve');
    echoTerminal(' ');

    //──── Balance ─────────────────────────────────────────────────────────
    echoTerminal(str_repeat('=', 80));
    echoTerminal(" BALANCE FINAL: {$passed}/" . ($passed + $failed) . ' PASADAS ');
    echoTerminal(str_repeat('=', 80));
    echoTerminal('');
    echoTerminal('[TEST:DateField] Suite finalizada.', true, "\r\n", $failed === 0 ? '32' : '31');
    echoTerminal('');

    return [
        'success' => $failed === 0,
        'message' => $failed === 0
            ? 'Suite ejecutada correctamente.'
            : "Suite completada con {$failed} prueba(s) fallida(s).",
    ];

})->setDescription('La pieza de fecha y hora: el calendario del tema y nunca un control nativo, lo que recibe escapado y el valor en el formato que lee el servidor. No escribe.')->setEffects([CliActions::EFFECT_NONE])->register();
