<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
/**
 * La ventana de cambiar la persona encargada, que pintan my-organization-profile y su variante de asignar encargado.
 * La abren my-organization-profile.js y my-organization-profile-assign-administrator.js por [change-organization-admin-modal].
 * Sus id son fijos: cada página la pinta una sola vez.
 *
 * @var string $langGroup
 * @var string $actionChangeAdministrator
 * @var string $optionsUsersAdministrators Las <option> ya escapadas
 */
?>
<div class="ui tiny modal" change-organization-admin-modal aria-labelledby="change-organization-admin-title" data-confirm-message="<?= escape_html(__($langGroup, '¿Cambiar a la persona encargada de esta organización?')); ?>">
    <i class="close icon" aria-label="<?= escape_html(__($langGroup, 'Cerrar')); ?>"></i>
    <div class="header" id="change-organization-admin-title"><?= __($langGroup, 'Cambiar persona encargada'); ?></div>
    <div class="content">
        <form action="<?= escape_html($actionChangeAdministrator); ?>" class="ui form" id="change-organization-admin-form">
            <div class="field">
                <label for="change-organization-admin-user" hidden><?= __($langGroup, 'Persona encargada'); ?></label>
                <select required name="newUserAdminID" id="change-organization-admin-user" class="ui dropdown search auto"><?= $optionsUsersAdministrators; ?></select>
            </div>
        </form>
    </div>
    <div class="actions">
        <button type="submit" form="change-organization-admin-form" class="ui primary button"><?= __($langGroup, 'Cambiar'); ?></button>
    </div>
</div>
