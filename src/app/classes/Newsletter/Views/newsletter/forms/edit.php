<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
use Newsletter\Mappers\NewsletterSuscriberMapper;

/**
 * @var NewsletterSuscriberMapper $element
 */

/**
 * @var string $langGroup
 * @var string $backLink
 * @var string $action
 */

$consentHistory = $element->consentHistoryDisplay();
?>

<section class="module-view-container">

    <div class="limiter-content">

        <?php
            //La cabecera del panel (diseno/01-contenidos.md §2.1).
            $this->helpController->_render('panel/built-in/content/page-header.php', [
                'breadcrumbs' => $breadcrumbs,
                'title' => $title,
                'description' => $description ?? '',
            ]);
        ?>


        <form method='POST' action="<?= $action; ?>" class="ui form initial newsletter" data-content-form>

            <div class="container-standard-form">

                <input type="hidden" name="id" value="<?= $element->id; ?>">

                <div class="field required">
                    <label for="contact-name"><?= __($langGroup, 'Nombre'); ?></label>
                    <input required type="text" id="contact-name" name="name" maxlength="200" value="<?= htmlspecialchars((string) $element->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                </div>

                <div class="field required">
                    <label for="contact-email"><?= __($langGroup, 'Email'); ?></label>
                    <input required type="email" id="contact-email" name="email" maxlength="200" value="<?= htmlspecialchars((string) $element->email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                </div>

                <div class="field">
                    <div class="ui toggle checkbox">
                        <input type="checkbox" id="contact-accept" name="acceptUpdates" value="<?= NewsletterSuscriberMapper::ACCEPT_UPDATES_YES; ?>" <?= $element->acceptUpdates() ? 'checked' : ''; ?>>
                        <label for="contact-accept"><?= __($langGroup, 'Acepta comunicaciones'); ?></label>
                    </div>
                </div>

                <div class="field">
                    <label id="consent-history-label"><?= __($langGroup, 'Historial del consentimiento'); ?></label>
                    <?php if (count($consentHistory) > 0): ?>
                    <ul class="ui list" aria-labelledby="consent-history-label">
                        <?php foreach ($consentHistory as $change): ?>
                        <li><?= escape_html($change['date']); ?> · <strong><?= escape_html($change['accepts']); ?></strong> · <?= escape_html($change['origin']); ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?>
                    <p><?= __($langGroup, 'Todavía no hay cambios registrados.'); ?></p>
                    <?php endif; ?>
                </div>

            </div>

            <?php
                //La barra aparte (§2.3). «Eliminar», secundaria en rojo y type=button, con lo que busca delete-config.js.
                $this->helpController->_render('panel/built-in/content/form-action-bar.php', [
                    'saveText' => __($langGroup, 'Guardar'),
                    'secondaryActions' => $allowDelete ? [[
                        'text' => __($langGroup, 'Eliminar'),
                        'type' => 'button',
                        'icon' => 'trash alternate',
                        'danger' => true,
                        'attributes' => ['delete-newsletter-suscriber-button' => '', 'data-route' => $deleteRoute],
                    ]] : [],
                ]);
            ?>

        </form>

    </div>

</section>
