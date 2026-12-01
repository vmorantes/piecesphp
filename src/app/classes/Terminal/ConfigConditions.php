<?php

/**
 * ConfigConditions.php
 */

namespace Terminal;

use PiecesPHP\AdminPanel\HomeDestinationRegistry;
use PiecesPHP\AI\AICapabilityRegistry;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\ProjectStart;
use PiecesPHP\UserSystem\UserTypes;

/**
 * ConfigConditions - Lo que una suite necesita de la CONFIGURACIÓN de la instalación, medido en el momento (H563).
 *
 * Un clon puede apagar la zona pública, la traducción con IA o un idioma, o cambiar sus tipos de usuario y su inicio. Una
 * suite que prueba eso con la configuración de fábrica no tiene nada que probar allí: no aplica, y lo dice con su motivo.
 * Nunca cuenta como pasada, y vuelve a correr sola el día que la configuración cambie, porque cada condición se MIDE aquí,
 * no se lee de una lista.
 *
 * Dos usos: la cabecera `//@requires-config <condición> [<condición>…]` de una suite, que gates mira antes de correrla
 * (toda la suite), y `unmet()` dentro de una suite para omitir solo los casos que dependen de ella («[OMITIDA] motivo»).
 *
 * Las condiciones:
 * - `public-pages`: la zona pública sirve sus páginas HTML (`$config['public_area']` en true).
 * - `public-data`: la zona pública sirve sus rutas de datos (JSON, altas de máquina): true o 'headless'.
 * - `constant:<NOMBRE>`: la constante está definida y vale true (un interruptor sin clase Routes con ENABLE).
 * - `ai:<capacidad>`: la capacidad de IA está registrada (p. ej. `ai:translation`, que apaga API_TRANSLATION_MODULE).
 * - `lang:<código>`: el idioma está en `allowed_langs`.
 * - `general-organization` y `general-profile`: el tipo general pide organización, o perfil (user-types.php).
 * - `type:<código>`: el tipo existe y no está retirado. `creatable:<código>`: además, se puede crear desde el panel.
 * - `factory-home:<código>`: ese tipo tiene el inicio de fábrica, sin un destino registrado por un módulo.
 * - `factory-label:<código>`: ese tipo conserva su etiqueta de fábrica (UserTypes::CORE_LABELS).
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class ConfigConditions
{

    /**
     * El prefijo de la línea de gates de una suite que no aplica a la configuración.
     *
     * @var string
     */
    const NOT_APPLICABLE = '[NO APLICA A LA CONFIGURACIÓN]';

    /**
     * Las condiciones sin argumento.
     *
     * @var string[]
     */
    const SIMPLE = ['public-pages', 'public-data', 'general-organization', 'general-profile'];

    /**
     * Las condiciones con argumento, `<nombre>:<valor>`.
     *
     * @var string[]
     */
    const WITH_ARGUMENT = ['ai', 'lang', 'type', 'creatable', 'factory-home', 'factory-label', 'constant'];

    /**
     * Si la condición tiene una forma que se puede medir. Las de tipo piden un código entero.
     *
     * @param string $condition
     * @return bool
     */
    public static function isKnown(string $condition): bool
    {
        if (in_array($condition, self::SIMPLE, true)) {
            return true;
        }
        $parts = explode(':', $condition, 2);
        if (count($parts) !== 2 || !in_array($parts[0], self::WITH_ARGUMENT, true) || $parts[1] === '') {
            return false;
        }
        return !in_array($parts[0], ['type', 'creatable', 'factory-home', 'factory-label'], true) || preg_match('/^-?\d+$/', $parts[1]) === 1;
    }

    /**
     * Por qué esta instalación no cumple la condición, o null si la cumple.
     *
     * @param string $condition
     * @return string|null
     * @throws \InvalidArgumentException si la condición no tiene una forma conocida
     */
    public static function unmet(string $condition): ?string
    {
        if (!self::isKnown($condition)) {
            throw new \InvalidArgumentException("«{$condition}» no es una condición de configuración conocida (ConfigConditions).");
        }
        [$name, $value] = array_pad(explode(':', $condition, 2), 2, '');
        switch ($name) {
            case 'public-pages':
                return ProjectStart::publicPages() ? null : "esta instalación no sirve las páginas públicas (\$config['public_area'] no es true)";
            case 'public-data':
                return ProjectStart::publicData() ? null : "esta instalación no sirve las rutas públicas de datos (\$config['public_area'] es false)";
            case 'constant':
                return defined($value) && constant($value) === true ? null : "esta instalación tiene {$value} apagado";
            case 'ai':
                return AICapabilityRegistry::get($value) !== null ? null : "esta instalación no tiene registrada la capacidad de IA «{$value}» (la traducción la apaga API_TRANSLATION_MODULE)";
            case 'lang':
                return in_array($value, Config::get_allowed_langs(), true) ? null : "esta instalación no admite el idioma «{$value}» (allowed_langs de lang.php)";
            case 'general-organization':
                return UserTypes::requiresOrganization(\PiecesPHP\UserSystem\ORM\UsersModel::TYPE_USER_GENERAL) ? null : 'en esta instalación el tipo general no pide organización (user-types.php)';
            case 'general-profile':
                return UserTypes::shouldHaveProfile(\PiecesPHP\UserSystem\ORM\UsersModel::TYPE_USER_GENERAL) ? null : 'en esta instalación el tipo general no tiene perfil (user-types.php)';
            case 'type':
                return in_array((int) $value, UserTypes::codes(), true) ? null : "esta instalación no tiene el tipo de usuario {$value} (retirado o sin definir en user-types.php)";
            case 'creatable':
                return UserTypes::isCreatable((int) $value) ? null : "en esta instalación el tipo de usuario {$value} no se puede crear desde el panel (user-types.php)";
            case 'factory-label':
                $label = UserTypes::labels()[(int) $value] ?? null;
                return $label !== null && $label === (UserTypes::CORE_LABELS[(int) $value] ?? null) ? null : "en esta instalación el tipo de usuario {$value} no lleva su etiqueta de fábrica (user-types.php)";
            default:
                return HomeDestinationRegistry::has((int) $value) ? "en esta instalación el tipo de usuario {$value} tiene un inicio propio, registrado por un módulo (HomeDestinationRegistry)" : null;
        }
    }

    /**
     * Las condiciones que declara una suite: las líneas `//@requires-config <condición> [<condición>…]` de su cabecera,
     * antes de CliActions::make.
     *
     * @param string $file La ruta absoluta del archivo de la suite
     * @return string[]
     */
    public static function declaredBy(string $file): array
    {
        $source = (string) @file_get_contents($file);
        $head = strstr($source, 'CliActions::make', true);
        $head = $head !== false ? $head : $source;
        //RETORNO-IGNORADO: lo que cuenta son las coincidencias; sin ninguna, la suite no pide nada de la configuración.
        preg_match_all('/^\s*\/\/@requires-config\s+(.+?)\s*$/m', $head, $matches);
        $conditions = [];
        foreach ($matches[1] as $line) {
            foreach (preg_split('/\s+/', trim($line)) ?: [] as $condition) {
                $conditions[] = $condition;
            }
        }
        return array_values(array_unique($conditions));
    }

    /**
     * Lo que gates hace con una suite: las condiciones mal escritas, y el motivo de la primera que no se cumple.
     *
     * @param string[] $conditions
     * @return array{invalid:string[],reason:?string}
     */
    public static function evaluate(array $conditions): array
    {
        $invalid = array_values(array_filter($conditions, fn(string $condition): bool => !self::isKnown($condition)));
        if ($invalid !== []) {
            return ['invalid' => $invalid, 'reason' => null];
        }
        foreach ($conditions as $condition) {
            $reason = self::unmet($condition);
            if ($reason !== null) {
                return ['invalid' => [], 'reason' => "{$condition}: {$reason}"];
            }
        }
        return ['invalid' => [], 'reason' => null];
    }
}
