<?php

/**
 * @pcsphp-config framework
 * Qué conviene editar aquí: nada: es el manejador de prueba del framework. Los tuyos van en config/extensions/queues.php.
 */

use PiecesPHP\Core\Http\FreezeRequest;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\Routing\Slim3Compatibility\Http\StatusCode;
use PiecesPHP\Core\TestQueueRequest;
use PiecesPHP\Terminal\QueueHandlerResponse;
use PiecesPHP\Terminal\QueueTask;

/**
 * @var array<int, QueueTask>
 */
$queueHandlers = [];

//Es de prueba: no lo saques de esta condición; en producción no debe ejecutarse. Un return temprano haría fallar verify-integrity en un servidor.
if (is_local()) {
    // Manejador de prueba robusto
    $queueHandlers[] = QueueTask::make(TestQueueRequest::QUEUE_NAME, function ($data) {

        $freezeRequest = FreezeRequest::fromArray($data);
        $request = $freezeRequest->inject();
        $response = new ResponseRoute(StatusCode::HTTP_OK);
        $controller = new TestQueueRequest();
        $response = $controller->process($request, $response, $freezeRequest->getCustomData());
        $responseJSON = $response->getRawJsonDataInserted();
        //Devuelve QueueHandlerResponse::success(), ::fail() o ::wait().
        $queueResult = $responseJSON['success'] ?? false
            ? QueueHandlerResponse::success($responseJSON['message'] ?? 'Tarea completada')
            : (
            $responseJSON['retry'] ?? false
                ? QueueHandlerResponse::wait($responseJSON['message'] ?? 'Tarea pospuesta')
                : QueueHandlerResponse::fail($responseJSON['message'] ?? 'Tarea fallida')
        );
        if ($responseJSON['success'] ?? false) {
            $freezeRequest->cleanupFiles();
        }
        return $queueResult;
    });
}

// Registrar los manejadores en la configuración global
QueueTask::addQueueHandlers($queueHandlers);
