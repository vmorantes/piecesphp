<?php

//El mapa del código, R2b (ADR 0091, precisión 6 de R1): la constante de los roles de una ruta se verifica por SÍMBOLO.
//Dos constantes reales con el mismo valor: la evaluación que diga la otra no se acepta. Solo lee.
//@areas nucleo

use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\Atlas\Expression;
use PiecesPHP\Core\Atlas\RouteDeclarations;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-route-symbols', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasRouteSymbols] La constante de los roles de una ruta, verificada por símbolo y no solo por valor\e[39m");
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
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 500);
    $index = TokenIndex::get();
    $declarations = RouteDeclarations::get();
    //La primera declaración de ese archivo cuyo rolesAllowed se escribe exactamente así.
    $declarationWith = function (string $fileEnd, string $written) use ($index): ?array {
        foreach ($index->routes() as $declaration) {
            $argument = $declaration['arguments']['rolesAllowed'] ?? null;
            if (!str_ends_with($declaration['file'], $fileEnd) || $argument === null) {
                continue;
            }
            $tokens = $index->file($declaration['file'])['tokens'] ?? [];
            $text = '';
            for ($i = $argument['start']; $i < $argument['end']; $i++) {
                $text .= $tokens[$i]->text ?? '';
            }
            if (trim($text) === $written) {
                return $declaration;
            }
        }
        return null;
    };
    $checkSymbol = new \ReflectionMethod(RouteDeclarations::class, 'checkSymbol');
    $join = new \ReflectionMethod(RouteDeclarations::class, 'join');

    try {
        //─── a · Lo real: las 34 uniones con constante, verificadas ─────────────────────────────────────
        echoTerminal('[a] Las uniones reales con constante, verificadas por símbolo');
        $withSymbol = array_filter($declarations->allLocated(), fn(array $e): bool => $e['symbolVerified'] !== null);
        $rejected = array_filter($withSymbol, fn(array $e): bool => $e['symbolVerified'] !== true);
        $check(count($withSymbol) >= 1 && $rejected === [], 'a1 ' . count($withSymbol) . ' uniones con constante: todas verificadas por símbolo', $show(array_map(fn(array $e): ?string => $e['symbolNote'], $rejected)));
        $security = $declarations->located('configurations-system-security');
        $check(($security['roles']['symbol'] ?? null) === SettingsController::class . '::ROLES_SECURITY_AND_AI' && ($security['symbolVerified'] ?? null) === true, 'a2 configurations-system-security: ROLES_SECURITY_AND_AI, escrita en la declaración', $show($security));
        //Con Organizaciones apagado la ruta no se registra y no hay unión que mirar; c lee el archivo y sigue.
        if (!OrganizationsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m a3: esta instalación tiene Organizaciones apagado (OrganizationsRoutes::ENABLE) y organizations-admin-forms-add no se registra.");
        } else {
            $viaVariable = $declarations->located('organizations-admin-forms-add');
            $check(($viaVariable['roles']['kind'] ?? null) === 'variable' && ($viaVariable['roles']['symbol'] ?? null) === OrganizationMapper::class . '::CAN_MODIFY_ALL' && ($viaVariable['symbolVerified'] ?? null) === true, 'a3 organizations-admin-forms-add, por la variable $creation: CAN_MODIFY_ALL, siguiendo su asignación', $show($viaVariable));
        }
        $withoutSymbol = array_filter($declarations->allLocated(), fn(array $e): bool => $e['roles']['symbol'] === null);
        $check($withoutSymbol !== [] && array_filter($withoutSymbol, fn(array $e): bool => $e['symbolVerified'] === true) === [], 'a4 sin constante, ninguna unión se da por verificada por símbolo');
        $coverage = $declarations->coverage();
        echoTerminal("   cobertura: {$coverage['located']} de {$coverage['total']} rutas localizadas");
        $check($coverage['located'] + count($coverage['notLocated']) === $coverage['total'] && $coverage['located'] > 0, 'a5 localizadas y no localizadas suman todas las registradas');
        echoTerminal(' ');

        //─── b · DISCRIMINANTE con dos constantes reales del mismo valor ────────────────────────────────
        echoTerminal('[b] ROLES_SECURITY_AND_AI y ROLES_SAVE_COLORS valen lo mismo: el valor no las distingue; el símbolo, sí');
        $real = $declarationWith('SettingsController.php', 'self::ROLES_SECURITY_AND_AI');
        $sameValue = $declarationWith('SettingsController.php', 'self::ROLES_SAVE_COLORS');
        $other = SettingsController::class . '::ROLES_SAVE_COLORS';
        $otherDeclared = $index->constant($other);
        $check($real !== null && $sameValue !== null && $otherDeclared !== null, 'b0 CANARIO: hay una declaración con cada constante y ROLES_SAVE_COLORS está en el índice');
        if ($real !== null && $sameValue !== null && $otherDeclared !== null) {
            $argument = $real['arguments']['rolesAllowed'];
            $genuine = Expression::evaluate($index, $real['file'], $argument['start'], $argument['end']);
            $otherValue = Expression::evaluate($index, $sameValue['file'], $sameValue['arguments']['rolesAllowed']['start'], $sameValue['arguments']['rolesAllowed']['end']);
            $check(RouteDeclarations::filteredRoles($genuine['value']) !== null && RouteDeclarations::filteredRoles($genuine['value']) === RouteDeclarations::filteredRoles($otherValue['value']), 'b1 CANARIO: las dos valen lo mismo filtradas (la verificación por valor no las distingue)', $show([$genuine['value'], $otherValue['value']]));

            $accepted = $checkSymbol->invoke(null, $index, $real['file'], $argument, $genuine);
            $check($accepted['verified'] === true && $accepted['roles']['symbol'] === SettingsController::class . '::ROLES_SECURITY_AND_AI', 'b2 la evaluación con la constante escrita: verificada y conservada', $show($accepted));

            //La evaluación que dijera la otra constante, con su mismo valor y su sitio: mandaría a editar ROLES_SAVE_COLORS.
            $forged = $genuine;
            $forged['symbol'] = $other;
            $forged['at'] = ['file' => $otherDeclared['file'], 'line' => $otherDeclared['line']];
            $refused = $checkSymbol->invoke(null, $index, $real['file'], $argument, $forged);
            $check($refused['verified'] === false && $refused['roles']['symbol'] === null && str_contains((string) $refused['note'], 'ROLES_SECURITY_AND_AI'), 'b3 DISCRIMINANTE: la que dice ROLES_SAVE_COLORS se rechaza, sin símbolo y con el motivo que nombra la escrita', $show($refused));
            $check($refused['roles']['at']['file'] === $real['file'] && $refused['roles']['at']['line'] !== $otherDeclared['line'], 'b4 y su sitio vuelve a la declaración: no manda a editar la otra constante', $show($refused['roles']['at']));

            //Por la unión entera: la misma declaración con el argumento de la otra se une y su símbolo es el escrito.
            $swapped = $real;
            $swapped['arguments']['rolesAllowed'] = $sameValue['arguments']['rolesAllowed'];
            $joined = $join->invoke($declarations, $index, $swapped);
            $check(is_array($joined) && is_array($joined[1]) && $joined[1]['roles']['symbol'] === $other && $joined[1]['symbolVerified'] === true, 'b5 con el argumento de la otra, la unión dice ROLES_SAVE_COLORS (la escrita), verificada', $show($joined));
        }
        echoTerminal(' ');

        //─── c · DISCRIMINANTE por una variable ─────────────────────────────────────────────────────────
        echoTerminal('[c] Por la variable $creation: CAN_MODIFY_ALL y CAN_DELETE_ALL valen lo mismo');
        $byVariable = $declarationWith('OrganizationsController.php', '$creation');
        $deleteAll = OrganizationMapper::class . '::CAN_DELETE_ALL';
        $check($byVariable !== null && $index->constant($deleteAll) !== null, 'c0 CANARIO: la declaración con $creation existe y CAN_DELETE_ALL está en el índice');
        if ($byVariable !== null && $index->constant($deleteAll) !== null) {
            $argument = $byVariable['arguments']['rolesAllowed'];
            $genuine = Expression::evaluate($index, $byVariable['file'], $argument['start'], $argument['end']);
            $check(RouteDeclarations::filteredRoles($genuine['value']) === RouteDeclarations::filteredRoles(OrganizationMapper::CAN_DELETE_ALL), 'c1 CANARIO: CAN_MODIFY_ALL y CAN_DELETE_ALL valen lo mismo filtradas', $show([$genuine['value'], OrganizationMapper::CAN_DELETE_ALL]));
            $accepted = $checkSymbol->invoke(null, $index, $byVariable['file'], $argument, $genuine);
            $check($accepted['verified'] === true && $accepted['roles']['symbol'] === OrganizationMapper::class . '::CAN_MODIFY_ALL', 'c2 la de la asignación de $creation: verificada', $show($accepted));
            $forged = $genuine;
            $forged['symbol'] = $deleteAll;
            $refused = $checkSymbol->invoke(null, $index, $byVariable['file'], $argument, $forged);
            $check($refused['verified'] === false && $refused['roles']['symbol'] === null && str_contains((string) $refused['note'], 'CAN_MODIFY_ALL'), 'c3 DISCRIMINANTE: la que dice CAN_DELETE_ALL se rechaza y el motivo nombra CAN_MODIFY_ALL', $show($refused));
        }

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R2b (ADR 0091): la constante de los roles de una ruta se verifica por símbolo; con dos constantes reales del mismo valor, la que la declaración no escribe se rechaza.')->setEffects([CliActions::EFFECT_NONE])->register();
