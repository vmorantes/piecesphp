<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
/**
 * La ventana de extender una sesión (la abre sessions.js con el botón [data-session-extend]).
 * Sus id son fijos: cada página pinta una sola ventana (tab, user-list o user-table).
 *
 * @var string $langGroup
 */
?>
<div class="ui tiny modal" data-session-extend-modal aria-labelledby="session-extend-modal-title">
    <i class="close icon" aria-label="<?= escape_html(__($langGroup, 'Cerrar')); ?>"></i>
    <div class="header" id="session-extend-modal-title"><?= __($langGroup, 'Extender sesión'); ?></div>
    <div class="content">
        <form class="ui form" data-session-extend-form>
            <div class="field">
                <label for="session-extend-days"><?= __($langGroup, 'Días desde ahora'); ?></label>
                <div class="ui input">
                    <input type="number" id="session-extend-days" name="days" min="1" max="365" value="30" required>
                </div>
            </div>
            <p><span class="ui grey text"><?= __($langGroup, 'Como mucho hasta'); ?> <span data-session-ceiling></span></span></p>
        </form>
    </div>
    <div class="actions">
        <button type="button" class="ui basic button" data-session-extend-cancel><?= __($langGroup, 'Cancelar'); ?></button>
        <button type="button" class="ui primary button" data-session-extend-confirm><?= __($langGroup, 'Extender'); ?></button>
    </div>
</div>
