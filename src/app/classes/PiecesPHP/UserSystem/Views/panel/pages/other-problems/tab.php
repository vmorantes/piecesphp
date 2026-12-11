<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
/**
 * La pestaña «Otros problemas» de «Registros»: los mensajes del formulario de la pantalla de acceso. Solo lectura.
 *
 * @var string $langGroup
 * @var string $processTableLink
 * @var bool $hasDestination
 */
?>
<?php if (!$hasDestination) : ?>
<div class="ui warning message">
    <p><?= __($langGroup, 'Estos mensajes no llegan a nadie: configura osTicket o añade destinatarios en other_problems_recipients de config.php.'); ?></p>
</div>
<?php endif; ?>
<div class="ui fluid card container-standard-table">
    <table url="<?= escape_html($processTableLink); ?>" class="ui selectable very basic table content-table" data-search-placeholder="<?= escape_html(__($langGroup, 'Nombre, correo o mensaje')); ?>" data-other-problems-table>
        <thead>
            <tr>
                <th><?= __($langGroup, 'Fecha'); ?></th>
                <th><?= __($langGroup, 'Nombre'); ?></th>
                <th><?= __($langGroup, 'Correo'); ?></th>
                <th><?= __($langGroup, 'Mensaje'); ?></th>
                <th order="false" search="false"><?= __($langGroup, 'Enviado'); ?></th>
                <th order="false" search="false"><?= __($langGroup, 'IP'); ?></th>
            </tr>
        </thead>
    </table>
</div>
