<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");

use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\UserTypes;

/**
 * El formulario genérico de un usuario (ADR 0078 y 0089): UsersController pinta el de su tipo, `<modo>/<carpeta>/form.php`,
 * si existe, y este si no. Los de fábrica lo incluyen. users-forms.js lo toma por las clases del `form` (`users <modo>`);
 * el servidor, por sus `name`.
 *
 * @var string $formMode 'create', 'edit' o 'profile'.
 * @var int $typeCode El código del tipo; sin él, sale de $formType.
 * @var string $formType La carpeta del tipo de fábrica (UsersController::FORM_TYPE_FOLDERS), si lo incluye un envoltorio sin el código.
 * @var array<string,int> $status_options Sin 'profile'.
 * @var \stdClass $edit_user Sin 'create'.
 * @var string $formAction Opcional: otro destino del formulario. El cambio de tipo (H184) lo pone y manda además el tipo.
 * @var string $formConfirmation Opcional, con $formAction: lo que se pregunta antes de enviar.
 */
$langGroup = UsersController::LANG_GROUP;
$typeConstants = array_flip(UsersController::FORM_TYPE_FOLDERS);
$isCreate = $formMode === 'create';
$isProfile = $formMode === 'profile';
//Un tipo que no esté en la tabla pertenece a una organización, como hasta ahora.
$typeCode = isset($typeCode) ? (int) $typeCode : ($typeConstants[$formType ?? ''] ?? -1);
//La clase del tipo se conserva para los de fábrica; uno del proyecto lleva la suya.
$typeClass = array_flip($typeConstants)[$typeCode] ?? "type-{$typeCode}";
$hasOrganization = UserTypes::requiresOrganization($typeCode);
//Con Organizaciones apagado no se lee su tabla (H381): el alta pone la global y la edición conserva la suya (P384 a).
$canPickOrganization = $hasOrganization && !$isProfile && OrganizationsRoutes::enabled() && OrganizationMapper::canModifyAnyOrganization(getLoggedFrameworkUserOrFail()->type);
$organizations = $canPickOrganization ? OrganizationMapper::all(false) : [];
//Su organización eliminada se enseña, deshabilitada y elegida: sin ella el navegador elegía la primera y guardar lo movía.
$currentOrganization = $canPickOrganization && !$isCreate && $edit_user->organization !== null ? OrganizationMapper::getBy($edit_user->organization, 'id') : null;
$deletedOrganization = is_object($currentOrganization) && (int) $currentOrganization->status === OrganizationMapper::DELETED ? $currentOrganization : null;
$formAction = isset($formAction) && is_string($formAction) && $formAction !== '' ? $formAction : null;
$formConfirmation = $formAction !== null && isset($formConfirmation) && is_string($formConfirmation) ? $formConfirmation : null;
//El cambio de tipo solo envía id, type y organization: lo demás se enseña sin poder editarse (y un disabled no se envía).
$locked = $formAction !== null;
$userValue = fn(string $property): string => $isCreate ? '' : escape_html($edit_user->$property);
$idOf = fn(string $inputName): string => "user-{$formMode}-{$inputName}";
$textField = function (string $inputName, string $property, string $label, bool $required, string $type = 'text') use ($idOf, $userValue, $locked): void {
    $required = $required && !$locked;
    ?>
    <div class="<?= $required ? 'required ' : ''; ?><?= $locked ? 'disabled ' : ''; ?>field">
        <label for="<?= $idOf($inputName); ?>"><?= $label; ?></label>
        <input <?= $required ? 'required ' : ''; ?><?= $locked ? 'disabled ' : ''; ?>type="<?= $type; ?>" id="<?= $idOf($inputName); ?>" name="<?= $inputName; ?>" value="<?= ($userValue)($property); ?>">
    </div>
    <?php
        };
    ?>
<form class="ui form initial segment users <?= $formMode; ?> <?= $typeClass; ?>" action="<?= escape_html($formAction ?? UsersController::routeName($isCreate ? 'register-request' : 'edit-request')); ?>" data-content-form<?= $formAction !== null ? ' data-change-type' : ''; ?><?= $formConfirmation !== null ? ' data-confirmation-title="' . escape_html(__($langGroup, 'Cambiar tipo de usuario')) . '" data-confirmation-message="' . escape_html($formConfirmation) . '"' : ''; ?>>

    <?php if ($isCreate || $formAction !== null): ?>
    <input type="hidden" name="type" value="<?= $typeCode; ?>">
    <?php endif; ?>
    <?php if (!$isCreate): ?>
    <input type="hidden" name='id' value="<?= $edit_user->id; ?>">
    <?php endif; ?>
    <?php if ($isProfile): ?>
    <input type="hidden" name='status' value="<?= $edit_user->status; ?>">
    <input type="hidden" name='is_profile' value="yes">
    <?php if ($hasOrganization): ?>
    <input type="hidden" name='organization' value="<?= $edit_user->organization; ?>">
    <?php endif; ?>
    <?php elseif ($hasOrganization && !$canPickOrganization): ?>
    <?php //La del usuario editado, no la de quien edita. En el alta, la propia: la única que admite canCreateUser(). ?>
    <input type="hidden" name="organization" value="<?= $isCreate ? getLoggedFrameworkUserOrFail()->organization : $edit_user->organization; ?>">
    <?php endif; ?>

    <?php if ($canPickOrganization): ?>
    <section aria-labelledby="user-organization-title">
        <?php $this->helpController->_render('panel/built-in/content/section-header.php', ['id' => 'user-organization-title', 'title' => __($langGroup, 'Organización')]); ?>
        <div class="fields">
            <div class="eight wide required field">
                <label><?= __($langGroup, 'Organización base'); ?></label>
                <select class="ui fluid dropdown" required name="organization">
                    <option value="" disabled><?= __($langGroup, 'Selecciona una organización'); ?></option>
                    <?php if ($deletedOrganization !== null): ?>
                    <option value="<?= (int) $deletedOrganization->id; ?>" disabled selected><?= sprintf(__($langGroup, '%s (eliminada)'), escape_html($deletedOrganization->name)); ?></option>
                    <?php endif; ?>
                    <?php foreach ($organizations as $organization): ?>
                    <?php $selected = $isCreate ? $organization->id == OrganizationMapper::INITIAL_ID_GLOBAL : $organization->id == $edit_user->organization; ?>
                    <option value="<?= $organization->id; ?>"<?= $selected ? ' selected' : ''; ?>><?= escape_html($organization->name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
    </section>
    <div class="ui section divider"></div>
    <?php endif; ?>

    <section aria-labelledby="user-personal-title">
        <?php $this->helpController->_render('panel/built-in/content/section-header.php', ['id' => 'user-personal-title', 'title' => __($langGroup, 'Datos personales')]); ?>
        <div class="two fields">
            <?php ($textField)('firstname', 'firstname', __($langGroup, 'firstname'), true); ?>
            <?php ($textField)('secondname', 'secondname', __($langGroup, 'secondname'), false); ?>
        </div>
        <div class="two fields">
            <?php ($textField)('first_lastname', 'firstLastname', __($langGroup, 'first-lastname'), true); ?>
            <?php ($textField)('second_lastname', 'secondLastname', __($langGroup, 'second-lastname'), false); ?>
        </div>
    </section>

    <div class="ui section divider"></div>

    <section aria-labelledby="user-access-title">
        <?php $this->helpController->_render('panel/built-in/content/section-header.php', ['id' => 'user-access-title', 'title' => __($langGroup, 'Acceso')]); ?>
        <div class="two fields">
            <?php ($textField)('username', 'username', __($langGroup, 'user'), true); ?>
            <?php ($textField)('email', 'email', __($langGroup, 'email-standard'), true, 'email'); ?>
        </div>
        <?php if ($isProfile): ?>
        <div class="two fields">
            <?php
                $this->helpController->_render('panel/built-in/content/password-field.php', [
                    'id' => $idOf('current-password'),
                    'inputName' => 'current-password',
                    'label' => __($langGroup, 'current-password'),
                    'fieldExtra' => '<div class="description">' . escape_html(__($langGroup, 'Para cambiar tu usuario, tu correo o tu contraseña, escribe tu contraseña actual.')) . '</div>',
                ]);
            ?>
        </div>
        <?php endif; ?>
        <div class="two fields"<?= $locked ? ' hidden' : ''; ?>>
            <?php
                $passwordAttributes = $locked ? ['disabled' => 'disabled'] : [];
                $this->helpController->_render('panel/built-in/content/password-field.php', [
                    'id' => $idOf('password'),
                    'inputName' => 'password',
                    'label' => __($langGroup, $isCreate ? 'password' : 'password_restored'),
                    'autocomplete' => 'new-password',
                    //Al crear es obligatoria (el servidor ya la exige); al editar, vacía no la cambia.
                    'required' => $isCreate,
                    'attributes' => $passwordAttributes,
                ]);
                $this->helpController->_render('panel/built-in/content/password-field.php', [
                    'id' => $idOf('password2'),
                    'inputName' => 'password2',
                    'label' => __($langGroup, 'confirm-password'),
                    'autocomplete' => 'new-password',
                    'required' => $isCreate,
                    'attributes' => $passwordAttributes,
                ]);
            ?>
        </div>
        <?php if (!$isProfile): ?>
        <div class="fields">
            <div class="eight wide <?= $locked ? 'disabled' : 'required'; ?> field">
                <label><?= __($langGroup, 'status'); ?></label>
                <select class="ui fluid dropdown" <?= $locked ? 'disabled' : 'required'; ?> name="status">
                    <option value=""><?= __($langGroup, 'status'); ?></option>
                    <?php foreach ($status_options as $statusName => $statusValue): ?>
                    <option value="<?= $statusValue; ?>"<?= !$isCreate && $statusValue == $edit_user->status ? ' selected' : ''; ?>><?= $statusName; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <?php endif; ?>
    </section>

    <?php $this->helpController->_render('panel/built-in/content/form-action-bar.php', ['saveText' => __($langGroup, 'save')]); ?>

</form>
