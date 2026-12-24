<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");

/**
 * @var string $langGroup
 * @var string $actionURL
 * @var string $title
 * @var string $description
 * @var string $indexLink
 * @var \PiecesPHP\AdminPanel\Controllers\HelperController $helpController El que pinta las piezas del panel.
 */
use PiecesPHP\AI\AICapability;
use PiecesPHP\AI\AICapabilityRegistry;
use PiecesPHP\AI\AIGateway;
use PiecesPHP\AI\Providers\AIProviderCatalog;
use PiecesPHP\AI\Providers\AIProviderRegistry;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\UserSystem\ORM\UsersModel;
?>
<section class="module-view-container ai-view">

    <?php
        //La cabecera del diseño de contenidos (diseno/02-configuracion.md §2.1).
        $helpController->_render('panel/built-in/content/page-header.php', [
            'title' => $title,
            'description' => $description,
        ]);

        //Root no se ofrece: siempre puede (AIGateway::denialReason()). El tipo que ya no se crea no es una opción: con
        //usuarios sale aparte, de solo lectura; sin ellos, no sale. Guardar conserva lo suyo (H784, aiCenterFromInput()).
        $userTypeRows = \PiecesPHP\UserSystem\UserTypesInUse::rows(UsersModel::getTypesUser());
        $userTypesOptions = array_diff_key($userTypeRows['painted'], array_flip($userTypeRows['frozen']), [UsersModel::TYPE_USER_ROOT => true]);
        $frozenUserTypes = array_intersect_key($userTypeRows['painted'], array_flip($userTypeRows['frozen']));
        $periodOptions = [
            AICapability::PERIOD_ACCUMULATED => __($langGroup, 'Acumulado'),
            AICapability::PERIOD_MONTHLY => __($langGroup, 'Mensual'),
            AICapability::PERIOD_EVERY_DAYS => __($langGroup, 'Cada N días'),
            AICapability::PERIOD_EVERY_MONTHS => __($langGroup, 'Cada N meses'),
        ];
        $resetURL = SettingsController::allowedRoute('integrations-ai-usage-reset') ? (string) SettingsController::routeName('integrations-ai-usage-reset') : '';
        $tokensLimitElement = new \PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper(\PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper::CONTENT_TOKENS_LIMIT);
        $tokensLimitName = $tokensLimitElement->userSetContentName();
        $tokensLimitAction = \PiecesPHP\BuiltIn\Helpers\Controllers\GenericContentController::allowedRoute('actions-edit') ? (string) \PiecesPHP\BuiltIn\Helpers\Controllers\GenericContentController::routeName('actions-edit') : '';
        //La línea del consumo: el JS la rehace tras «Reiniciar el contador» con las mismas plantillas.
        $usageTemplate = __($langGroup, 'Consumo de este periodo: %usage% tokens, desde %start%.');
        $usageQuotaTemplate = __($langGroup, 'Consumo de este periodo: %usage% tokens de %quota%, desde %start%.');
    ?>

    <form action="<?= $actionURL; ?>" method="POST" class="ui form initial ai segment" data-content-form>

        <?php //Tres pestañas dentro del formulario: un solo «Guardar» debajo guarda lo de las tres (ai.js salta a la del campo que falla). ?>
        <div class="ui secondary pointing menu tabs-controls content-tabs" data-ai-tabs>
            <a class="active item" data-tab="general"><i class="power off icon" aria-hidden="true"></i><?= __($langGroup, 'General'); ?></a>
            <a class="item" data-tab="proveedores"><i class="plug icon" aria-hidden="true"></i><?= __($langGroup, 'Proveedores'); ?></a>
            <a class="item" data-tab="funciones"><i class="th list icon" aria-hidden="true"></i><?= __($langGroup, 'Funciones'); ?></a>
            <a class="item" data-tab="registro"><i class="list alternate outline icon" aria-hidden="true"></i><?= __($langGroup, 'Registro'); ?></a>
        </div>

        <div class="ui active tab" data-tab="general">
        <section aria-labelledby="ai-center-title">
            <?php
                $helpController->_render('panel/built-in/content/section-header.php', [
                    'id' => 'ai-center-title',
                    'title' => __($langGroup, 'La inteligencia artificial'),
                ]);
                $helpController->_render('panel/built-in/content/toggle-field.php', [
                    'id' => 'ai-center-enabled',
                    'inputName' => AIGateway::CONFIG_NAME . '[enabled]',
                    'label' => __($langGroup, 'IA activada'),
                    'description' => __($langGroup, 'Apagada, ninguna función de IA llama a un proveedor.'),
                    'checked' => AIGateway::isEnabled(),
                    'attributes' => ['data-ai-toggle' => ''],
                ]);
            ?>
        </section>
        </div>

        <div class="ui tab" data-tab="proveedores">
        <?php
            $records = AIProviderRegistry::all();
            $pendingConverted = AIProviderRegistry::convertedPending();
            //Las claves escritas: las guardadas y, sin la conversión escrita, las de antes de los convertidos (solo sus 4 últimos).
            $savedKeys = AIProviderRegistry::keys() + array_filter(array_map(fn(array $converted): string => $converted['key'], $pendingConverted), fn(string $key): bool => $key !== '');
            $typeOptions = array_map(fn(array $type): string => $type['name'], AIProviderCatalog::TYPES);
            $typeOptions[AIProviderCatalog::TYPE_CUSTOM] = __($langGroup, 'Personalizado');
            //Las listas de modelos de cada registro, para el desplegable de cada función y de «Probar» (ai.js, sin pedir nada).
            $modelLists = [];
            foreach ($records as $record) {
                $chatModels = AIGateway::providerModels($record, AIProviderCatalog::CAPABILITY_CHAT);
                $modelLists[$record->id()] = [
                    'chat' => $chatModels['models'],
                    'speech' => AIGateway::providerModels($record, AIProviderCatalog::CAPABILITY_SPEECH)['models'],
                    'remembered' => $record->models(),
                    'source' => $chatModels['source'],
                    'fetchedAt' => $chatModels['fetchedAt'],
                    'fallbackMeasured' => (string) (AIProviderCatalog::get($record->type())['fallbackMeasured'] ?? ''),
                ];
            }
            $providerListTemplate = __($langGroup, 'Lista del proveedor, actualizada el %fecha%');
            $fallbackListTemplate = __($langGroup, 'Lista de respaldo (documentación del %fecha%)');
            $modelsSourceText = fn(array $list): string => $list['source'] === 'provider'
                ? strReplaceTemplate($providerListTemplate, ['%fecha%' => SettingsController::aiPeriodStartText((string) $list['fetchedAt'])])
                : strReplaceTemplate($fallbackListTemplate, ['%fecha%' => SettingsController::aiPeriodStartText($list['fallbackMeasured'] . ' 00:00:00')]);
            $modelsURL = SettingsController::allowedRoute('integrations-ai-provider-models') ? (string) SettingsController::routeName('integrations-ai-provider-models') : '';
            //Por tipo, lo que ai.js necesita para rehacer las opciones de «Funciones» sin recargar: nombre, capacidades e intensidades.
            $effortLabels = ['' => __(SettingsController::LANG_GROUP, 'La de fábrica del modelo'), 'minimal' => __(SettingsController::LANG_GROUP, 'Mínima'), 'low' => __(SettingsController::LANG_GROUP, 'Baja'), 'medium' => __(SettingsController::LANG_GROUP, 'Media'), 'high' => __(SettingsController::LANG_GROUP, 'Alta')];
            $typesForScript = [];
            foreach ($typeOptions as $typeKey => $typeName) {
                $typesForScript[$typeKey] = ['name' => $typeName, 'capabilities' => AIProviderCatalog::get($typeKey)['capabilities'] ?? [], 'efforts' => AIProviderCatalog::reasoningEfforts($typeKey)];
            }
        ?>
        <section aria-labelledby="ai-provider-title" data-ai-providers data-test-url="<?= escape_html(SettingsController::allowedRoute('integrations-ai-provider-test') ? (string) SettingsController::routeName('integrations-ai-provider-test') : ''); ?>" data-models-url="<?= escape_html($modelsURL); ?>" data-ai-models="<?= escape_html((string) json_encode($modelLists, \JSON_UNESCAPED_UNICODE)); ?>" data-other-text="<?= escape_html(__($langGroup, 'Otro…')); ?>" data-provider-list-template="<?= escape_html($providerListTemplate); ?>" data-ai-types="<?= escape_html((string) json_encode($typesForScript, \JSON_UNESCAPED_UNICODE)); ?>" data-ai-effort-labels="<?= escape_html((string) json_encode($effortLabels, \JSON_UNESCAPED_UNICODE)); ?>">
            <?php
                $helpController->_render('panel/built-in/content/section-header.php', [
                    'id' => 'ai-provider-title',
                    'title' => __($langGroup, 'Proveedores'),
                    'description' => __($langGroup, 'Cada proveedor con su sobrenombre y de dónde sale su clave; cada función elige el suyo abajo. La clave escrita no se vuelve a enseñar.'),
                ]);
            ?>

            <input type="hidden" name="<?= escape_html(AIGateway::CONFIG_NAME); ?>[providers_sent]" value="1">
            <?php //Solo este formulario escribe la conversión: uno de una versión anterior no manda converted_sent. ?>
            <input type="hidden" name="<?= escape_html(AIGateway::CONFIG_NAME); ?>[converted_sent]" value="1">
            <div data-ai-providers-list>
                <?php //Los convertidos de la configuración de antes salen como filas normales: guardar los escribe. ?>
                <?php $savedProviders = array_values($records); ?>
                <?php $savedProviderIds = array_keys(SettingsController::aiProviderEntries()); ?>
                <?php $savedEntries = SettingsController::aiProviderEntries() + array_map(fn(array $converted): array => $converted['entry'], $pendingConverted); ?>
                <?php foreach ($savedProviders as $position => $record): ?>
                <?php $entry = $savedEntries[$record->id()] ?? ['id' => $record->id(), 'type' => $record->type(), 'alias' => $record->alias()]; ?>
                <?php $index = (string) $position; ?>
                <?php include __DIR__ . '/ai-provider-row.php'; ?>
                <?php endforeach; ?>
            </div>
            <?php if ($savedProviders === []): ?>
            <p class="ui muted text" data-ai-providers-empty><?= __($langGroup, 'Todavía no hay proveedores guardados.'); ?></p>
            <?php endif; ?>
            <?php $entry = []; ?>
            <?php $savedProviderIds = $savedProviderIds ?? []; ?>
            <?php $index = '__INDEX__'; ?>
            <template data-ai-provider-template><?php include __DIR__ . '/ai-provider-row.php'; ?></template>
            <button type="button" class="ui basic button" data-ai-provider-add data-next-index="<?= count($savedProviders); ?>"><i class="plus icon" aria-hidden="true"></i><?= __($langGroup, 'Añadir proveedor'); ?></button>
        </section>
        </div>

        <div class="ui tab" data-tab="funciones">
        <section aria-labelledby="ai-capabilities-title">
            <?php
                $helpController->_render('panel/built-in/content/section-header.php', [
                    'id' => 'ai-capabilities-title',
                    'title' => __($langGroup, 'Funciones'),
                ]);
            ?>
            <?php $firstCapability = true; ?>
            <?php foreach (AICapabilityRegistry::all() as $capabilityKey => $capability): ?>
            <?php if (!$firstCapability): ?>
            <div class="ui divider"></div>
            <?php endif; ?>
            <?php
                $firstCapability = false;
                $settings = AIGateway::settingsFor($capabilityKey);
                $field = AIGateway::CONFIG_NAME . '[capabilities][' . $capabilityKey . ']';
                $idBase = 'ai-capability-' . $capabilityKey;
                $periodStart = AIGateway::periodStart($capabilityKey);
                try {
                    $usage = AIGateway::usage($capabilityKey);
                } catch (\Throwable $e) {
                    log_exception($e);
                    $usage = null;
                }
                $usageText = $usage === null
                    ? __($langGroup, 'El consumo no está disponible.')
                    : strReplaceTemplate($settings['quota'] > 0 ? $usageQuotaTemplate : $usageTemplate, [
                    '%usage%' => (string) $usage,
                    '%quota%' => (string) $settings['quota'],
                    '%start%' => SettingsController::aiPeriodStartText($periodStart),
                ]);
            ?>
            <section class="ai-capability" aria-labelledby="<?= escape_html($idBase); ?>-title" data-ai-capability="<?= escape_html($capabilityKey); ?>">
                <h3 class="ui header" id="<?= escape_html($idBase); ?>-title"><?= escape_html($capability->name()); ?></h3>
                <?php
                    $helpController->_render('panel/built-in/content/toggle-field.php', [
                        'id' => $idBase . '-enabled',
                        'inputName' => $field . '[enabled]',
                        'label' => __($langGroup, 'Activada'),
                        'checked' => $settings['enabled'],
                        'attributes' => ['data-ai-toggle' => ''],
                    ]);
                ?>
                <div class="two fields">
                    <div class="field">
                        <label for="<?= escape_html($idBase); ?>-users"><?= __($langGroup, 'Quién la usa'); ?></label>
                        <select id="<?= escape_html($idBase); ?>-users" name="<?= escape_html($field); ?>[userTypes][]" class="ui fluid dropdown" multiple data-ai-user-types>
                            <?= array_to_html_options($userTypesOptions, $settings['userTypes'], true); ?>
                        </select>
                        <div class="description"><?= __($langGroup, 'Root siempre puede.'); ?></div>
                        <?php foreach ($frozenUserTypes as $frozenCode => $frozenName): ?>
                        <div class="field" data-ai-frozen-type="<?= (int) $frozenCode; ?>">
                            <div class="ui disabled checkbox">
                                <input type="checkbox" id="<?= escape_html($idBase); ?>-frozen-<?= (int) $frozenCode; ?>"<?= in_array((int) $frozenCode, $settings['userTypes'], true) ? ' checked' : ''; ?> disabled>
                                <label for="<?= escape_html($idBase); ?>-frozen-<?= (int) $frozenCode; ?>"><?= escape_html($frozenName); ?></label>
                            </div>
                            <p><small class="ui muted text"><?= escape_html(__(\PiecesPHP\Settings\Controllers\SettingsController::LANG_GROUP, 'Tipo que el proyecto ya no crea: conserva el acceso que tenga')); ?></small></p>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($capabilityKey === \PiecesPHP\Mcp\Assistant::CAPABILITY): ?>
                    <?php //Dónde se abre la ventana del chat (ADR 0075): los valores del componente del tema. ?>
                    <div class="field">
                        <label for="<?= escape_html($idBase); ?>-position"><?= __($langGroup, 'Posición de la ventana'); ?></label>
                        <select id="<?= escape_html($idBase); ?>-position" name="<?= escape_html($field); ?>[position]" class="ui fluid selection dropdown" data-ai-assistant-position>
                            <?= array_to_html_options(SettingsController::aiAssistantPositionOptions(), \PiecesPHP\Mcp\Assistant::position()); ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="<?= escape_html($idBase); ?>-forget"><?= __($langGroup, 'Olvidar la conversación tras (minutos)'); ?></label>
                        <input type="number" id="<?= escape_html($idBase); ?>-forget" name="<?= escape_html($field); ?>[forgetAfterMinutes]" min="<?= \PiecesPHP\Mcp\Assistant::FORGET_AFTER_MINUTES_MIN; ?>" max="<?= \PiecesPHP\Mcp\Assistant::FORGET_AFTER_MINUTES_MAX; ?>" step="1" value="<?= \PiecesPHP\Mcp\Assistant::forgetAfterMinutes(); ?>" aria-describedby="<?= escape_html($idBase); ?>-forget-description">
                        <div class="description" id="<?= escape_html($idBase); ?>-forget-description"><?= __($langGroup, 'La conversación se guarda en el navegador de cada persona y se olvida tras ese tiempo sin usarla.'); ?></div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php
                    //La selección EFECTIVA: sin la conversión escrita, la de antes ya rellena (guardar la deja explícita).
                    $selection = AIGateway::effectiveSelectionFor($capabilityKey);
                    //Los que saben lo que pide la función: chat y, si usa herramientas, herramientas.
                    $isSpeech = $capability->providerType() === AICapability::PROVIDER_SPEECH;
                    $choices = ['' => __($langGroup, 'Ninguno (la función no está disponible)')];
                    foreach ($records as $record) {
                        $fits = $isSpeech ? $record->supports(AIProviderCatalog::CAPABILITY_SPEECH) : $record->supports(AIProviderCatalog::CAPABILITY_CHAT) && (!$capability->usesTools() || $record->supports(AIProviderCatalog::CAPABILITY_TOOLS));
                        if ($fits) {
                            $choices[$record->id()] = $record->alias() . ' (' . ($record->type() === AIProviderCatalog::TYPE_CUSTOM ? __($langGroup, 'Personalizado') : AIProviderCatalog::TYPES[$record->type()]['name']) . ')';
                        }
                    }
                    $currentModel = (string) ($selection['model'] ?? '');
                ?>
                <div class="two fields">
                    <div class="field">
                        <label for="<?= escape_html($idBase); ?>-provider"><?= __($langGroup, 'Proveedor'); ?></label>
                        <select id="<?= escape_html($idBase); ?>-provider" name="<?= escape_html($field); ?>[provider]" class="ui fluid selection dropdown" data-ai-capability-provider data-ai-needs="<?= escape_html($isSpeech ? AIProviderCatalog::CAPABILITY_SPEECH : ($capability->usesTools() ? AIProviderCatalog::CAPABILITY_TOOLS : AIProviderCatalog::CAPABILITY_CHAT)); ?>">
                            <?= array_to_html_options($choices, $selection['provider'] ?? ''); ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="<?= escape_html($idBase); ?>-model"><?= __($langGroup, 'Modelo'); ?></label>
                        <?php //Las opciones las pone ai.js con las listas de la página; «Otro…» enseña el campo de texto. ?>
                        <select id="<?= escape_html($idBase); ?>-model" name="<?= escape_html($field); ?>[model]" class="ui fluid search selection dropdown" data-ai-model-select data-ai-model-capability="<?= escape_html($isSpeech ? AIProviderCatalog::CAPABILITY_SPEECH : AIProviderCatalog::CAPABILITY_CHAT); ?>" data-ai-model-provider="<?= escape_html((string) ($selection['provider'] ?? '')); ?>" data-current="<?= escape_html($currentModel); ?>" aria-describedby="<?= escape_html($idBase); ?>-model-description">
                            <?php if ($currentModel !== ''): ?>
                            <option value="<?= escape_html($currentModel); ?>" selected><?= escape_html($currentModel); ?></option>
                            <?php endif; ?>
                        </select>
                        <input type="text" value="" autocomplete="off" spellcheck="false" aria-label="<?= escape_html(__($langGroup, 'Otro modelo')); ?>" placeholder="<?= escape_html(__($langGroup, 'Escribe el modelo')); ?>" data-ai-model-other hidden>
                        <div class="description" id="<?= escape_html($idBase); ?>-model-description"><?= __($langGroup, 'Obligatorio si eliges un proveedor.'); ?></div>
                    </div>
                </div>
                <?php if (!$isSpeech): ?>
                <?php
                    //Los valores que el catálogo declara para el tipo del proveedor elegido; vacía, no se manda nada.
                    $selectedRecord = $selection['provider'] !== null ? AIProviderRegistry::get($selection['provider']) : null;
                    $effortChoices = ['' => $effortLabels['']];
                    foreach ($selectedRecord !== null ? AIProviderCatalog::reasoningEfforts($selectedRecord->type()) : [] as $effort) {
                        $effortChoices[$effort] = $effortLabels[$effort] ?? $effort;
                    }
                    $currentEffort = $selectedRecord !== null ? (string) AIGateway::reasoningEffortFor($capabilityKey, $selectedRecord->type()) : '';
                ?>
                <div class="field">
                    <label for="<?= escape_html($idBase); ?>-reasoning"><?= __(SettingsController::LANG_GROUP, 'Intensidad de razonamiento'); ?></label>
                    <select id="<?= escape_html($idBase); ?>-reasoning" name="<?= escape_html($field); ?>[reasoningEffort]" class="ui fluid selection dropdown" data-ai-reasoning-effort aria-describedby="<?= escape_html($idBase); ?>-reasoning-description">
                        <?= array_to_html_options($effortChoices, $currentEffort); ?>
                    </select>
                    <div class="description" id="<?= escape_html($idBase); ?>-reasoning-description"><?= __(SettingsController::LANG_GROUP, 'Solo se manda si el modelo la admite. Las opciones son las del tipo del proveedor elegido.'); ?></div>
                </div>
                <?php endif; ?>
                <div class="three fields">
                    <div class="field">
                        <label for="<?= escape_html($idBase); ?>-quota"><?= __($langGroup, 'Cuota (tokens)'); ?></label>
                        <input type="number" id="<?= escape_html($idBase); ?>-quota" name="<?= escape_html($field); ?>[quota]" min="0" step="1" value="<?= (int) $settings['quota']; ?>" aria-describedby="<?= escape_html($idBase); ?>-quota-description">
                        <div class="description" id="<?= escape_html($idBase); ?>-quota-description"><?= __($langGroup, '0 = sin límite'); ?></div>
                    </div>
                    <div class="field">
                        <label for="<?= escape_html($idBase); ?>-period"><?= __($langGroup, 'Periodo'); ?></label>
                        <select id="<?= escape_html($idBase); ?>-period" name="<?= escape_html($field); ?>[period]" class="ui fluid selection dropdown" data-ai-period>
                            <?= array_to_html_options($periodOptions, $settings['period']); ?>
                        </select>
                    </div>
                    <div class="field" data-ai-period-length>
                        <label for="<?= escape_html($idBase); ?>-length">N</label>
                        <input type="number" id="<?= escape_html($idBase); ?>-length" name="<?= escape_html($field); ?>[periodLength]" min="1" step="1" value="<?= (int) $settings['periodLength']; ?>">
                    </div>
                </div>
                <div class="field">
                    <p class="ui text" data-ai-usage data-template="<?= escape_html($usageTemplate); ?>" data-template-quota="<?= escape_html($usageQuotaTemplate); ?>" data-quota="<?= (int) $settings['quota']; ?>"><?= escape_html($usageText); ?></p>
                    <?php if ($resetURL !== ''): ?>
                    <button type="button" class="ui basic button" data-ai-usage-reset="<?= escape_html($capabilityKey); ?>" data-url="<?= escape_html($resetURL); ?>" data-confirm-message="<?= escape_html(strReplaceTemplate(__($langGroup, '¿Reiniciar el contador de «%s»? Lo gastado hasta ahora se conserva, pero la cuota vuelve a contar desde cero.'), ['%s' => $capability->name()])); ?>">
                        <i class="redo icon" aria-hidden="true"></i><?= __($langGroup, 'Reiniciar el contador'); ?>
                    </button>
                    <?php endif; ?>
                </div>
            </section>
            <?php endforeach; ?>
        </section>
        </div>

        <div class="ui tab" data-tab="registro">
        <?php //El «Registro» (ADR 0077 §8): lo rinde el servidor; sus filtros son enlaces (GET), no un formulario dentro de este. ?>
        <section aria-labelledby="ai-usage-report-title">
            <?php
                $helpController->_render('panel/built-in/content/section-header.php', [
                    'id' => 'ai-usage-report-title',
                    'title' => __($langGroup, 'Registro'),
                    'description' => __($langGroup, 'Lo que ha gastado cada función, cada proveedor y cada modelo, por periodo, con su coste aproximado.'),
                ]);
                $reportGroup = (string) ($usageReportGroup ?? \PiecesPHP\AI\AIUsageReport::GROUP_CAPABILITY);
                $reportSince = (int) ($usageReportSince ?? \PiecesPHP\AI\AIUsageReport::SINCE_ALL);
                $reportGroups = [
                    \PiecesPHP\AI\AIUsageReport::GROUP_CAPABILITY => __($langGroup, 'Función'),
                    \PiecesPHP\AI\AIUsageReport::GROUP_PROVIDER => __($langGroup, 'Proveedor'),
                    \PiecesPHP\AI\AIUsageReport::GROUP_MODEL => __($langGroup, 'Modelo'),
                ];
                $reportSinces = [3 => __($langGroup, 'Últimos 3 meses'), 6 => __($langGroup, 'Últimos 6 meses'), 12 => __($langGroup, 'Últimos 12 meses'), \PiecesPHP\AI\AIUsageReport::SINCE_ALL => __($langGroup, 'Todo')];
                $reportNumber = fn(int $value): string => number_format($value, 0, ',', '.');
                //La cifra sola (la columna ya dice «≈ USD»), y «parcial» debajo: a 390 no cabe en la misma línea.
                $reportCost = function (?float $cost, bool $partial) use ($langGroup): string {
                    if ($cost === null) {
                        return '—';
                    }
                    $text = escape_html(number_format($cost, 4, ',', '.'));
                    return $partial ? $text . '<br><small class="ui muted text">' . escape_html(__($langGroup, 'parcial')) . '</small>' : $text;
                };
                $reportPeriod = fn(string $start): string => $start === \PiecesPHP\AI\Mappers\AIUsageMapper::ACCUMULATED_PERIOD_START
                    ? __($langGroup, 'Acumulado')
                    : (($date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $start)) !== false ? $date->format('d-m-Y') : $start);
            ?>
            <div class="ui vertical flex">
                <small class="ui muted text" id="ai-usage-report-group-label"><?= __($langGroup, 'Agrupar por'); ?></small>
                <div class="ui fluid mini stackable buttons" role="group" aria-labelledby="ai-usage-report-group-label">
                    <?php foreach ($reportGroups as $reportGroupValue => $reportGroupName): ?>
                    <a class="ui button<?= $reportGroup === $reportGroupValue ? ' active primary' : ''; ?>" href="<?= escape_html(SettingsController::aiUsageReportURL($reportGroupValue, $reportSince)); ?>"<?= $reportGroup === $reportGroupValue ? ' aria-current="true"' : ''; ?>><?= escape_html($reportGroupName); ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="ui hidden divider"></div>
            <div class="ui vertical flex">
                <small class="ui muted text" id="ai-usage-report-since-label"><?= __($langGroup, 'Desde'); ?></small>
                <div class="ui fluid mini stackable buttons" role="group" aria-labelledby="ai-usage-report-since-label">
                    <?php foreach ($reportSinces as $reportSinceValue => $reportSinceName): ?>
                    <a class="ui button<?= $reportSince === $reportSinceValue ? ' active primary' : ''; ?>" href="<?= escape_html(SettingsController::aiUsageReportURL($reportGroup, $reportSinceValue)); ?>"<?= $reportSince === $reportSinceValue ? ' aria-current="true"' : ''; ?>><?= escape_html($reportSinceName); ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if (is_array($usageReport ?? null) && $usageReport['providerCostMissing']): ?>
            <p class="ui text" data-ai-usage-report-cost-missing><?= __($langGroup, 'Falta la actualización 2026-11-16-coste-de-la-ia: el coste del proveedor no se cuenta.'); ?></p>
            <?php endif; ?>
            <?php if (!is_array($usageReport ?? null)): ?>
            <p class="ui text" data-ai-usage-report-error><?= __($langGroup, 'El consumo no está disponible.'); ?></p>
            <?php elseif ($usageReport['rows'] === []): ?>
            <p class="ui muted text" data-ai-usage-report-empty><?= __($langGroup, 'Todavía no hay consumo anotado en ese periodo.'); ?></p>
            <?php else: ?>
            <?php //En el móvil caben el grupo (con su periodo y su total debajo) y el coste: el resto, en el escritorio. ?>
            <table class="ui very basic very compact unstackable table" data-ai-usage-report>
                <thead>
                    <tr>
                        <th scope="col"><?= escape_html($reportGroups[$reportGroup]); ?></th>
                        <th scope="col" class="mobile hidden"><?= __($langGroup, 'Periodo'); ?></th>
                        <th scope="col" class="mobile hidden right aligned"><?= __($langGroup, 'Llamadas'); ?></th>
                        <th scope="col" class="mobile hidden right aligned"><?= __($langGroup, 'Tokens de entrada'); ?></th>
                        <th scope="col" class="mobile hidden right aligned"><?= __($langGroup, 'Tokens de salida'); ?></th>
                        <th scope="col" class="mobile hidden right aligned"><?= __($langGroup, 'Total'); ?></th>
                        <th scope="col" class="right aligned"><?= __($langGroup, '≈ USD'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($usageReport['rows'] as $reportRow): ?>
                    <tr data-ai-usage-report-row>
                        <td><?= escape_html($reportRow['label'] !== '' ? $reportRow['label'] : '—'); ?><br class="mobile only"><small class="ui muted mobile only text"><?= escape_html($reportPeriod($reportRow['periodStart']) . ' · ' . strReplaceTemplate(__($langGroup, '%n% tokens'), ['%n%' => $reportNumber($reportRow['total'])])); ?></small></td>
                        <td class="mobile hidden"><?= escape_html($reportPeriod($reportRow['periodStart'])); ?></td>
                        <td class="mobile hidden right aligned"><?= $reportNumber($reportRow['requests']); ?></td>
                        <td class="mobile hidden right aligned"><?= $reportNumber($reportRow['input']); ?></td>
                        <td class="mobile hidden right aligned"><?= $reportNumber($reportRow['output']); ?></td>
                        <td class="mobile hidden right aligned"><?= $reportNumber($reportRow['total']); ?></td>
                        <td class="right aligned"><?= $reportCost($reportRow['cost'], $reportRow['partial']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr data-ai-usage-report-totals>
                        <th scope="row"><?= __($langGroup, 'Total'); ?><br class="mobile only"><small class="ui muted mobile only text"><?= escape_html(strReplaceTemplate(__($langGroup, '%n% tokens'), ['%n%' => $reportNumber($usageReport['totals']['total'])])); ?></small></th>
                        <th class="mobile hidden"></th>
                        <th class="mobile hidden right aligned"><?= $reportNumber($usageReport['totals']['requests']); ?></th>
                        <th class="mobile hidden right aligned"><?= $reportNumber($usageReport['totals']['input']); ?></th>
                        <th class="mobile hidden right aligned"><?= $reportNumber($usageReport['totals']['output']); ?></th>
                        <th class="mobile hidden right aligned"><?= $reportNumber($usageReport['totals']['total']); ?></th>
                        <th class="right aligned"><?= $reportCost($usageReport['totals']['cost'], $usageReport['totals']['partial']); ?></th>
                    </tr>
                </tfoot>
            </table>
            <?php endif; ?>
            <p class="ui muted text" data-ai-usage-report-note><?= __($langGroup, 'El coste es aproximado: tokens por el precio que pongas a cada modelo, o el que da el proveedor. Lo que cobra el proveedor puede ser otra cosa. Las funciones con periodo acumulado tienen una sola fila: no se parten por meses.'); ?></p>
        </section>
        </div>

        <?php
            //La barra al final del formulario (§2.3), fuera de las pestañas: siempre a la vista.
            $helpController->_render('panel/built-in/content/form-action-bar.php', [
                'saveText' => __($langGroup, 'Guardar'),
                'secondaryActions' => [['text' => __($langGroup, 'Cancelar'), 'url' => $indexLink, 'icon' => 'times']],
            ]);
        ?>

    </form>

    <?php if ($tokensLimitAction !== ''): ?>
    <?php //Un formulario aparte, dentro no cabe: guarda en su propia ruta (GenericContentController). ?>
    <?php //Solo con «General» activa (ai.js lo enseña u oculta al cambiar de pestaña). ?>
    <form action="<?= escape_html($tokensLimitAction); ?>" method="POST" class="ui form initial tokens-limit segment" aria-labelledby="ai-quota-title" data-content-form data-ai-quota>
        <?php
            $helpController->_render('panel/built-in/content/section-header.php', [
                'id' => 'ai-quota-title',
                'title' => __($langGroup, 'Cuota de tokens'),
                'description' => __($langGroup, 'Solo para el informe de consumo: no limita. La cuota que limita cada función está arriba, en «Funciones».'),
            ]);
        ?>
        <input type="hidden" name="configName" value="<?= escape_html($tokensLimitName); ?>">
        <?php foreach (\PiecesPHP\Core\Config::get_allowed_langs() as $tokensLang): ?>
        <?php $tokensMultilang = $tokensLimitElement->isTranslatable($tokensLimitName); ?>
        <?php if ($tokensMultilang || $tokensLang === \PiecesPHP\Core\Config::get_default_lang()): ?>
        <div class="two fields">
            <div class="field required">
                <label><?= __(\PiecesPHP\BuiltIn\Helpers\HelpersSystemLang::LANG_GROUP, 'Límite de tokens de IA') . ($tokensMultilang ? " ({$tokensLang})" : ''); ?></label>
                <input type="number" step="1" name="<?= escape_html($tokensLimitName); ?>[<?= $tokensLang; ?>]" value="<?= escape_html((string) $tokensLimitElement->getLangData($tokensLang, $tokensLimitName, true, '')); ?>" required>
            </div>
        </div>
        <?php endif; ?>
        <?php endforeach; ?>
        <?php
            $helpController->_render('panel/built-in/content/form-action-bar.php', [
                'saveText' => __($langGroup, 'Guardar'),
            ]);
        ?>
    </form>
    <?php endif; ?>

</section>
