<?php

//H720: con Organizaciones apagado, el administrador de organización no tiene rol y no se ofrece ni se acepta al crear un
//usuario. Mide los dos estados con UserTypes::swapOrganizationsForTesting(), y lo repone al terminar.
//@areas nucleo
//@requires-config type:2

use DataImportExportUtility\Definitions\UsersImportDefinition;
use PiecesPHP\Core\Roles;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;

CliActions::make('unit-tests:core/user-types-assignable', function ($args) {

    echoTerminal("\e[33m[TEST:UserTypesAssignable] solo se ofrecen y se aceptan los tipos que tienen rol\e[39m");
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

    $adminOrg = UsersModel::TYPE_USER_ADMIN_ORG;
    $previous = UserTypes::swapOrganizationsForTesting(null);
    try {
        $real = defined('CRITICAL_CONSTANTS') && is_array(CRITICAL_CONSTANTS) && (bool) (CRITICAL_CONSTANTS['ORGANIZATIONS_MODULE'] ?? false);
        echoTerminal('Organizaciones en esta instalación: ' . ($real ? 'ENCENDIDO' : 'APAGADO') . '; se miden los dos estados.');
        $import = (new \ReflectionClass(UsersImportDefinition::class))->newInstanceWithoutConstructor();
        $resolve = new \ReflectionMethod(UsersImportDefinition::class, 'resolveType');
        foreach (['on' => true, 'off' => false] as $tag => $withOrganizations) {
            UserTypes::swapOrganizationsForTesting($withOrganizations);
            $codes = UserTypes::codes();
            $assignable = UserTypes::assignableCodes();
            echoTerminal(' ');
            echoTerminal("[{$tag}] Organizaciones " . ($withOrganizations ? 'ENCENDIDO' : 'APAGADO') . '; codes(): ' . implode(', ', $codes) . '; assignableCodes(): ' . implode(', ', $assignable));
            $check(array_values(array_intersect($codes, $assignable)) === $assignable, "{$tag}1 assignableCodes() es un subconjunto de codes(), en su mismo orden", json_encode([$codes, $assignable]) ?: '');
            $check(in_array($adminOrg, $codes, true), "{$tag}2 codes() sigue dando el administrador de organización (no cambia)", implode(', ', $codes));
            $check(array_values(array_diff($codes, $assignable)) === ($withOrganizations ? [] : [$adminOrg]), $withOrganizations ? "{$tag}3 encendido: se pueden asignar todos" : "{$tag}3 apagado: lo único que no se puede asignar es el administrador de organización", json_encode(array_values(array_diff($codes, $assignable))) ?: '');
            $roleCodes = array_column(UserTypes::roles(['generals' => [], 'administratives' => [], 'superiors' => []]), 'code');
            sort($roleCodes);
            $sortedAssignable = $assignable;
            sort($sortedAssignable);
            $check($roleCodes === $sortedAssignable, "{$tag}4 la misma regla que roles(): sus códigos son exactamente assignableCodes()", json_encode([$roleCodes, $sortedAssignable]) ?: '');
            $offered = array_keys(UsersModel::getTypesUser());
            $check(array_diff($offered, $assignable) === [], "{$tag}5 getTypesUser() (selector y validación del alta en el panel) solo da tipos asignables", implode(', ', $offered));
            $check(in_array($adminOrg, $offered, true) === ($withOrganizations && Roles::roleExists($adminOrg)), "{$tag}6 getTypesUser() da el administrador de organización solo con Organizaciones (y su rol registrado)", implode(', ', $offered));
            $resolved = $resolve->invoke($import, (string) $adminOrg);
            $byLabel = $resolve->invoke($import, (string) (UserTypes::labels()[$adminOrg] ?? ''));
            $expected = $withOrganizations ? $adminOrg : null;
            $check($resolved === $expected && $byLabel === $expected, "{$tag}7 la importación resuelve el administrador de organización (por código y por etiqueta) solo con Organizaciones", json_encode([$resolved, $byLabel]) ?: '');
            $check($resolve->invoke($import, (string) UsersModel::TYPE_USER_GENERAL) === UsersModel::TYPE_USER_GENERAL, "{$tag}8 la importación sigue resolviendo el usuario general");
        }
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        UserTypes::swapOrganizationsForTesting($previous);
        $check(UserTypes::swapOrganizationsForTesting($previous) === $previous, 'z1 el interruptor de pruebas vuelve a su valor');
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Los tipos de usuario que se pueden asignar: sin Organizaciones, el administrador de organización no se ofrece ni se acepta.')->setEffects([CliActions::EFFECT_NONE])->register();
