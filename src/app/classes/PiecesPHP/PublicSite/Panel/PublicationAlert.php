<?php

/**
 * PublicationAlert.php
 */

namespace PiecesPHP\PublicSite\Panel;

use PiecesPHP\PublicSite\Panel\Controllers\SiteDesignController;
use PiecesPHP\PublicSite\SitePublisher;
use PiecesPHP\SystemStatus\SystemAlert;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * PublicationAlert - El aviso flotante de «se publicó» o «se rechazó» un diseño, para root. Se apaga cuando ese usuario abre
 * «Diseño del sitio»: en su `meta` queda la última publicación que vio.
 *
 * @package     PiecesPHP\PublicSite\Panel
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublicationAlert
{
    const KEY = 'public-site-publication';
    const META_LAST_SEEN = 'siteDesignLastSeen';

    /**
     * @return void
     */
    public static function register(): void
    {
        SystemAlertRegistry::register(new SystemAlert(
            self::KEY,
            SystemAlert::SEVERITY_INFO,
            fn (): string => self::message(self::lastEntry(self::history())),
            fn (): bool => self::isActiveForCurrent(),
            false,
            SiteDesignController::ALLOWED,
            true,
            SiteDesignController::fullRouteName('view'),
            __(SiteDesignLang::LANG_GROUP, 'Diseño del sitio'),
            [],
            fn (): string => (string) (self::lastEntry(self::history())['id'] ?? '')
        ));
    }

    /**
     * Lo último que se publicó o se rechazó; null si nada. «Sin cambios» y lo que había antes no avisan. Pura.
     *
     * @param array<int,array<string,mixed>> $history SitePublisher::history(), de lo más nuevo a lo más viejo
     * @return array<string,mixed>|null
     */
    public static function lastEntry(array $history): ?array
    {
        foreach ($history as $entry) {
            if (($entry['origin'] ?? null) !== SitePublisher::ORIGIN_INITIAL && in_array($entry['result'] ?? null, [SitePublisher::RESULT_PUBLISHED, SitePublisher::RESULT_REJECTED], true)) {
                return $entry;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed>|null $entry La de lastEntry()
     * @param string $seen El id que vio ese usuario; '' si ninguno
     * @return bool
     */
    public static function isPending(?array $entry, string $seen): bool
    {
        return $entry !== null && (string) ($entry['id'] ?? '') !== $seen;
    }

    /**
     * @param int $userID
     * @return string
     */
    public static function lastSeen(int $userID): string
    {
        $value = UsersModel::metaValue($userID, self::META_LAST_SEEN);
        return is_string($value) ? $value : '';
    }

    /**
     * La pantalla lo llama al abrirse. Solo escribe si hay algo que no había visto.
     *
     * @param int $userID
     * @param array<int,array<string,mixed>> $history
     * @return void
     */
    public static function markSeen(int $userID, array $history): void
    {
        $entry = self::lastEntry($history);
        if ($entry !== null && self::isPending($entry, self::lastSeen($userID))) {
            UsersModel::setMetaValue($userID, self::META_LAST_SEEN, (string) ($entry['id'] ?? ''));
        }
    }

    /**
     * @param array<string,mixed>|null $entry
     * @return string
     */
    public static function message(?array $entry): string
    {
        $date = SiteDesignController::dateText((string) ($entry['date'] ?? ''));
        return sprintf(($entry['result'] ?? null) === SitePublisher::RESULT_PUBLISHED
            ? __(SiteDesignLang::LANG_GROUP, 'Se publicó un diseño del sitio (%s).')
            : __(SiteDesignLang::LANG_GROUP, 'Se rechazó un diseño del sitio (%s): mira qué falló y cómo se arregla.'), $date);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function history(): array
    {
        return (new SitePublisher())->history();
    }

    /**
     * @return bool
     */
    private static function isActiveForCurrent(): bool
    {
        $user = getLoggedFrameworkUser();
        if ($user === null || !in_array((int) $user->type, SiteDesignController::ALLOWED, true)) {
            return false;
        }
        $entry = self::lastEntry(self::history());
        return $entry !== null && self::isPending($entry, self::lastSeen((int) $user->id));
    }
}
