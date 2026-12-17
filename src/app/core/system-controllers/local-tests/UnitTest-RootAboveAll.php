<?php

//Root siempre es el máximo (P494): ningún tipo propio llega a su prioridad ni tiene autoridad sobre él. En proceso, sin
//tocar user-types.php ni la foto de src/app/cache/; nada se escribe.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;

CliActions::make('unit-tests:core/root-above-all', function ($args) {

    echoTerminal("\e[33m[TEST:RootAboveAll] Root siempre es el máximo: ningún tipo propio llega a su prioridad ni tiene autoridad sobre él\e[39m");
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
    $show = fn(mixed $value): string => (string) json_encode($value, \JSON_UNESCAPED_UNICODE);

    $root = UsersModel::TYPE_USER_ROOT;
    $adminGeneral = UsersModel::TYPE_USER_ADMIN_GRAL;
    //Un usuario sin guardar: con id, getHigherPriorityTypes() compara prioridades; sin él, lo deja por debajo de todos.
    $userOfType = function (int $type): UsersModel {
        $user = new UsersModel();
        $user->id = 999999;
        $user->type = $type;
        return $user;
    };

    $loaded = ['labels' => UserTypes::labels(), 'errors' => UserTypes::errors(), 'priorities' => UserTypes::priorities()];
    //Una carpeta que no existe: sin foto que leer, y fromArray() no escribe ninguna.
    $missingDirectory = sys_get_temp_dir() . '/zz-suite-root-above-all-' . getmypid() . '-' . bin2hex(random_bytes(4));
    UserTypes::useFiles($missingDirectory . '/user-types.php', $missingDirectory);

    try {
        //──── a) Ningún tipo propio se registra con la prioridad de root o más ──────────────────
        echoTerminal("\e[36m a) Un tipo propio con prioridad >= la de root se rechaza y no se registra\e[39m");

        UserTypes::fromArray([]);
        $rootPriority = UserTypes::priority($root);
        $check($rootPriority === UserTypes::PRIORITY_LIMIT, 'a1 root tiene la prioridad límite (' . UserTypes::PRIORITY_LIMIT . ')', $show($rootPriority));

        $code = 9001;
        foreach ([UserTypes::PRIORITY_LIMIT, UserTypes::PRIORITY_LIMIT + 1, \PHP_INT_MAX] as $priority) {
            UserTypes::fromArray(['types' => [['id' => $code, 'label' => 'zz-Por encima de root', 'priority' => $priority]]]);
            $errors = implode(' | ', UserTypes::errors());
            $check(
                str_contains($errors, "el tipo {$code}: priority tiene que ser menor que " . UserTypes::PRIORITY_LIMIT)
                    && !in_array($code, UserTypes::codes(), true)
                    && UserTypes::priority($code) === null,
                "a2 prioridad {$priority} en un tipo propio: error, y el tipo no existe",
                $errors
            );
            $prioridades = UserTypes::priorities();
            $check($prioridades !== [] && max($prioridades) === $rootPriority && array_keys(UserTypes::priorities(), $rootPriority, true) === [$root], "a3 con {$priority} pedido, root sigue siendo el único con la prioridad máxima", $show(UserTypes::priorities()));
        }
        //El tope de un propio es PRIORITY_LIMIT - 1: se aplica (el aviso de quedar al nivel de la administración general no se mira aquí).
        UserTypes::fromArray(['types' => [['id' => $code, 'label' => 'zz-Justo bajo root', 'priority' => UserTypes::PRIORITY_LIMIT - 1]]]);
        $check(UserTypes::errors() === [] && UserTypes::priority($code) === UserTypes::PRIORITY_LIMIT - 1, 'a4 prioridad ' . (UserTypes::PRIORITY_LIMIT - 1) . ' en un tipo propio: se aplica', implode(' | ', UserTypes::errors()));

        //──── b) Nadie que no sea root tiene autoridad sobre root ───────────────────────────────
        echoTerminal('');
        echoTerminal("\e[36m b) hasAuthorityOver(root) es false para todo tipo que no sea root\e[39m");

        $own = [
            ['id' => 9001, 'label' => 'zz-Propio 499', 'priority' => 499],
            ['id' => 9002, 'label' => 'zz-Propio 450', 'priority' => 450, 'authorityOverSameType' => false],
            ['id' => 9003, 'label' => 'zz-Propio 400', 'priority' => 400],
            ['id' => 9004, 'label' => 'zz-Propio 3', 'priority' => 3],
            ['id' => 9005, 'label' => 'zz-Propio negativo', 'priority' => -10],
        ];
        UserTypes::fromArray(['types' => $own]);
        $check(UserTypes::errors() === [] && count(array_intersect([9001, 9002, 9003, 9004, 9005], UserTypes::codes())) === 5, 'b1 los cinco tipos propios de prueba se registran', implode(' | ', UserTypes::errors()));
        foreach (UserTypes::codes() as $type) {
            if ($type === $root) {
                continue;
            }
            $check($userOfType($type)->hasAuthorityOver($root) === false, "b2 el tipo {$type} (prioridad " . UserTypes::priority($type) . ') no tiene autoridad sobre root');
        }
        $check($userOfType($root)->hasAuthorityOver($root) === true, 'b3 root sí tiene autoridad sobre root');

        //──── c) Un propio de 400 a 499 manda sobre la administración general, POR DISEÑO ───────
        echoTerminal('');
        echoTerminal("\e[36m c) Un tipo propio de prioridad 400-499 tiene autoridad sobre la administración general: es lo decidido (P494), no un fallo\e[39m");

        foreach ([9001, 9002, 9003] as $type) {
            $check(
                $userOfType($type)->hasAuthorityOver($adminGeneral) === true,
                "c1 el tipo {$type} (prioridad " . UserTypes::priority($type) . ") tiene autoridad sobre la administración general: POR DISEÑO (P494, «los que clonan deben poder hacer lo que quieran»); no se «arregla»"
            );
        }
        $check($userOfType(9004)->hasAuthorityOver($adminGeneral) === false, 'c2 un tipo propio bajo 400 no tiene autoridad sobre la administración general');
    } finally {
        //Vuelta al archivo y a la foto de la instalación: lo que corra después en este proceso ve los tipos de verdad.
        UserTypes::useFiles(null, null);
    }

    $check(!file_exists($missingDirectory), 'd1 la suite no creó la carpeta temporal: nada se escribió');
    $check(UserTypes::labels() === $loaded['labels'] && UserTypes::errors() === $loaded['errors'] && UserTypes::priorities() === $loaded['priorities'], 'd2 de vuelta a los tipos de la instalación, los mismos que al empezar');

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Root siempre es el máximo (P494): un tipo propio no se registra con prioridad >= la de root, nadie más tiene autoridad sobre root, y un propio de 400-499 manda sobre la administración general por diseño.')->setEffects([CliActions::EFFECT_NONE])->register();
