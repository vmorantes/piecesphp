<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");

use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\App\Locations\LocationsLang;
use PiecesPHP\App\Locations\Mappers\CityMapper;
use PiecesPHP\App\Locations\Mappers\CountryMapper;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserDataPackage;
use SystemApprovals\Mappers\SystemApprovalsMapper;
/**
 * @var SystemApprovalsMapper $approvalMapper
 * @var string $langGroup
 * @var string $action
 */
$userPackage = new UserDataPackage($approvalMapper->referenceValue);
$mapper = $userPackage->getMapper();
$profileMapper = $userPackage->profile;
$organizationMapper = $userPackage->organizationMapper;
$affiliatedInstitutions = $profileMapper->affiliatedInstitutions;
$affiliatedInstitutions ??= [];
//Lo que escribe un usuario se escapa al pintar: nada lo limpia al entrar (pendientes.md 394).
$escape = fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
//Un usuario puede no tener organización (el administrador general, por ejemplo): se pinta «N/A», no un 500.
$organizationText = $organizationMapper !== null ? $organizationMapper->currentLangData('name') : __($langGroup, 'N/A');
$userTypeText = UsersModel::getTypeUserName($userPackage->type);
$isBaseOrganization = $organizationMapper !== null && $organizationMapper->id == OrganizationMapper::INITIAL_ID_GLOBAL;
if ($isBaseOrganization && OrganizationsRoutes::enabled()) {
    $organizationText = __($langGroup, 'N/A');
}
if ($userPackage->type == UsersModel::TYPE_USER_GENERAL) {
    if ($isBaseOrganization && OrganizationsRoutes::enabled()) {
        $userTypeText = __($langGroup, 'Usuario independiente');
    }
}
?>
<section class="module-view-container">


    <div class="limiter-content">

        <?php
            $this->helpController->_render('panel/built-in/content/page-header.php', [
                'breadcrumbs' => $breadcrumbs,
                'title' => $title,
                'description' => $description ?? '',
            ]);
        ?>
        <div class="approval-time"><?= $approvalMapper->getTimeTag(); ?></div>

        <form method="POST" action="<?= $action; ?>" class="ui form initial system-approval datasheet" data-content-form>

            <input type="hidden" name="id" value="<?= $approvalMapper->id; ?>">
            <button type="submit" hidden save></button>

            <div class="ui small header base-title size2"><?= __($langGroup, 'Nombres'); ?></div>
            <div class="ui large text base-text mark"><?= $escape($mapper->getNames()); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui small header base-title size2"><?= __($langGroup, 'Apellidos'); ?></div>
            <div class="ui large text base-text mark"><?= $escape($mapper->getLastNames()); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui small header base-title size2"><?= __($langGroup, 'Organización'); ?></div>
            <div class="ui large text base-text mark"><?= $escape($organizationText); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Tipo de actor'); ?></div>
            <div class="base-text"><?= $userTypeText; ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Usuario'); ?></div>
            <div class="base-text"><?= $escape($mapper->username); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Correo electrónico'); ?></div>
            <div class="base-text"><?= $escape($mapper->email); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Teléfono'); ?></div>
            <?php $text = $profileMapper->getPhone(); ?>
            <?php $text = is_string($text) ? $text : ''; ?>
            <?php $text = mb_strlen($text) > 0 ? $text : '-'; ?>
            <div class="base-text"><?= $escape($text); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'LinkedIn'); ?></div>
            <?php $text = $profileMapper->getLinkedinLink(); ?>
            <?php $text = is_string($text) ? $text : ''; ?>
            <?php $text = mb_strlen($text) > 0 ? $text : '-'; ?>
            <div class="base-text"><?= $escape($text); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Página web'); ?></div>
            <?php $text = $profileMapper->getWebsiteLink(); ?>
            <?php $text = is_string($text) ? $text : ''; ?>
            <?php $text = mb_strlen($text) > 0 ? $text : '-'; ?>
            <div class="base-text"><?= $escape($text); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Nacionalidad'); ?></div>
            <?php $text = $profileMapper->currentLangData('nationality'); ?>
            <?php $text = is_string($text) ? $text : ''; ?>
            <?php $text = mb_strlen($text) > 0 ? $text : '-'; ?>
            <div class="base-text"><?= $escape($text); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Título o posición'); ?></div>
            <?php $text = $profileMapper->currentLangData('jobPosition'); ?>
            <?php $text = is_string($text) ? $text : ''; ?>
            <?php $text = mb_strlen($text) > 0 ? $text : '-'; ?>
            <div class="base-text"><?= $escape($text); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'País'); ?></div>
            <?php $text = $profileMapper->country instanceof CountryMapper ? __(LocationsLang::LANG_GROUP_NAMES, $profileMapper->country->name) : ''; ?>
            <?php $text = is_string($text) ? $text : ''; ?>
            <?php $text = mb_strlen($text) > 0 ? $text : '-'; ?>
            <div class="base-text"><?= $escape($text); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Ciudad'); ?></div>
            <?php $text = $profileMapper->city instanceof CityMapper ? __(LocationsLang::LANG_GROUP_NAMES, $profileMapper->city->name) : ''; ?>
            <?php $text = is_string($text) ? $text : ''; ?>
            <?php $text = mb_strlen($text) > 0 ? $text : '-'; ?>
            <div class="base-text"><?= $escape($text); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Latitud'); ?></div>
            <?php $text = $profileMapper->latitude !== null ? (string) $profileMapper->latitude : ''; ?>
            <?php $text = is_string($text) ? $text : ''; ?>
            <?php $text = mb_strlen($text) > 0 ? $text : '-'; ?>
            <div class="base-text"><?= $escape($text); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Longitud'); ?></div>
            <?php $text = $profileMapper->longitude !== null ? (string) $profileMapper->longitude : ''; ?>
            <?php $text = is_string($text) ? $text : ''; ?>
            <?php $text = mb_strlen($text) > 0 ? $text : '-'; ?>
            <div class="base-text"><?= $escape($text); ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="ui tiny header base-title"><?= __($langGroup, 'Instituciones a las que pertenece'); ?></div>
            <div class="base-text"><?= !empty($affiliatedInstitutions) ? implode(', ', array_map($escape, $affiliatedInstitutions)) : '-'; ?></div>

            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="container-standard-form">
                <div class="ui header base-title size3"><?= __($langGroup, 'Imágenes'); ?></div>
                <div class="ui hidden divider base-horizontal-space"></div>
                <div class="form-attachments-regular">
                    <div data-trigger-open-link="<?= $escape($userPackage->getAvatarURL()); ?>" class="attach-placeholder tall">
                        <?php $uniqueIdentifier = "attach-id-" . uniqid(); ?>
                        <div class="ui top right attached basic green label">
                            <i class="paperclip icon"></i>
                        </div>
                        <label for="<?= $uniqueIdentifier; ?>">
                            <div class="image fullsize">
                                <img src="<?= $escape($userPackage->getAvatarURL()); ?>">
                            </div>
                            <div class="text">
                                <div class="header">
                                    <div class="title"><?= __($langGroup, 'Imagen de perfil'); ?></div>
                                </div>
                            </div>
                        </label>
                        <input type="file" accept="image/*" id="<?= $uniqueIdentifier; ?>">
                    </div>
                </div>
            </div>

            <div class="ui hidden divider base-horizontal-space"></div>


            <div class="ui hidden divider base-horizontal-space"></div>

            <div class="container-standard-form mw-800">
                <div class="field">
                    <label><?= __($langGroup, 'Motivo'); ?></label>
                    <textarea name="reason"></textarea>
                </div>
            </div>

            <?php
                $this->helpController->_render('panel/built-in/content/form-action-bar.php', [
                    'saveText' => __($langGroup, 'Aprobar'),
                    'saveAttributes' => ['approve-trigger' => ''],
                    'secondaryActions' => [
                        ['text' => __($langGroup, 'Rechazar'), 'type' => 'button', 'icon' => 'times', 'danger' => true, 'attributes' => ['reject-trigger' => '']],
                    ],
                ]);
            ?>

        </form>

    </div>

</section>
