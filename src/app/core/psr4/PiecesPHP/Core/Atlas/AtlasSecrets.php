<?php

/**
 * AtlasSecrets.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * AtlasSecrets - El criterio del mapa del código (ADR 0091) para decidir qué valor NO se enseña por su nombre: el de una
 * constante (route_explain, symbol_uses) y el valor por defecto de un parámetro (el índice de símbolos). Sin estado.
 *
 * Los dos criterios difieren a propósito: el de las constantes es estrecho, porque esconder ahí quita información de
 * permisos a quien pregunta (TOKEN y PASSWORD solo al final: `MSG_TOKEN_ISSUED` nombra un suceso, no una clave); el de
 * los parámetros es ancho (también `$keyword`, `$maxTokens`), porque un valor por
 * defecto escondido de más solo cuesta un «…», y uno enseñado de menos puede ser una clave.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class AtlasSecrets
{
    /**
     * El nombre de una constante cuyo valor no se enseña. Lo usa Atlas: cambiarlo cambia lo que enseñan sus herramientas.
     */
    const CONSTANT_PATTERN = '/(SECRET|PASSWORD$|PASSWD$|TOKEN$|API_?KEY|PRIVATE|SALT|CREDENTIAL|_KEY$|^KEY_)/i';

    /**
     * Un nombre en PascalCase que acaba en «Key» (`CronJobKey`, como las opciones): con mayúsculas, porque `MONKEY` no lo
     * es; y no en camelCase, porque `$configKey` o `$cacheKey` nombran una clave de un arreglo, no una credencial.
     */
    const PASCAL_KEY_PATTERN = '/^[A-Z][A-Za-z0-9]*[a-z0-9]Key$/';

    /**
     * Lo que parece un nombre de opción o de constante: palabras de letras y cifras unidas por `_`, como mucho 64.
     */
    const NAME_VALUE_PATTERN = '/^[A-Za-z][A-Za-z0-9]*(?:_[A-Za-z0-9]+)*$/';

    /**
     * Prefijos de credenciales conocidas: un valor que empieza así no se enseña aunque parezca un nombre.
     */
    const CREDENTIAL_PREFIX_PATTERN = '/^(?:sk|pk|rk)[_-]|^(?:ghp|gho|ghs|ghu|github_pat|xox[abprs]|AKIA|ASIA|AIza|eyJ)|^-----BEGIN/';

    /**
     * El nombre (sin `$`) de un parámetro cuyo valor por defecto no se guarda. Sin anclas: casa en cualquier parte.
     */
    const PARAMETER_PATTERN = '/(key|pass|pwd|clave|secret|token|cred|salt|private)/i';

    /**
     * El nombre de un atributo que marca un parámetro como sensible, sin la barra inicial.
     */
    const SENSITIVE_ATTRIBUTE = 'SensitiveParameter';

    private function __construct()
    {
    }

    /**
     * Si el valor de una constante con ese nombre se esconde.
     *
     * @param string $name
     * @return bool
     */
    public static function constantName(string $name): bool
    {
        return preg_match(self::CONSTANT_PATTERN, $name) === 1 || preg_match(self::PASCAL_KEY_PATTERN, $name) === 1;
    }

    /**
     * Si un texto nombra un secreto: alguna de sus palabras (identificadores y trozos entre comillas) casa con
     * CONSTANT_PATTERN. Sin PASCAL_KEY_PATTERN: nombrar una opción (`'GoogleReCaptchaV3SiteKey'`) no enseña su valor.
     *
     * @param string $text
     * @return bool
     */
    public static function textNamesSecret(string $text): bool
    {
        if (preg_match_all('/[A-Za-z_][A-Za-z0-9_]*/', $text, $words) === 0) {
            return false;
        }
        foreach ($words[0] as $word) {
            if (preg_match(self::CONSTANT_PATTERN, $word) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Si el valor de una constante con nombre de secreto puede enseñarse porque es el NOMBRE de algo (una opción, un
     * tipo): cadenas, o listas de cadenas, con forma de identificador, sin cifras seguidas ni prefijo de credencial.
     *
     * @param mixed $value
     * @return bool
     */
    public static function nameValue(mixed $value): bool
    {
        if (is_array($value)) {
            return $value !== [] && array_filter($value, fn(mixed $item): bool => !self::nameValue($item)) === [];
        }
        return is_string($value) && strlen($value) <= 64 && preg_match(self::NAME_VALUE_PATTERN, $value) === 1 && !self::credentialLike($value);
    }

    /**
     * Si un valor tiene forma de credencial: un prefijo conocido, o un trozo (entre `_`, `-`, `.`, `:`, `|`, `/`) de 12 o más
     * caracteres con 3 o más cifras. Las listas, si lo es alguno de sus elementos o claves.
     *
     * @param mixed $value
     * @return bool
     */
    public static function credentialLike(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (self::credentialLike($key) || self::credentialLike($item)) {
                    return true;
                }
            }
            return false;
        }
        if (!is_string($value)) {
            return false;
        }
        if (preg_match(self::CREDENTIAL_PREFIX_PATTERN, $value) === 1) {
            return true;
        }
        foreach (preg_split('#[\s_.:|/-]+#', $value) ?: [] as $piece) {
            if (strlen($piece) >= 12 && preg_match_all('/[0-9]/', $piece) >= 3) {
                return true;
            }
        }
        return false;
    }

    /**
     * Si el valor por defecto de un parámetro se esconde: por su nombre (con o sin `$`) o porque lleva #[\SensitiveParameter].
     *
     * @param string $name
     * @param bool $sensitiveAttribute
     * @return bool
     */
    public static function parameterName(string $name, bool $sensitiveAttribute): bool
    {
        return $sensitiveAttribute || preg_match(self::PARAMETER_PATTERN, ltrim($name, '$')) === 1;
    }

    /**
     * Una dirección sin credenciales: deja el esquema, la máquina y la ruta, quita `usuario:clave@` y cambia cada valor de
     * la consulta por «…» (`?key=…&v=…`). Vale sobre un texto con varias direcciones; lo que no es una dirección pasa igual.
     *
     * @param string $text
     * @return string
     */
    public static function url(string $text): string
    {
        $text = (string) preg_replace('#(//)[^/\s@?\#\'"]+@#', '$1', $text);
        return (string) preg_replace_callback('/\?[^\s\'"\#]*/', fn(array $m): string => (string) preg_replace('/=[^&;]+/', '=…', $m[0]), $text);
    }

    /**
     * Esconde con «…» los literales que pueden ser un valor de configuración o una credencial: el valor que se da a una
     * opción (set_config y compañía), el de una clave o variable con nombre de secreto (PARAMETER_PATTERN), las
     * credenciales HTTP (`Basic …`, `Bearer …`) y todo literal con forma de credencial (credentialLike(), también uno
     * posicional). Un texto que copia código (un sitio de ModuleSwitches, un motivo de ViewIndex) enseña qué hace, nunca
     * con qué valor.
     *
     * @param string $text
     * @return string
     */
    public static function hideValues(string $text): string
    {
        $literal = '\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"';
        $text = (string) preg_replace('/\b((?:\\\\?[\w\\\\]+::)?set_configs?(?:_[a-z_]+)?\s*\(\s*[^,()]+,\s*)(?:' . $literal . ')/i', '$1\'…\'', $text);
        $text = (string) preg_replace_callback('/((?:\$\w+|\'[^\']*\'|"[^"]*"|\b\w+)\s*(?:=>|=|:)\s*)(' . $literal . ')/', fn(array $m): string => self::parameterName(trim($m[1], " \t=>:'\"\$"), false) ? $m[1] . "'…'" : $m[0], $text);
        $text = (string) preg_replace('/([\'"])(?:Basic|Bearer)\s[^\'"]*\1/i', "'…'", $text);
        return (string) preg_replace_callback('/' . $literal . '/', fn(array $m): string => self::credentialLike(stripcslashes(mb_substr($m[0], 1, -1))) ? "'…'" : $m[0], $text);
    }
}
