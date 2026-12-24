<?php

/**
 * AttachmentsPayload.php
 */

namespace PiecesPHP\Core\Forms\Attachments;

/**
 * AttachmentsPayload - Lo que envía un campo de adjuntos (panel/built-in/content/attachments-field.php y
 * AttachmentsField.js), leído del envío.
 *
 * Por adjunto, con N desde 1: `<campo>ID_N` (el que ya existe), `<campo>File_N` (el archivo, si llega uno) y
 * `<campo>Name_N`. Un índice cuenta si llegan su nombre y su archivo, o su nombre y su id. Por baja, con M desde 1:
 * `<campo>Delete_M` con el id. Aquí no se decide de quién es cada id: eso lo comprueba el AttachmentStore de la entidad.
 *
 * @package     PiecesPHP\Core\Forms\Attachments
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class AttachmentsPayload
{
    /**
     * @var string
     */
    private $field;
    /**
     * @var array<int|string,mixed>
     */
    private $post;
    /**
     * @var array<int|string,mixed>
     */
    private $files;

    /**
     * @param string $field El prefijo del campo (el `field` de la pieza)
     * @param array<int|string,mixed>|null $post Por omisión, $_POST
     * @param array<int|string,mixed>|null $files Por omisión, $_FILES
     */
    public function __construct(string $field = 'attachments', ?array $post = null, ?array $files = null)
    {
        $this->field = $field;
        $this->post = $post ?? (isset($_POST) && is_array($_POST) ? $_POST : []);
        $this->files = $files ?? (isset($_FILES) && is_array($_FILES) ? $_FILES : []);
    }

    /**
     * @return string
     */
    public function field(): string
    {
        return $this->field;
    }

    /**
     * Los adjuntos enviados, en el orden en que llegan sus nombres. Las claves son la posición del nombre en el envío
     * y no son correlativas: se usan solo para emparejar. `id` y `name` llegan tal cual (el id puede no ser entero).
     *
     * @return array<int|string, array{id: mixed, nameOnFiles: string|null, name: string, file: mixed}>
     */
    public function items(): array
    {
        //Cambiar qué índice cuenta cambia lo que se guarda: un nombre que no es texto no cuenta.
        $idPrefix = "{$this->field}ID_";
        $namePrefix = "{$this->field}Name_";
        $filePrefix = "{$this->field}File_";
        $post = $this->post;
        $files = $this->files;
        $idKeys = array_filter(array_keys($post), fn($e) => str_starts_with((string) $e, $idPrefix));
        $nameKeys = array_filter(array_keys($post), fn($e) => str_starts_with((string) $e, $namePrefix));
        $fileKeys = array_filter(array_keys($files), fn($e) => str_starts_with((string) $e, $filePrefix));
        $existsByIndex = function (string $index) use ($idPrefix, $namePrefix, $filePrefix, $idKeys, $nameKeys, $fileKeys): bool {
            $hasName = in_array("{$namePrefix}{$index}", $nameKeys);
            return ($hasName && in_array("{$filePrefix}{$index}", $fileKeys)) || ($hasName && in_array("{$idPrefix}{$index}", $idKeys));
        };
        $indexes = array_map(fn($e) => explode('_', mb_substr((string) $e, mb_strlen($namePrefix)))[0], $nameKeys);
        $items = array_map(fn(string $e) => $existsByIndex($e) ? [
            'id' => $post["{$idPrefix}{$e}"] ?? null,
            'nameOnFiles' => array_key_exists("{$filePrefix}{$e}", $files) ? "{$filePrefix}{$e}" : null,
            'name' => $post["{$namePrefix}{$e}"],
            'file' => $files["{$filePrefix}{$e}"] ?? null,
        ] : null, $indexes);
        return array_filter($items, fn($e) => $e !== null && is_string($e['name']));
    }

    /**
     * Los ids de las bajas (`<campo>Delete_M`), enteros y sin repetir, en el orden en que llegan. Lo que no es un entero
     * se descarta.
     *
     * @return list<int>
     */
    public function deletedIds(): array
    {
        $deletePrefix = "{$this->field}Delete_";
        $ids = [];
        foreach ($this->post as $key => $value) {
            if (!str_starts_with((string) $key, $deletePrefix)) {
                continue;
            }
            $id = is_int($value) ? $value : (is_string($value) ? filter_var($value, \FILTER_VALIDATE_INT) : false);
            if (is_int($id) && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

}
