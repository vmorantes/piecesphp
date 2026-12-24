<?php

/**
 * PublicationAttachmentStore.php
 */

namespace Publications\Util;

use PiecesPHP\Core\Forms\Attachments\AttachmentStore;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Statics\ProtectedUploads;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\AttachmentPublicationMapper;
use Publications\Mappers\PublicationMapper;

/**
 * PublicationAttachmentStore - Los adjuntos de una publicación en un idioma.
 *
 * Un id cuenta solo si es de esta publicación y de este idioma (getExactAttachment). Los archivos van a
 * `<carpeta de la publicación>/attachments`, con el nombre del adjunto y, fuera del idioma base, el sufijo del idioma.
 *
 * @package     Publications\Util
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublicationAttachmentStore implements AttachmentStore
{
    /**
     * Lo que acepta un adjunto: lo validan el alta y la edición, y lo anuncia el `accept` del formulario.
     */
    const ALLOWED_TYPES = [
        FileValidator::TYPE_ALL_IMAGES,
        FileValidator::TYPE_PDF,
        FileValidator::TYPE_DOC,
        FileValidator::TYPE_DOCX,
        FileValidator::TYPE_XLS,
        FileValidator::TYPE_XLSX,
    ];

    /**
     * @var PublicationMapper
     */
    private $publication;
    /**
     * @var string
     */
    private $lang;
    /**
     * @var \Closure
     */
    private $uploader;
    /**
     * Los archivos de las filas ya borradas, para purgeDeleted().
     * @var string[]
     */
    private $pendingFiles = [];

    /**
     * @param PublicationMapper $publication Ya guardada: con id y carpeta
     * @param string $lang
     * @param \Closure $uploader El handlerUpload() del controlador: (nameOnFiles, folder, currentRoute, allowedTypes, setNameByInput, name, suffixName) => ruta relativa o ''
     */
    public function __construct(PublicationMapper $publication, string $lang, \Closure $uploader)
    {
        $this->publication = $publication;
        $this->lang = $lang;
        $this->uploader = $uploader;
    }

    /**
     * El `accept` del selector de archivos, sacado de ALLOWED_TYPES: lo que anuncia es lo que el servidor acepta.
     *
     * @return string
     */
    public static function acceptAttribute(): string
    {
        $extensions = [];
        foreach (self::ALLOWED_TYPES as $type) {
            foreach (FileValidator::extensionsFor($type) as $extension) {
                $extensions[] = '.' . $extension;
            }
        }
        return implode(',', array_values(array_unique($extensions)));
    }

    /**
     * @inheritDoc
     * @return AttachmentPublicationMapper|null
     */
    public function findAttachment(int $id): ?AttachmentPublicationMapper
    {
        if ($this->publication->id === null) {
            return null;
        }
        $attachment = AttachmentPublicationMapper::getExactAttachment((int) $this->publication->id, $id, $this->lang, true);
        return $attachment instanceof AttachmentPublicationMapper && $attachment->id !== null ? $attachment : null;
    }

    /**
     * @inheritDoc
     * @return AttachmentPublicationMapper|null
     */
    public function createAttachment(string $name, ?string $nameOnFiles): ?AttachmentPublicationMapper
    {
        if ($nameOnFiles === null) {
            return null;
        }
        $attachment = new AttachmentPublicationMapper();
        $this->fillAttachment($attachment, $name);
        $file = ($this->uploader)($nameOnFiles, $attachment->folder, null, self::ALLOWED_TYPES, false, $this->fileName($name, null)); //@pcsphp-llama \Publications\Controllers\PublicationsController::handlerUpload
        if (mb_strlen((string) $file) < 1) {
            return null;
        }
        $attachment->fileLocation = $file;
        $attachment->save();
        return $attachment;
    }

    /**
     * @inheritDoc
     * @return AttachmentPublicationMapper|null
     */
    public function updateAttachment(int $id, string $name, ?string $nameOnFiles): ?AttachmentPublicationMapper
    {
        /** @var AttachmentPublicationMapper|null $attachment */
        $attachment = $this->findAttachment($id);
        if ($attachment === null) {
            return null;
        }
        $this->fillAttachment($attachment, $name);
        //Dos anexos antiguos con el mismo título comparten archivo: el que usa otra fila ni se retira ni se pisa.
        $current = $this->isShared($attachment) ? null : (string) $attachment->fileLocation;
        $file = $nameOnFiles !== null
            ? ($this->uploader)($nameOnFiles, $attachment->folder, $current, self::ALLOWED_TYPES, false, $this->fileName($name, $current)) //@pcsphp-llama \Publications\Controllers\PublicationsController::handlerUpload
            : $attachment->fileLocation;
        //Sin archivo guardado ni subido no se guarda ni el nombre.
        if (mb_strlen((string) $file) > 0) {
            $attachment->fileLocation = $file;
            $attachment->update();
        }
        return $attachment;
    }

    /**
     * @inheritDoc
     */
    public function deleteAttachment(int $id): bool
    {
        /** @var AttachmentPublicationMapper|null $attachment */
        $attachment = $this->findAttachment($id);
        if ($attachment === null) {
            return false;
        }
        /** @var \PiecesPHP\Core\Database\Database|null $database */
        $database = $attachment->getModel()->getDatabase();
        if ($database === null) {
            throw new \RuntimeException('No pudo conectarse a la base de datos');
        }
        //La condición repite el ámbito: entre findAttachment() y aquí, el id no puede pasar a ser de otra.
        /** @var \PDOStatement $statement */
        $statement = $database->prepare('DELETE FROM `' . AttachmentPublicationMapper::TABLE . '` WHERE id = :id AND publication = :publication AND lang = :lang');
        $statement->execute([':id' => $id, ':publication' => (int) $this->publication->id, ':lang' => $this->lang]);
        if ($statement->rowCount() < 1) {
            return false;
        }
        $this->pendingFiles[] = (string) $attachment->fileLocation;
        return true;
    }

    /**
     * @inheritDoc
     */
    public function purgeDeleted(): void
    {
        $files = $this->pendingFiles;
        $this->pendingFiles = [];
        foreach ($files as $fileLocation) {
            $this->deleteFile($fileLocation);
        }
    }

    /**
     * @param AttachmentPublicationMapper $attachment
     * @param string $name
     * @return void
     */
    private function fillAttachment(AttachmentPublicationMapper $attachment, string $name): void
    {
        $publicationID = $this->publication->id;
        if ($publicationID === null) {
            throw new \LogicException('Los adjuntos necesitan una publicación guardada');
        }
        $attachment->publication = $publicationID;
        $attachment->lang = $this->lang;
        $attachment->attachmentName = $name;
        $attachment->folder = $this->publication->folder . '/' . 'attachments';
    }

    /**
     * Si otra fila guarda la misma ruta que este adjunto.
     *
     * @param AttachmentPublicationMapper $attachment
     * @return bool
     */
    private function isShared(AttachmentPublicationMapper $attachment): bool
    {
        /** @var \PiecesPHP\Core\Database\ActiveRecordModel $sharing */
        $sharing = AttachmentPublicationMapper::model();
        $sharing->resetAll();
        $sharing->select('id')->where(['fileLocation' => (string) $attachment->fileLocation])->execute();
        foreach ((array) $sharing->result() as $row) {
            if (is_object($row) && (int) ($row->id ?? 0) !== (int) $attachment->id) {
                return true;
            }
        }
        return false;
    }

    /**
     * El nombre en disco, sin extensión: único entre los adjuntos de la carpeta, porque la subida sobrescribe el que ya
     * exista y dos títulos iguales se pisarían el archivo.
     *
     * @param string $name
     * @param string|null $ownLocation El archivo del propio adjunto, que puede reutilizar su nombre
     * @return string
     */
    private function fileName(string $name, ?string $ownLocation): string
    {
        $base = friendly_url($name);
        $base = ($base !== '' ? $base : 'anexo') . ($this->publication->baseLang != $this->lang ? "_{$this->lang}" : '');
        /** @var \PiecesPHP\Core\Database\ActiveRecordModel $model */
        $model = AttachmentPublicationMapper::model();
        $model->resetAll();
        $model->select('fileLocation')->where(['folder' => $this->publication->folder . '/' . 'attachments'])->execute();
        $taken = [];
        foreach ((array) $model->result() as $row) {
            $location = is_object($row) && is_string($row->fileLocation ?? null) ? $row->fileLocation : '';
            if ($location !== '' && $location !== $ownLocation) {
                $taken[pathinfo($location, \PATHINFO_FILENAME)] = true;
            }
        }
        $candidate = $base;
        for ($suffix = 2; isset($taken[$candidate]); $suffix++) {
            $candidate = "{$base}-{$suffix}";
        }
        return $candidate;
    }

    /**
     * Como FormUploadHandler al sustituir: con o sin el sufijo de lo privado, y solo dentro de la carpeta de ESTA
     * publicación. Lo que no se puede borrar se registra: la fila ya no está.
     *
     * @param string $fileLocation
     * @return void
     */
    private function deleteFile(string $fileLocation): void
    {
        $folder = is_string($this->publication->folder) ? trim($this->publication->folder) : '';
        if ($fileLocation === '' || $folder === '' || str_contains($folder, '..') || str_contains($folder, '/') || str_contains($folder, '\\')) {
            return;
        }
        //Dos adjuntos con el mismo título comparten archivo: quitar uno no deja al otro sin el suyo.
        /** @var \PiecesPHP\Core\Database\ActiveRecordModel $sharing */
        $sharing = AttachmentPublicationMapper::model();
        $sharing->resetAll();
        $sharing->select('id')->where(['fileLocation' => $fileLocation])->execute(false, 1, 1);
        if (!empty($sharing->result())) {
            return;
        }
        $attachmentsDir = realpath(append_to_path_system(append_to_path_system(append_to_path_system((string) get_config('upload_dir'), PublicationsController::UPLOAD_DIR), $folder), 'attachments'));
        [$diskFile] = ProtectedUploads::resolve(append_to_url(basepath(), $fileLocation));
        $diskFileReal = $diskFile !== null && !is_link($diskFile) ? realpath($diskFile) : false;
        if ($attachmentsDir === false || $diskFile === null || $diskFileReal === false || !str_starts_with($diskFileReal, $attachmentsDir . \DIRECTORY_SEPARATOR)) {
            return;
        }
        if (!is_writable(dirname($diskFileReal)) || !unlink($diskFile)) {
            log_exception(new \RuntimeException('No se pudo borrar el archivo del anexo: ' . $diskFileReal));
        }
    }

}
