<?php
/**
 * Una fecha, una fecha con hora o una hora con el calendario del tema (`calendar-js`, que configurations.js inicia al
 * cargar): el `.field` lleva el calendario y dentro va el `<input type="text">` que Fomantic espera. Nunca un control
 * nativo (`type="date"` ni sus parientes): lo vigila verify-integrity.
 *
 * Lo que llega al servidor, en el formato que escribe calendar-js (configurations.js, `configCalendar.formatter`):
 * - date: «d-m-Y». Se valida con `Validator::isDate($v, 'd-m-Y')` y se lee con
 *   `\DateTime::createFromFormat('d-m-Y H:i:s', "{$v} 00:00:00")` (PublicationsController, `publicDate`).
 * - datetime: «d-m-Y h:i A». `Validator::isDate($v, 'd-m-Y h:i A')` y `\DateTime::createFromFormat('d-m-Y h:i A', $v)`.
 * - time: «g:i A» (la hora sin cero: «h:mm A» del calendario). `\DateTime::createFromFormat('g:i A', $v)`.
 * Vacío, si no se elige nada: el servidor lo trata como ausente.
 *
 * @var string $inputName El `name` del input; sin él, no se envía. No se llama `name`: esa variable ya la lleva render().
 * @var string $label Ya traducida, con `__()`. Vacía, sin `<label>`: la pone el `.field` que la envuelve.
 * @var string $type date (por omisión), datetime o time.
 * @var \DateTimeInterface|null $value El valor inicial; null, vacío.
 * @var bool $required
 * @var string $id Opcional: enlaza la etiqueta con el input.
 * @var string $placeholder Opcional.
 * @var array<string,string> $attributes Atributos extra del input, con el filtro de RowActions::attributes(); sin los que
 *      pinta la pieza (type, name, id, value, required, autocomplete, placeholder).
 */
use PiecesPHP\Core\Utilities\Helpers\RowActions;

$inputName = isset($inputName) && is_string($inputName) ? $inputName : '';
$label = isset($label) && is_string($label) ? $label : '';
$type = isset($type) && in_array($type, ['date', 'datetime', 'time'], true) ? $type : 'date';
$value = isset($value) && $value instanceof \DateTimeInterface ? $value : null;
$required = isset($required) && $required === true;
$id = isset($id) && is_string($id) ? $id : '';
$placeholder = isset($placeholder) && is_string($placeholder) ? $placeholder : '';
//Los que pinta la pieza no se repiten ni se cambian desde fuera: un `type` de más volvería al control nativo.
$attributes = isset($attributes) && is_array($attributes) ? RowActions::attributes(array_filter($attributes, fn ($attributeValue, $attributeName): bool => is_string($attributeValue) && !in_array(strtolower((string) $attributeName), ['type', 'name', 'id', 'value', 'required', 'autocomplete', 'placeholder'], true), \ARRAY_FILTER_USE_BOTH)) : '';
$text = $value === null ? '' : $value->format(['date' => 'd-m-Y', 'datetime' => 'd-m-Y h:i A', 'time' => 'g:i A'][$type]);
?>
<div class="field<?= $required ? ' required' : ''; ?>" calendar-js calendar-type="<?= $type; ?>">
    <?php if ($label !== ''): ?>
    <label<?= $id !== '' ? ' for="' . escape_html($id) . '"' : ''; ?>><?= escape_html($label); ?></label>
    <?php endif; ?>
    <input type="text" autocomplete="off"<?= $id !== '' ? ' id="' . escape_html($id) . '"' : ''; ?><?= $inputName !== '' ? ' name="' . escape_html($inputName) . '"' : ''; ?> value="<?= escape_html($text); ?>"<?= $placeholder !== '' ? ' placeholder="' . escape_html($placeholder) . '"' : ''; ?><?= $required ? ' required' : ''; ?><?= $attributes; ?>>
</div>
