<?php

/**
 * @pcsphp-config framework
 * Qué conviene editar aquí: nada: son las tareas programadas del framework. Las tuyas van en config/extensions/cronjobs.php.
 */

use PiecesPHP\Core\Backups\BackupPolicy;
use PiecesPHP\Core\Backups\BackupRotation;
use PiecesPHP\Terminal\CronJobTask;
use Terminal\Tasks\DbBackupTask;

/**
 * @var array<int, CronJobTask>
 */
$cronjobs = [];

//Respaldar base de datos
$cronjobs[] = CronJobTask::make('Respaldar base de datos', function () {

    \PiecesPHP\Core\BaseModel::destroyDb(
        \PiecesPHP\Core\Config::app_db('default')['db'],
        \PiecesPHP\Core\Config::app_db('default')['host']
    );
    \PiecesPHP\Core\BaseModel::restoreInstancesDb(
        \PiecesPHP\Core\Config::app_db('default')['db'],
        \PiecesPHP\Core\Config::app_db('default')['host']
    );

    $controller = new DbBackupTask();
    $success = false;
    $message = 'Proceso completado correctamente.';
    try {
        $success = $controller->main(null, null, [], true);
    } catch (\Throwable $th) {
        $message = $th->getMessage();
    }

    //La conservación SOLO tras un respaldo correcto, y en la misma pasada. Decide BackupRotation,
    //que es donde la prueba puede comprobar que un fallo no borra nada. ADR 0038 §3.
    $rotation = BackupRotation::afterBackup(
        $success,
        DbBackupTask::lastWrittenFile(),
        BackupPolicy::dumpsDirectory(),
        BackupPolicy::current()
    );

    //El libro de tareas solo guarda `message`: las vistas omitidas van ahí o no quedan en ningún registro.
    $skippedViews = $success ? DbBackupTask::lastSkippedViews() : [];
    $response = [
        'success' => $success,
        'message' => $success ? $rotation['message'] . ($skippedViews !== [] ? ' ' . strReplaceTemplate(__(\PiecesPHP\SystemStatus\SystemStatusLang::LANG_GROUP, 'Vistas rotas omitidas: ${views}.'), ['${views}' => implode(', ', $skippedViews)]) : '') : $message,
        'extra_data' => $rotation,
    ];

    return $response;
})->when(fn () => BackupPolicy::isDue());

//Rellenar los slugs que falten tras una importación o un alta directa en base
$cronjobs[] = CronJobTask::make('Rellenar slugs pendientes', function () {

    $summary = \Terminal\Jobs\PreferSlugsFiller::run();

    return [
        'success' => true,
        'message' => strReplaceTemplate(__(\PiecesPHP\SystemStatus\SystemStatusLang::LANG_GROUP, 'Rellenados ${filled} slug(s) en ${tables} tabla(s).'), ['${filled}' => (string) $summary['filled'], '${tables}' => (string) $summary['tables']]),
        'extra_data' => $summary['detail'],
    ];
})->dailyAt("00:10");

//Las carpetas de publicaciones cuya visibilidad cambió con la fecha (startDate o endDate): cada hora, al minuto 5. Con el módulo apagado, no.
if (\Publications\PublicationsRoutes::ENABLE) {
    $cronjobs[] = CronJobTask::make('Sincronizar visibilidad de publicaciones', function () {

        $summary = \Publications\Controllers\PublicationsController::syncAllUploadsVisibility();

        return [
            'success' => $summary['failed'] === 0,
            'message' => strReplaceTemplate(__(\PiecesPHP\SystemStatus\SystemStatusLang::LANG_GROUP, 'Revisadas ${publications} publicación(es) activas: ${renamed} archivo(s) renombrados, ${conflicts} conflicto(s), ${failed} fallo(s).'), [
                '${publications}' => (string) $summary['publications'],
                '${renamed}' => (string) $summary['renamed'],
                '${conflicts}' => (string) $summary['conflicts'],
                '${failed}' => (string) $summary['failed'],
            ]),
            'extra_data' => $summary,
        ];
    })->onMinute(5);
}

//Drenar la cola en cada pasada del ejecutor, por el mismo camino que la tarea process-queue.
$cronjobs[] = CronJobTask::make('Procesar la cola', function () {

    $result = \Terminal\Tasks\ProcessQueueTask::processPending();
    $noTurn = $result['reason'] === \Terminal\Tasks\ProcessQueueTask::ABORTED_NO_TURN;
    $aborted = $noTurn
        ? __(\PiecesPHP\SystemStatus\SystemStatusLang::LANG_GROUP, 'No se pudo tomar turno en la cola: el usuario con el que corre esta tarea no puede escribir en la carpeta de turnos (tmp/process_queue_locks). No procesó nada.')
        : __(\PiecesPHP\SystemStatus\SystemStatusLang::LANG_GROUP, 'Otra ejecución tenía la cola: esta pasada no procesó nada.');

    return [
        'success' => !$result['aborted'],
        'message' => $result['aborted'] ? $aborted : strReplaceTemplate(__(\PiecesPHP\SystemStatus\SystemStatusLang::LANG_GROUP, 'Procesadas ${processed} tarea(s) de la cola.'), ['${processed}' => (string) $result['processed']]),
        'extra_data' => $result['messages'],
        CronJobTask::RESULT_NO_PERMISSION => $noTurn,
    ];
})->when(fn () => true);

//Lo viejo de los registros (G8, G10): suaves de más de 30 días, trazas de más de 90 y la cola terminada o fallida.
$cronjobs[] = CronJobTask::make('Purgar registros viejos', function () {

    $errors = \PiecesPHP\Core\CustomErrorsHandlers\GenericHandler::pruneStorage();
    $queue = \Terminal\Mappers\QueueJobMapper::purge();

    return [
        'success' => true,
        'message' => strReplaceTemplate(__(\PiecesPHP\SystemStatus\SystemStatusLang::LANG_GROUP, 'Borrados ${soft} contador(es) de suaves, ${traces} traza(s), ${completed} trabajo(s) terminado(s) y ${failed} fallido(s) de la cola.'), [
            '${soft}' => (string) $errors['soft'],
            '${traces}' => (string) $errors['traces'],
            '${completed}' => (string) $queue['completed'],
            '${failed}' => (string) $queue['failed'],
        ]),
        'extra_data' => ['errors' => $errors, 'queue' => $queue],
    ];
})->dailyAt("03:30");

//Asignación global
CronJobTask::addCronJobs($cronjobs);
