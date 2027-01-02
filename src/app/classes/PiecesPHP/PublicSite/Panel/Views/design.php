<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");

/**
 * @var string $langGroup
 * @var string $title
 * @var string $description
 * @var bool $hasSite Si hay un sitio público activo
 * @var string|null $inboxProblem Por qué el panel no puede dejar nada en la carpeta
 * @var string|null $stateProblem Por qué el panel no puede leer el historial
 * @var string[] $taskNotes Lo que avisó la última pasada
 * @var string|null $sftpDirectory La carpeta del diseñador, si la hay y la última pasada la dio por buena
 * @var string|null $sftpProblem Por qué no se recoge nada de ella
 * @var bool $isSftpServed Si cae dentro de lo que sirve la web
 * @var string $tooBigText
 * @var string $maxUploadText En MB
 * @var bool $isServerLimit Si ese máximo lo pone PHP, y por SFTP cabe más
 * @var int $maxUploadBytes
 * @var array{pending:array<int,array{name:string,detail:string}>,stale:bool,scheduleLine:string,latest:string} $state
 * @var array<int,array{id:string,date:string,facts:string[],result:string,isInitial:bool,isInstalled:bool,changes:array<string,array{paths:string[],count:int}>,problems:array<int,array{where:string,message:string,fix:string}>,moreProblems:int,restorable:bool,downloadURL:string}> $history
 * @var string $uploadURL
 * @var string $restoreURL
 * @var string $statusURL
 * @var string $viewURL La de esta pantalla: con <base>, un enlace vacío lleva a la portada
 * @var string $tokenField
 * @var string $token
 * @var \PiecesPHP\AdminPanel\Controllers\HelperController $helpController El que pinta las piezas del panel.
 */
use PiecesPHP\Core\Utilities\Helpers\StatusLabel;
use PiecesPHP\PublicSite\Panel\Controllers\SiteDesignController;
use Terminal\InstallationCommands;

$canPublish = $hasSite && $inboxProblem === null;
//Todo lo del historial viene de un zip o de quien lo subió: se escapa siempre.
$results = [
    //Con su grupo por nombre: por la variable, el censo de cadenas daría por usadas las de otros módulos.
    'published' => StatusLabel::html(__(SiteDesignController::LANG_GROUP, 'Publicado'), StatusLabel::POSITIVE),
    'rejected' => StatusLabel::html(__(SiteDesignController::LANG_GROUP, 'Rechazado'), StatusLabel::NEGATIVE),
    'unchanged' => StatusLabel::neutral(__($langGroup, 'Sin cambios')),
];
$changeTitles = [
    'added' => __($langGroup, 'Añadido'),
    'changed' => __($langGroup, 'Cambiado'),
    'removed' => __($langGroup, 'Quitado'),
];
$isPublishedHere = array_filter($history, fn (array $entry): bool => $entry['result'] === 'published' && !$entry['isInitial']) !== [];
//Se descarga el diseño que hay puesto, no el último del historial: pueden ser distintos.
$installed = array_values(array_filter($history, fn (array $entry): bool => $entry['isInstalled']))[0] ?? null;
?>
<section class="module-view-container site-design-view" data-site-design data-status-url="<?= escape_html($statusURL); ?>" data-restore-url="<?= escape_html($restoreURL); ?>" data-token-field="<?= escape_html($tokenField); ?>" data-token="<?= escape_html($token); ?>" data-max-bytes="<?= (int) $maxUploadBytes; ?>" data-too-big="<?= escape_html($tooBigText); ?>" data-state="<?= escape_html((string) json_encode($state, \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE)); ?>">

    <?php
        $helpController->_render('panel/built-in/content/page-header.php', [
            'title' => $title,
            'description' => $description,
        ]);
    ?>

    <?php if (!$hasSite): ?>
    <div class="ui warning message" data-site-design-no-site>
        <div class="header"><?= escape_html(__($langGroup, 'Aún no hay un sitio público activo')); ?></div>
        <p><?= escape_html(__($langGroup, 'Desde aquí se cambia un sitio que ya existe. La primera vez se importa en la terminal y se pone su nombre en la configuración:')); ?></p>
        <ul class="list">
            <li><code><?= escape_html(InstallationCommands::action('public-site-import')); ?></code></li>
            <li><code>$config['public_site']</code> · <code>app/config/config.php</code></li>
        </ul>
    </div>
    <?php endif; ?>

    <?php if ($inboxProblem !== null): ?>
    <div class="ui negative message" data-site-design-inbox-problem>
        <div class="header"><?= escape_html(__($langGroup, 'El panel no puede recibir diseños')); ?></div>
        <p><span class="ui breaking text"><?= escape_html($inboxProblem); ?></span></p>
    </div>
    <?php endif; ?>

    <?php if ($isSftpServed || $sftpProblem !== null): ?>
    <div class="ui negative message" data-site-design-sftp-problem>
        <div class="header"><?= escape_html(__($langGroup, 'La carpeta del diseñador no vale')); ?></div>
        <p><span class="ui breaking text"><?= escape_html($isSftpServed ? __($langGroup, 'Está dentro de lo que publica la web: quien suba archivos ahí podría ejecutar código en el servidor. Quita su acceso y pon una carpeta de fuera.') : (string) $sftpProblem); ?></span></p>
    </div>
    <?php endif; ?>

    <div class="ui negative message" data-site-design-stale<?= $state['stale'] ? '' : ' hidden'; ?>>
        <div class="header"><?= escape_html(__($langGroup, 'La tarea del servidor no está corriendo')); ?></div>
        <p><?= escape_html(__($langGroup, 'No ha pasado en los últimos 5 minutos. Añade esta línea al programador de tareas del servidor, con el usuario dueño de los archivos del sitio:')); ?></p>
        <pre class="ui code segment"><code data-site-design-line><?= escape_html($state['scheduleLine']); ?></code></pre>
        <button type="button" class="ui basic labeled icon button" data-site-design-copy data-copied="<?= escape_html(__($langGroup, 'Línea copiada')); ?>"><i class="copy icon" aria-hidden="true"></i><?= escape_html(__($langGroup, 'Copiar la línea')); ?></button>
        <p><?= escape_html(__($langGroup, 'Si la línea ya está puesta, esta orden dice por qué no publica:')); ?> <code><?= escape_html(InstallationCommands::action(SiteDesignController::TASK . ' check=yes')); ?></code></p>
    </div>

    <?php if ($taskNotes !== []): ?>
    <div class="ui warning message" data-site-design-notes>
        <div class="header"><?= escape_html(__($langGroup, 'Lo que avisó la tarea en su última pasada')); ?></div>
        <ul class="list">
            <?php foreach ($taskNotes as $note): ?>
            <li><span class="ui breaking text"><?= escape_html($note); ?></span></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <?php if ($isPublishedHere): ?>
    <div class="ui info message" data-site-design-reminder>
        <div class="ui stackable relaxed flex">
            <p class="fluid"><?= escape_html($installed !== null ? __($langGroup, 'Lleva lo publicado al repositorio del proyecto: el próximo despliegue pondrá el diseño que haya allí.') : __($langGroup, 'El sitio que hay puesto no es ninguna versión de este historial: llegó por un despliegue o una importación. Comprueba que el repositorio del proyecto tiene el diseño que quieres: el próximo despliegue pondrá el que haya allí.')); ?></p>
            <?php if ($installed !== null && $installed['downloadURL'] !== ''): ?>
            <a class="ui basic labeled icon button" href="<?= escape_html($installed['downloadURL']); ?>"><i class="download icon" aria-hidden="true"></i><?= escape_html(__($langGroup, 'Descargar')); ?></a>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($canPublish): ?>
    <form method="POST" action="<?= escape_html($uploadURL); ?>" enctype="multipart/form-data" class="ui form initial segment" data-content-form data-site-design-form>
        <?php
            $helpController->_render('panel/built-in/content/section-header.php', [
                'title' => __($langGroup, 'Publicar un diseño'),
                'description' => __($langGroup, 'Sube el zip que entrega el diseñador.'),
            ]);
        ?>
        <input type="hidden" name="<?= escape_html($tokenField); ?>" value="<?= escape_html($token); ?>">
        <div class="required field" data-site-design-file>
            <label><?= escape_html(__($langGroup, 'Archivo zip')); ?></label>
            <?php
                simpleUploadPlaceholderWorkSpace([
                    'onlyButton' => false,
                    'inputNameAttr' => 'site',
                    'buttonText' => __($langGroup, 'Elegir zip'),
                    'required' => true,
                    'multiple' => false,
                    'icon' => 'file archive outline',
                    'accept' => '.zip,application/zip',
                ]);
            ?>
            <div class="description"><span><?= escape_html(sprintf(!$isServerLimit ? __($langGroup, 'Hasta %s MB.') : ($sftpDirectory !== null ? __($langGroup, 'Hasta %s MB. Si pesa más, súbelo por SFTP a la carpeta:') : __($langGroup, 'Hasta %s MB. Si pesa más, pide a quien lleva el servidor la entrada por SFTP.')), $maxUploadText)); ?><?php if ($isServerLimit && $sftpDirectory !== null): ?> <span class="ui breaking text" data-site-design-inbox><?= escape_html($sftpDirectory); ?></span><?php endif; ?></span></div>
        </div>
        <?php
            $helpController->_render('panel/built-in/content/toggle-field.php', [
                'id' => 'site-design-remove-pages',
                'inputName' => 'removePages',
                'label' => __($langGroup, 'Quitar también las páginas que ya no vienen'),
                'description' => __($langGroup, 'Apagado, un zip al que le falte una página del sitio se rechaza.'),
                'attributes' => ['value' => 'yes'],
            ]);
            $helpController->_render('panel/built-in/content/form-action-bar.php', [
                'saveText' => __($langGroup, 'Publicar'),
            ]);
        ?>
    </form>
    <?php endif; ?>

    <section class="ui segment" aria-labelledby="site-design-queue-title" data-site-design-queue<?= $state['pending'] === [] ? ' hidden' : ''; ?>>
        <h2 class="ui header" id="site-design-queue-title"><?= escape_html(__($langGroup, 'En cola')); ?></h2>
        <?php //La lista la pinta site-design.js, siempre como texto. ?>
        <div class="ui relaxed divided list" data-site-design-queue-list></div>
    </section>

    <div role="status">
        <div class="ui info message" data-site-design-news hidden>
            <p><?= escape_html(__($langGroup, 'Hay un resultado nuevo.')); ?> <a href="<?= escape_html($viewURL); ?>"><?= escape_html(__($langGroup, 'Verlo')); ?></a></p>
        </div>
    </div>

    <?php if ($stateProblem !== null): ?>
    <div class="ui negative message" data-site-design-state-problem>
        <div class="header"><?= escape_html(__($langGroup, 'No se puede leer el historial')); ?></div>
        <p><span class="ui breaking text"><?= escape_html($stateProblem); ?></span></p>
    </div>
    <?php elseif ($history === []): ?>
    <?php
        $helpController->_render('panel/built-in/content/empty-state.php', [
            'text' => __($langGroup, 'Aún no se ha publicado ningún diseño desde aquí.'),
            'icon' => 'history',
        ]);
    ?>
    <?php else: ?>
    <section class="ui segment" aria-labelledby="site-design-history-title">
        <h2 class="ui header" id="site-design-history-title"><?= escape_html(__($langGroup, 'Historial')); ?></h2>
        <div class="ui very relaxed divided list" role="list" data-site-design-history>
            <?php foreach ($history as $entry): ?>
            <?php $isRejected = $entry['result'] === 'rejected'; ?>
            <div class="item" role="listitem" data-site-design-entry="<?= escape_html($entry['id']); ?>"<?= $entry['isInstalled'] ? ' data-site-design-installed' : ''; ?>>
                <div class="ui stackable relaxed flex">
                    <div class="fluid">
                        <?= $entry['isInitial'] ? '' : ($results[$entry['result']] ?? StatusLabel::neutral($entry['result'])); ?>
                        <?= $entry['isInstalled'] ? StatusLabel::html(__(SiteDesignController::LANG_GROUP, 'Publicada ahora'), StatusLabel::INFO) : ''; ?>
                        <strong><?= SiteDesignController::unbrokenDate(escape_html($entry['date'])); ?></strong>
                        <div class="description"><span class="ui small muted breaking text"><?= SiteDesignController::unbrokenDate(escape_html(implode(' · ', $entry['facts']))); ?></span></div>
                    </div>
                    <?php if ($entry['downloadURL'] !== '' || ($entry['restorable'] && $canPublish)): ?>
                    <div class="ui stackable spaced buttons">
                        <?php if ($entry['downloadURL'] !== ''): ?>
                        <a class="ui basic labeled icon button" href="<?= escape_html($entry['downloadURL']); ?>"><i class="download icon" aria-hidden="true"></i><?= escape_html(__($langGroup, 'Descargar')); ?></a>
                        <?php endif; ?>
                        <?php if ($entry['restorable'] && $canPublish): ?>
                        <button type="button" class="ui basic labeled icon button" data-site-design-restore="<?= escape_html($entry['id']); ?>" data-confirm="<?= escape_html(sprintf(__($langGroup, 'El sitio volverá a ser el del %s. Las páginas que no estaban en esa versión se quitan. Se comprueba y se publica en el próximo minuto.'), $entry['date'])); ?>" data-confirm-no="<?= escape_html(__($langGroup, 'Cancelar')); ?>"><i class="history icon" aria-hidden="true"></i><?= escape_html(__($langGroup, 'Volver a esta versión')); ?></button>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php if ($entry['problems'] !== []): ?>
                <div class="ui accordion" data-site-design-detail>
                    <div class="<?= $isRejected ? 'active ' : ''; ?>title"><i class="dropdown icon" aria-hidden="true"></i><?= escape_html($isRejected ? __($langGroup, 'Qué falló y cómo se arregla') : __($langGroup, 'Avisos')); ?> (<?= count($entry['problems']) + $entry['moreProblems']; ?>)</div>
                    <div class="<?= $isRejected ? 'active ' : ''; ?>content">
                        <div class="ui relaxed list">
                            <?php foreach ($entry['problems'] as $problem): ?>
                            <div class="item">
                                <span class="ui breaking text"><?php if ($problem['where'] !== ''): ?><strong><?= escape_html($problem['where']); ?></strong> · <?php endif; ?><?= escape_html($problem['message']); ?></span>
                                <?php if ($problem['fix'] !== ''): ?>
                                <div><span class="ui small muted breaking text"><?= escape_html(sprintf(__($langGroup, 'Arreglo: %s'), $problem['fix'])); ?></span></div>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                            <?php if ($entry['moreProblems'] > 0): ?>
                            <div class="item"><?= escape_html(sprintf(__($langGroup, 'y %d más'), $entry['moreProblems'])); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($entry['changes'] !== []): ?>
                <div class="ui accordion" data-site-design-detail>
                    <div class="title"><i class="dropdown icon" aria-hidden="true"></i><?= escape_html(__($langGroup, 'Qué cambió')); ?> (<?= array_sum(array_column($entry['changes'], 'count')); ?>)</div>
                    <div class="content">
                        <?php foreach ($entry['changes'] as $kind => $change): ?>
                        <strong><?= escape_html($changeTitles[$kind]); ?></strong>
                        <div class="ui relaxed list">
                            <?php foreach ($change['paths'] as $path): ?>
                            <div class="item"><span class="ui breaking text"><?= escape_html($path); ?></span></div>
                            <?php endforeach; ?>
                            <?php if ($change['count'] > count($change['paths'])): ?>
                            <div class="item"><?= escape_html(sprintf(__($langGroup, 'y %d más'), $change['count'] - count($change['paths']))); ?></div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

</section>
