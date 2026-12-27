<?php

/**
 * ReadableMeta.php
 */

namespace PiecesPHP\Core\Database\Meta;

/**
 * ReadableMeta - La columna `meta` de una fila, leída con lo que se pueda.
 *
 * Conserva lo que se pueda leer; lo que no, falta, y quien la usa pone su valor por omisión. No escribe ni anota nada.
 *
 * @package     PiecesPHP\Core\Database\Meta
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ReadableMeta
{

    /**
     * @param mixed $value Como está en la fila
     * @param array<string,MetaProperty> $properties
     * @param string[] $references Las que se guardan por su id: solo se mira que lo parezca, no que exista
     * @param array<string,mixed> $whenUnreadable Lo que vale una propiedad si ella, o la `meta` entera, no se puede leer
     * @param array<string,string[]> $textFields Por propiedad de traducciones, los campos de cada idioma que son texto
     * @return array{0:\stdClass,1:bool} La `meta` y si estaba dañada
     */
    public static function from(mixed $value, array $properties, array $references = [], array $whenUnreadable = [], array $textFields = []): array
    {
        $meta = is_string($value) ? json_decode($value) : $value;
        $damaged = false;
        if (!$meta instanceof \stdClass) {
            $data = is_string($value) ? json_decode($value, true) : null;
            //Sin valor, o vacía, no hay daño: es una fila que aún no la tiene.
            $damaged = $data !== [] && !in_array(is_string($value) ? trim($value) : $value, [null, '', 'null', []], true);
            $meta = is_array($data) ? self::withReadableKeys(array_filter($data, static fn (int|string $key): bool => !str_starts_with((string) $key, "\0"), \ARRAY_FILTER_USE_KEY)) : new \stdClass();
            //Un objeto con claves que PHP no admite se recupera, y manda lo que traiga; cualquier otra cosa no dice nada.
            if ($damaged && (!is_array($data) || array_is_list($data))) {
                foreach ($whenUnreadable as $name => $fallback) {
                    $meta->$name = $fallback;
                }
            }
        }
        foreach ($properties as $name => $property) {
            if (!property_exists($meta, $name)) {
                continue;
            }
            if (self::isReadable($meta->$name, $property, in_array($name, $references, true))) {
                if (isset($textFields[$name]) && $meta->$name instanceof \stdClass) {
                    $damaged = self::dropUnreadableTranslations($meta->$name, $textFields[$name]) || $damaged;
                }
                continue;
            }
            if (array_key_exists($name, $whenUnreadable) && $meta->$name !== null) {
                $damaged = true;
                $meta->$name = $whenUnreadable[$name];
                continue;
            }
            $damaged = $damaged || !in_array($meta->$name, [null, []], true);
            $list = $meta->$name instanceof \stdClass ? array_values((array) $meta->$name) : null;
            if ($list !== null && $property->validateValue($list)) {
                $meta->$name = $list;
            } else {
                unset($meta->$name);
            }
        }
        //Lo que no se puede volver a escribir (un número fuera de rango) dejaría al mapper sin nada: se conserva el resto.
        if (json_encode($meta) === false) {
            $rest = json_decode((string) json_encode($meta, \JSON_PARTIAL_OUTPUT_ON_ERROR));
            return [$rest instanceof \stdClass ? $rest : new \stdClass(), true];
        }
        return [$meta, $damaged];
    }

    /**
     * @param mixed $value
     * @param MetaProperty $property
     * @param bool $isReference
     * @return bool
     */
    private static function isReadable(mixed $value, MetaProperty $property, bool $isReference): bool
    {
        //Un número fuera de rango no es ningún número: falta, en vez de guardarse como un 0 que nadie puso.
        if (is_float($value) && !is_finite($value)) {
            return false;
        }
        if ($isReference) {
            return $value === null || (is_scalar($value) && ctype_digit(ltrim((string) $value, '-')));
        }
        //Un JSON cuyo valor por omisión es un objeto (las traducciones) solo vale como objeto: su tipo admite cualquier cosa.
        if ($property->getValue() instanceof \stdClass && !$value instanceof \stdClass) {
            return false;
        }
        return $value !== null && $property->validateValue($value);
    }

    /**
     * Un idioma que no es un objeto queda vacío, y un texto que no lo es se quita: vale el del idioma base. Lo que no está en
     * $textFields se respeta, sea lo que sea.
     *
     * @param \stdClass $translations
     * @param string[] $textFields
     * @return bool Si había algo que no se podía leer
     */
    private static function dropUnreadableTranslations(\stdClass $translations, array $textFields): bool
    {
        $damaged = false;
        foreach (array_keys(get_object_vars($translations)) as $lang) {
            $data = $translations->$lang;
            if ($data === null) {
                continue;
            }
            if (!$data instanceof \stdClass) {
                $damaged = $damaged || $data !== [];
                $translations->$lang = new \stdClass();
                continue;
            }
            foreach ($textFields as $field) {
                if (isset($data->$field) && !is_scalar($data->$field)) {
                    $damaged = true;
                    unset($data->$field);
                }
            }
        }
        return $damaged;
    }

    /**
     * El mismo contenido con claves que un objeto admite. Dos que queden iguales no se pisan.
     *
     * @param array<mixed> $data
     * @return \stdClass
     */
    private static function withReadableKeys(array $data): \stdClass
    {
        $object = new \stdClass();
        foreach ($data as $key => $value) {
            $key = ltrim((string) $key, "\0");
            while (property_exists($object, $key)) {
                $key .= '_';
            }
            $object->$key = is_array($value) && ($value === [] || !array_is_list($value)) ? self::withReadableKeys($value) : $value;
        }
        return $object;
    }
}
