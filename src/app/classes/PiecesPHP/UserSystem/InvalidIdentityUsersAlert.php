<?php

/**
 * InvalidIdentityUsersAlert.php
 */

namespace PiecesPHP\UserSystem;

use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\SystemStatus\SystemAlert;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * InvalidIdentityUsersAlert - El aviso de root de los usuarios cuyo nombre de usuario o correo no cumple UserIdentity
 * (P427 d): son de antes de la regla, no se tocan, y siguen guardándose mientras no cambien esos campos. No cuenta al
 * usuario de sistema ni a los borrados.
 *
 * @package     PiecesPHP\UserSystem
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class InvalidIdentityUsersAlert
{
    const KEY = 'users-invalid-identity';

    /**
     * @var int|null Lo contado en esta petición: el aviso pregunta varias veces por página
     */
    private static $memo = null;

    /**
     * @return void
     */
    public static function register(): void
    {
        SystemAlertRegistry::register(new SystemAlert(
            self::KEY,
            SystemAlert::SEVERITY_WARNING,
            fn(): string => self::message(self::count()),
            fn(): bool => self::count() > 0,
            false,
            [UsersModel::TYPE_USER_ROOT],
            true,
            'users-list',
            __(UserSystemFeaturesLang::LANG_GROUP, 'Ver usuarios'),
            [],
            fn(): string => (string) self::count()
        ));
    }

    /**
     * Cuántos usuarios tienen un nombre de usuario o un correo que hoy no se admitiría.
     *
     * @param bool $fresh true vuelve a contar aunque ya se haya contado en esta petición
     * @return int
     */
    public static function count(bool $fresh = false): int
    {
        if (self::$memo !== null && !$fresh) {
            return self::$memo;
        }
        $model = UsersModel::model();
        $model->resetAll();
        $model->select(['username', 'email'])->where(new WhereSegment([
            UsersModel::excludeSystemUserWhereItem('id', WhereItem::AND_OPERATOR),
            new WhereItem('status', WhereItem::NOT_EQUAL_OPERATOR, UsersModel::STATUS_USER_DELETED),
        ]))->execute();
        $count = 0;
        foreach ((array) $model->result() as $row) {
            if (!UserIdentity::usernameIsValid((string) $row->username) || !UserIdentity::emailIsValid((string) $row->email)) {
                $count++;
            }
        }
        self::$memo = $count;
        return $count;
    }

    /**
     * @param int $count
     * @return string
     */
    public static function message(int $count): string
    {
        return $count === 1
            ? __(UserSystemFeaturesLang::LANG_GROUP, '1 usuario tiene un nombre de usuario o un correo con caracteres que ya no se admiten')
            : sprintf(__(UserSystemFeaturesLang::LANG_GROUP, '%d usuarios tienen un nombre de usuario o un correo con caracteres que ya no se admiten'), $count);
    }
}
