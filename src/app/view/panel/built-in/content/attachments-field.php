<?php
/**
 * Los anexos de un formulario: el disparador de añadir, un `.attach-placeholder` por anexo y, dentro, la `<template>` de
 * los nuevos. Lo maneja `AttachmentsField` (JS), uno por contenedor; ya trae la maqueta de `.form-attachments-regular`:
 * no se envuelve en otro. La pantalla carga `statics/core/own-plugins/AttachmentsField.js` con set_custom_assets(). Descartable.
 *
 * Lo que llega al servidor (`AttachmentsField.appendTo()`), con N desde 1 por anexo enviado:
 * - existente: `<field>ID_N` (su id), `<field>File_N` solo si se cambió el archivo, `<field>Name_N` (el título);
 * - nuevo con archivo: `<field>File_N` y `<field>Name_N`; nuevo sin archivo: nada;
 * - y cada existente quitado: `<field>Delete_M`, con su propio M desde 1.
 *
 * @var string $field El prefijo del protocolo, p. ej. `attachments`. Obligatorio.
 * @var array<int,array{id?:int|null,name:string,url?:string|null,isImage?:bool,required?:bool}> $items Ya resueltos,
 * nunca un mapper. Con `id`, existente; sin él, un hueco con nombre (`required` lo hace obligatorio mientras no tenga url).
 * @var int $slots Huecos vacíos sin nombre, al final. Por omisión 0.
 * @var string $accept El `accept` de los input de archivo.
 * @var string|null $maxSizeText La línea de tamaño máximo del disparador; null, sin ella.
 * @var bool $removable El botón «Quitar» en cada anexo. Por omisión true.
 * @var array<string,string> $attributes Atributos extra del contenedor, con el filtro de RowActions::attributes(); ni
 * `class` ni `data-attachments-field`: el contenedor ya los lleva.
 */
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Utilities\Helpers\RowActions;

$langGroup = AdminPanelController::ADMIN_LANG_GROUP;
$field = isset($field) && is_string($field) ? $field : '';
$items = isset($items) && is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
$slots = isset($slots) && is_int($slots) && $slots > 0 ? $slots : 0;
$accept = isset($accept) && is_string($accept) && $accept !== '' ? $accept : 'image/*,.pdf,.doc,.docx,.xls,.xlsx';
$maxSizeText = isset($maxSizeText) && is_string($maxSizeText) && $maxSizeText !== '' ? $maxSizeText : null;
$removable = !isset($removable) || $removable !== false;
$attributes = isset($attributes) && is_array($attributes) ? RowActions::attributes(array_filter($attributes, 'is_string')) : '';

$changeText = __($langGroup, 'Cambiar');
$attachText = __($langGroup, 'Anexar');
$titleText = __($langGroup, 'Título');
$removeText = __($langGroup, 'Quitar');

for ($i = 0; $i < $slots; $i++) {
    $items[] = ['name' => ''];
}

$cards = [];
foreach ($items as $item) {
    $itemId = isset($item['id']) && is_int($item['id']) ? $item['id'] : null;
    $url = isset($item['url']) && is_string($item['url']) && $item['url'] !== '' ? $item['url'] : null;
    $cards[] = [
        'uid' => 'attach-id-' . bin2hex(random_bytes(8)),
        'id' => $itemId,
        'name' => isset($item['name']) && is_string($item['name']) ? $item['name'] : '',
        'url' => $url,
        'urlAttr' => ($item['isImage'] ?? false) === true ? 'data-image' : 'data-file',
        'required' => $url === null && ($item['required'] ?? false) === true,
    ];
}
?>
<div class="form-attachments-regular" data-attachments-field="<?= escape_html($field); ?>"<?= $attributes; ?>>

    <div class="attach-placeholder tall" data-attachments-add>
        <div class="ui top right attached basic green label">
            <i class="paperclip icon"></i>
        </div>
        <label role="button" tabindex="0">
            <div data-image="" class="image mark" data-on-change-text="<?= escape_html($changeText); ?>">
                <i class="icon upload"></i>
                <div class="caption"><?= escape_html($attachText); ?></div>
            </div>
            <div class="text">
                <div class="filename"></div>
                <div class="header">
                    <div class="title"><?= __($langGroup, 'Agregar un nuevo anexo'); ?></div>
                </div>
                <?php if ($maxSizeText !== null): ?>
                <div class="description ui muted text"><?= escape_html($maxSizeText); ?></div>
                <?php endif; ?>
            </div>
        </label>
    </div>

    <?php foreach ($cards as $card): ?>
    <div class="attach-placeholder" data-dynamic-attachment="<?= $card['uid']; ?>"<?= $card['id'] !== null ? ' data-attachment-id="' . $card['id'] . '"' : ''; ?>>
        <div class="ui top right attached basic green label">
            <i class="paperclip icon"></i>
        </div>
        <?php //La entrada de archivo mide cero: el foco del teclado va a la tarjeta, que la abre con Intro o Espacio. ?>
        <label for="<?= $card['uid']; ?>" tabindex="0">
            <div <?= $card['url'] !== null ? $card['urlAttr'] . '="' . escape_html($card['url']) . '"' : 'data-image=""'; ?> class="image" data-on-change-text="<?= escape_html($changeText); ?>">
                <i class="icon upload"></i>
                <div class="caption"><?= escape_html($attachText); ?></div>
            </div>
            <div class="text">
                <div class="filename"></div>
                <div class="header">
                    <div class="title"><?= escape_html($card['name']); ?></div>
                </div>
            </div>
        </label>
        <input<?= $card['required'] ? ' required' : ''; ?> type="file" accept="<?= escape_html($accept); ?>" id="<?= $card['uid']; ?>" tabindex="-1">
        <?php //Fuera del <label for> del archivo: dentro, un clic en el anexo caía en el título (H535). ?>
        <div class="field name">
            <label for="<?= $card['uid']; ?>-name"><?= escape_html($titleText); ?></label>
            <input type="text" attachment-name id="<?= $card['uid']; ?>-name" value="<?= escape_html($card['name']); ?>"<?= $card['name'] !== '' ? ' data-file-name="' . escape_html($card['name']) . '"' : ''; ?>>
        </div>
        <?php if ($removable): ?>
        <button type="button" class="ui small basic labeled icon button" data-attachment-remove><i class="trash alternate outline icon" aria-hidden="true"></i><?= escape_html($removeText); ?></button>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php //Los ids y el número los pone AttachmentsField al clonarla. ?>
    <template data-attachments-template>
        <div class="attach-placeholder" data-dynamic-attachment="">
            <div class="ui top right attached basic green label">
                <i class="paperclip icon"></i>
            </div>
            <label tabindex="0">
                <div data-image="" class="image" data-on-change-text="<?= escape_html($changeText); ?>">
                    <i class="icon upload"></i>
                    <div class="caption"><?= escape_html($attachText); ?></div>
                </div>
                <div class="text">
                    <div class="filename"></div>
                    <div class="header">
                        <div class="title" data-attachment-title><?= __($langGroup, 'Anexo'); ?></div>
                    </div>
                </div>
            </label>
            <input type="file" accept="<?= escape_html($accept); ?>" tabindex="-1">
            <div class="field name">
                <label><?= escape_html($titleText); ?></label>
                <input type="text" attachment-name value="">
            </div>
            <?php if ($removable): ?>
            <button type="button" class="ui small basic labeled icon button" data-attachment-remove><i class="trash alternate outline icon" aria-hidden="true"></i><?= escape_html($removeText); ?></button>
            <?php endif; ?>
        </div>
    </template>

</div>
