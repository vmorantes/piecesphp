<?php

//P432 (H538): las suites de local-tests/ solo se incluyen en terminal o en una instalación local; en producción, una petición web no carga ninguna.
//Se mira el predicado, el código de Test::registerRoutes() con tokens y sin comentarios, y que la terminal sigue cargándolas.
//@areas nucleo

use PiecesPHP\Core\Helpers\Directories\DirectoryObject;
use PiecesPHP\Core\Test;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\Terminal\LoadFailures;

CliActions::make('unit-tests:core/local-tests-loading', function ($args) {

    echoTerminal("\e[33m[TEST:local-tests-loading] Las suites solo se cargan en terminal o en local\e[39m");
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

    echoTerminal('[c1] La tabla de verdad del predicado');
    $tabla = [
        [true, true, true],
        [true, false, true],
        [false, true, true],
        [false, false, false],
    ];
    foreach ($tabla as $n => [$terminal, $local, $esperado]) {
        $obtenido = Test::shouldLoadLocalTests($terminal, $local);
        $check($obtenido === $esperado, 'c1.' . ($n + 1) . ' terminal=' . var_export($terminal, true) . ', local=' . var_export($local, true) . ' → ' . var_export($esperado, true), 'devolvió ' . var_export($obtenido, true));
    }
    echoTerminal(' ');

    echoTerminal('[c2] Test::registerRoutes() solo incluye las suites dentro del if del predicado');
    $ruta = basepath('app/core/system-controllers/Test.php');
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
    if (!$check(count($lista) > 200, 'banco: se lee Test.php')) {
        return $balance();
    }
    $abre = fn(array $t): bool => $t[0] === '{' || $t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES;
    //El if guardián: su condición es EXACTAMENTE esta, sin espacios; buscar solo los nombres dejaba pasar un «|| true» o un «!».
    $condicionEsperada = 'self::shouldLoadLocalTests(TerminalData::getInstance()->isTerminal()===true,is_local())';
    $condiciones = [];
    $cuerpo = null;
    foreach ($lista as $i => $token) {
        if ($token[0] !== T_IF || ($lista[$i + 1][0] ?? null) !== '(') {
            continue;
        }
        $nivel = 0;
        $texto = '';
        $j = $i + 1;
        for (; $j < count($lista); $j++) {
            if ($lista[$j][0] === '(') {
                $nivel++;
            } elseif ($lista[$j][0] === ')') {
                $nivel--;
                if ($nivel === 0) {
                    break;
                }
            }
            if ($j > $i + 1) {
                $texto .= $lista[$j][1];
            }
        }
        if (str_contains($texto, 'shouldLoadLocalTests')) {
            $condiciones[] = $texto;
        }
        if ($texto !== $condicionEsperada) {
            continue;
        }
        if (($lista[$j + 1][0] ?? null) !== '{') {
            continue;
        }
        $inicio = $j + 1;
        $nivel = 0;
        for ($k = $inicio; $k < count($lista); $k++) {
            if ($abre($lista[$k])) {
                $nivel++;
            } elseif ($lista[$k][0] === '}') {
                $nivel--;
                if ($nivel === 0) {
                    $cuerpo = [$inicio, $k];
                    break;
                }
            }
        }
        break;
    }
    $hayGuarda = $check($cuerpo !== null, 'c2.1 DISCRIMINANTE: hay un if cuya condición es justo shouldLoadLocalTests(isTerminal() === true, is_local())', 'condiciones con el predicado: ' . ($condiciones === [] ? 'ninguna' : implode(' | ', $condiciones)));
    if (!$hayGuarda || $cuerpo === null) {
        return $balance();
    }
    [$desde, $hasta] = $cuerpo;
    $dentro = fn(int $i): bool => $i > $desde && $i < $hasta;
    $suiteDentro = 0;
    $fuera = [];
    foreach ($lista as $i => $token) {
        $esInclude = in_array($token[0], [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true);
        $esIncludeFile = $token[0] === T_STRING && $token[1] === 'includeFile';
        $nombraCarpeta = $token[0] === T_CONSTANT_ENCAPSED_STRING && str_contains($token[1], 'local-tests');
        if (!$esInclude && !$esIncludeFile && !$nombraCarpeta) {
            continue;
        }
        if (!$dentro($i)) {
            $fuera[] = "{$token[1]} (línea {$token[2]})";
            continue;
        }
        if ($esIncludeFile) {
            for ($k = $i; $k < $hasta && $lista[$k][0] !== ';'; $k++) {
                if ($lista[$k][0] === T_STRING && $lista[$k][1] === 'TYPE_SUITE') {
                    $suiteDentro++;
                    break;
                }
            }
        }
    }
    $check($suiteDentro === 1, 'c2.2 DISCRIMINANTE: LoadFailures::includeFile(…, TYPE_SUITE) está dentro de ese if', "dentro: {$suiteDentro}");
    $check($fuera === [], 'c2.3 DISCRIMINANTE: ningún include, require, includeFile ni mención de local-tests fuera de ese if', implode(', ', $fuera));
    //El resto de src/app: ningún otro archivo carga las suites, y el literal 'local-tests' solo vive en los que las
    //excluyen o las listan; un cargador que arme la ruta en otra sentencia lo nombra y cae aquí.
    $conLiteralPermitido = [
        'classes/Terminal/FormActionFields.php',
        'classes/Terminal/Tasks/GatesTask.php',
        'classes/Terminal/Tasks/VerifyIntegrityTask.php',
        'core/psr4/PiecesPHP/Core/Atlas/Atlas.php',
        'core/psr4/PiecesPHP/Core/Atlas/AtlasChecks.php',
        'core/psr4/PiecesPHP/Core/Atlas/AtlasStore.php',
        'core/psr4/PiecesPHP/Core/Atlas/TokenIndex.php',
    ];
    $conLiteral = [];
    $raiz = basepath('app');
    $carpetaSuites = str_replace('\\', '/', dirname(__FILE__));
    $cargadores = [];
    $mirados = 0;
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS)) as $archivo) {
        $camino = str_replace('\\', '/', $archivo->getPathname());
        if (!str_ends_with($camino, '.php') || str_starts_with($camino, $carpetaSuites . '/') || $camino === str_replace('\\', '/', $ruta)) {
            continue;
        }
        $mirados++;
        $fichas = array_values(array_filter(token_get_all((string) file_get_contents($camino)), fn($t) => !is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)));
        $relativo = mb_substr($camino, mb_strlen(str_replace('\\', '/', $raiz)) + 1);
        foreach ($fichas as $i => $ficha) {
            if (is_array($ficha) && in_array($ficha[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && str_contains($ficha[1], 'local-tests') && !in_array($relativo, $conLiteralPermitido, true)) {
                $conLiteral[] = "{$relativo}:{$ficha[2]}";
            }
            $esInclude = is_array($ficha) && in_array($ficha[0], [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true);
            $esIncludeFile = is_array($ficha) && $ficha[0] === T_STRING && $ficha[1] === 'includeFile';
            if (!$esInclude && !$esIncludeFile) {
                continue;
            }
            //Lo que sigue hasta el punto y coma: la ruta que incluye o los argumentos de includeFile.
            $sentencia = '';
            for ($k = $i + 1; $k < count($fichas) && $fichas[$k] !== ';'; $k++) {
                $sentencia .= is_array($fichas[$k]) ? $fichas[$k][1] : $fichas[$k];
            }
            if (($esInclude && str_contains($sentencia, 'local-tests')) || ($esIncludeFile && str_contains($sentencia, 'TYPE_SUITE'))) {
                $cargadores[] = mb_substr($camino, mb_strlen($raiz) + 1) . ':' . (is_array($ficha) ? $ficha[2] : 0);
            }
        }
    }
    $check($mirados > 500 && $cargadores === [], "c2.4 DISCRIMINANTE: ningún otro PHP de src/app ({$mirados} mirados) incluye local-tests/ ni llama a includeFile con TYPE_SUITE", implode(', ', $cargadores));
    $check($conLiteral === [], 'c2.5 DISCRIMINANTE: el literal local-tests solo aparece en los ' . count($conLiteralPermitido) . ' archivos que excluyen o listan las suites', implode(', ', $conLiteral));
    echoTerminal(' ');

    echoTerminal('[c3] En terminal se siguen cargando');
    //Contadas con la misma regla que Test::registerRoutes(): DirectoryObject y la extensión php.
    $carpeta = new DirectoryObject(dirname(__FILE__));
    $carpeta->process();
    $enCarpeta = count(array_filter($carpeta->getFiles(), fn($archivo) => $archivo->getExists() && mb_strtolower($archivo->getExtension()) == 'php'));
    $cargadas = LoadFailures::loadedCount(LoadFailures::TYPE_SUITE);
    $fallidas = count(LoadFailures::all(LoadFailures::TYPE_SUITE));
    $check($enCarpeta > 0 && $cargadas + $fallidas === $enCarpeta, 'c3 DISCRIMINANTE: esta ejecución (terminal) intentó cargar todas las suites de la carpeta', "cargadas {$cargadas} + sin cargar {$fallidas}, en la carpeta {$enCarpeta}");

    return $balance();

})->setDescription('P432 (H538): Test::registerRoutes() solo incluye las suites de local-tests/ en terminal o en una instalación local; mirado en el predicado, en el código con tokens y en la carga de esta ejecución.')->setEffects([CliActions::EFFECT_NONE])->register();
