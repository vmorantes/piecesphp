<?php defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>"); ?>
<!DOCTYPE html>
<html lang="<?= escape_html((string) get_config('app_lang')); ?>" dlang="<?= escape_html((string) get_config('default_lang')); ?>"<?= \PiecesPHP\AdminPanel\Controllers\AdminPanelController::htmlPreferenceAttributes(); ?>>

<head>
    <meta charset="UTF-8">
    <meta name="front-configurations" value="<?= base64EncodeOrDefault(jsonEncodeFallbackNull(get_front_configurations()), '[]'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <base href="<?= escape_html(baseurl()); ?>">
    <?php \PiecesPHP\Core\Utilities\Helpers\MetaTags::setRobots('noindex, nofollow'); ?>
    <?= \PiecesPHP\Core\Utilities\Helpers\MetaTags::getMetaTagsGeneric(); ?>
    <link rel="shortcut icon" href="<?= escape_html(add_cache_stamp_to_url(get_config('favicon-back'))); ?>" type="image/x-icon">
    <?php load_css(['base_url' => "", 'custom_url' => ""]) ?>
    <?php $themeTogglePart = 'head'; include app_basepath('view/panel/built-in/content/theme-toggle.php'); ?>
</head>

<body>

    <?php ob_start(); ?>

    <section class="container">

        <?= $this->render('usuarios/problems/inc/topbar', [
    'defaultImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-other.svg'),
    'altImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-other.svg'),
    'headerText' => __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Solicitud de soporte'),
    'classesCSS' => "one",
    'active' => false,
]); ?>

        <?= $this->render('usuarios/problems/inc/topbar', [
    'defaultImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-other.svg'),
    'altImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-other.svg'),
    'text' => __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Su solicitud de soporte <br> ha sido creada'),
    'classesCSS' => "two",
    'active' => true,
]); ?>

        <div class="form-container" data-system-mail="<?= escape_html((string) \PiecesPHP\Core\ConfigHelpers\MailConfig::getValue('user')); ?>">

            <div message class="ui large text"></div>

            <div claim>

                <form class="ui form initial" style="max-width: 450px; margin:0 auto;">
                    <div class="field required">
                        <input required type="text" name="name" placeholder="<?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Nombres'); ?>">
                    </div>
                    <div class="field required">
                        <input required type="text" name="lastname" placeholder="<?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Apellidos'); ?>">
                    </div>
                    <!-- <div class="field required">
                        <input required type="hidden" name="extra[0][display]" value="Otra cosa">
                        <input required type="text" name="extra[0][text]" placeholder="Otra cosa">
                    </div> -->
                    <div class="field required">
                        <input required type="email" name="email" placeholder="<?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Correo electrónico'); ?>">
                    </div>
                    <div class="field required">
                        <textarea required name="message" placeholder="<?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Problema presentado'); ?>"></textarea>
                    </div>

                    <div class="horizontal-section-buttons">
                        <div class="field buttons ui right aligned flex">
                            <div class="field">
                                <a href="<?= \PiecesPHP\UserSystem\Controllers\UserProblemsController::routeName('problems-list'); ?>" class="ui basic button back-color">
                                    <?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Atrás')?>
                                </a>
                                <button type="submit" class="ui primary button custom-color">
                                    <?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Enviar')?>
                                </button>
                            </div>
                        </div>
                    </div>

                </form>

            </div>

            <div finish>

                <form class="ui form initial">
                    <div class="field">
                        <a href="<?= \PiecesPHP\UserSystem\Controllers\UsersController::routeName('form-login'); ?>" class="ui primary button custom-color">
                            <?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Ingresar')?>
                        </a>
                    </div>
                </form>

            </div>

        </div>

    </section>

    <?php $accessContent = (string) ob_get_clean(); require dirname(__DIR__) . '/inc/access-frame.php'; ?>

    <?php load_js(['base_url' => "", 'custom_url' => ""])?>
</body>

</html>
