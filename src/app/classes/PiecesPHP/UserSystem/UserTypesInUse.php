<?php

/**
 * UserTypesInUse.php
 */

namespace PiecesPHP\UserSystem;

use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * UserTypesInUse - Qué tipos pinta una pantalla que reparte algo por tipo de usuario y guarda la lista entera (H784): el
 * que se crea desde el panel se pinta y se edita; root, siempre; el que ya no se crea, de solo lectura si tiene usuarios,
 * y oculto si no. Lo de las filas ocultas y de solo lectura se conserva al guardar, diga lo que diga la petición.
 *
 * @package     PiecesPHP\UserSystem
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class UserTypesInUse
{
    /**
     * Parte de los tipos que la pantalla ofrecería (UsersModel::getTypesUser(), como «Agregar usuario»). El que no se
     * crea (UserTypes::isCreatable()) sale en `frozen` si tiene usuarios y, si no, sale de `painted`; root no se toca.
     * `hidden` son los de UserTypes::codes() que no se pintan (también los que no tienen rol).
     *
     * @param array<int|string,string> $types código => nombre traducido
     * @return array{painted:array<int,string>, frozen:list<int>, hidden:list<int>} painted incluye los de frozen
     */
    public static function rows(array $types): array
    {
        $painted = [];
        $notCreatable = [];
        foreach ($types as $code => $name) {
            $code = (int) $code;
            $painted[$code] = (string) $name;
            if ($code !== UsersModel::TYPE_USER_ROOT && !UserTypes::isCreatable($code)) {
                $notCreatable[] = $code;
            }
        }
        $withUsers = $notCreatable !== [] ? self::typesWithUsers() : [];
        $frozen = [];
        foreach ($notCreatable as $code) {
            if (in_array($code, $withUsers, true)) {
                $frozen[] = $code;
            } else {
                unset($painted[$code]);
            }
        }
        return [
            'painted' => $painted,
            'frozen' => $frozen,
            'hidden' => array_values(array_diff(UserTypes::codes(), array_keys($painted))),
        ];
    }

    /**
     * La lista que se guarda: lo enviado para las filas editables y lo vigente para las ocultas y las de solo lectura.
     * Sin esto, una pantalla que manda la lista entera borraría en silencio lo que no pinta.
     *
     * @param int[] $posted Lo que llegó, ya validado
     * @param int[] $current Lo que rige hoy
     * @param array{painted:array<int,string>, frozen:list<int>, hidden:list<int>} $rows Las de rows()
     * @return list<int>
     */
    public static function keepProtected(array $posted, array $current, array $rows): array
    {
        $protected = array_merge($rows['frozen'], $rows['hidden']);
        $sent = array_filter(array_map('intval', $posted), fn(int $code): bool => !in_array($code, $protected, true));
        $kept = array_filter(array_map('intval', $current), fn(int $code): bool => in_array($code, $protected, true));
        return array_values(array_unique(array_merge($sent, $kept)));
    }

    /**
     * Los tipos que tienen algún usuario no borrado, sin el de sistema (la regla de InvalidTypeUsersAlert). Un inactivo
     * cuenta: conserva lo que tiene y puede volver.
     *
     * @return list<int>
     */
    public static function typesWithUsers(): array
    {
        $model = UsersModel::model();
        $model->resetAll();
        $model->select(['type'])->where(new WhereSegment([
            UsersModel::excludeSystemUserWhereItem('id', WhereItem::AND_OPERATOR),
            new WhereItem('status', WhereItem::NOT_EQUAL_OPERATOR, UsersModel::STATUS_USER_DELETED),
        ]))->groupBy('type')->execute();
        return array_values(array_map(fn($row): int => (int) $row->type, (array) $model->result()));
    }
}
