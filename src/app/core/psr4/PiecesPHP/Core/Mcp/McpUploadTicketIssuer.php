<?php

/**
 * McpUploadTicketIssuer.php
 */

namespace PiecesPHP\Core\Mcp;

use PiecesPHP\UserSystem\UserDataPackage;

/**
 * McpUploadTicketIssuer - El emisor y almacén de los tickets de subida de la entrada externa (ADR 0102 §1). El núcleo lo
 * define y no lo implementa: no conoce la tabla. Lo implementa el módulo que sirve la entrada y se lo pasa a
 * ExternalServer::handle(); sin él, una puerta con archivos no se ve desde fuera.
 *
 * @package     PiecesPHP\Core\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
interface McpUploadTicketIssuer
{
    /**
     * Emite el ticket de una puerta con archivos pedida desde fuera: la acción NO se ha ejecutado; se ejecutará con
     * ExternalServer::completeWithFiles() cuando lleguen los archivos. Los argumentos ya pasaron el esquema y la
     * comprobación propia de la herramienta.
     *
     * @param int $keyId La clave que lo pide
     * @param UserDataPackage $owner El dueño de la clave
     * @param McpTool $tool La puerta (con McpTool::fileFields())
     * @param array<string,mixed> $arguments Los argumentos ya validados
     * @return array{ticketId:string,uploadUrl:string,uploadPage:string,fields?:list<array<string,mixed>>,expiresAt:string}|string
     * El ticket, con `fields` si el emisor recorta los campos (los topes que de verdad admitirá la subida; sin él, los de
     * McpTool::fileFields()); o, si no se emite (por ejemplo, demasiados vivos para la clave), el motivo ya traducido,
     * que vuelve al cliente como error
     */
    public function issue(int $keyId, UserDataPackage $owner, McpTool $tool, array $arguments): array|string;

    /**
     * El estado de un ticket de ESA clave, para mcp_upload_status; null si no existe o es de otra clave (la misma
     * respuesta, para no revelar los de otras).
     *
     * @param int $keyId
     * @param string $ticketId
     * @return array<string,mixed>|null
     */
    public function status(int $keyId, string $ticketId): ?array;
}
