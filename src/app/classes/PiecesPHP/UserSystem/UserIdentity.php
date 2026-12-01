<?php

/**
 * UserIdentity.php
 */

namespace PiecesPHP\UserSystem;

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
     * Letras sin tildes, números y «. _ @ + -», al menos tres: también un correo vale como nombre de usuario.
     */
    const USERNAME_PATTERN = '/^[A-Za-z0-9._@+-]{3,}$/D';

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
}
