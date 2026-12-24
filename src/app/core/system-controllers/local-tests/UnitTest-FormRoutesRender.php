<?php

//verify-integrity 85: cada ruta -forms-add y -forms-edit pinta una plantilla que existe y lleva la barra común. Controladores y plantillas falsos en memoria, y el árbol de verdad.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\VerifyIntegrityTask;

CliActions::make('unit-tests:core/form-routes-render', function ($args) {

    echoTerminal("\e[33m[TEST:form-routes-render] Cada formulario de alta y de edición pinta la barra común\e[39m");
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
    $json = fn ($value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

    //El mundo falso: un controlador con sus métodos (archivo, líneas y cuántos pintados escriben) y las plantillas del disco.
    $controller = 'src/app/classes/Zz/Controllers/ZzController.php';
    $methods = [
        'Zz\ZzController:addForm' => ['file' => $controller, 'start' => 10, 'end' => 20, 'renders' => 3],
        'Zz\ZzController:editForm' => ['file' => $controller, 'start' => 30, 'end' => 40, 'renders' => 3],
        'Zz\ZzController:dynamicForm' => ['file' => $controller, 'start' => 50, 'end' => 60, 'renders' => 3],
        'Zz\ZzController:noRender' => ['file' => $controller, 'start' => 70, 'end' => 80, 'renders' => 0],
        'Zz\ZzController:oneRender' => ['file' => $controller, 'start' => 90, 'end' => 100, 'renders' => 1],
    ];
    $call = fn (int $line, string $template, bool $exists = true): array => ['archivo' => $controller, 'linea' => $line, 'resuelta' => $template, 'existe' => $exists];
    $header = 'src/app/view/panel/layout/header.php';
    $footer = 'src/app/view/panel/layout/footer.php';
    $piece = "<?php \$this->helpController->_render('panel/built-in/content/form-action-bar.php', []); ?>\n";
    $files = [
        $header => "<html>\n<?php \$this->render('panel/layout/topbar'); ?>\n",
        'src/app/view/panel/layout/topbar.php' => $piece,
        $footer => "</html>\n",
        'src/app/classes/Zz/Views/forms/add.php' => "<form>\n{$piece}</form>\n",
        'src/app/classes/Zz/Views/forms/modal.php' => "<?php \$this->helpController->_render('panel/built-in/content/form-modal.php', []); ?>\n",
        'src/app/classes/Zz/Views/forms/bare.php' => "<form><button type=\"submit\">x</button></form>\n",
        'src/app/classes/Zz/Views/forms/commented.php' => "<form>\n<?php //form-action-bar.php ?>\n<?php /* 'panel/built-in/content/form-modal.php' */ ?>\n</form>\n",
        'src/app/classes/Zz/Views/forms/edit.php' => "<form>\n<?php \$this->render('forms/_fields'); ?>\n</form>\n",
        'src/app/classes/Zz/Views/forms/_fields.php' => "<input name=\"a\">\n{$piece}",
        'src/app/classes/Zz/Views/forms/deep.php' => "<?php \$this->render('forms/deep2'); ?>\n",
        'src/app/classes/Zz/Views/forms/deep2.php' => "<?php \$this->render('forms/deep3'); ?>\n",
        'src/app/classes/Zz/Views/forms/deep3.php' => "<?php \$this->render('forms/deep4'); ?>\n",
        'src/app/classes/Zz/Views/forms/deep4.php' => $piece,
        'src/app/classes/Zz/Views/forms/header-only.php' => "<?php \$this->render('panel/layout/header'); ?>\n<form></form>\n",
        'src/app/classes/Zz/Views/forms/loop.php' => "<?php \$this->render('forms/loop'); ?>\n",
    ];
    $run = fn (array $routes, array $resolved): array => VerifyIntegrityTask::formRouteProblems($routes, $resolved, $methods, $files);
    $route = fn (string $controller): array => ['controller' => $controller];

    try {
        echoTerminal('[1] Lo que está bien no cae');
        $resolved = [$call(11, $header), $call(12, 'src/app/classes/Zz/Views/forms/add.php'), $call(13, $footer)];
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:addForm')], $resolved);
        $check($result['failures'] === [] && $result['checked'] === 1 && $result['unresolved'] === [], '1a la plantilla pinta form-action-bar.php directamente', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:addForm')], [$call(11, $header), $call(12, 'src/app/classes/Zz/Views/forms/modal.php'), $call(13, $footer)]);
        $check($result['failures'] === [] && $result['checked'] === 1, '1b o form-modal.php', $json($result));
        $result = $run(['zz-forms-edit' => $route('Zz\ZzController:editForm')], [$call(31, $header), $call(32, 'src/app/classes/Zz/Views/forms/edit.php'), $call(33, $footer)]);
        $check($result['failures'] === [] && $result['checked'] === 1, '1c o una plantilla que la incluye (forms/_fields, buscada en Views/ del módulo)', $json($result));
        $result = $run(['zz-forms-edit' => $route('Zz\ZzController:editForm')], [$call(32, 'src/app/classes/Zz/Views/forms/deep2.php')]);
        $check($result['failures'] === [] && $result['checked'] === 1, '1d a dos saltos todavía vale', $json($result));

        echoTerminal('');
        echoTerminal('[2] Lo que está mal cae, con su nombre');
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:addForm')], [$call(11, $header), $call(12, 'src/app/classes/Zz/Views/forms/bare.php'), $call(13, $footer)]);
        $check(count($result['failures']) === 1 && str_starts_with($result['failures'][0], 'zz-forms-add: ') && str_contains($result['failures'][0], 'ninguna lleva la barra común'), '2a DISCRIMINANTE: una plantilla con su propio submit y sin la pieza cae', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:addForm')], [$call(11, $header), $call(12, 'src/app/classes/Zz/Views/forms/commented.php'), $call(13, $footer)]);
        $check(count($result['failures']) === 1, '2b DISCRIMINANTE: la pieza nombrada en un comentario no cuenta', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:addForm')], [$call(11, $header), $call(12, 'src/app/classes/Zz/Views/forms/deep.php'), $call(13, $footer)]);
        $check(count($result['failures']) === 1, '2c DISCRIMINANTE: a tres saltos ya no se sigue', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:addForm')], [$call(11, $header), $call(12, 'src/app/classes/Zz/Views/forms/loop.php'), $call(13, $footer)]);
        $check(count($result['failures']) === 1, '2d una plantilla que se incluye a sí misma no cuelga y cae', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:oneRender')], [$call(91, 'src/app/classes/Zz/Views/forms/zz-no-existe.php', false)]);
        $check(count($result['failures']) === 1 && str_contains($result['failures'][0], 'que no existe'), '2e pinta una plantilla que no existe', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:noExiste')], []);
        $check(count($result['failures']) === 1 && str_contains($result['failures'][0], 'Zz\ZzController::noExiste() no existe'), '2f el método de la ruta no existe', $json($result));
        $result = $run(['zz-forms-add' => ['controller' => fn () => null], 'zz-forms-edit' => $route('sin-metodo')], []);
        $check(count($result['failures']) === 2 && str_contains($result['failures'][0], 'no apunta a un Clase:método'), '2g la ruta no apunta a un Clase:método (un cierre, una cadena sin «:»)', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:oneRender')], [$call(25, 'src/app/classes/Zz/Views/forms/add.php'), $call(91, 'src/app/classes/Zz/Views/forms/bare.php')]);
        $check(count($result['failures']) === 1, '2h DISCRIMINANTE: un pintado de otro método (fuera de sus líneas) no le cuenta', $json($result));

        $result = $run(['zz-forms-add' => $route('Zz\ZzController:oneRender')], [$call(91, $header)]);
        $check(count($result['failures']) === 1 && str_contains($result['failures'][0], 'solo el marco del panel'), '2i DISCRIMINANTE: el marco del panel no es el formulario aunque su barra lateral (topbar) lleve la pieza', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:oneRender')], [$call(91, 'src/app/classes/Zz/Views/forms/header-only.php')]);
        $check(count($result['failures']) === 1, '2j DISCRIMINANTE: una plantilla del módulo que solo incluye el marco tampoco', $json($result));

        echoTerminal('');
        echoTerminal('[3] Lo que no se resuelve se cuenta, no se falla');
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:noRender')], []);
        $check($result['failures'] === [] && $result['unresolved'] === ['zz-forms-add'] && $result['checked'] === 0, '3a sin ningún pintado con cadena literal: sin resolver, con su nombre', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:dynamicForm')], [$call(51, $header), $call(53, $footer)]);
        $check($result['failures'] === [] && $result['unresolved'] === ['zz-forms-add'], '3b con un pintado dinámico de más (3 escritos, 2 resueltos) y sin la pieza: sin resolver, no fallo', $json($result));
        $result = $run(['zz-forms-add' => $route('Zz\ZzController:dynamicForm')], [$call(51, $header), $call(52, 'src/app/classes/Zz/Views/forms/bare.php'), $call(53, $footer)]);
        $check(count($result['failures']) === 1 && $result['unresolved'] === [], '3c DISCRIMINANTE: el mismo método con sus tres pintados resueltos y ninguno con la pieza cae', $json($result));

        echoTerminal('');
        echoTerminal('[4] El árbol de verdad');
        $fallos = (new \ReflectionMethod(VerifyIntegrityTask::class, 'checkFormRoutesRender'))->invoke(null);
        $check($fallos === [], '4a toda ruta -forms-add|-forms-edit registrada pinta la barra común o no se puede resolver', implode(' · ', $fallos));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('verify-integrity 85: cada ruta -forms-add y -forms-edit registrada tiene un Clase:método que existe, pinta una plantilla que existe y esa plantilla lleva form-action-bar.php o form-modal.php (directa o por una que incluya); lo que pinta con cadena compuesta se cuenta sin resolver.')->setEffects([CliActions::EFFECT_NONE])->register();
