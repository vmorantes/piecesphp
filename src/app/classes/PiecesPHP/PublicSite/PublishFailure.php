<?php

/**
 * PublishFailure.php
 */

namespace PiecesPHP\PublicSite;

/**
 * PublishFailure - Un fallo de la publicación del diseño cuyo motivo se puede traducir: lleva su aviso, y su mensaje es ese en español.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublishFailure extends \RuntimeException
{

    public readonly PublishNotice $notice;

    /**
     * @param string $code Uno de PublishNotice::text()
     * @param string ...$data
     */
    public function __construct(string $code, string ...$data)
    {
        $this->notice = PublishNotice::make($code, ...$data);
        parent::__construct($this->notice->spanish());
    }
}
