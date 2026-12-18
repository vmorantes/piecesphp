<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");

/**
 * La página de subida de un ticket de la entrada externa del MCP (ADR 0102 §2), sin el diseño del sitio ni del panel: la
 * sirve McpExternalController::uploadPage() con una CSP estricta, así que aquí no va ni un script ni un estilo en línea.
 * El secreto lo lee upload-page.js del fragmento de la dirección; esta vista no lo ve nunca.
 *
 * @var string $infoURL
 * @var string $uploadURL
 * @var string $ticketField
 */
?>
<!DOCTYPE html>
<?php //@sin-cargador página pública sin el diseño del sitio: no pinta el cargador, y su CSP no admitiría sus estilos. ?>
<html lang="<?= escape_html((string) get_config('app_lang')); ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title><?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Subir archivos')); ?></title>
    <?php load_css(['base_url' => "", 'custom_url' => ""]) ?>
</head>

<body>

    <main class="mcp-upload" data-mcp-upload
        data-info-url="<?= escape_html($infoURL); ?>"
        data-upload-url="<?= escape_html($uploadURL); ?>"
        data-ticket-field="<?= escape_html($ticketField); ?>"
        data-text-no-ticket="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Este enlace no trae el ticket de subida. Ábrelo completo, tal como te lo dieron (incluida la parte que va tras «#»).')); ?>"
        data-text-loading="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Comprobando el enlace…')); ?>"
        data-text-network="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'No se pudo hablar con la plataforma. Comprueba la conexión y vuelve a intentarlo.')); ?>"
        data-text-unknown="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'La plataforma respondió algo inesperado. Vuelve a intentarlo en un momento.')); ?>"
        data-text-required="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Obligatorio')); ?>"
        data-text-optional="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Opcional')); ?>"
        data-text-limits="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Hasta %size%. Tipos: %types%.')); ?>"
        data-text-limits-any="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Hasta %size%.')); ?>"
        data-text-too-big="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'El archivo «%label%» pasa del tamaño máximo (%size%).')); ?>"
        data-text-missing="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Elige el archivo «%label%».')); ?>"
        data-text-omitted="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, '… (+${n} caracteres)')); ?>"
        data-text-expires="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'El enlace caduca el %date%.')); ?>"
        data-text-sending="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Subiendo los archivos… No cierres esta página.')); ?>"
        data-text-done="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Hecho. Ya puedes cerrar esta página.')); ?>"
        data-text-failed="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'No se pudo completar.')); ?>"
        data-text-spent="<?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'El enlace ya se gastó y no admite otro intento: pide la acción otra vez para recibir uno nuevo.')); ?>">

        <h1><?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Subir archivos')); ?></h1>
        <p class="mcp-upload-intro"><?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Un programa pidió hacer una acción en la plataforma que necesita estos archivos. Al subirlos, la acción se hará en nombre de quien le dio la clave a ese programa. El enlace sirve una sola vez.')); ?></p>

        <noscript>
            <p class="mcp-upload-message is-error"><?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Esta página necesita JavaScript para subir los archivos.')); ?></p>
        </noscript>

        <p class="mcp-upload-message" data-mcp-upload-message role="status" aria-live="polite"></p>

        <div class="mcp-upload-form" data-mcp-upload-form hidden>
            <h2 data-mcp-upload-title></h2>
            <ul class="mcp-upload-summary" data-mcp-upload-summary hidden></ul>
            <p class="mcp-upload-expires" data-mcp-upload-expires></p>
            <div data-mcp-upload-fields></div>
            <button type="button" data-mcp-upload-submit><?= escape_html(__(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'Subir y completar')); ?></button>
        </div>

    </main>

    <?php load_js(['base_url' => "", 'custom_url' => ""]) ?>

</body>

</html>
