<?php

//img-gen: ancho y alto entre 1 y Test::MAX_DIMENSION; fuera de rango o no numérico, 400 sin generar nada.
//En proceso, contra Test::generateImage(), sin HTTP ni base de datos.
//@areas nucleo

use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\Test;
use PiecesPHP\Terminal\CliActions;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:core/img-gen-limits', function ($args) {

    echoTerminal("\e[33m[TEST:img-gen-limits] img-gen rechaza dimensiones fuera de rango\e[39m");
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

    $pedir = function (string $w, string $h): ResponseRoute {
        $peticion = new RequestRoute('GET', (new UriFactory())->createUri("http://localhost/img-gen/{$w}/{$h}"), new Headers(), [], [], (new StreamFactory())->createStream(''));
        return (new Test())->generateImage($peticion, new ResponseRoute(), ['w' => $w, 'h' => $h]);
    };

    echoTerminal('[c1] El tope es 4000');
    $check(Test::MAX_DIMENSION === 4000, 'c1.1 Test::MAX_DIMENSION vale 4000', 'vale ' . Test::MAX_DIMENSION);
    echoTerminal(' ');

    echoTerminal('[c2] Dentro de rango se sirve la imagen');
    foreach ([['2000', '2000'], ['4000', '10'], ['10', '4000'], ['1', '1'], ['400', '300']] as [$w, $h]) {
        $respuesta = $pedir($w, $h);
        $cuerpo = (string) $respuesta->getBody();
        $tamano = $cuerpo !== '' ? getimagesizefromstring($cuerpo) : false;
        $check(
            $respuesta->getStatusCode() === 200
                && str_starts_with($respuesta->getHeaderLine('Content-Type'), 'image/jpeg')
                && is_array($tamano) && $tamano[0] === (int) $w && $tamano[1] === (int) $h,
            "c2 {$w}x{$h} → 200 y JPEG de {$w}x{$h}",
            'estado ' . $respuesta->getStatusCode() . ', tipo ' . $respuesta->getHeaderLine('Content-Type') . ', tamaño ' . (is_array($tamano) ? "{$tamano[0]}x{$tamano[1]}" : 'ilegible')
        );
    }
    echoTerminal(' ');

    echoTerminal('[c3] Fuera de rango o no numérico, 400 sin imagen');
    $malos = [
        ['4001', '10'], ['10', '4001'], ['4001', '4001'], ["10\n", '10'],
        ['0', '10'], ['10', '0'], ['-1', '10'], ['10', '-5'],
        ['abc', '10'], ['10', '1e3'], ['12abc', '10'], ['99999999999999999999', '10'], ['10.5', '10'], ['', '10'],
    ];
    foreach ($malos as [$w, $h]) {
        $respuesta = $pedir($w, $h);
        $check(
            $respuesta->getStatusCode() === 400 && !str_starts_with($respuesta->getHeaderLine('Content-Type'), 'image/'),
            "c3 «{$w}» x «{$h}» → 400",
            'estado ' . $respuesta->getStatusCode() . ', tipo ' . $respuesta->getHeaderLine('Content-Type')
        );
    }
    echoTerminal(' ');

    echoTerminal('[c4] parseDimension() en sus bordes');
    $casos = [['1', 1], ['4000', 4000], ['0100', 100], ['4001', null], ["10\n", null], ['0', null], ['-1', null], [' 10', null], [10, null], [null, null]];
    foreach ($casos as [$entrada, $esperado]) {
        $obtenido = Test::parseDimension($entrada);
        $check($obtenido === $esperado, 'c4 ' . var_export($entrada, true) . ' → ' . var_export($esperado, true), 'devolvió ' . var_export($obtenido, true));
    }

    return $balance();

})->setDescription('img-gen: ancho y alto entre 1 y 4000 se sirven como JPEG del tamaño pedido; fuera de rango, cero, negativos o no numéricos dan 400 sin imagen. En proceso; no escribe.')->setEffects([CliActions::EFFECT_NONE])->register();
