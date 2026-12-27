<?php
/**
 * @var string $message
 * @var string $field
 */
$errorField = isset($field) && is_string($field) ? $field : '';
$errorPageTitle = __('page400', '400 - Datos no válidos');
$errorCode = '';
$errorIcon = 'exclamation triangle';
$errorHeading = __('page400', 'No se pudo leer lo que enviaste');
$errorText = isset($message) && is_string($message) ? $message : '';
$errorFootnote = $errorField !== '' ? strReplaceTemplate(__('page400', 'Código 400 · Campo: ${field}'), ['${field}' => $errorField]) : __('page400', 'Código 400');
$errorActions = [['text' => __('page404', 'Volver al inicio'), 'url' => base_url()]];
require __DIR__ . '/error-page.php';
