<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
use PiecesPHP\AdminPanel\Controllers\HelperController;
use PiecesPHP\Core\Utilities\Helpers\StatusLabel;

/**
 * Las claves de API de quien mira y el formulario para crear una (Mi espacio › Seguridad). Lo pinta
 * McpApiKeysMineController::myKeysHTML(); lo maneja api-keys-mine.js. El secreto nunca se pinta aquí: llega una vez en
 * la respuesta de crear y solo vive en el campo del modal hasta que se cierra.
 *
 * @var string $langGroup
 * @var array<int,array{id:int,label:string,prefix:string,tools:list<string>,status:string,live:bool,expiresAt:string,lastUsedAt:string,lastUsedIp:string,usedToday:int|null,revokeURL:string}> $rows status y las fechas, ya escapados
 * @var bool $canCreate
 * @var string $addURL
 * @var array<int,array{key:string,title:string,description:string,writes:bool}> $tools
 * @var bool $twoFactor
 * @var string $endpoint
 * @var int $labelMaxLength
 * @var int $maxCallsPerDay
 */
?>
<div data-api-keys-mine>

    <p><?= __($langGroup, 'Una clave de API deja a un programa externo usar, en tu nombre, las herramientas que elijas del MCP de la plataforma. Trátala como una contraseña.'); ?></p>

    <div data-api-keys-list>
        <?php if ($rows === []): ?>
        <div class="ui message"><?= __($langGroup, 'No tienes claves de API.'); ?></div>
        <?php else: ?>
        <table class="ui very basic table content-table">
            <thead>
                <tr>
                    <th><?= __($langGroup, 'Clave'); ?></th>
                    <th><?= __($langGroup, 'Herramientas'); ?></th>
                    <th><?= __($langGroup, 'Estado'); ?></th>
                    <th><?= __($langGroup, 'Caduca'); ?></th>
                    <th><?= __($langGroup, 'Último uso'); ?></th>
                    <th class="collapsing"><?= __($langGroup, 'Acciones'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                <tr>
                    <td data-label="<?= escape_html(__($langGroup, 'Clave')); ?>">
                        <strong>#<?= (int) $row['id']; ?> · <?= escape_html($row['label']); ?></strong>
                        <br><small class="ui muted text"><code><?= escape_html($row['prefix']); ?></code></small>
                    </td>
                    <td data-label="<?= escape_html(__($langGroup, 'Herramientas')); ?>"><?= escape_html(implode(', ', $row['tools'])); ?></td>
                    <td data-label="<?= escape_html(__($langGroup, 'Estado')); ?>"><?= $row['status']; ?></td>
                    <td data-label="<?= escape_html(__($langGroup, 'Caduca')); ?>"><?= $row['expiresAt']; ?></td>
                    <td data-label="<?= escape_html(__($langGroup, 'Último uso')); ?>">
                        <?php if ($row['lastUsedAt'] !== ''): ?>
                        <?= $row['lastUsedAt']; ?>
                        <?php if ($row['lastUsedIp'] !== ''): ?>
                        <br><small class="ui muted text"><?= escape_html($row['lastUsedIp']); ?></small>
                        <?php endif; ?>
                        <?php else: ?>
                        <span class="ui muted text"><?= __($langGroup, 'Nunca'); ?></span>
                        <?php endif; ?>
                        <?php if ($row['usedToday'] !== null): ?>
                        <br><small class="ui muted text"><?= escape_html(strReplaceTemplate(__($langGroup, 'Hoy: %count% de %max% peticiones'), ['%count%' => (string) $row['usedToday'], '%max%' => (string) $maxCallsPerDay])); ?></small>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($row['revokeURL'] !== ''): ?>
                        <button type="button" class="ui basic negative button" data-api-keys-revoke="<?= escape_html($row['revokeURL']); ?>" data-confirmation-message="<?= escape_html(strReplaceTemplate(__($langGroup, 'Se revocará la clave «%label%»: el programa que la use dejará de tener acceso.'), ['%label%' => $row['label']])); ?>"><i class="ban icon"></i><?= __($langGroup, 'Revocar'); ?></button>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <?php if ($canCreate): ?>
    <form action="<?= escape_html($addURL); ?>" method="POST" class="ui form initial segment" data-api-keys-add data-content-form autocomplete="off">

        <h4 class="ui header"><?= __($langGroup, 'Crear clave'); ?></h4>

        <div class="field required">
            <label><?= __($langGroup, 'Nombre'); ?></label>
            <input type="text" name="label" required maxlength="<?= (int) $labelMaxLength; ?>" placeholder="<?= escape_html(__($langGroup, 'Para qué es: «Informe semanal», «Integración con el ERP»…')); ?>">
        </div>

        <div class="grouped fields required">
            <label><?= __($langGroup, 'Herramientas'); ?></label>
            <?php if ($tools === []): ?>
            <div class="ui message"><?= __($langGroup, 'Ahora mismo no hay herramientas que puedas dar a una clave.'); ?></div>
            <?php endif; ?>
            <?php foreach ($tools as $tool): ?>
            <div class="field">
                <div class="ui checkbox">
                    <input type="checkbox" name="tools[]" value="<?= escape_html($tool['key']); ?>">
                    <label>
                        <?= escape_html($tool['title']); ?>
                        <?php if ($tool['writes']): ?>
                        <?= StatusLabel::html(__($langGroup, 'Escribe'), StatusLabel::WARNING); ?>
                        <?php endif; ?>
                        <?php if ($tool['description'] !== ''): ?>
                        <br><small class="ui muted text"><?= escape_html($tool['description']); ?></small>
                        <?php endif; ?>
                    </label>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="field required" calendar-js calendar-type="date" data-api-keys-expires>
            <label><?= __($langGroup, 'Caduca el'); ?></label>
            <input type="text" name="expiresAt" required autocomplete="off">
        </div>
        <div class="field">
            <div class="ui tiny basic buttons">
                <button type="button" class="ui button" data-api-keys-expires-in="30d"><?= __($langGroup, '30 días'); ?></button>
                <button type="button" class="ui button" data-api-keys-expires-in="1y"><?= __($langGroup, '1 año'); ?></button>
                <button type="button" class="ui button" data-api-keys-expires-in="50y"><?= __($langGroup, '50 años'); ?></button>
            </div>
        </div>

        <?php if ($twoFactor): ?>
        <div class="field required">
            <label><?= __($langGroup, 'Código de tu app de doble factor o código de seguridad'); ?></label>
            <input type="text" name="totp" required autocomplete="one-time-code" inputmode="numeric">
        </div>
        <?php else: ?>
        <div class="field required">
            <label><?= __($langGroup, 'Tu contraseña'); ?></label>
            <input type="password" name="password" required autocomplete="current-password">
        </div>
        <?php endif; ?>

        <?php
            //Un HelperController nuevo: el que pinta esta vista busca en Mcp/Views/ y no encontraría la pieza.
            (new HelperController())->_render('panel/built-in/content/form-action-bar.php', ['saveText' => __($langGroup, 'Crear clave')]);
        ?>

    </form>
    <?php else: ?>
    <div class="ui message" data-api-keys-cannot-create>
        <p><?= $rows !== [] ? __($langGroup, 'Tu tipo de usuario no puede crear claves nuevas. Puedes revocar las que tienes.') : __($langGroup, 'Tu tipo de usuario no puede crear claves.'); ?> <?= __($langGroup, 'Qué tipos pueden lo decide quien administra la política de claves de la plataforma.'); ?></p>
    </div>
    <?php endif; ?>

    <div class="ui small modal" data-api-keys-secret-modal>
        <div class="header"><?= __($langGroup, 'Tu clave de API'); ?></div>
        <div class="content">
            <div class="ui warning message"><?= __($langGroup, 'Cópiala ahora y guárdala en un lugar seguro: no se volverá a mostrar. Si la pierdes, revócala y crea otra.'); ?></div>
            <div class="ui form">
                <div class="field">
                    <label><?= __($langGroup, 'Clave'); ?></label>
                    <div class="ui action input">
                        <input type="text" readonly data-api-keys-secret autocomplete="off" spellcheck="false">
                        <button type="button" class="ui button" data-api-keys-copy data-copied-message="<?= escape_html(__($langGroup, 'Clave copiada.')); ?>"><i class="copy icon"></i><?= __($langGroup, 'Copiar'); ?></button>
                    </div>
                </div>
                <div class="field">
                    <label><?= __($langGroup, 'Dirección (POST)'); ?></label>
                    <input type="text" readonly value="<?= escape_html($endpoint); ?>">
                </div>
                <div class="field">
                    <label><?= __($langGroup, 'Cabecera'); ?></label>
                    <input type="text" readonly value="Authorization: Bearer <?= escape_html(__($langGroup, '<tu clave>')); ?>">
                </div>
            </div>
        </div>
        <div class="actions">
            <button type="button" class="ui primary button" data-api-keys-secret-close><?= __($langGroup, 'Ya la he guardado'); ?></button>
        </div>
    </div>

</div>
