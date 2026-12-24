<?php

/**
 * AttachmentStore.php
 */

namespace PiecesPHP\Core\Forms\Attachments;

/**
 * AttachmentStore - Los adjuntos de UNA entidad (y, si la entidad los separa, de un idioma): lo que el controlador
 * aplica de un AttachmentsPayload.
 *
 * El ámbito lo fija quien lo construye. Todo id ajeno a ese ámbito se trata como inexistente: findAttachment() da null, updateAttachment()
 * da null y deleteAttachment() da false. El controlador comprueba con findAttachment() cada baja ANTES de mover nada.
 *
 * @package     PiecesPHP\Core\Forms\Attachments
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
interface AttachmentStore
{
    /**
     * @param int $id
     * @return object|null El adjunto, o null si no existe o no es de esta entidad
     */
    public function findAttachment(int $id): ?object;

    /**
     * Sube el archivo del campo y crea el adjunto. Sin archivo no crea nada.
     *
     * @param string $name
     * @param string|null $nameOnFiles El campo en $_FILES
     * @return object|null El creado, o null si no llegó archivo
     * @throws \Exception Si la subida se rechaza o falla
     */
    public function createAttachment(string $name, ?string $nameOnFiles): ?object;

    /**
     * Renombra el adjunto y, si llega archivo, sustituye el suyo.
     *
     * @param int $id
     * @param string $name
     * @param string|null $nameOnFiles El campo en $_FILES; null, se conserva el archivo
     * @return object|null El adjunto, o null si no existe o no es de esta entidad (y entonces no toca nada)
     * @throws \Exception Si la subida se rechaza o falla
     */
    public function updateAttachment(int $id, string $name, ?string $nameOnFiles): ?object;

    /**
     * Borra la fila; su archivo espera a purgeDeleted(), para que una transacción deshecha no deje filas sin archivo.
     *
     * @param int $id
     * @return bool false si no existe o no es de esta entidad (y entonces no toca nada)
     */
    public function deleteAttachment(int $id): bool;

    /**
     * Borra los archivos de las filas que deleteAttachment() quitó: tras confirmar la transacción, nunca antes.
     *
     * @return void
     */
    public function purgeDeleted(): void;
}
