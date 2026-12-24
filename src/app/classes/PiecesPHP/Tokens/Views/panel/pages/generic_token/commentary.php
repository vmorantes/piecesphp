<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
use PiecesPHP\Tokens\Controllers\GenericTokenController;
$langGroup = GenericTokenController::LANG_GROUP;
?>

<div class="ui fixed inverted menu">
    <div class="ui container" id="conaner">
        <a href='<?= escape_html(base_url()); ?>' class="header item">
            <?= get_title(); ?>
        </a>

    </div>
</div>

<br>
<br>
<br>
<br>

<div class="ui raised very padded text container segment">

    <h2 class="ui header"><?= __($langGroup, 'Comentarios'); ?></h2>

    <form pcs-generic-handler-js action="<?= $action; ?>" method="<?= $method_action; ?>" class="ui form">
        <input type="hidden" name="token" value="<?= $token; ?>">

        <div class="field required">
            <label><?= __($langGroup, 'Correo electrónico'); ?></label>
            <input type="email" name="email" required>
        </div>

        <div class="field required">
            <label><?= __($langGroup, 'Asunto'); ?></label>
            <input type="text" name="subject" required>
        </div>

        <div class="field required">
            <label><?= __($langGroup, 'Comentario'); ?></label>
            <textarea name="message" required></textarea>
        </div>

        <div class="field">
            <?php //@envio-propio página del enlace con token, fuera del panel y sin su marco: el formulario lo envía pcs-generic-handler-js ?>
            <button type="submit" class="ui primary button"><?= __($langGroup, 'Enviar'); ?></button>
        </div>

    </form>

</div>
