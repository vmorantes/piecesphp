<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\Controllers\UserSessionsController;
$langGroup = UsersController::LANG_GROUP;
$onlyProfile = isset($onlyProfile) ? $onlyProfile : false;
$onlyImage = isset($onlyImage) ? $onlyImage : false;
//Misma regla que la ruta: solo root o administrador general, y a un root solo lo cierra otro root.
$canRevokeSessions = !$create && !$onlyProfile && isset($edit_user) && UsersController::canRevokeSessionsOf((int) $edit_user->type);
//«Preferencias» solo la pide el perfil propio (formProfileByType); crear y editar a otro no la pasan.
$showPreferences = isset($showPreferences) && $showPreferences === true;
$visibleTabs = array_keys(array_filter([
    'form-container' => !$onlyImage,
    'avatar-photo-container' => !$create && !$onlyProfile,
    'sessions-container' => $canRevokeSessions,
    UsersController::PROFILE_PREFERENCES_TAB => $showPreferences,
]));
//La activa la decide el servidor (?tab=): una que no está visible cae en la de siempre.
$requestedTab = isset($requestedTab) && is_string($requestedTab) ? $requestedTab : '';
$activeTab = in_array($requestedTab, $visibleTabs, true) ? $requestedTab : ($onlyImage ? 'avatar-photo-container' : 'form-container');
$activeClass = fn(string $tab): string => $activeTab === $tab ? ' active' : '';
?>
<section class="module-view-container">

<div class="limiter-content">

<?php
//La cabecera del panel (diseno/01-contenidos.md §2.1): las migas, el título y de quién es la cuenta.
$this->helpController->_render('panel/built-in/content/page-header.php', [
    'breadcrumbs' => $breadcrumbs ?? [],
    'title' => $pageTitle ?? '',
    'description' => $pageDescription ?? '',
    'secondaryActions' => $pageSecondaryActions ?? [],
]);
?>

<div class="user-form-component">

    <?php
        //Con una sola pestaña (crear) no hay barra (vistas-referencia.md §3.44). Los iconos, los del prototipo (§3.46).
        $tabsCount = count($visibleTabs);
    ?>
    <?php if ($tabsCount > 1): ?>
    <div class="ui pointing secondary menu">
        <?php if (!$onlyImage): ?>
        <a class="item<?= $activeClass('form-container'); ?>" data-tab="form-container"><i class="user icon" aria-hidden="true"></i><?= __($langGroup, 'Cuenta'); ?></a>
        <?php endif;?>
        <?php if (!$create && !$onlyProfile): ?>
        <a class="item<?= $activeClass('avatar-photo-container'); ?>" data-tab="avatar-photo-container"><i class="image icon" aria-hidden="true"></i><?= __($langGroup, 'Foto de perfil'); ?></a>
        <?php endif;?>
        <?php if ($canRevokeSessions): ?>
        <a class="item<?= $activeClass('sessions-container'); ?>" data-tab="sessions-container"><i class="desktop icon" aria-hidden="true"></i><?= __($langGroup, 'Sesiones'); ?></a>
        <?php endif;?>
        <?php if ($showPreferences): ?>
        <a class="item<?= $activeClass(UsersController::PROFILE_PREFERENCES_TAB); ?>" data-tab="<?= UsersController::PROFILE_PREFERENCES_TAB; ?>"><i class="sliders horizontal icon" aria-hidden="true"></i><?= __($langGroup, 'Preferencias'); ?></a>
        <?php endif;?>
    </div>
    <?php endif; ?>

    <?php if (!$onlyImage): ?>
    <div class="ui tab<?= $activeClass('form-container'); ?>" data-tab="form-container">
        <?= $form; ?>
    </div>
    <?php endif;?>

    <?php if (!$create && !$onlyProfile): ?>

    <div class="ui tab<?= $activeClass('avatar-photo-container'); ?>" data-tab="avatar-photo-container">

        <section class="ui segment" aria-labelledby="user-photo-title" data-user-avatar="<?= (int) $edit_user->id; ?>" data-user-avatar-url="<?= escape_html(get_route('push-avatars')); ?>">
            <?php
                $this->helpController->_render('panel/built-in/content/section-header.php', [
                    'id' => 'user-photo-title',
                    'title' => __($langGroup, 'Foto de perfil'),
                    'description' => __($langGroup, 'Se muestra en el menú del usuario, en su tarjeta de la lista de usuarios y junto a lo que publica.'),
                ]);
            ?>
            <div class="ui one stackable horizontal cards">
                <?php
                    $this->helpController->_render('panel/built-in/content/image-card.php', [
                        'id' => 'user-avatar-card',
                        'title' => __($langGroup, 'Foto de perfil'),
                        'description' => __($langGroup, 'Una foto del rostro, centrada y con buena luz. Se recorta en círculo donde se muestra.'),
                        'hint' => __($langGroup, 'Formatos: JPG, PNG o WEBP'),
                        'accept' => 'image/jpeg,image/png,image/webp',
                        'image' => $hasAvatar ? (string) $avatar : '',
                        'field' => 'image',
                        'width' => 400,
                        'height' => 400,
                        'format' => 'image/png',
                        'emptyText' => __($langGroup, 'Sin foto'),
                    ]);
                ?>
            </div>
        </section>

        <?php $this->helpController->_render('panel/built-in/content/image-editor.php'); ?>

    </div>

    <?php endif;?>

    <?php if ($canRevokeSessions): ?>

    <div class="ui tab<?= $activeClass('sessions-container'); ?>" data-tab="sessions-container">

        <?php //Primero cerrar todas, luego la tabla (vistas-referencia.md §3.46). ?>
        <?php //Sin segmento: la pieza ya lo es, y la tabla va en su tarjeta. ?>
        <section aria-labelledby="user-sessions-title">
            <?php //El botón tiene que quedar DENTRO del form: genericFormHandler solo pide la confirmación si lo encuentra ahí. ?>
            <form action="<?= UsersController::routeName('revoke-sessions-request'); ?>" method="POST" revoke-user-sessions data-user-sessions-close-all data-confirmation-title="<?= escape_html(__($langGroup, 'Cerrar sesiones')); ?>" data-confirmation-message="<?= escape_html(strReplaceTemplate(__($langGroup, 'Se cerrarán todas las sesiones de %s.'), ['%s' => $edit_user->username])); ?>">
                <input type="hidden" name="id" value="<?= (int) $edit_user->id; ?>">
                <?php
                    $this->helpController->_render('panel/built-in/content/main-action.php', [
                        'title' => __($langGroup, 'Cerrar todas sus sesiones'),
                        'titleId' => 'user-sessions-title',
                        'description' => __($langGroup, 'Expulsa a este usuario de todos los dispositivos de una sola vez, en lugar de cerrarlas una a una. Tendrá que volver a iniciar sesión en cada uno.'),
                        'buttonText' => __($langGroup, 'Cerrar todas sus sesiones'),
                        'variant' => 'negative',
                        'icon' => 'sign out alternate',
                        'buttonType' => 'submit',
                    ]);
                ?>
            </form>

            <?= UserSessionsController::userSessionsTableHTML((int) $edit_user->id); ?>
        </section>

    </div>

    <?php endif;?>

    <?php if ($showPreferences): ?>

    <div class="ui tab<?= $activeClass(UsersController::PROFILE_PREFERENCES_TAB); ?>" data-tab="<?= UsersController::PROFILE_PREFERENCES_TAB; ?>">

        <?php //Sin título propio: la pestaña ya se llama «Preferencias». La organización es la del tema (H354), con «Como el sitio». ?>
        <section aria-label="<?= escape_html(__($langGroup, 'Preferencias')); ?>">
            <?php
                $preferenceAdmin = AdminPanelController::ADMIN_LANG_GROUP;
                $preferenceSite = AdminPanelController::PREFERENCE_SITE;
                $preferenceSites = is_array($sitePreferences ?? null) ? $sitePreferences : [];
                //Un grupo de botones: lo guarda y lo aplica configurations.js al momento. La primera opción, «Como el sitio»
                //(H327), borra la meta; debajo, lo que pone el sitio.
                $preferenceGroup = function (string $label, string $id, array $options, string $current, string $siteValue, string $attributes) use ($preferenceAdmin, $preferenceSite): string {
                    $dataAttribute = (string) array_values($options)[0][1];
                    $options = [$preferenceSite => ['Como el sitio', $dataAttribute]] + $options;
                    $html = '<div class="field"><label id="' . $id . '-label">' . escape_html(__($preferenceAdmin, $label)) . '</label>';
                    //wrapping (del tema): un grupo de cuatro se parte en una columna estrecha en lugar de cortarse.
                    $html .= '<div class="ui fluid wrapping buttons" role="radiogroup" aria-labelledby="' . $id . '-label" ' . $attributes . '>';
                    foreach ($options as $value => [$name, $optionAttribute]) {
                        $active = $current === $value;
                        $described = $value === $preferenceSite ? ' aria-describedby="' . $id . '-site"' : '';
                        //La elegida, con primary: a 3:1 de las demás (WCAG 1.4.11), también con «Más contraste».
                        $html .= '<button type="button" class="ui button' . ($active ? ' active primary' : '') . '" role="radio" aria-checked="' . ($active ? 'true' : 'false') . '" tabindex="' . ($active ? '0' : '-1') . '"' . $described . ' ' . $optionAttribute . '="' . escape_html((string) $value) . '">' . escape_html(__($preferenceAdmin, $name)) . '</button>';
                    }
                    $siteName = isset($options[$siteValue]) ? __($preferenceAdmin, $options[$siteValue][0]) : $siteValue;
                    $html .= '</div><small class="ui muted text" id="' . $id . '-site">' . escape_html(strReplaceTemplate(__($preferenceAdmin, 'Como el sitio: %s'), ['%s' => $siteName])) . '</small>';
                    return $html . '</div>';
                };
                $preferenceURL = escape_html(AdminPanelController::routeName('accessibility-preference'));
            ?>
            <p class="ui muted text" id="user-preferences-intro"><?= __($langGroup, 'Cómo ves el panel. Cada opción se aplica al momento y solo para ti.'); ?></p>
            <div class="ui stackable two column grid">
                <div class="column">
                    <section class="ui segment" aria-labelledby="user-preferences-appearance-title">
                        <h2 class="ui small header" id="user-preferences-appearance-title"><?= __($langGroup, 'Apariencia'); ?></h2>
                        <div class="ui form">
                            <?= $preferenceGroup('Modo de color', 'user-preferences-theme-mode', ['light' => ['Claro', 'data-theme-mode'], 'dark' => ['Oscuro', 'data-theme-mode'], 'auto' => ['Sistema', 'data-theme-mode']], (string) ($themeMode ?? ''), (string) ($preferenceSites['themeMode'] ?? ''), 'theme-mode-selector data-url="' . escape_html(AdminPanelController::routeName('theme-mode')) . '"'); ?>
                            <?= $preferenceGroup('Tamaño de letra', 'user-preferences-text-size', ['normal' => ['Normal', 'data-text-size'], 'large' => ['Grande', 'data-text-size'], 'larger' => ['Más grande', 'data-text-size']], (string) ($textSize ?? ''), (string) ($preferenceSites['textSize'] ?? ''), 'aria-describedby="user-preferences-intro" text-size-selector data-url="' . escape_html(AdminPanelController::routeName('text-size')) . '"'); ?>
                            <?= $preferenceGroup('Espaciado del texto', 'user-preferences-text-spacing', ['normal' => ['Normal', 'data-value'], 'wide' => ['Amplio', 'data-value']], (string) ($textSpacing ?? ''), (string) ($preferenceSites['textSpacing'] ?? ''), 'accessibility-preference-selector data-preference="text-spacing" data-url="' . $preferenceURL . '"'); ?>
                            <?php //«Como el sitio» quita data-font de <html>: manda la de Colores › Fuente. ?>
                            <?= $preferenceGroup('Fuente', 'user-preferences-font', ['atkinson-hyperlegible-next' => ['Atkinson Hyperlegible Next', 'data-value'], 'red-hat-text' => ['Red Hat Text', 'data-value'], 'ibm-plex-sans' => ['IBM Plex Sans', 'data-value'], 'onest' => ['Onest', 'data-value']], (string) ($font ?? ''), (string) ($preferenceSites['font'] ?? ''), 'accessibility-preference-selector data-preference="font" data-url="' . $preferenceURL . '"'); ?>
                        </div>
                    </section>
                </div>
                <div class="column">
                    <section class="ui segment" aria-labelledby="user-preferences-reading-title">
                        <h2 class="ui small header" id="user-preferences-reading-title"><?= __($langGroup, 'Lectura y movimiento'); ?></h2>
                        <div class="ui form">
                            <?= $preferenceGroup('Contraste', 'user-preferences-contrast', ['auto' => ['Automático', 'data-value'], 'more' => ['Más contraste', 'data-value']], (string) ($contrast ?? ''), (string) ($preferenceSites['contrast'] ?? ''), 'accessibility-preference-selector data-preference="contrast" data-url="' . $preferenceURL . '"'); ?>
                            <?= $preferenceGroup('Movimiento', 'user-preferences-motion', ['auto' => ['Automático', 'data-value'], 'reduce' => ['Reducir movimiento', 'data-value']], (string) ($motion ?? ''), (string) ($preferenceSites['motion'] ?? ''), 'accessibility-preference-selector data-preference="motion" data-url="' . $preferenceURL . '"'); ?>
                            <?= $preferenceGroup('Transparencias', 'user-preferences-transparency', ['auto' => ['Como el sistema', 'data-value'], 'reduce' => ['Reducir', 'data-value']], (string) ($transparency ?? ''), (string) ($preferenceSites['transparency'] ?? ''), 'accessibility-preference-selector data-preference="transparency" data-url="' . $preferenceURL . '"'); ?>
                            <?= $preferenceGroup('Indicador de foco', 'user-preferences-focus', ['normal' => ['Normal', 'data-value'], 'strong' => ['Reforzado', 'data-value']], (string) ($focus ?? ''), (string) ($preferenceSites['focus'] ?? ''), 'accessibility-preference-selector data-preference="focus" data-url="' . $preferenceURL . '"'); ?>
                        </div>
                    </section>
                </div>
                <div class="sixteen wide column">
                    <?php //Decorativa: no envía nada y reacciona sola a los atributos de <html>. inert la saca del tabulador y del lector de pantalla. ?>
                    <section class="ui segment" aria-labelledby="user-preferences-preview-title" user-preferences-preview>
                        <h2 class="ui small header" id="user-preferences-preview-title"><?= __($langGroup, 'Vista previa'); ?></h2>
                        <div inert>
                            <p><?= strReplaceTemplate(__($langGroup, 'Así se lee el texto del panel con tus preferencias. Las rutas largas como %s se parten si no caben.'), ['%s' => '<code>src/app/classes/PiecesPHP/UserSystem/Views/usuarios/form-by-type/user-form.php</code>']); ?></p>
                            <p><?= __($langGroup, 'Un segundo párrafo, para ver la separación entre párrafos con el espaciado amplio.'); ?></p>
                            <div class="ui wrapping spaced buttons">
                                <button type="button" class="ui primary button"><?= __($langGroup, 'Guardar'); ?></button>
                                <button type="button" class="ui button"><?= __($langGroup, 'Cancelar'); ?></button>
                            </div>
                            <div class="ui hidden divider"></div>
                            <div class="ui labels">
                                <span class="ui label"><?= __($langGroup, 'Diseño'); ?></span>
                                <span class="ui label"><?= __($langGroup, 'Web'); ?></span>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </section>

    </div>

    <?php endif;?>

</div>

</div>

</section>
