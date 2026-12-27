<?php
/**
 * Las páginas de error (patrón `pagina-error`): marca, bloque centrado y pie, sin el layout. Las pintan 400.php, 403.php,
 * 404.php y 503.php, tanto en el panel como en la zona pública: traen su hoja del tema y no pasan por los assets de la página.
 *
 * @var string $errorPageTitle El <title>.
 * @var string $errorCode El código grande, o vacío si lleva icono.
 * @var string $errorIcon El icono, si no lleva código.
 * @var string $errorHeading
 * @var string $errorText
 * @var string $errorFootnote Bajo el texto, en pequeño: «Código 403» o la hora.
 * @var array<int,array{text:string,url:string,icon?:string}> $errorActions La primera es la principal.
 * @var bool $errorWithoutSession Sin preguntar por la persona: las preferencias del sitio y el selector de sin sesión.
 */
$errorActions = isset($errorActions) && is_array($errorActions) ? $errorActions : [];
$errorWithoutSession = isset($errorWithoutSession) && $errorWithoutSession === true;
//El pie, como el del acceso: el propietario (vacío, el nombre de la aplicación) y los patrocinadores.
$errorOwner = trim((string) get_config('owner'));
$errorOwner = $errorOwner !== '' ? $errorOwner : (string) get_config('title_app');
$errorPartnersText = \PiecesPHP\Settings\Controllers\SettingsController::partnersText();
$errorPartners = trim((string) get_config('partners'));
?>
<!DOCTYPE html>
<html lang="<?= escape_html((string) get_config('app_lang')); ?>" dlang="<?= escape_html((string) get_config('default_lang')); ?>" class="no-js"<?= \PiecesPHP\AdminPanel\Controllers\AdminPanelController::htmlPreferenceAttributes($errorWithoutSession); ?>>

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= escape_html($errorPageTitle); ?></title>
    <base href="<?= escape_html(base_url()); ?>">
    <link rel="shortcut icon" href="<?= escape_html(add_cache_stamp_to_url(get_config('favicon'))); ?>" type="image/x-icon">
    <link rel="stylesheet" href="<?= add_cache_stamp_to_url('statics/plugins/fomantic-piecesphp/semantic.min.css'); ?>">
    <link rel="stylesheet" href="<?= escape_html(\PiecesPHP\CSSVariables::globalVersionedURL()); ?>">
    <link rel="stylesheet" href="<?= add_cache_stamp_to_url('statics/core/css/ui-pcs.css'); ?>">
    <?php $themeTogglePart = 'head'; include app_basepath('view/panel/built-in/content/theme-toggle.php'); ?>
</head>

<body>

    <?php $themeTogglePart = 'button'; include app_basepath('view/panel/built-in/content/theme-toggle.php'); ?>
    <div class="ui fullscreen vertical flex">

        <header class="ui basic center aligned segment">
            <a class="ui medium header inline relaxed flex" href="<?= escape_html(base_url()); ?>">
                <?= \PiecesPHP\Settings\Controllers\SettingsController::brandImageTag('logo', 'ui mini image'); ?>
                <?= escape_html((string) get_config('title_app')); ?>
            </a>
        </header>

        <main class="fluid ui centered flex">
            <section class="ui center aligned narrow text container" aria-labelledby="error-page-title">
                <div class="ui vertical centered wide flex">
                    <div class="ui vertical centered very relaxed flex">
                        <?php if ($errorCode !== ''): ?>
                        <div class="ui massive primary header" aria-hidden="true"><?= escape_html($errorCode); ?></div>
                        <?php else: ?>
                        <i class="huge primary bordered <?= escape_html($errorIcon); ?> icon" aria-hidden="true"></i>
                        <?php endif; ?>
                        <div class="ui vertical centered flex">
                            <h1 class="ui large header" id="error-page-title"><?= escape_html($errorHeading); ?></h1>
                            <p class="ui muted text"><?= escape_html($errorText); ?></p>
                            <?php if (isset($errorFootnote) && $errorFootnote !== ''): ?>
                            <small class="ui muted text"><b><?= escape_html($errorFootnote); ?></b></small>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ($errorActions !== []): ?>
                    <div class="fluid ui stackable centered relaxed flex">
                        <?php foreach ($errorActions as $errorIndex => $errorAction): ?>
                        <a class="ui <?= $errorIndex === 0 ? 'primary' : 'basic'; ?> button" href="<?= escape_html($errorAction['url']); ?>"><?php if ($errorIndex === 0): ?><i class="<?= escape_html($errorAction['icon'] ?? 'home'); ?> icon" aria-hidden="true"></i><?php endif; ?><?= escape_html($errorAction['text']); ?></a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </section>
        </main>

        <footer class="ui basic center aligned segment">
            <div class="ui vertical centered tight flex">
                <?php if ($errorPartners !== ''): ?>
                <div class="ui vertical centered relaxed flex" data-error-partners>
                    <?php if ($errorPartnersText !== ''): ?>
                    <small class="ui muted text"><strong><?= escape_html($errorPartnersText); ?></strong></small>
                    <?php endif; ?>
                    <?= \PiecesPHP\Settings\Controllers\SettingsController::brandImageTag('partners', 'ui image'); ?>
                </div>
                <?php endif; ?>
                <small class="ui muted text" data-error-footer><?= escape_html(strReplaceTemplate(__(USER_LOGIN_LANG_GROUP, '© ${year} · Todos los derechos reservados a ${owner}'), ['${year}' => date('Y'), '${owner}' => $errorOwner])); ?></small>
            </div>
        </footer>

    </div>

</body>

</html>
