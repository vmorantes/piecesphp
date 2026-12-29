<?php

//QueueTask::dispatch() devuelve el id de la tarea encolada (database 5.2.0: save() deja el id). Escribe una tarea zz
//en la cola local y la borra al final. Y el manejador de prueba del framework solo funciona en local.
//@areas nucleo

use PiecesPHP\Core\AppEnvironment;
use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\EventIndex;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Routing\RequestRouteFactory;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\TestQueueRequest;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\Terminal\QueueHandlerResponse;
use PiecesPHP\Terminal\QueueTask;
use Terminal\Mappers\QueueJobMapper;

CliActions::make('unit-tests:core/queue-dispatch', function ($args) {

    echoTerminal("\e[33m[TEST:QueueDispatch] dispatch() devuelve el id de la tarea encolada\e[39m");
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

    $name = 'zz-prueba-queue-dispatch-' . bin2hex(random_bytes(4));
    $database = (new BaseModel())->getDatabase();
    $table = QueueJobMapper::TABLE;

    try {
        $id = QueueTask::dispatch($name, ['zz' => true], 1);
        $check(is_int($id) && $id > 0, 'a1 dispatch() devuelve un id entero', var_export($id, true));

        $statement = $database->prepare("SELECT id, name, status FROM `{$table}` WHERE name = ?");
        $statement->execute([$name]);
        $rows = $statement->fetchAll(\PDO::FETCH_OBJ);
        $check(count($rows) === 1 && (int) $rows[0]->id === $id, 'a2 es el id de la fila encolada, y hay una sola', (string) json_encode($rows));
        $check(count($rows) === 1 && $rows[0]->status === QueueJobMapper::STATUS_PENDING, 'a3 la tarea queda pendiente');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        $statement = $database->prepare("DELETE FROM `{$table}` WHERE name = ?");
        $statement->execute([$name]);
        $statement = $database->prepare("SELECT COUNT(*) FROM `{$table}` WHERE name = ?");
        $statement->execute([$name]);
        $check((int) $statement->fetchColumn() === 0, 'z1 la tarea de prueba se borró');
    }

    echoTerminal('');
    echoTerminal("\e[36m[b] El manejador de prueba del framework, solo en local (no se ejecuta)\e[39m");
    $previousTerminal = $_SERVER['PCSPHP_TERMINAL_DATA'] ?? null;
    $previousHandlers = get_config('SystemQueues');
    $foreign = 'zz-prueba-manejador-ajeno';
    $restore = function () use ($previousTerminal, $previousHandlers): void {
        if ($previousTerminal === null) {
            unset($_SERVER['PCSPHP_TERMINAL_DATA']);
        } else {
            $_SERVER['PCSPHP_TERMINAL_DATA'] = $previousTerminal;
        }
        set_config('SystemQueues', $previousHandlers);
    };
    //Incluye el archivo de extensiones en su propio ámbito, con el entorno pedido y solo el manejador ajeno registrado.
    $namesWith = function (bool $local) use ($previousTerminal, $foreign): array {
        $_SERVER['PCSPHP_TERMINAL_DATA'] = array_merge(is_array($previousTerminal) ? $previousTerminal : [], ['isTerminal' => true, 'local' => $local]);
        set_config('SystemQueues', []);
        QueueTask::addQueueHandler(QueueTask::make($foreign, fn($data): QueueHandlerResponse => QueueHandlerResponse::success('zz')));
        (static function (): void {
            include basepath('app/core/extensions/queues.php');
        })();
        return array_map('strval', array_keys(QueueTask::getQueueHandlers()));
    };
    try {
        $inLocal = $namesWith(true);
        $check(in_array(TestQueueRequest::QUEUE_NAME, $inLocal, true), 'b1 en local, el manejador de prueba queda registrado', (string) json_encode($inLocal));
        $outOfLocal = $namesWith(false);
        $check(!in_array(TestQueueRequest::QUEUE_NAME, $outOfLocal, true), 'b2 DISCRIMINANTE: fuera de local, no queda registrado', (string) json_encode($outOfLocal));
        $check(in_array($foreign, $inLocal, true) && in_array($foreign, $outOfLocal, true), 'b3 un manejador ajeno registrado antes sigue en los dos casos', (string) json_encode([$inLocal, $outOfLocal]));

        //Antes de leer el mapa, que se guarda en memoria: no debe construirse con el entorno cambiado.
        $restore();
        $live = EventIndex::live();
        $live['queues'] = array_values(array_diff(array_map('strval', is_array($previousHandlers) ? array_keys($previousHandlers) : []), [TestQueueRequest::QUEUE_NAME]));
        $result = EventIndex::failures(Atlas::events(), $live);
        $naming = fn(array $lines): array => array_values(array_filter($lines, fn(string $line): bool => str_contains($line, TestQueueRequest::QUEUE_NAME)));
        $check($naming($result['failures']) === [] && count($naming($result['info'])) === 1, 'b4 DISCRIMINANTE: sin registrar, verify-integrity lo da por INFO y no por fallo', (string) json_encode([$naming($result['failures']), $naming($result['info'])], \JSON_UNESCAPED_UNICODE));
    } catch (\Throwable $e) {
        $check(false, 'los casos del manejador de prueba corren enteros', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        $restore();
    }

    echoTerminal('');
    echoTerminal("\e[36m[c] El manejador no hace nada si environment.php no dice local, aunque se registre\e[39m");
    $production = append_to_path_system(sys_get_temp_dir(), 'zz-prueba-entorno-cola-' . bin2hex(random_bytes(4)) . '.php');
    $previousFiles = $_FILES;
    $uploads = append_to_path_system(get_config('upload_dir'), 'testing-queue-request');
    $folders = function () use ($uploads): array {
        clearstatcache();
        return is_dir($uploads) ? array_values(array_diff(scandir($uploads) ?: [], ['.', '..'])) : ['(no existe)'];
    };
    try {
        $check(file_put_contents($production, "<?php\nreturn 'production';\n") !== false, 'c0 banco: un entorno de producción de prueba');
        $before = $folders();
        $_FILES = [];
        $_SERVER['PCSPHP_TERMINAL_DATA'] = array_merge(is_array($previousTerminal) ? $previousTerminal : [], ['isTerminal' => true, 'local' => true]);
        AppEnvironment::useForTesting($production);
        $answer = (new TestQueueRequest())->process(RequestRouteFactory::createFromGlobals(), new ResponseRoute(), [])->getRawJsonDataInserted();
        $check(is_local() && ($answer['success'] ?? null) === false && ($answer['retry'] ?? null) === false && ($answer['message'] ?? null) === __(\PiecesPHP\SystemStatus\SystemStatusLang::LANG_GROUP, 'La cola de prueba solo funciona en local.'), 'c1 DISCRIMINANTE: con environment.php en producción contesta el fallo de la barrera, aunque is_local() diga que sí', (string) json_encode($answer, \JSON_UNESCAPED_UNICODE));
        $check($folders() === $before, 'c2 y no crea ninguna carpeta en las subidas', (string) json_encode([$before, $folders()]));
    } catch (\Throwable $e) {
        $check(false, 'los casos de la barrera corren enteros', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        AppEnvironment::useForTesting(null);
        $restore();
        $_FILES = $previousFiles;
        if (is_file($production)) {
            //RETORNO-IGNORADO: es un temporal propio en /tmp; si no se borra, no cambia nada.
            unlink($production);
        }
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('QueueTask::dispatch() devuelve el id de la tarea encolada (database 5.2.0), y el manejador de prueba solo funciona en local.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
