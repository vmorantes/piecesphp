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
    const COLLISION_KEY = 'users-identity-collision';

    /**
     * @var int|null Lo contado en esta petición: el aviso pregunta varias veces por página
     */
    private static $memo = null;

    /**
     * @var int|null Lo mismo para las coincidencias
     */
    private static $collisionsMemo = null;

    /**
     * Cada nombre de usuario y cada correo (no vacío) en minúsculas, con su cuenta; sin el usuario de sistema (el criterio
     * de UsersModel::excludeSystemUserSQL(), que una constante no puede llamar).
     */
    private const IDENTIFIERS_SQL = '(SELECT id, LOWER(username) AS identifier FROM `' . UsersModel::TABLE . '` WHERE id != ' . UsersModel::SYSTEM_USER_ID . ' AND username != \'\' UNION ALL SELECT id, LOWER(email) FROM `' . UsersModel::TABLE . '` WHERE id != ' . UsersModel::SYSTEM_USER_ID . ' AND email != \'\')';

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
        SystemAlertRegistry::register(new SystemAlert(
            self::COLLISION_KEY,
            SystemAlert::SEVERITY_WARNING,
            fn(): string => self::collisionMessage(self::collisionCount()),
            fn(): bool => self::collisionCount() > 0,
            false,
            [UsersModel::TYPE_USER_ROOT],
            true,
            'users-list',
            __(UserSystemFeaturesLang::LANG_GROUP, 'Ver usuarios'),
            [],
            fn(): string => (string) self::collisionCount()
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
        self::$memo = count(self::invalidUsers());
        return self::$memo;
    }

    /**
     * Los que cuenta count(): su id y su nombre de usuario, nada más (bin/cli invalid-identity-users list=yes).
     *
     * @return array<int,string> id => nombre de usuario
     */
    public static function invalidUsers(): array
    {
        $model = UsersModel::model();
        $model->resetAll();
        $model->select(['id', 'username', 'email'])->where(new WhereSegment([
            UsersModel::excludeSystemUserWhereItem('id', WhereItem::AND_OPERATOR),
            new WhereItem('status', WhereItem::NOT_EQUAL_OPERATOR, UsersModel::STATUS_USER_DELETED),
        ]))->execute();
        $invalid = [];
        foreach ((array) $model->result() as $row) {
            if (!UserIdentity::usernameIsValid((string) $row->username) || !UserIdentity::emailIsValid((string) $row->email)) {
                $invalid[(int) $row->id] = (string) $row->username;
            }
        }
        return $invalid;
    }

    /**
     * Cuántas coincidencias hay: por cada nombre de usuario o correo que comparten n cuentas (sin distinguir mayúsculas),
     * n·(n−1)/2. Un par que comparte dos identificadores cuenta dos veces. Contado en la base: no trae filas a PHP.
     *
     * @param bool $fresh
     * @return int
     */
    public static function collisionCount(bool $fresh = false): int
    {
        if (self::$collisionsMemo !== null && !$fresh) {
            return self::$collisionsMemo;
        }
        $pdo = UsersModel::model()->getDatabase();
        if ($pdo === null) {
            return 0;
        }
        $count = $pdo->query('SELECT COALESCE(SUM(n * (n - 1) DIV 2), 0) FROM (SELECT COUNT(DISTINCT id) AS n FROM ' . self::IDENTIFIERS_SQL . ' AS identifiers GROUP BY identifier HAVING n > 1) AS shared')->fetchColumn();
        self::$collisionsMemo = (int) $count;
        return self::$collisionsMemo;
    }

    /**
     * Los pares de cuentas que comparten un nombre de usuario o un correo, los primeros $limit por id (bin/cli
     * invalid-identity-users list=yes).
     *
     * @param int $limit
     * @return array<int,array{0:int,1:int}> [id menor, id mayor]
     */
    public static function collisionPairs(int $limit = 100): array
    {
        $pdo = UsersModel::model()->getDatabase();
        if ($pdo === null) {
            return [];
        }
        $rows = $pdo->query('SELECT DISTINCT lower_ids.id, higher_ids.id FROM ' . self::IDENTIFIERS_SQL . ' AS lower_ids JOIN ' . self::IDENTIFIERS_SQL . ' AS higher_ids ON lower_ids.identifier = higher_ids.identifier AND lower_ids.id < higher_ids.id ORDER BY lower_ids.id, higher_ids.id LIMIT ' . max(1, $limit))->fetchAll(\PDO::FETCH_NUM);
        return array_map(fn(array $row): array => [(int) $row[0], (int) $row[1]], $rows);
    }

    /**
     * @param int $count
     * @return string
     */
    public static function collisionMessage(int $count): string
    {
        return $count === 1
            ? __(UserSystemFeaturesLang::LANG_GROUP, '1 coincidencia: dos cuentas comparten un nombre de usuario o un correo, sin distinguir mayúsculas')
            : sprintf(__(UserSystemFeaturesLang::LANG_GROUP, '%d coincidencias: hay cuentas que comparten un nombre de usuario o un correo, sin distinguir mayúsculas'), $count);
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
