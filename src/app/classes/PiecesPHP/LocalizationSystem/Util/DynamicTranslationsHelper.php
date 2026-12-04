<?php

/**
 * DynamicTranslationsHelper.php
 */

namespace PiecesPHP\LocalizationSystem\Util;

use PiecesPHP\Core\Helpers\Directories\DirectoryObject;
use PiecesPHP\LocalizationSystem\Packages\JSONTranslationsPackage;

/**
 * DynamicTranslationsHelper.
 *
 * @package     PiecesPHP\LocalizationSystem\Util
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2025
 */
class DynamicTranslationsHelper
{

    //Los topes salen de los 17 JSON guardados (#065): 687 caracteres y 47 claves como máximo, por dos.
    const GROUP_PATTERN = '/^[A-Za-z0-9_\\\\-]{1,64}$/';
    const KEY_MAX_LENGTH = 1400;
    const KEYS_MAX_PER_GROUP = 100;
    const FORBIDDEN_TAGS = ['script', 'iframe', 'object', 'embed', 'style'];
    //Una etiqueta entera: un «>» dentro de un valor entre comillas no la cierra.
    const TAG_PATTERN = '/<\\s*\\/?\\s*[a-zA-Z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>/';
    //Como el lector de sprintf: todo «%» que no sea «%%» abre un marcador y la conversión es UN carácter cualquiera, o
    //ninguno al final del texto. %nombre% (dos letras o más) va antes para que «%email%» no se lea como «%e».
    const PLACEHOLDER_PATTERN = '/%%|\\$\\{[^{}]*\\}|%[A-Za-z_][A-Za-z0-9_]+%|\\{[A-Za-z_][A-Za-z0-9_]*\\}'
        . '|%(?:(?<pos>\\d+)\\$)?(?:[-+ 0]|\'[\x00-\x7F])*(?<width>\\d+|\\*)?(?<dot>\\.(?<precision>\\d+|\\*)?)?l?(?<conversion>.?)/su';
    const PRINTF_CONVERSIONS = 'bcdeEfFgGhHosuxX';

    /**
     * Filtra lo que llega como traducción de unas claves: solo cuentan las pedidas, y cada valor
     * tiene que conservar las etiquetas de su clave, en el mismo orden, sin carga ejecutable, y
     * su esqueleto: cada etiqueta con el mismo texto (atributos, valores y comillas) y, fuera de
     * ellas, no más «"», «<» ni «>» que la clave. Solo cambia el texto visible; el apóstrofo es libre.
     *
     * Y los mismos marcadores que la clave, en cualquier orden: printf, ${x}, %nombre% y {NOMBRE}.
     *
     * Motivos de rechazo: falta, no-es-texto, etiqueta-prohibida:<nombre>, atributo-on, javascript,
     * no-analizable, etiquetas-distintas, estructura-distinta y marcadores-distintos.
     *
     * @param array<int|string,mixed> $keys
     * @param array<int|string,mixed> $aiResult
     * @return array{accepted: array<string,string>, rejected: array<string,string>}
     */
    public static function acceptTranslations(array $keys, array $aiResult): array
    {
        $accepted = [];
        $rejected = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                continue;
            }
            if (!array_key_exists($key, $aiResult)) {
                $rejected[$key] = 'falta';
                continue;
            }
            $value = $aiResult[$key];
            if (!is_string($value) || trim($value) === '') {
                $rejected[$key] = 'no-es-texto';
                continue;
            }
            //Se mira el VALOR aunque la clave traiga lo mismo: lo que se guarda es el valor.
            $danger = self::dangerIn($value);
            if ($danger !== null) {
                $rejected[$key] = $danger;
                continue;
            }
            $keyTags = self::tagSequence($key);
            if ($keyTags === null) {
                $rejected[$key] = 'no-analizable';
                continue;
            }
            if (self::tagSequence($value) !== $keyTags) {
                $rejected[$key] = 'etiquetas-distintas';
                continue;
            }
            //«<=» y no «==»: lo que se pinta en un atributo no trae «"» en la clave (su traducción queda en 0), y donde la trae, «==» tampoco impedía recolocarla.
            $keySkeleton = self::skeleton($key);
            $valueSkeleton = self::skeleton($value);
            if ($keySkeleton === null || $valueSkeleton === null) {
                $rejected[$key] = 'no-analizable';
                continue;
            }
            if ($valueSkeleton['tags'] !== $keySkeleton['tags'] || $valueSkeleton['quotes'] > $keySkeleton['quotes'] || $valueSkeleton['lt'] > $keySkeleton['lt'] || $valueSkeleton['gt'] > $keySkeleton['gt']) {
                $rejected[$key] = 'estructura-distinta';
                continue;
            }
            $keyPlaceholders = self::placeholders($key);
            $valuePlaceholders = self::placeholders($value);
            if ($keyPlaceholders === null || $valuePlaceholders === null) {
                $rejected[$key] = 'no-analizable';
                continue;
            }
            //Lo inválido se mira en el VALOR aunque la clave lo traiga igual: sprintf(__(…)) lanzaría con lo guardado.
            if ($valuePlaceholders['invalid'] || $valuePlaceholders['found'] !== $keyPlaceholders['found']) {
                $rejected[$key] = 'marcadores-distintos';
                continue;
            }
            $accepted[$key] = $value;
        }
        return ['accepted' => $accepted, 'rejected' => $rejected];
    }

    /**
     * Los nombres de etiqueta en orden, con «/» delante de los de cierre.
     *
     * @param string $html
     * @return string[]|null null si la expresión no pudo analizar el texto: quien llama rechaza.
     */
    private static function tagSequence(string $html): ?array
    {
        if (preg_match_all('/<\s*(\/?)\s*([a-zA-Z][a-zA-Z0-9-]*)/', $html, $matches, \PREG_SET_ORDER) === false) {
            return null;
        }
        return array_map(fn (array $tag): string => $tag[1] . mb_strtolower($tag[2]), $matches);
    }

    /**
     * El esqueleto de un texto: cada etiqueta tal cual (nombre, atributos y valores, en orden) y cuántas «"», «<» y «>»
     * quedan fuera de ellas. El apóstrofo no cuenta: lo usan el francés y el inglés.
     *
     * @param string $html
     * @return array{tags: string[], quotes: int, lt: int, gt: int}|null null si la expresión no pudo analizar el texto.
     */
    private static function skeleton(string $html): ?array
    {
        if (preg_match_all(self::TAG_PATTERN, $html, $matches) === false) {
            return null;
        }
        $outside = preg_replace(self::TAG_PATTERN, '', $html);
        if ($outside === null) {
            return null;
        }
        return [
            'tags' => $matches[0],
            'quotes' => substr_count($outside, '"'),
            'lt' => substr_count($outside, '<'),
            'gt' => substr_count($outside, '>'),
        ];
    }

    /**
     * Los marcadores de un texto, ordenados: la traducción puede moverlos, no cambiarlos. De printf cuenta lo que decide
     * cuántos argumentos consume y cuánto ocupa: posición, ancho, precisión (con sus «*») y conversión. Las banderas y
     * la «l» no consumen argumento y no cuentan: «% s» es «%s». invalid: algún marcador con el que sprintf lanzaría
     * (conversión desconocida, «%» al final, posición 0, un número que pasa de INT_MAX).
     *
     * @param string $text
     * @return array{found: string[], invalid: bool}|null null si la expresión no pudo analizar el texto.
     */
    private static function placeholders(string $text): ?array
    {
        if (preg_match_all(self::PLACEHOLDER_PATTERN, $text, $matches, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL) === false) {
            return null;
        }
        $found = [];
        $invalid = false;
        foreach ($matches as $match) {
            if ($match[0] === '%%') {
                continue;
            }
            if (!isset($match['conversion'])) {
                $found[] = (string) $match[0];
                continue;
            }
            $conversion = $match['conversion'];
            if ($conversion === '' || !str_contains(self::PRINTF_CONVERSIONS, $conversion) || $match['pos'] === '0') {
                $invalid = true;
            }
            foreach ([$match['pos'], $match['width'], $match['precision']] as $number) {
                if ($number !== null && $number !== '*' && (strlen(ltrim($number, '0')) > 10 || (int) $number >= 2147483647)) {
                    $invalid = true;
                }
            }
            $found[] = '%' . (isset($match['pos']) ? $match['pos'] . '$' : '') . ($match['width'] ?? '') . (isset($match['dot']) ? '.' . ($match['precision'] ?? '') : '') . $conversion;
        }
        sort($found, \SORT_STRING);
        return ['found' => $found, 'invalid' => $invalid];
    }

    /**
     * @param string $value
     * @return string|null El motivo de rechazo, o null si no trae carga.
     */
    private static function dangerIn(string $value): ?string
    {
        $tags = self::tagSequence($value);
        if ($tags === null) {
            return 'no-analizable';
        }
        foreach ($tags as $tag) {
            $name = ltrim($tag, '/');
            if (in_array($name, self::FORBIDDEN_TAGS, true)) {
                return "etiqueta-prohibida:{$name}";
            }
        }
        if (preg_match('/<[^>]*\son[a-z]+\s*=/i', $value) === 1) {
            return 'atributo-on';
        }
        //También fuera de «<…>»: el valor se pinta dentro de atributos. Sin letra ni cifra delante, para no tocar «salmón=».
        if (preg_match('/(?<![\p{L}\p{N}_-])on[a-z]+\s*=/iu', $value) === 1) {
            return 'atributo-on';
        }
        if (preg_match('/javascript\s*:/i', $value) === 1) {
            return 'javascript';
        }
        return null;
    }

    /**
     * Obtiene el archivo de traducciones dinámicas actual
     *
     * @return JSONTranslationsPackage
     */
    public static function getCurrentDynamicTranslationsJSON()
    {
        $DYNAMIC_TRANSLATIONS_CONFIG = get_config('DYNAMIC_TRANSLATIONS');
        $baseFolderName = $DYNAMIC_TRANSLATIONS_CONFIG['folderName'];
        $langDynamicTranslationsDirectory = new DirectoryObject(basepath("app/lang/{$baseFolderName}/"));
        $currentJSONFile = append_to_path_system($langDynamicTranslationsDirectory->getPath(), 'current-translations.json');
        $currentJSONData = new JSONTranslationsPackage(new \DateTime('1990-01-01 00:00:00'), []);
        if (file_exists($currentJSONFile)) {
            $currentJSON = file_get_contents($currentJSONFile);
            $currentJSONData = JSONTranslationsPackage::createFromJSON($currentJSON);
        }
        return $currentJSONData;
    }

    /**
     * Guarda el archivo de traducciones dinámicas actual. false si no se pudo: quien vacía la base tiene que mirarlo.
     *
     * @param JSONTranslationsPackage $currentJSONData
     * @return bool
     */
    public static function saveCurrentDynamicTranslationsJSON(JSONTranslationsPackage $currentJSONData): bool
    {
        $DYNAMIC_TRANSLATIONS_CONFIG = get_config('DYNAMIC_TRANSLATIONS');
        $baseFolderName = $DYNAMIC_TRANSLATIONS_CONFIG['folderName'];
        $langDynamicTranslationsDirectory = new DirectoryObject(basepath("app/lang/{$baseFolderName}/"));
        $currentJSONFile = append_to_path_system($langDynamicTranslationsDirectory->getPath(), 'current-translations.json');
        return self::writeJSONFile($currentJSONFile, $currentJSONData);
    }

    /**
     * Escribe el JSON entero o nada: un temporal en la misma carpeta y rename(). false si no se pudo codificar o escribir;
     * sin avisos, que aquí abortarían la petición.
     *
     * @param string $file
     * @param mixed $data
     * @return bool
     */
    public static function writeJSONFile(string $file, $data): bool
    {
        $json = json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $directory = dirname($file);
        if ($json === false || !is_dir($directory) || !is_writable($directory)) {
            return false;
        }
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $file)) {
            if (is_file($temporary)) {
                //RETORNO-IGNORADO: el temporal que no llegó a su sitio se retira si se puede; el fallo ya se devuelve.
                unlink($temporary);
            }
            return false;
        }
        return true;
    }

}
