<?php

/**
 * DocumentFileTypes.php
 */

namespace Documents\Util;

use Documents\DocumentsLang;
use PiecesPHP\Core\Forms\FileValidator;

/**
 * DocumentFileTypes - Los tipos de archivo que admite un documento: el único sitio que lo decide para el alta, la edición
 * con archivo nuevo, el formulario y la puerta MCP con su ticket de subida.
 *
 * Los pone el proyecto en la opción `documents_allowed_types` de app/config/config.php, con claves de FileValidator. Lo ya
 * guardado no se vuelve a mirar: editar un documento sin cambiar su archivo no pasa por aquí.
 *
 * @package     Documents\Util
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class DocumentFileTypes
{
    const CONFIG_NAME = 'documents_allowed_types';

    /**
     * Los de fábrica. Ni SVG ni HTML: el navegador los abre y ejecutan sus guiones.
     */
    const DEFAULT_TYPES = [
        FileValidator::TYPE_PDF,
        FileValidator::TYPE_DOC,
        FileValidator::TYPE_DOCX,
        FileValidator::TYPE_XLS,
        FileValidator::TYPE_XLSX,
        FileValidator::TYPE_PPT,
        FileValidator::TYPE_PPTX,
        FileValidator::TYPE_ODT,
        FileValidator::TYPE_ODS,
        FileValidator::TYPE_ODP,
        FileValidator::TYPE_TXT,
        FileValidator::TYPE_CSV,
        FileValidator::TYPE_JPG,
        FileValidator::TYPE_JPEG,
        FileValidator::TYPE_PNG,
        FileValidator::TYPE_WEBP,
        FileValidator::TYPE_GIF,
        FileValidator::TYPE_ZIP,
        FileValidator::TYPE_RAR,
        FileValidator::TYPE_7Z,
    ];

    const LANG_GROUP = DocumentsLang::LANG_GROUP;

    /**
     * Si ya se avisó en este proceso de una lista que no vale.
     *
     * @var bool
     */
    private static bool $invalidLogged = false;

    /**
     * Los tipos que rigen. Sin la opción (un config.php de antes), los de fábrica; con una lista vacía o que no vale, también,
     * con un aviso por proceso en el registro de errores. La lista se lee en cada llamada.
     *
     * @return list<string> Claves de FileValidator
     */
    public static function allowed(): array
    {
        $configured = get_config(self::CONFIG_NAME);
        if ($configured === false || $configured === null) {
            return self::DEFAULT_TYPES;
        }
        //Con algo que no existe se descarta ENTERA: quedarse con el resto escondería una errata.
        $valid = is_array($configured) && $configured !== [] && array_is_list($configured)
            && count(array_filter($configured, fn (mixed $type): bool => !is_string($type) || !array_key_exists($type, FileValidator::EXTENSIONS))) === 0;
        if ($valid) {
            return array_values(array_unique($configured));
        }
        if (!self::$invalidLogged) {
            self::$invalidLogged = true;
            log_exception(new \UnexpectedValueException('La opción «' . self::CONFIG_NAME . '» no es válida: rigen los tipos de fábrica. Se admite una lista no vacía de claves de FileValidator (TYPE_*).'));
        }
        return self::DEFAULT_TYPES;
    }

    /**
     * La lista que se le da al validador en la acción y en la puerta MCP: los tipos que rigen, y que valgan por su contenido
     * los legítimos que libmagic no reconoce. Documentos los guarda y los entrega; no los abre.
     *
     * @return list<string>
     */
    public static function validatorTypes(): array
    {
        return array_merge(self::allowed(), [FileValidator::BY_CONTENT]);
    }

    /**
     * Las extensiones que rigen; vacía, cualquiera (TYPE_ANY).
     *
     * @return list<string> Sin punto
     */
    public static function extensions(): array
    {
        $types = self::allowed();
        if (in_array(FileValidator::TYPE_ANY, $types, true)) {
            return [];
        }
        return array_values(array_unique(array_merge(...array_map(fn (string $type): array => FileValidator::extensionsFor($type), $types))));
    }

    /**
     * El `accept` del campo del formulario; null con cualquiera.
     *
     * @return string|null
     */
    public static function acceptAttribute(): ?string
    {
        $extensions = self::extensions();
        return $extensions !== [] ? '.' . implode(',.', $extensions) : null;
    }

    /**
     * Las extensiones para la persona («.pdf, .docx»); null con cualquiera.
     *
     * @return string|null
     */
    public static function extensionsText(): ?string
    {
        $extensions = self::extensions();
        return $extensions !== [] ? '.' . implode(', .', $extensions) : null;
    }

    /**
     * El rechazo de una subida, con los tipos que valen si es por el tipo; por el tamaño o por otra cosa, tal cual.
     *
     * @param string $message El de FileValidator, ya traducido
     * @return string
     */
    public static function explainRejection(string $message): string
    {
        $extensions = self::extensionsText();
        if ($extensions === null || !str_contains($message, __(FileValidator::LANG_GROUP, 'Tipo de archivo inválido.'))) {
            return $message;
        }
        return trim($message) . ' ' . sprintf(__(self::LANG_GROUP, 'Tipos de archivo admitidos: %s.'), $extensions);
    }

}
