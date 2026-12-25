<?php

/**
 * ReadableMeta.php
 */

namespace PiecesPHP\UserSystem\Profile;

use PiecesPHP\Core\Database\Meta\MetaProperty;

/**
 * ReadableMeta - La columna `meta` de un perfil, de persona o de organización, leída con lo que se pueda.
 *
 * Conserva lo que se pueda leer; lo que no, falta, y quien la usa pone su valor por omisión. No escribe ni anota nada.
 *
 * @package     PiecesPHP\UserSystem\Profile
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ReadableMeta
{

    /**
     * @param mixed $value Como está en la fila
     * @param array<string,MetaProperty> $properties
     * @param string[] $references Las que se guardan por su id: solo se mira que lo parezca, no que exista
     * @return array{0:\stdClass,1:bool} La `meta` y si estaba dañada
     */
    public static function from(mixed $value, array $properties, array $references = []): array
    {
        $meta = is_string($value) ? json_decode($value) : $value;
        $damaged = false;
        if (!$meta instanceof \stdClass) {
            //Sin valor, o vacía, no hay daño: es una fila que aún no la tiene.
            $damaged = !in_array(is_string($value) ? trim($value) : $value, [null, '', 'null', '[]', []], true);
            $data = is_string($value) ? json_decode($value, true) : null;
            $meta = is_array($data) ? self::withReadableKeys(array_filter($data, static fn (int|string $key): bool => !str_starts_with((string) $key, "\0"), \ARRAY_FILTER_USE_KEY)) : new \stdClass();
        }
        foreach ($properties as $name => $property) {
            if (!property_exists($meta, $name) || self::isReadable($meta->$name, $property, in_array($name, $references, true))) {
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
