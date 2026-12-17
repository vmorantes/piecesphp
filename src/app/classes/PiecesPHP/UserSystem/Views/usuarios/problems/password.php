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
    'defaultImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'altImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'headerText' => __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'No recuerdo mi contraseña'),
    'classesCSS' => "one",
    'active' => false,
]); ?>

        <?= $this->render('usuarios/problems/inc/topbar', [
    'defaultImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'altImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'headerText' => __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'No recuerdo mi contraseña'),
    'classesCSS' => "two",
    'active' => false,
]); ?>

        <?= $this->render('usuarios/problems/inc/topbar', [
    'defaultImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'altImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'headerText' => __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'No recuerdo mi contraseña'),
    'classesCSS' => "two-two",
    'active' => false,
]); ?>

        <?= $this->render('usuarios/problems/inc/topbar', [
    'defaultImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'altImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'headerText' => __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'No recuerdo mi contraseña'),
    'text' => __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Código incorrecto'),
    'classesCSS' => "four",
    'active' => true,
]); ?>

        <?= $this->render('usuarios/problems/inc/topbar', [
    'defaultImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'altImage' => \PiecesPHP\UserSystem\UserSystemFeaturesRoutes::staticRoute('images/problems/forms/u-error-user.svg'),
    'headerText' => __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'No recuerdo mi contraseña'),
    'text' => __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Su contraseña ha sido cambiada'),
    'classesCSS' => "five",
    'active' => true,
]); ?>

        <div class="form-container" data-system-mail="<?= escape_html((string) \PiecesPHP\Core\ConfigHelpers\MailConfig::getValue('user')); ?>">

            <div message class="ui large text"></div>

            <div recovery>

                <form class="ui form initial">

                <div class="horizontal-section-form">
                    <div class="ui small primary header number-step"><?= mb_strtoupper(__(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Paso')); ?> 1</div>
                    <div class="field">
                        <label><?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Ingrese su correo electrónico')?></label>
                        <input required type="email" name="username" placeholder="<?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'name@domain.com')?>">
                    </div>
                </div>

                <div class="horizontal-section-buttons">
                    <div class="field buttons ui right aligned flex">
                        <a href="#" class="ui basic button" has-code><?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Ya tengo un código')?></a>
                        <a href="<?= \PiecesPHP\UserSystem\Controllers\UserProblemsController::routeName('problems-list'); ?>" class="ui basic button back-color">
                            <?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Atrás')?>
                        </a>
                        <button type="submit" class="ui primary button custom-color">
                            <?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Siguiente')?>
                        </button>
                    </div>
                    </p>
                </div>
                </form>

            </div>

            <div code>

                <form class="ui form initial">

                <div class="horizontal-section-form">
                    <div class="ui small primary header number-step"><?= mb_strtoupper(__(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Paso')); ?> 2</div>
                    <div class="field"><input required type="email" name="username" placeholder="<?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'name@domain.com')?>"></div>
                    <div class="field">
                        <input required type="text" name="code" placeholder="<?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Ingrese el código'); ?>">
                    </div>
                </div>

                <div class="horizontal-section-buttons">
                    <div class="field buttons ui right aligned flex">
                        <div class="field">
                            <a href="#" class="ui basic button back-color" repeat><?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Introducir un email diferente')?></a>
                            <button type="submit" class="ui primary button custom-color"><?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Enviar')?></button>
                        </div>
                    </div>
                </div>

                </form>

            </div>

            <div change-password>

                <form class="ui form initial">
                    <input required type="hidden" name="code">
                    <input required type="hidden" name="username">
                    <div class="field required">
                        <input required type="password" name="password" placeholder="<?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Ingrese su nueva contraseña'); ?>">
                    </div>
                    <div class="field required">
                        <input required type="password" name="repassword" placeholder="<?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Confirme su nueva contraseña'); ?>">
                    </div>
                    <div class="field">
                        <button type="submit" class="ui primary button custom-color">
                            <?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Restablecer contraseña'); ?>
                        </button>
                    </div>
                </form>

            </div>

            <div error>

                <form class="ui form initial">
                    <div class="two fields">
                        <div class="field">
                            <a href="#" class="ui basic button back-color" repeat><?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Atrás')?></a>
                        </div>
                        <div class="field">
                            <a href="<?= \PiecesPHP\UserSystem\Controllers\UserProblemsController::routeName('other-problems-form'); ?>" class="ui primary button custom-color">
                                <?= __(\PiecesPHP\UserSystem\Controllers\UserProblemsController::LANG_GROUP, 'Solicitud de soporte')?>
                            </a>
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
