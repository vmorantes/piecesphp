<?php

/**
 * McpUploadPageView.php
 */

namespace PiecesPHP\Mcp\Controllers;

use PiecesPHP\Core\BaseController;
use PiecesPHP\Mcp\McpRoutes;

/**
 * McpUploadPageView - Pinta la página de subida de un ticket (ADR 0102 §2) para McpExternalController::uploadPage(), con
 * sus dos recursos y nada más: la página va sin el diseño del sitio ni del panel, con una CSP que solo admite lo propio.
 *
 * @package     PiecesPHP\Mcp\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class McpUploadPageView extends BaseController
{
    public function __construct()
    {
        //Sin modelo: la página no lee la base.
        parent::__construct(false);
        $this->setInstanceViewDir(__DIR__ . '/../Views/');
    }

    /**
     * El HTML de la página. Los recursos se fijan aquí, después del constructor, que vacía los de la petición.
     *
     * @param string $infoURL La de POST mcp/upload/info
     * @param string $uploadURL La de POST mcp/upload
     * @param string $ticketField El campo del secreto
     * @return string
     */
    public function page(string $infoURL, string $uploadURL, string $ticketField): string
    {
        //Ni los globales obligatorios: los de la sesión del usuario hablarían con el panel, y esta página va sin cookies.
        set_global_assets([], 'css');
        set_global_assets([], 'js');
        set_custom_assets([McpRoutes::staticRoute('css/upload-page.css')], 'css');
        set_custom_assets([McpRoutes::staticRoute('js/upload-page.js')], 'js');
        $html = $this->render('upload/page', [
            'infoURL' => $infoURL,
            'uploadURL' => $uploadURL,
            'ticketField' => $ticketField,
        ], false);
        //render() solo devuelve texto sin el eco (su tercer argumento a false); con él, nada.
        return is_string($html) ? $html : '';
    }
}
