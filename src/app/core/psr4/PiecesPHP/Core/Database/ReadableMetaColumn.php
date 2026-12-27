<?php

/**
 * ReadableMetaColumn.php
 */

namespace PiecesPHP\Core\Database;

use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Database\Meta\DamagedMetaNotice;
use PiecesPHP\Core\Database\Meta\ReadableMeta;

/**
 * ReadableMetaColumn - Lee la columna `meta` de una fila con lo que se pueda (ReadableMeta) y anota una vez si algo no se pudo.
 *
 * Para un mapper de EntityMapperExtensible con su constante TABLE y su propiedad $translatableProperties: leer no
 * escribe, y el siguiente guardado deja la columna entera. Un convertidor de fila a mapper usa además fillMeta(). Si una
 * meta-propiedad se guarda por su id, el mapper la nombra en metaReferences().
 *
 * @package     PiecesPHP\Core\Database
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
trait ReadableMetaColumn
{

    /**
     * Si en esta petición ya se anotó que hay `meta` que no se puede leer entera: una vez por mapper, no en cada lectura.
     *
     * @var bool
     */
    private static bool $damagedMetaReported = false;

    /**
     * El mapper sin fila de metaFromRow(): solo se le leen sus meta-propiedades.
     *
     * @var self|null
     */
    private static ?self $emptyMapper = null;

    /**
     * Al cargar la fila, `meta` llega como texto: se lee con lo que se pueda, y el resto, por omisión.
     *
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public function __set($name, $value)
    {
        parent::__set($name, $name === $this->metaColumnName && is_string($value) ? $this->readableMeta($value) : $value);
    }

    /**
     * Las meta-propiedades que se guardan por su id: solo se mira que lo parezca, no que exista.
     *
     * @return string[]
     */
    protected static function metaReferences(): array
    {
        return [];
    }

    /**
     * Lo que vale una meta-propiedad si ella, o la `meta` entera, no se puede leer, cuando no es lo mismo que si faltara.
     *
     * @return array<string,mixed>
     */
    protected static function metaWhenUnreadable(): array
    {
        return [];
    }

    /**
     * La `meta` de una fila, siempre legible. No escribe en la base.
     *
     * @param mixed $value Como está en la fila
     * @return \stdClass
     */
    private function readableMeta(mixed $value): \stdClass
    {
        $properties = $this->getMetaProperties();
        //Solo los campos de texto que el mapper traduce: lo demás que haya en un idioma puede ser una lista a propósito.
        $textFields = array_filter($this->translatableProperties, fn (string $field): bool => in_array($this->fields[$field]['type'] ?? null, ['string', 'text', 'varchar', 'mediumtext', 'longtext'], true));
        [$meta, $damaged] = ReadableMeta::from($value, $properties, self::metaReferences(), self::metaWhenUnreadable(), ['langData' => array_values($textFields)]);
        //El idioma base solo vale como texto, igual que en baseLangForSQL().
        if (isset($meta->baseLang) && !is_string($meta->baseLang) && isset($properties['baseLang'])) {
            unset($meta->baseLang);
            $damaged = true;
        }
        if ($damaged && !self::$damagedMetaReported) {
            self::$damagedMetaReported = true;
            //Con el archivo del mapper y no con log_soft_error(): el registro agrupa por archivo y línea, y esta la comparten todos.
            $mapperClass = new \ReflectionClass(self::class);
            GenericHandler::logSoft(new DamagedMetaNotice(self::TABLE, self::unreadableRowsForSQL(), $this->getModel()->getDatabase(), (string) $mapperClass->getFileName(), (int) $mapperClass->getStartLine()), 'log_soft_error');
        }
        return $meta;
    }

    /**
     * Las meta-propiedades de una fila, para quien la lee sin construir su mapper: las mismas que tendría él.
     *
     * @param mixed $value La columna `meta`, como está en la fila
     * @return \stdClass
     */
    public static function metaFromRow(mixed $value): \stdClass
    {
        self::$emptyMapper ??= new self();
        $mapper = self::$emptyMapper;
        $meta = $mapper->readableMeta($value);
        $filled = new \stdClass();
        foreach ($mapper->getMetaProperties() as $name => $property) {
            $default = $property->getValue();
            $filled->$name = property_exists($meta, $name) ? $meta->$name : (is_object($default) ? clone $default : $default);
        }
        return $filled;
    }

    /**
     * Pone en el mapper las meta-propiedades de una fila; la que falta, con su valor por omisión.
     *
     * @param self $mapper
     * @param mixed $value La columna `meta`, como está en la fila
     * @return string[] Las que declara el mapper: todas quedan con valor
     */
    private static function fillMeta(self $mapper, mixed $value): array
    {
        $filled = get_object_vars(self::metaFromRow($value));
        foreach ($filled as $name => $metaValue) {
            $mapper->$name = $metaValue;
        }
        return array_keys($filled);
    }

    /**
     * Si la `meta` entera no se puede leer, en SQL y con la regla de ReadableMeta: ni un objeto ni lo que cuenta como «aún no tiene».
     *
     * @return string 1 o 0, nunca NULL
     */
    public static function unreadableMetaForSQL(): string
    {
        $meta = self::TABLE . '.meta';
        $empty = "JSON_TYPE({$meta}) = 'NULL' OR (JSON_TYPE({$meta}) = 'ARRAY' AND JSON_LENGTH({$meta}) = 0)";
        return "IF({$meta} IS NULL, 0, IF(JSON_VALID({$meta}), NOT (JSON_TYPE({$meta}) = 'OBJECT' OR {$empty}), {$meta} REGEXP '[^[:space:]]'))";
    }

    /**
     * Las filas que cuenta el aviso, en SQL. Un mapper que esconda algo más por no poder leerlo lo suma aquí.
     *
     * @return string
     */
    protected static function unreadableRowsForSQL(): string
    {
        return self::unreadableMetaForSQL();
    }

    /**
     * El idioma base de la fila en SQL, el mismo que da el mapper al leerla: si falta o no es un texto, el del sitio.
     *
     * @return string
     */
    public static function baseLangForSQL(): string
    {
        $meta = self::TABLE . '.meta';
        $baseLang = "JSON_EXTRACT({$meta}, '$.baseLang')";
        return "IF(JSON_VALID({$meta}) AND JSON_TYPE({$baseLang}) = 'STRING', JSON_UNQUOTE({$baseLang}), '" . Config::get_default_lang() . "')";
    }
}
