<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");

/**
 * «Claves de API» en Configuración: pestañas «Claves» (la tabla) y «Qué puede cada tipo» (la política).
 *
 * @var string $langGroup
 * @var string $title
 * @var string $description
 * @var \PiecesPHP\AdminPanel\Controllers\HelperController $helpController
 * @var bool $hasTable
 * @var bool $seesAll Si quien mira ve las claves de todos
 * @var string $updateFile
 * @var string $processTableLink
 * @var string $policyURL Vacía: quien mira no puede cambiar la política
 * @var string $policyResetURL
 * @var array{factory:bool, equalsFactory:bool, tools:list<array{key:string,title:string}>, types:list<array{code:int,name:string,canCreate:bool,locked:bool,frozen:bool,tools:list<array{key:string,title:string,checked:bool,allowed:bool}>}>} $policy
 * @var bool $readOnly
 * @var list<array{tool:string,types:list<string>}> $uncovered
 * @var array{maxUploadMegabytes:int, ticketTtlMinutes:int, ceilingMegabytes:int, minMegabytes:int, minMinutes:int, maxMinutes:int} $uploadLimits
 */
$canSave = !$readOnly && $policyURL !== '';
$canReset = !$readOnly && $policyResetURL !== '';
//La pestaña entera, de solo lectura: la fija el archivo, o quien mira no la administra.
$policyReadOnly = !$canSave;
?>
<section class="module-view-container api-keys-admin-view" data-api-keys-admin
    data-text-losing-title="<?= escape_html(__($langGroup, 'Claves que pierden herramientas')); ?>"
    data-text-losing-intro="<?= escape_html(__($langGroup, 'Con este cambio, estas claves vivas dejan de poder usar algunas herramientas:')); ?>"
    data-text-losing-others="<?= escape_html(__($langGroup, 'Y %count% clave(s) más de usuarios que no ves.')); ?>"
    data-text-losing-confirm="<?= escape_html(__($langGroup, 'Guardar igualmente')); ?>"
    data-text-usage="<?= escape_html(__($langGroup, 'Uso: %minute% de %maxMinute% llamadas en este minuto y %day% de %maxDay% hoy.')); ?>">

    <div class="limiter-content">

        <?php
            $helpController->_render('panel/built-in/content/page-header.php', [
                'title' => $title,
                'description' => $description,
            ]);
        ?>

        <?php if ($uncovered !== []): ?>
        <div class="ui warning message" data-api-keys-uncovered>
            <p><strong><?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Herramientas que hoy nadie puede usar desde fuera')); ?></strong></p>
            <ul class="list">
                <?php foreach ($uncovered as $item): ?>
                <li><?= escape_html(strReplaceTemplate($policyReadOnly ? __(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Ningún tipo que puede crear claves puede usar «%tool%».') : ($policy['factory'] ? __(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Ningún tipo que puede crear claves puede usar «%tool%». Para usarla, permite crear claves a %types%.') : __(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Ningún tipo que puede crear claves puede usar «%tool%». Para usarla, permite crear claves a %types% y marca la herramienta en su fila.')), ['%tool%' => $item['tool'], '%types%' => implode(' ' . __(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'o') . ' ', $item['types'])])); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <div class="ui secondary pointing menu tabs-controls">
            <div class="active item" data-tab="keys"><?= escape_html(__($langGroup, 'Claves')); ?></div>
            <div class="item" data-tab="policy"><?= escape_html(__($langGroup, 'Qué puede cada tipo')); ?></div>
        </div>

        <div class="ui tab active" data-tab="keys">

            <?php if (!$hasTable): ?>
            <div class="ui warning message">
                <p><?= escape_html(__($langGroup, 'Las claves de API todavía no están instaladas en la base de datos de esta instalación: falta aplicar su actualización.')); ?></p>
                <p><small class="ui muted text">(<?= escape_html($updateFile); ?>)</small></p>
            </div>
            <?php else: ?>
            <div class="ui info message">
                <p><?= escape_html(__($langGroup, 'Hoy estas claves dan acceso a las herramientas del MCP de la plataforma.')); ?></p>
                <p><?= escape_html($seesAll ? __($langGroup, 'Ves las claves de todos los usuarios.') : __($langGroup, 'Ves tus claves y las de los usuarios de rango inferior al tuyo.')); ?></p>
            </div>

            <div class="ui fluid card container-standard-table">
                <table url="<?= escape_html($processTableLink); ?>" class="ui selectable very basic table content-table" data-search-placeholder="<?= escape_html(__($langGroup, 'Nombre, dueño o herramienta')); ?>" data-api-keys-table>
                    <thead>
                        <tr>
                            <th><?= escape_html(__($langGroup, 'N.º y nombre')); ?></th>
                            <th><?= escape_html(__($langGroup, 'Dueño')); ?></th>
                            <th><?= escape_html(__($langGroup, 'Herramientas')); ?></th>
                            <th class-name="collapsing" order="false" search="false"><?= escape_html(__($langGroup, 'Estado')); ?></th>
                            <th class-name="collapsing" search="false"><?= escape_html(__($langGroup, 'Caducidad')); ?></th>
                            <th class-name="collapsing" search="false"><?= escape_html(__($langGroup, 'Último uso')); ?></th>
                            <th class-name="collapsing" search="false"><?= escape_html(__($langGroup, 'Creada')); ?></th>
                            <th class-name="collapsing right aligned" order="false" search="false"><?= escape_html(__($langGroup, 'Acciones')); ?></th>
                        </tr>
                    </thead>
                </table>
            </div>

            <div class="ui modal" data-api-key-activity-modal>
                <div class="header"><?= escape_html(__($langGroup, 'Actividad de la clave')); ?> <span data-api-key-activity-title></span></div>
                <div class="content">
                    <p data-api-key-activity-usage></p>
                    <table class="ui very basic table">
                        <thead>
                            <tr>
                                <th class="collapsing"><?= escape_html(__($langGroup, 'Fecha')); ?></th>
                                <th><?= escape_html(__($langGroup, 'Qué pasó')); ?></th>
                            </tr>
                        </thead>
                        <tbody data-api-key-activity-rows></tbody>
                    </table>
                    <p class="ui muted text" data-api-key-activity-empty hidden><?= escape_html(__($langGroup, 'Esta clave no tiene actividad anotada.')); ?></p>
                </div>
                <div class="actions">
                    <button type="button" class="ui basic cancel button"><?= escape_html(__($langGroup, 'Cerrar')); ?></button>
                </div>
            </div>
            <?php endif; ?>

        </div>

        <div class="ui tab" data-tab="policy">

            <?php if ($policyURL === '' && !$readOnly): ?>
            <div class="ui message" data-api-keys-policy-read-only>
                <p><?= escape_html(__($langGroup, 'Qué puede cada tipo lo decide quien administra la política de claves. Aquí puedes consultarlo, no cambiarlo.')); ?></p>
            </div>
            <?php endif; ?>
            <?php if ($readOnly): ?>
            <div class="ui warning message">
                <p><?= escape_html(__($langGroup, 'La política de claves la fija la configuración del servidor de esta instalación: aquí solo se puede consultar.')); ?></p>
            </div>
            <?php elseif ($policy['factory']): ?>
            <div class="ui info message">
                <p><strong><?= escape_html(__($langGroup, 'Sin guardar: rige lo de fábrica.')); ?></strong></p>
                <p><?= escape_html(__($langGroup, 'Solo root crea claves, y cada tipo puede llevar las herramientas que le dan sus permisos. Lo marcado abajo es lo que hoy concede la fábrica.')); ?></p>
            </div>
            <?php elseif ($policy['equalsFactory']): ?>
            <div class="ui info message">
                <p><strong><?= escape_html(__($langGroup, 'Guardada: hoy concede lo mismo que la de fábrica.')); ?></strong></p>
                <p><?= escape_html(__($langGroup, 'Manda la política guardada: una herramienta nueva o un permiso que se dé más adelante no se conceden solos, como sí haría la de fábrica.')); ?></p>
            </div>
            <?php else: ?>
            <div class="ui info message">
                <p><strong><?= escape_html(__($langGroup, 'Guardada: distinta de la de fábrica.')); ?></strong></p>
                <p><?= escape_html(__($langGroup, 'Manda lo marcado abajo: lo que no está marcado no se concede.')); ?></p>
            </div>
            <?php endif; ?>

            <form class="ui form initial" action="<?= escape_html($policyURL); ?>" method="POST" data-api-keys-policy-form data-content-form>
                <input type="hidden" name="dryRun" value="no" data-api-keys-dry-run>

                <div class="container-standard-form">
                    <?php if ($policy['tools'] === []): ?>
                    <div class="ui message">
                        <p><?= escape_html(__($langGroup, 'Ahora mismo no hay herramientas para programas externos.')); ?></p>
                    </div>
                    <?php endif; ?>

                    <div class="form-section-title"><?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Subidas de archivos')); ?></div>
                    <p><small class="ui muted text"><?= escape_html(strReplaceTemplate(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Cuando una herramienta lleva archivos, el programa recibe un enlace de un solo uso para subirlos. El techo lo pone PHP en esta instalación: %ceiling% MB por archivo (y el servidor web puede poner otro).'), ['%ceiling%' => (string) $uploadLimits['ceilingMegabytes']])); ?></small></p>
                    <div class="two fields">
                        <div class="field">
                            <label for="api-keys-max-upload"><?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Tamaño máximo de cada archivo (MB)')); ?></label>
                            <input type="number" id="api-keys-max-upload" name="maxUploadMegabytes" min="<?= (int) $uploadLimits['minMegabytes']; ?>" max="<?= (int) $uploadLimits['ceilingMegabytes']; ?>" step="1" value="<?= (int) $uploadLimits['maxUploadMegabytes']; ?>"<?= $policyReadOnly ? ' disabled' : ''; ?>>
                        </div>
                        <div class="field">
                            <label for="api-keys-ticket-ttl"><?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Vida del enlace de subida (minutos)')); ?></label>
                            <input type="number" id="api-keys-ticket-ttl" name="ticketTtlMinutes" min="<?= (int) $uploadLimits['minMinutes']; ?>" max="<?= (int) $uploadLimits['maxMinutes']; ?>" step="1" value="<?= (int) $uploadLimits['ticketTtlMinutes']; ?>"<?= $policyReadOnly ? ' disabled' : ''; ?>>
                        </div>
                    </div>

                    <?php foreach ($policy['types'] as $type): ?>
                    <?php $rowReadOnly = $policyReadOnly || $type['locked']; ?>
                    <div class="form-section-title"><?= escape_html($type['name']); ?></div>
                    <?php if ($type['frozen']): ?>
                    <p><small class="ui muted text" data-api-keys-frozen-type><?= escape_html(__($langGroup, 'Tipo que el proyecto ya no crea: sus claves conservan lo que tienen')); ?></small></p>
                    <?php elseif ($type['locked'] && !$policyReadOnly): ?>
                    <p><small class="ui muted text"><?= escape_html(__($langGroup, 'Solo root cambia esta fila.')); ?></small></p>
                    <?php endif; ?>
                    <input type="hidden" name="types[]" value="<?= (int) $type['code']; ?>">
                    <div class="field">
                        <div class="ui toggle checkbox<?= $rowReadOnly ? ' disabled' : ''; ?>">
                            <input type="checkbox" id="api-keys-creator-<?= (int) $type['code']; ?>" name="creators[]" value="<?= (int) $type['code']; ?>"<?= $type['canCreate'] ? ' checked' : ''; ?><?= $rowReadOnly ? ' disabled' : ''; ?>>
                            <label for="api-keys-creator-<?= (int) $type['code']; ?>"><?= escape_html(__($langGroup, 'Puede crear claves')); ?></label>
                        </div>
                    </div>
                    <div class="grouped fields">
                        <?php foreach ($type['tools'] as $tool): ?>
                        <?php $toolID = 'api-keys-tool-' . (int) $type['code'] . '-' . $tool['key']; ?>
                        <div class="field">
                            <div class="ui checkbox<?= $rowReadOnly || !$tool['allowed'] ? ' disabled' : ''; ?>">
                                <input type="checkbox" id="<?= escape_html($toolID); ?>" name="grantable[<?= (int) $type['code']; ?>][]" value="<?= escape_html($tool['key']); ?>"<?= $tool['checked'] ? ' checked' : ''; ?><?= $rowReadOnly || !$tool['allowed'] ? ' disabled' : ''; ?>>
                                <label for="<?= escape_html($toolID); ?>">
                                    <?= escape_html($tool['title']); ?>
                                    <?php if (!$tool['allowed']): ?>
                                    <small class="ui muted text">(<?= escape_html(__($langGroup, 'su tipo no tiene permiso para esta herramienta')); ?>)</small>
                                    <?php endif; ?>
                                </label>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php
                    $policySecondaryActions = $canReset && !$policy['factory'] ? [
                        [
                            'text' => __($langGroup, 'Volver a lo de fábrica'),
                            'attributes' => [
                                'data-api-keys-policy-reset' => $policyResetURL,
                                'data-confirmation-message' => __($langGroup, '¿Volver a lo de fábrica? Se borra la política guardada y cada tipo vuelve a poder lo que le dan sus permisos.'),
                            ],
                        ],
                    ] : [];
                ?>
                <?php if ($canSave): ?>
                <?php
                    $helpController->_render('panel/built-in/content/form-action-bar.php', [
                        'saveText' => __($langGroup, 'Guardar'),
                        'secondaryActions' => $policySecondaryActions,
                    ]);
                ?>
                <?php elseif ($policySecondaryActions !== []): ?>
                <?php //Sin guardar, la pieza no sirve: siempre pinta «Guardar». ?>
                <div class="actions form-action-bar">
                    <button type="button" class="ui basic button" data-api-keys-policy-reset="<?= escape_html($policyResetURL); ?>" data-confirmation-message="<?= escape_html($policySecondaryActions[0]['attributes']['data-confirmation-message']); ?>"><?= escape_html($policySecondaryActions[0]['text']); ?></button>
                </div>
                <?php endif; ?>
            </form>

        </div>

    </div>

</section>
