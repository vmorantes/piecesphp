<?php

//H709 b: TasksManager::task() recibe el evento de Composer como object, porque su clase solo existe dentro de Composer.
//Solo se prueba la lectura de argumentos y una tarea inexistente con COMPOSER_DEV_MODE=0: lo demás llama a composer.
//@areas nucleo

use PiecesPHP\ComposerTasks\TasksManager;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/composer-tasks-manager', function ($args) {

    echoTerminal("\e[33m[TEST:ComposerTasksManager] la tarea de Composer lee sus argumentos sin depender de la clase del evento\e[39m");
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

    //Imita a Composer\Script\Event: lo único que la tarea usa de él es getArguments().
    $eventWith = function (array $arguments): object {
        return new class($arguments) {
            /** @param string[] $arguments */
            public function __construct(private array $arguments)
            {}
            /** @return string[] */
            public function getArguments(): array
            {
                return $this->arguments;
            }
        };
    };

    $previousDevMode = getenv('COMPOSER_DEV_MODE');

    try {
        echoTerminal('[1] La firma no nombra la clase de Composer');
        $parameter = (new \ReflectionMethod(TasksManager::class, 'task'))->getParameters()[0] ?? null;
        $type = $parameter !== null ? (string) $parameter->getType() : '';
        $check($type === 'object', '1a task() tipa su parámetro como object', $type);
        $source = (string) @file_get_contents(basepath('../tasks/TasksManager.php'));
        $check($source !== '' && !str_contains($source, 'Composer\\Script\\Event'), '1b TasksManager.php no nombra Composer\\Script\\Event', $source === '' ? 'no se pudo leer' : '');
        echoTerminal(' ');

        echoTerminal('[2] Con getArguments(): «nombre=valor», y task de «a-b-c» a «aBC»');
        $params = TasksManager::params($eventWith(['task=langs-to-excels', 'x=1', 'suelto', 'a=b=c']));
        $check($params === ['task' => 'langsToExcels', 'x' => '1'], '2a task en camelCase, x=1 se guarda, lo que no es «nombre=valor» se descarta', json_encode($params) ?: '');
        $params = TasksManager::params($eventWith(['task=UNO-b-Dos']));
        $check($params === ['task' => 'unoBDos'], '2b la primera palabra en minúscula, un segmento de una letra en mayúscula', json_encode($params) ?: '');
        echoTerminal(' ');

        echoTerminal('[3] Sin getArguments(): sin argumentos y sin error');
        $check(TasksManager::params(new \stdClass()) === [], '3a un objeto sin getArguments() da un array vacío');
        echoTerminal(' ');

        echoTerminal('[4] task() entero, sin modo desarrollo y con tareas que no hacen nada fuera');
        if (!putenv('COMPOSER_DEV_MODE=0')) {
            throw new \RuntimeException('no se pudo cambiar COMPOSER_DEV_MODE');
        }
        ob_start();
        TasksManager::task($eventWith(['task=zz-no-existe']));
        $output = (string) ob_get_clean();
        $check(str_contains($output, 'La tarea zzNoExiste no existe') && str_contains($output, 'Sin modo desarrollo'), '4a una tarea inexistente se anuncia con su nombre convertido', $output);
        ob_start();
        TasksManager::task(new \stdClass());
        $output = (string) ob_get_clean();
        $check(!str_contains($output, 'La tarea') && str_contains($output, 'Sin modo desarrollo'), '4b un evento sin getArguments() no ejecuta ninguna tarea', $output);
        echoTerminal(' ');

        //H716 B5: params() y task() son públicos, y method_exists() los daba por tareas (TypeError); php-binary, interno.
        echoTerminal('[5] La maquinaria no es una tarea: params, task y los métodos internos se rechazan');
        foreach (['a' => ['params', 'params'], 'b' => ['task', 'task'], 'c' => ['php-binary', 'phpBinary']] as $letra => [$argumento, $convertido]) {
            $output = '';
            $error = '';
            ob_start();
            try {
                TasksManager::task($eventWith(["task={$argumento}"]));
            } catch (\Throwable $e) {
                $error = get_class($e) . ': ' . $e->getMessage();
            } finally {
                $output = (string) ob_get_clean();
            }
            $check($error === '' && str_contains($output, "La tarea {$convertido} no existe"), "5{$letra} task={$argumento} se anuncia como inexistente, sin ejecutarse", $error !== '' ? $error : $output);
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        if (!putenv($previousDevMode === false ? 'COMPOSER_DEV_MODE' : 'COMPOSER_DEV_MODE=' . $previousDevMode)) {
            throw new \RuntimeException('no se pudo cambiar COMPOSER_DEV_MODE');
        }
        $check(getenv('COMPOSER_DEV_MODE') === $previousDevMode, 'z1 COMPOSER_DEV_MODE vuelve a su valor anterior');
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La tarea de Composer (tasks/TasksManager.php): lee los argumentos del evento sin nombrar su clase, y un evento sin getArguments() no ejecuta nada.')->setEffects([CliActions::EFFECT_NONE])->register();
