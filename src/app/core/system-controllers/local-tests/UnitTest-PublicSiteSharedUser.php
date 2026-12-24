<?php

//El usuario compartido de la petición queda intacto tras la zona pública (H794), y el fallo de un lector se registra con su
//recurso y, en local, se relanza. No escribe en la base; lo que deja en el registro de errores lo poda bin/con-marca.
//@areas nucleo

use App\Controller\PublicAreaController;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\BuiltIn\Banner\Controllers\BuiltInBannerPublicController;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\Terminal\CliActions;
use Publications\Controllers\PublicationsPublicController;
use Publications\PublicationsRoutes;

CliActions::make('unit-tests:public-site/shared-user', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteSharedUser] El usuario compartido y el fallo de un lector\e[39m");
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

    $previousUser = get_config('current_user');
    $previousStored = get_config('pcsphp_current_user_stored');
    $previousTerminal = $_SERVER['PCSPHP_TERMINAL_DATA'] ?? null;
    $previousResources = ResourceRegistry::swapForTesting(null);
    $logFile = rtrim((string) (defined('LOG_ERRORS_PATH') ? LOG_ERRORS_PATH : basepath('app/logs')), '/') . '/' . GenericHandler::FILE_ENTRIES;
    $logLines = function () use ($logFile): array {
        clearstatcache(true, $logFile);
        return is_file($logFile) ? (file($logFile, \FILE_IGNORE_NEW_LINES) ?: []) : [];
    };

    try {
        echoTerminal('[1/2] La zona pública con sesión: la vista recibe una copia');
        set_config('current_user', (object) ['id' => 1]);
        set_config('pcsphp_current_user_stored', null);
        $shared = getLoggedFrameworkUser(true)?->userStdClass;
        if ($check($shared instanceof \stdClass && (int) ($shared->id ?? 0) === 1, 'u0 PRE: con el id 1 hay usuario y su objeto compartido lleva el id') && $shared instanceof \stdClass) {
            $before = array_keys(get_object_vars($shared));
            $controller = new PublicAreaController();
            $variables = (new \ReflectionProperty($controller, 'global_variables'))->getValue($controller);
            $viewUser = is_array($variables) ? ($variables['user'] ?? null) : null;
            $after = array_keys(get_object_vars($shared));
            $check(isset($shared->id) && (int) $shared->id === 1 && $after === $before, 'u1 DISCRIMINANTE: tras PublicAreaController el objeto compartido sigue entero (id, password, meta…): nada se borra ni se añade', (string) json_encode(array_values(array_diff($before, $after))));
            $check($viewUser instanceof \stdClass && $viewUser !== $shared && !property_exists($viewUser, 'id') && !property_exists($viewUser, 'password') && !property_exists($viewUser, 'meta') && property_exists($viewUser, 'hasAvatar'), 'u2 la vista recibe una copia sin id, contraseña ni meta, y con el avatar (ADR 0061 §10)');
            if (PublicationsRoutes::ENABLE) {
                //La cadena de H794: después, en la misma petición, Publications lee el id del mismo objeto.
                $chain = null;
                try {
                    new PublicationsPublicController();
                } catch (\Throwable $e) {
                    $chain = get_class($e) . ': ' . $e->getMessage();
                }
                $check($chain === null, 'u3 la cadena que falló en un proyecto: PublicationsPublicController, tras la zona pública y con sesión, no cae por el id que faltaba', (string) $chain);
            } else {
                echoTerminal("   \e[33m[OMITIDA]\e[39m u3: Publicaciones está apagado (PublicationsRoutes::ENABLE).");
            }
            //Los demás que dan el usuario a su vista: cada uno, con una copia; el compartido, entero.
            $others = ['u4 BuiltInBannerPublicController' => fn () => new BuiltInBannerPublicController(), 'u5 AdminPanelController' => fn () => new AdminPanelController()];
            if (PublicationsRoutes::ENABLE) {
                $others['u6 PublicationsPublicController'] = fn () => new PublicationsPublicController();
            }
            foreach ($others as $label => $make) {
                //Cada uno, con el usuario recién cargado: lo que hiciera el anterior no se le atribuye.
                $shared = getLoggedFrameworkUser(true)?->userStdClass;
                if (!$shared instanceof \stdClass) {
                    $check(false, "{$label} PRE: el usuario se recarga");
                    continue;
                }
                $reference = array_keys(get_object_vars($shared));
                $other = $make();
                $otherVariables = (new \ReflectionProperty($other, 'global_variables'))->getValue($other);
                $otherUser = is_array($otherVariables) ? ($otherVariables['user'] ?? null) : null;
                $check(array_keys(get_object_vars($shared)) === $reference && isset($shared->password) && $otherUser instanceof \stdClass && $otherUser !== $shared && !property_exists($otherUser, 'password') && !property_exists($otherUser, 'meta'), "{$label} DISCRIMINANTE: da a su vista una copia sin contraseña ni meta, y el compartido queda entero", (string) json_encode(array_values(array_diff($reference, array_keys(get_object_vars($shared))))));
            }
        }
        echoTerminal(' ');

        echoTerminal('[2/2] Un lector que lanza: registrado con su recurso; en local, relanzado');
        $fields = ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'ZZ']];
        $broken = new ResourceContract('zz-lector-roto', $fields, function (): array {
            throw new \RuntimeException('zz-fallo-del-lector');
        }, [], function (): array {
            throw new \RuntimeException('zz-fallo-del-paginador');
        });
        $context = new MarkContext('zz-sitio', 'zz-pagina');
        $_SERVER['PCSPHP_TERMINAL_DATA'] = array_merge(is_array($previousTerminal) ? $previousTerminal : [], ['isTerminal' => true, 'local' => true]);
        $thrown = [];
        foreach (['rows' => fn () => $broken->rows(3, $context), 'page' => fn () => $broken->page(0, 3, '', $context)] as $method => $call) {
            try {
                $call();
                $thrown[$method] = null;
            } catch (\RuntimeException $e) {
                $thrown[$method] = $e->getMessage() . ' <- ' . ($e->getPrevious()?->getMessage() ?? '');
            }
        }
        $check(str_contains((string) $thrown['rows'], '«zz-lector-roto»') && str_contains((string) $thrown['rows'], 'zz-fallo-del-lector') && str_contains((string) $thrown['page'], 'zz-fallo-del-paginador'), 'r1 DISCRIMINANTE: en local, rows() y page() relanzan, con el recurso nombrado y la causa', (string) json_encode($thrown, JSON_UNESCAPED_UNICODE));
        $_SERVER['PCSPHP_TERMINAL_DATA'] = array_merge(is_array($previousTerminal) ? $previousTerminal : [], ['isTerminal' => true, 'local' => false]);
        $linesBefore = count($logLines());
        $rows = $broken->rows(3, $context);
        $page = $broken->page(0, 3, '', $context);
        $written = array_slice($logLines(), $linesBefore);
        $named = array_filter($written, fn (string $line): bool => str_contains($line, 'zz-lector-roto'));
        $check($rows === [] && $page === ['rows' => [], 'isFinal' => true], 'r2 fuera de local la lista sale vacía, como antes (la página no cae)');
        $check(count($named) === 2, 'r3 y los dos fallos quedan en el registro de errores, con el recurso nombrado', count($written) . ' línea(s) nuevas, ' . count($named) . ' con el recurso');
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        if ($previousTerminal === null) {
            unset($_SERVER['PCSPHP_TERMINAL_DATA']);
        } else {
            $_SERVER['PCSPHP_TERMINAL_DATA'] = $previousTerminal;
        }
        ResourceRegistry::swapForTesting($previousResources);
        set_config('current_user', $previousUser);
        set_config('pcsphp_current_user_stored', $previousStored);
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El usuario compartido de la petición: la zona pública da a su vista una copia sin id y no borra nada del objeto; y el fallo de un lector del sitio por marcas se registra con su recurso y, en local, se relanza.')->setEffects([CliActions::EFFECT_NONE])->register();
