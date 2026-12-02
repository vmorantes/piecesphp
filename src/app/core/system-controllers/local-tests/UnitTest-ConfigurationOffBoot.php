<?php

//P429 (H534): APP_CONFIGURATION_MODULE solo oculta las pantallas; la siembra, el volcado y el aviso de lo no declarado corren siempre.
//Se mira en el código, con tokens y sin comentarios: apagar de verdad pide constants.php, y eso no lo hace una suite.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/configuration-off-boot', function ($args) {

    echoTerminal("\e[33m[TEST:configuration-off-boot] El interruptor de Configuración solo decide las pantallas\e[39m");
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

    $constante = 'APP_CONFIGURATION_MODULE';
    /**
     * Los tokens de un archivo sin comentarios ni espacios: una mención en un comentario no es una condición.
     * @return list<array{0:int|string,1:string,2:int}>
     */
    $tokens = function (string $relative): array {
        $ruta = basepath($relative);
        $lista = [];
        foreach (token_get_all(is_file($ruta) ? (string) file_get_contents($ruta) : '') as $token) {
            if (is_array($token)) {
                if (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                    $lista[] = [$token[0], $token[1], $token[2]];
                }
            } else {
                $lista[] = [$token, $token, 0];
            }
        }
        return $lista;
    };
    /** Las líneas donde aparece la constante: sin barra, con barra (\NOMBRE) o como cadena, la que pide constant(). */
    $usos = function (array $lista) use ($constante): array {
        $lineas = [];
        foreach ($lista as $i => $token) {
            if (($token[0] === T_STRING && $token[1] === $constante)
                || ($token[0] === T_NAME_FULLY_QUALIFIED && $token[1] === '\\' . $constante)
                || ($token[0] === T_CONSTANT_ENCAPSED_STRING && trim($token[1], '\'"') === $constante)) {
                $lineas[$i] = $token[2];
            }
        }
        return $lineas;
    };
    /** Profundidad de llaves a la que empieza la llamada Clase::metodo(; null si no está. */
    $profundidad = function (array $lista, string $clase, string $metodo): ?int {
        $nivel = 0;
        foreach ($lista as $i => $token) {
            if ($token[0] === '{' || $token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $nivel++;
            } elseif ($token[0] === '}') {
                $nivel--;
            } elseif ($token[0] === T_STRING && $token[1] === $clase
                && ($lista[$i + 1][0] ?? null) === T_DOUBLE_COLON
                && ($lista[$i + 2][1] ?? null) === $metodo
                && ($lista[$i + 3][0] ?? null) === '(') {
                return $nivel;
            }
        }
        return null;
    };

    $arranque = $tokens('index.php');
    $opciones = $tokens('app/core/extensions/config-options.php');
    $pantallas = $tokens('app/classes/PiecesPHP/Settings/Controllers/SettingsController.php');
    if (!$check(count($arranque) > 1000 && count($opciones) > 50 && count($pantallas) > 1000, 'banco: se leen index.php, config-options.php y SettingsController.php')) {
        return $balance();
    }

    echoTerminal('[a] El arranque no mira la constante');
    $enArranque = $usos($arranque);
    $check($enArranque === [], 'a1 DISCRIMINANTE: index.php no nombra APP_CONFIGURATION_MODULE, ni en un if ni fuera', 'líneas: ' . implode(', ', $enArranque));
    $sueltas = [
        ['SettingsModel', 'initializateConfigurations'],
        ['SettingsModel', 'getConfigurations'],
        ['ConfigOptions', 'applyDeclared'],
    ];
    foreach ($sueltas as $n => [$clase, $metodo]) {
        $nivel = $profundidad($arranque, $clase, $metodo);
        $check($nivel === 0, 'a' . ($n + 2) . " DISCRIMINANTE: {$clase}::{$metodo}() se llama en index.php fuera de todo bloque", $nivel === null ? 'no está' : "a profundidad {$nivel}");
    }
    $check($profundidad($arranque, 'ConfigOptions', 'warnUndeclared') !== null, 'a5 index.php sigue avisando de lo no declarado (ConfigOptions::warnUndeclared)');
    $enOpciones = $usos($opciones);
    $check($enOpciones === [] && $profundidad($opciones, 'SettingsModel', 'getConfigurations') !== null, 'a6 DISCRIMINANTE: la tarea config-options cuenta las filas sin mirar la constante', 'líneas: ' . implode(', ', $enOpciones));
    echoTerminal(' ');

    echoTerminal('[b] Las pantallas sí la miran');
    $enPantallas = $usos($pantallas);
    $formas = [];
    foreach (array_keys($enPantallas) as $i) {
        $antes = $pantallas[$i - 1][0] ?? null;
        $previo = $pantallas[$i - 2] ?? [null, ''];
        if ($antes === '(' && $previo[0] === T_STRING && $previo[1] === 'active') {
            $formas[] = 'active';
        } elseif ($antes === '(' && $previo[0] === T_IF) {
            $formas[] = 'if';
        } else {
            $formas[] = 'otra';
        }
    }
    sort($formas);
    $check($formas === ['active', 'if'], 'b1 SettingsController la nombra solo en $group->active(...) y en el if del inyector de traducciones', 'formas: ' . implode(', ', $formas) . ' · líneas: ' . implode(', ', $enPantallas));
    echoTerminal(' ');

    echoTerminal('[c] Las opciones de Configuración se declaran aunque sus pantallas estén apagadas');
    //Dentro del if (self::ENABLE), apagar las pantallas dejaría de aplicar todas las opciones de Settings.
    $rutas = $tokens('app/classes/PiecesPHP/Settings/SettingsRoutes.php');
    $declaracion = 'no está en routes()';
    $nivel = 0;
    $cuerpo = null;
    foreach ($rutas as $i => $token) {
        if ($cuerpo === null && $token[0] === T_FUNCTION && ($rutas[$i + 1][1] ?? null) === 'routes') {
            $cuerpo = -1;
        }
        if ($token[0] === '{' || $token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
            $nivel++;
            if ($cuerpo === -1) {
                $cuerpo = $nivel;
            }
        } elseif ($token[0] === '}') {
            if ($cuerpo !== null && $cuerpo > 0 && $nivel === $cuerpo) {
                break;
            }
            $nivel--;
        } elseif ($cuerpo !== null && $cuerpo > 0 && $token[0] === T_STRING && $token[1] === 'self'
            && ($rutas[$i + 1][0] ?? null) === T_DOUBLE_COLON && ($rutas[$i + 2][1] ?? null) === 'declareConfigOptions') {
            $previo = $rutas[$i - 1][0] ?? null;
            $declaracion = $nivel === $cuerpo && in_array($previo, ['{', ';', '}'], true) ? 'suelta' : "dentro de un bloque o tras una condición (profundidad {$nivel} de {$cuerpo}, antes: " . (is_int($previo) ? token_name($previo) : (string) $previo) . ')';
            break;
        }
    }
    $check($declaracion === 'suelta', 'c1 DISCRIMINANTE: SettingsRoutes::routes() llama a self::declareConfigOptions() fuera de todo if', $declaracion);

    return $balance();

})->setDescription('P429 (H534): APP_CONFIGURATION_MODULE solo oculta las pantallas de Configuración; la siembra, el volcado y el aviso de las opciones de la base no lo miran. Mirado en el código, con tokens.')->setEffects([CliActions::EFFECT_NONE])->register();
