<?php

/**
 * UserIdentity.php
 */

namespace PiecesPHP\UserSystem;

use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * UserIdentity - Los caracteres que admiten el nombre de usuario y el correo al crearse o cambiar (P427 d). Se pintan en
 * avisos, listados y correos: con esto, ni comillas, ni «<», ni espacios. Los que ya existen y no cumplen no se tocan:
 * los cuenta InvalidIdentityUsersAlert.
 *
 * @package     PiecesPHP\UserSystem
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class UserIdentity
{
    /**
     * Letras sin tildes, números y «. _ @ + -», de tres a 255 (la columna): también un correo vale como nombre de usuario.
     */
    const USERNAME_PATTERN = '/^[A-Za-z0-9._@+-]{3,255}$/D';

    /**
     * @param string $username
     * @return bool
     */
    public static function usernameIsValid(string $username): bool
    {
        return preg_match(self::USERNAME_PATTERN, $username) === 1;
    }

    /**
     * Un correo que FILTER_VALIDATE_EMAIL acepta y que además no lleva comillas, espacios, «<», «>» ni caracteres de
     * control: el filtro admite una parte local entre comillas con casi cualquier cosa dentro.
     *
     * @param string $email
     * @return bool
     */
    public static function emailIsValid(string $email): bool
    {
        return filter_var($email, \FILTER_VALIDATE_EMAIL) !== false && preg_match('/["\s<>\x00-\x1F\x7F]/', $email) !== 1;
    }

    /**
     * Si el valor ya es el nombre de usuario O el correo de OTRA cuenta, sin distinguir mayúsculas: el acceso y la
     * recuperación aceptan cualquiera de los dos, así que un mismo texto no puede nombrar a dos cuentas.
     *
     * @param string $value Un nombre de usuario o un correo
     * @param int $exceptID La propia cuenta, al editar; -1 al crear. El usuario de sistema cuenta: su nombre y su correo no se reutilizan
     * @return bool
     * @throws \RuntimeException sin conexión: no se puede afirmar que esté libre
     */
    public static function identifierTaken(string $value, int $exceptID = -1): bool
    {
        $pdo = UsersModel::model()->getDatabase();
        if ($pdo === null) {
            throw new \RuntimeException('Sin conexión a la base para comprobar el nombre de usuario o el correo.');
        }
        $statement = $pdo->prepare('SELECT 1 FROM `' . UsersModel::TABLE . '` WHERE (LOWER(username) = ? OR LOWER(email) = ?) AND id != ? LIMIT 1');
        $lowercase = mb_strtolower($value);
        $statement->execute([$lowercase, $lowercase, $exceptID]);
        return $statement->fetchColumn() !== false;
    }

    /**
     * Como identifierTaken(), pero exacto (lo que compara el acceso): para un cambio que solo toca mayúsculas.
     *
     * @param string $value
     * @param int $exceptID
     * @return bool
     * @throws \RuntimeException sin conexión
     */
    public static function identifierTakenExactly(string $value, int $exceptID): bool
    {
        $pdo = UsersModel::model()->getDatabase();
        if ($pdo === null) {
            throw new \RuntimeException('Sin conexión a la base para comprobar el nombre de usuario o el correo.');
        }
        $statement = $pdo->prepare('SELECT 1 FROM `' . UsersModel::TABLE . '` WHERE (username = ? OR email = ?) AND id != ? LIMIT 1');
        $statement->execute([$value, $value, $exceptID]);
        return $statement->fetchColumn() !== false;
    }

    /**
     * La cuenta que nombra un texto (su nombre de usuario o su correo, exactos, como siempre). Si nombra a más de una
     * (cuentas de antes de identifierTaken()), gana la más antigua y queda anotado con los ids, sin el texto. Nunca el
     * usuario de sistema.
     *
     * @param string $text
     * @return \stdClass|null La fila entera de la cuenta
     */
    public static function resolveByIdentifier(string $text): ?\stdClass
    {
        //Recortado, como lo hacía WhereItem al ligar: una app que mande «\n» detrás sigue encontrando su cuenta.
        $text = trim($text);
        //Un texto vacío no nombra a nadie: casaría con una cuenta sin correo.
        if ($text === '') {
            return null;
        }
        $pdo = UsersModel::model()->getDatabase();
        if ($pdo === null) {
            return null;
        }
        //El usuario de sistema no entra ni recupera por ningún camino: así tampoco tapa a una cuenta real con su texto.
        $statement = $pdo->prepare('SELECT * FROM `' . UsersModel::TABLE . '` WHERE (username = ? OR email = ?) AND id != ? ORDER BY id ASC LIMIT 2');
        $statement->execute([$text, $text, UsersModel::SYSTEM_USER_ID]);
        $rows = $statement->fetchAll(\PDO::FETCH_OBJ);
        if (count($rows) > 1) {
            log_soft_error('Un nombre de usuario o correo nombra a más de una cuenta; se usa la más antigua.', ['ids' => array_map(fn($row) => (int) $row->id, $rows)]);
        }
        return $rows[0] ?? null;
    }
}
