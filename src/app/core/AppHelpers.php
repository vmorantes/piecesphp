<?php

/**
 * AppHelpers.php
 * Funciones globales
 *
 * Grupo de funciones utilitarias de la aplicación.
 *
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 */

use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Exceptions\RouteDuplicateNameException;
use PiecesPHP\Core\Exceptions\SessionRequiredException;
use PiecesPHP\Core\Menu\MenuGroupCollection;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Routing\Router;
use PiecesPHP\Core\Routing\Slim3Compatibility\Http\StatusCode;
use PiecesPHP\Core\StringManipulate;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserDataPackage;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Middleware\ErrorMiddleware;
use Slim\Routing\RouteCollectorProxy;
use Spatie\Url\Url as URLManager;

/**
 * Obtiene el valor de la configuración solicitada.
 *
 * @param string $name Nombre de la configuración
 * @return mixed|boolean Devuelve el valor o false si no existe o es null
 */
function get_config(string $name)
{
    $initialName = $name;
    $isSEOElement = array_key_exists($name, array_flip(SettingsController::SEO_OPTIONS_CONFIG_NAME_BY_FORM_NAME));
    if ($isSEOElement) {

        $defaultLang = Config::get_default_lang();
        $currentLang = Config::get_lang();

        if ($defaultLang !== $currentLang) {
            $name .= "_{$currentLang}";
        }

    } else if ($name === 'cacheStamp') {
        $value = Config::get_config($name);
        if (is_string($value)) {
            return $value;
        } else {
            return static_files_cache_stamp();
        }
    }

    $value = Config::get_config($name);

    if ($isSEOElement && $value === false) {
        $value = Config::get_config($initialName);
    }

    return $value;
}

/**
 * Establece el valor de la configuración señalada.
 *
 * @param string $name Nombre de la configuración
 * @param mixed $value Valor que se establecerá
 * @return void
 */
function set_config(string $name, $value)
{
    Config::set_config($name, $value);
}

/**
 * Agrega información a la configuración front_configurations
 * @param string $name
 * @param mixed $value
 * @return array Devuelve el valor completo de front_configurations
 */
function add_to_front_configurations(string $name, $value)
{
    $frontConfigurations = get_config('front_configurations');
    $frontConfigurations = !is_array($frontConfigurations) ? [] : $frontConfigurations;
    $frontConfigurations[$name] = $value;
    set_config('front_configurations', $frontConfigurations);
    return $frontConfigurations;
}

/**
 * Devuelve el valor completo de front_configurations
 * @return array
 */
function get_front_configurations()
{
    $frontConfigurations = get_config('front_configurations');
    $frontConfigurations = !is_array($frontConfigurations) ? [] : $frontConfigurations;
    return $frontConfigurations;
}

/**
 * Devuelve el valor seleccionado de front_configurations
 * @param string $name
 * @return mixed
 */
function get_front_configuration(string $name)
{
    $frontConfigurations = get_config('front_configurations');
    $frontConfigurations = !is_array($frontConfigurations) ? [] : $frontConfigurations;
    $value = array_key_exists($name, $frontConfigurations) ? $frontConfigurations[$name] : null;
    return $value;
}

/**
 * Obtiene el valor de $config['title]
 *
 * @param bool $appendTitleApp
 * @param string $separator
 * @param bool $reverse
 *
 * @return string
 */
function get_title(bool $appendTitleApp = false, ?string $separator = null, bool $reverse = true)
{
    $title = get_config('title');
    $title_app = get_config('title_app');
    $separator = $separator !== null ? $separator : ' - ';

    if ($title !== false) {
        if ($appendTitleApp && $title_app != $title) {
            return $reverse ? $title_app . $separator . get_config('title') : get_config('title') . $separator . $title_app;
        } else {
            return get_config('title');
        }
    } else {

        if ($title_app !== false) {

            return $title_app;

        } else {

            return 'Web';

        }

    }
}

/**
 * Establece el valor de $config['title]
 *
 * @param string $title
 * @return void
 */
function set_title(string $title)
{
    mb_strlen($title) > 0 ? set_config('title', $title) : set_config('title', false);
}

/**
 * Obtiene el formato de fecha preferido para el idioma actual
 * @param string $defaultFormat
 * @param bool $sqlType
 * @return string
 */
function get_default_format_date(?string $defaultFormat = null, bool $sqlType = false)
{
    $default = !$sqlType ? 'Y-m-d' : '%Y-%m-%d';
    $defaultFormat = $defaultFormat ?? $default;
    $format = !$sqlType ? get_config('format_date_lang') : get_config('format_date_lang_sql');
    $format = is_array($format) && isset($format[Config::get_lang()]) ? $format[Config::get_lang()] : null;
    return is_string($format) ? $format : $defaultFormat;
}

/**
 * Verifica si la petición es del mismo dominio
 * @return bool
 */
function requestIsSameDomain()
{
    //Verificar si es acceso por terminal (CLI)
    if (defined('STDIN')) {
        return true;
    }
    // 1. Determinar el protocolo (considerando proxies)
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ||
        $_SERVER['SERVER_PORT'] == 443;
    $protocol = $isHttps ? 'https://' : 'http://';
    // 2. Determinar el dominio actual (considerando proxies)
    $allowedHosts = get_config('allowed_hosts');
    $host = \PiecesPHP\Core\AllowedHosts::hostForSameDomain($_SERVER, is_array($allowedHosts) ? $allowedHosts : [], get_config('allowed_hosts_infer_www') !== false);
    // 3. Obtener origen y referer
    $origin = is_string($_SERVER['HTTP_ORIGIN'] ?? null) ? $_SERVER['HTTP_ORIGIN'] : '';
    $referer = is_string($_SERVER['HTTP_REFERER'] ?? null) ? $_SERVER['HTTP_REFERER'] : '';
    //Origen EXACTO, no «empieza por»: https://sitio.com.otro.test empieza como https://sitio.com y no es el mismo dominio.
    return same_domain_request(url_origin($protocol . $host), $origin, $referer, is_local());
}

/**
 * @param string $resource
 * @param bool $withLang
 * @return string
 */
function baseurl(string $resource = "", bool $withLang = false)
{
    return Config::baseurl($resource, $withLang);
}

/**
 * Alias de baseurl()
 *
 * @param string $resource
 * @return string
 */
function base_url(string $resource = "")
{
    return baseurl($resource);
}

/**
 * Obtiene la url basado en el idioma actual
 * Nota: Solo si lang_by_url o lang_by_cookie es true alguno de los dos
 *
 * @param string $current_lang
 * @param string $target_lang
 * @return string
 */
function get_lang_url($current_lang = 'es', $target_lang = 'en')
{
    return convert_lang_url(get_current_url(), $current_lang, $target_lang);
}

/**
 * Convierte la url basado en el idioma actual en su par de otro idioma
 * Nota: Solo si lang_by_url o lang_by_cookie es true alguno de los dos
 *
 * @param string $input_url
 * @param string $current_lang
 * @param string $target_lang
 * @return string
 */
function convert_lang_url($input_url, $current_lang = 'es', $target_lang = 'en')
{

    $langByUrl = get_config('lang_by_url');
    $langByCookie = get_config('lang_by_cookie');
    $lang_url = '';

    if ($langByCookie) {
        $inputURLParams = get_url_params($input_url);
        $inputURLProcess = remove_url_params($input_url, $inputURLParams);
        $lang_url = URLManager::fromString($inputURLProcess)->withQueryParameter('i18n', $target_lang)->__toString();
    } elseif ($langByUrl) {
        $default_lang = get_config('default_lang');
        $target_is_default = $target_lang == $default_lang;
        $current_is_default = $current_lang == $default_lang;
        $current_is_same_target = $current_lang == $target_lang || Config::get_lang() == $target_lang;

        $lang_url = '';

        if (!$current_is_same_target) {

            $input_url_end_slash = last_char($input_url) === '/';

            $base_url = !$current_is_default ? base_url($current_lang) : base_url();

            $protocol_input_url = mb_strpos($input_url, 'https://') !== false ? 'https://' : 'http://';
            $protocol_base_url = mb_strpos($base_url, 'https://') !== false ? 'https://' : 'http://';

            $input_url = str_replace($protocol_input_url, '', $input_url);
            $base_url = str_replace($protocol_base_url, '', $base_url);
            $segment_url = str_replace($base_url, '', $input_url);

            $segments_url = array_filter(explode('/', $segment_url), function ($e) {
                return mb_strlen(trim($e)) > 0;
            });
            $segment_url = implode('/', $segments_url);

            $segment_is_equal_than_input_url = trim($input_url, '/') == $segment_url;
            $segment_is_equal_than_selected_lang = trim($target_lang, '/') == $segment_url;
            $lang_url = !$target_is_default ? (
                !$segment_is_equal_than_selected_lang ?
                baseurl("{$target_lang}/$segment_url") :
                $protocol_input_url . $input_url
            ) : (
                $segment_is_equal_than_input_url ?
                $protocol_input_url . $input_url :
                baseurl("$segment_url")
            );

            $lang_url = str_replace($protocol_base_url, $protocol_input_url, $lang_url);

            $lang_url_end_slash = last_char($lang_url) === '/';

            if ($input_url_end_slash && !$lang_url_end_slash) {
                $lang_url .= '/';
            }

        } else {
            $lang_url = $input_url;
        }

    }

    return $lang_url;
}

/**
 * Devuelve un array con las urls de idiomas posibles de la URL pasado por parámetros o
 * la actual en caso de no proporcionarla
 * Nota: Solo si lang_by_url o lang_by_cookie es true alguno de los dos
 *
 * @param string $url
 * @param bool $short_lang Define si el índice de cada URL es el lenguaje corto o largo ej. ES o Español
 * @return string[]
 */
function get_current_langs_urls(?string $url = null, bool $short_lang = false)
{

    $url = $url ?? get_current_url();
    $urls = [];
    $langs = get_config('allowed_langs');

    foreach ($langs as $lang) {

        $langShort = __($short_lang ? 'langShort' : 'lang', $lang);
        if (is_string($langShort)) {
            $urls[$langShort] = convert_lang_url($url, get_config('app_lang'), $lang);
        }

    }

    return $urls;

}

/**
 * Obtiene PiecesPHP\Core\Config::app_path() y lo une a "/".$resource
 *
 * @param string $resource
 * @return string
 */
function basepath(string $resource = "")
{
    return Config::basepath($resource);
}

/**
 * Obtiene PiecesPHP\Core\Config::app_path() y lo une a "/app/".$resource
 *
 * @param string $resource
 * @return string
 */
function app_basepath($resource = "")
{
    return Config::app_basepath($resource);
}

/**
 * Obtiene PiecesPHP\Core\Config::app_base()
 *
 * @return string
 */
function appbase()
{
    return Config::app_base();
}

/**
 * Traduce el mensaje usando los archivos situados en app/lang.
 *
 * Si el mensaje no existe usa el ingresado tal cual.
 *
 * @param string $type Índice del tipo de mensaje
 * @param string|null $message Índice del mensaje en el tipo dado
 * @param boolean $echo Si es true hace echo, si no solo retorna el mensaje
 * @return ($message is null ? array<string, string> : string)
 * Si $echo es true retorna el string y hace un echo de este.
 * Si $echo es false retorna un string correspondiente al mensaje.
 * Si $message es nulo devuelve el array completo de mensajes en $type
 */
function __(string $type, ?string $message = null, bool $echo = false)
{
    $message = $message === null ? '' : (string) $message;
    return Config::i18n($type, $message, $echo);
}

/**
 * Traduce el mensaje usando el archivo situado en
 * app/lang correspondiente al idioma escogido.
 *
 * Si el mensaje no existe intenta encontrarlo en los definidos en el idioma
 * de la aplicación usando __().
 *
 * @param string $type Índice del tipo de mensaje
 * @param string|null $message Índice del mensaje en el tipo dado
 * @param string $lang Idioma
 * @param boolean $echo Si es true hace echo, si no solo retorna el mensaje
 * @return ($message is null ? array<string, string> : string)
 * Si $echo es true retorna el string y hace un echo de este.
 * Si $echo es false retorna un string correspondiente al mensaje.
 * Si $message es nulo devuelve el array completo de mensajes en $type
 */
function lang(string $type, ?string $message = null, string $lang = 'es', bool $echo = false)
{
    $message = $message === null ? '' : (string) $message;
    return Config::i18n($type, $message, $echo, $lang);
}

/**
 * Devuele el codigo de lenguaje que considera más apropiado para el usuario actual
 * basándose en HTTP_ACCEPT_LANGUAGE
 *
 * @param string[] $supportedLanguages Recibe un array de los idiomas soportados
 * @param ?string $defaultLang
 * @return string
 */
function getPreferredLanguageByHeader(array $supportedLanguages, ?string $defaultLang = null)
{

    $default = $defaultLang !== null ? $defaultLang : Config::get_default_lang();

    //Verificar si se envió la cabecera Accept-Language
    if (!isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
        return $default; // Si no existe la cabecera, usar el idioma por defecto
    }

    //Obtener la cabecera y dividirla en las opciones separadas por comas
    $acceptLanguage = $_SERVER['HTTP_ACCEPT_LANGUAGE'];
    $languages = explode(',', $acceptLanguage);

    //Crear un arreglo para almacenar las preferencias del cliente
    $preferences = [];

    //Analizar cada opción del encabezado
    foreach ($languages as $lang) {
        //Dividir idioma y peso (q)
        $parts = explode(';', $lang);
        $language = trim($parts[0]); // Primer parte es el idioma
        $weight = isset($parts[1]) ? floatval(str_replace('q=', '', $parts[1])) : 1.0; // Peso por defecto es 1.0
        $preferences[$language] = $weight;
    }

    //Ordenar por peso (de mayor a menor)
    arsort($preferences);

    //Comparar las preferencias del usuario con los idiomas soportados
    foreach ($preferences as $language => $weight) {
        //Buscar coincidencias exactas primero
        if (in_array($language, $supportedLanguages)) {
            return $language;
        }

        //Si no hay coincidencia exacta, probar el código base (ej. "es" en vez de "es-ES")
        $baseLanguage = strtok($language, '-'); // Obtener solo la parte antes del guión
        if ($baseLanguage !== false && in_array($baseLanguage, $supportedLanguages)) {
            return $baseLanguage;
        }
    }

    //Si no hay coincidencias, devolver el idioma por defecto
    return $default;
}

/**
 * El archivo del sello de los estáticos. Con $override, solo para las pruebas, lo sustituye y devuelve el anterior.
 *
 * @param string|null $override Una ruta para las pruebas; '' quita la sustitución
 * @return string
 */
function static_files_cache_stamp_file(?string $override = null): string
{
    static $current = null;
    if ($override !== null) {
        $previous = $current ?? '';
        $current = $override === '' ? null : $override;
        return $previous;
    }
    return $current ?? basepath('app/cache/statics-files-stamp.txt');
}

/**
 * El archivo del sello, relativo a src/ cuando está dentro: para los mensajes, sin la ruta del servidor.
 *
 * @return string
 */
function static_files_cache_stamp_relative(): string
{
    $file = static_files_cache_stamp_file();
    $base = rtrim(str_replace('\\', '/', basepath('')), '/') . '/';
    return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
}

/**
 * @param bool $update
 * @param bool|null $written Sale con si se escribió el archivo; null si solo se leyó
 * @return string
 */
function static_files_cache_stamp(bool $update = false, ?bool &$written = null)
{
    $written = null;
    $stamp = 'none';
    $fileCache = static_files_cache_stamp_file();
    $fileCacheDir = dirname($fileCache);
    if (!is_dir($fileCacheDir)) {
        //RETORNO-IGNORADO: si no se pudo, avisa; abajo se mira si se puede escribir.
        \PiecesPHP\Core\Helpers\Directories\InheritedDirectory::createOrWarn($fileCacheDir);
    }

    if (file_exists($fileCache) && !$update) {
        $stamp = file_get_contents($fileCache);
        if (is_string($stamp)) {
            $stamp = substr($stamp, 0, 40);
        } else {
            $stamp = 'none';
        }
    } else {
        $stamp = sha1(uniqid());
        //Un temporal y rename(): reemplaza también un sello de otro dueño en 644 si la carpeta admite escritura (H727), y
        //sin permiso no se intenta, porque en local el aviso aborta. El 0664 lo deja reescribible por el grupo.
        $written = false;
        if (is_writable($fileCacheDir)) {
            $temporary = $fileCache . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (file_put_contents($temporary, $stamp) !== false) {
                //RETORNO-IGNORADO: sin el 0664 el sello sirve igual; solo otro usuario no podría reescribirlo.
                chmod($temporary, 0664);
                $written = rename($temporary, $fileCache);
            }
            if (!$written && is_file($temporary)) {
                //RETORNO-IGNORADO: un temporal que no se pudo borrar no cambia el sello; lo barre la carpeta de caché.
                @unlink($temporary);
            }
        }
        if (!$written && function_exists('log_soft_error')) {
            log_soft_error('El sello de los estáticos (' . static_files_cache_stamp_relative() . ') no se pudo escribir: la carpeta no admite escritura para este usuario; vale solo en memoria.');
        }
    }
    set_config('cacheStamp', $stamp);
    return $stamp;
}

/**
 * @param string $url
 * @return string
 */
function add_cache_stamp_to_url(string $url)
{
    return get_config('cache_stamp_render_files') === true ? add_static_version_to_url($url) : $url;
}

/**
 * La versión de un estático (ADR 0034): la fecha de modificación de su archivo con la marca global de sal, si la URL
 * cuelga de la URL base y resuelve a un archivo bajo src/ (enlaces de server-delegated incluidos); si no, la marca
 * global a secas. Renovar la marca global cambia todas las versiones. Solo un `stat`: nunca lee el archivo ni va a la red.
 *
 * @param string $url
 * @return string 16 caracteres hexadecimales, la marca global entera, o `none` si no hay marca.
 */
function static_file_version(string $url): string
{
    $stamp = get_config('cacheStamp');
    $stamp = is_string($stamp) ? $stamp : static_files_cache_stamp();
    if ($stamp === 'none') {
        return 'none';
    }
    $file = static_file_from_url($url);
    $modified = $file !== null ? @filemtime($file) : false;
    return $modified !== false ? substr(sha1($stamp . ':' . $modified), 0, 16) : $stamp;
}

/**
 * El archivo local que sirve una URL, o null si no cuelga de la URL base, sale de src/ o no existe.
 *
 * @param string $url
 * @return string|null
 */
function static_file_from_url(string $url): ?string
{
    $url = trim($url);
    //Sin URL, relativa al protocolo, o con un esquema que no es http(s) (data:, blob:, mailto:…): no es un archivo de aquí.
    if ($url === '' || str_starts_with($url, '//') || (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) === 1 && preg_match('/^https?:/i', $url) !== 1)) {
        return null;
    }
    $path = (string) parse_url($url, \PHP_URL_PATH);
    $base = baseurl();
    $basePath = '/' . trim((string) parse_url($base, \PHP_URL_PATH), '/');
    if (str_contains($url, '://')) {
        //Absoluta: solo si es de esta instalación.
        if (mb_strtolower((string) parse_url($url, \PHP_URL_HOST)) !== mb_strtolower((string) parse_url($base, \PHP_URL_HOST))) {
            return null;
        }
    }
    if (str_starts_with($path, '/')) {
        $prefix = rtrim($basePath, '/') . '/';
        if (!str_starts_with($path, $prefix)) {
            return null;
        }
        $path = mb_substr($path, mb_strlen($prefix));
    }
    $path = rawurldecode($path);
    //Nada de salir de src/: ni `..` ni un byte nulo.
    if ($path === '' || str_contains($path, "\0") || in_array('..', explode('/', str_replace('\\', '/', $path)), true)) {
        return null;
    }
    $root = realpath(basepath(''));
    $real = realpath(basepath($path));
    if ($root === false || $real === false || !is_file($real) || !str_starts_with($real, rtrim($root, '/') . '/')) {
        return null;
    }
    return $real;
}

/**
 * La URL con `cacheStamp=<versión del archivo>`. Una URL que ya lleva `cacheStamp` se deja como está.
 *
 * @param string $url
 * @return string
 */
function add_static_version_to_url(string $url): string
{
    $version = static_file_version($url);
    if ($version === 'none' || preg_match('/[?&]cacheStamp=/', $url) === 1) {
        return $url;
    }
    return URLManager::fromString($url)->withQueryParameter('cacheStamp', $version)->__toString();
}

/**
 * Imprime los scripts js cargados con las funciones auxiliares de assets
 *
 * @param array|array{
 *  base_url: string,
 *  custom_url: string,
 *  attr: array<string,string>,
 *  attrApplyTo: array<string,string[]>,
 *  attrNoApplyTo: array<string,string[]>,
 * } $config
 * @return void
 */
function load_js(array $config = [])
{
    $global_assets = get_config('global_assets');
    $custom_assets = get_config('custom_assets');
    $asModules = get_config('as_modules_assets');

    ksort($global_assets['js']);
    ksort($custom_assets['js']);

    $jsGlobal = $global_assets['js'];
    $jsCustom = $custom_assets['js'];

    /**
     * @return array<string,string>
     */
    $processAttr = function (array $config, array $currentAttr, string $src) {

        $attrApplyTo = array_key_exists('attrApplyTo', $config) ? $config['attrApplyTo'] : [];
        $attrApplyTo = is_array($attrApplyTo) ? $attrApplyTo : [];

        foreach ($attrApplyTo as $k => $i) {

            $unsetElement = false;

            if (!is_string($k)) {
                $unsetElement = true;
            }

            if (!is_array($i)) {
                $unsetElement = true;
            } else {
                foreach ($i as $ki => $ii) {
                    if (!is_string($ii)) {
                        $unsetElement = true;
                        break;
                    }
                }
            }

            if ($unsetElement) {
                unset($attrApplyTo[$k]);
            }

        }

        $attrNoApplyTo = array_key_exists('attrNoApplyTo', $config) ? $config['attrNoApplyTo'] : [];
        $attrNoApplyTo = is_array($attrNoApplyTo) ? $attrNoApplyTo : [];

        foreach ($attrNoApplyTo as $k => $i) {

            $unsetElement = false;

            if (!is_string($k)) {
                $unsetElement = true;
            }

            if (!is_array($i)) {
                $unsetElement = true;
            } else {
                foreach ($i as $ki => $ii) {
                    if (!is_string($ii)) {
                        $unsetElement = true;
                        break;
                    }
                }
            }

            if ($unsetElement) {
                unset($attrNoApplyTo[$k]);
            }

        }

        $attr = array_key_exists('attr', $config) ? $config['attr'] : [];
        $attr = is_array($attr) ? $attr : [];

        foreach ($attr as $k => $i) {

            $unsetElement = false;

            if (!is_string($k)) {
                $unsetElement = true;
            }

            if (!is_string($i)) {
                $unsetElement = true;
            }

            if ($unsetElement) {
                unset($attr[$k]);
            }

        }

        foreach ($attr as $k => $i) {

            $allowedTo = array_key_exists($k, $attrApplyTo) ? $attrApplyTo[$k] : null;
            $excludeTo = array_key_exists($k, $attrNoApplyTo) ? $attrNoApplyTo[$k] : null;

            if (is_array($allowedTo)) {

                $isAllowed = false;

                foreach ($allowedTo as $regexp) {

                    $regexp = str_replace('/', '\/', $regexp);
                    $isMatch = preg_match('/' . $regexp . '/i', $src) === 1;

                    if ($isMatch) {
                        $isAllowed = true;
                        break;
                    }

                }

                if (is_array($excludeTo)) {

                    foreach ($excludeTo as $regexp) {

                        $regexp = str_replace('/', '\/', $regexp);
                        $isMatch = preg_match('/' . $regexp . '/i', $src) === 1;

                        if ($isMatch) {
                            $isAllowed = false;
                            break;
                        }

                    }

                }

                if ($isAllowed) {
                    $currentAttr[$k] = $i;
                }

            }

        }

        return $currentAttr;

    };

    /**
     * @return string
     */
    $processElement = function (array $config, string $src, array $ingoreConfig = []) use ($processAttr, $asModules) {

        $defaultConfig = [
            'base_url' => [
                'outputName' => 'baseURL',
                'default' => '',
            ],
            'custom_url' => [
                'outputName' => 'baseURL',
                'default' => '',
                'overwrite' => true,
            ],
        ];

        $configValues = [];
        $attributes = [];

        foreach ($defaultConfig as $configName => $configOptions) {

            $outputName = array_key_exists('outputName', $configOptions) ? $configOptions['outputName'] : $configName;
            $defaultValue = array_key_exists('default', $configOptions) ? $configOptions['default'] : null;
            $onAttribute = array_key_exists('onAttribute', $configOptions) ? $configOptions['onAttribute'] : null;
            $overwrite = array_key_exists('overwrite', $configOptions) ? $configOptions['overwrite'] : false;

            if (!in_array($configName, $ingoreConfig)) {

                $isConfigured = array_key_exists($outputName, $configValues);
                $exists = array_key_exists($configName, $config);
                $value = $exists ? $config[$configName] : $defaultValue;

                if (!$isConfigured || ($exists && $overwrite)) {

                    $configValues[$outputName] = $value;

                    if (is_string($onAttribute)) {
                        $attributes[$onAttribute] = $value;
                    }

                }

            }

        }

        $path = ($configValues['baseURL'] ?? '') . $src;
        $attributes['src'] = $path;
        //Revisar si es tipo módulo
        foreach ($asModules as $asModule) {
            if (mb_strpos($src, $asModule) !== false) {
                $attributes['type'] = 'module';
                break;
            }
        }

        $attributes = ($processAttr)($config, $attributes, $src);

        $attributesString = [];

        foreach ($attributes as $ka => $ia) {
            unset($attributes[$ka]);
            $attributesString[] = "{$ka}='{$ia}'";
        }

        $attributesString = implode(' ', $attributesString);
        $element = "<script {$attributesString}></script>";
        return $element;

    };

    foreach ($jsGlobal as $script) {
        $script = rtrim($script, '/');
        $script = add_static_version_to_url($script);
        $tag = ($processElement)($config, $script, [
            'custom_url',
        ]);
        echo $tag . "\n";
    }

    foreach ($jsCustom as $script) {
        $script = rtrim($script, '/');
        $script = add_static_version_to_url($script);
        $tag = ($processElement)($config, $script, []);
        echo $tag . "\n";
    }
}

/**
 * Imprime los link css cargados con las funciones auxiliares de assets
 *
 * @param array|array{
 *  rel: string,
 *  base_url: string,
 *  custom_url: string,
 *  attr: array<string,string>,
 *  attrApplyTo: array<string,string[]>,
 * } $config
 * @return void
 */
function load_css(array $config = [])
{
    $global_assets = get_config('global_assets');
    $custom_assets = get_config('custom_assets');

    ksort($global_assets['css']);
    ksort($custom_assets['css']);

    $cssGlobal = $global_assets['css'];
    $cssCustom = $custom_assets['css'];

    /**
     * @return array<string,string>
     */
    $processAttr = function (array $config, array $currentAttr, string $src) {

        $attrApplyTo = array_key_exists('attrApplyTo', $config) ? $config['attrApplyTo'] : [];
        $attrApplyTo = is_array($attrApplyTo) ? $attrApplyTo : [];

        foreach ($attrApplyTo as $k => $i) {

            $unsetElement = false;

            if (!is_string($k)) {
                $unsetElement = true;
            }

            if (!is_array($i)) {
                $unsetElement = true;
            } else {
                foreach ($i as $ki => $ii) {
                    if (!is_string($ii)) {
                        $unsetElement = true;
                        break;
                    }
                }
            }

            if ($unsetElement) {
                unset($attrApplyTo[$k]);
            }

        }

        $attrNoApplyTo = array_key_exists('attrNoApplyTo', $config) ? $config['attrNoApplyTo'] : [];
        $attrNoApplyTo = is_array($attrNoApplyTo) ? $attrNoApplyTo : [];

        foreach ($attrNoApplyTo as $k => $i) {

            $unsetElement = false;

            if (!is_string($k)) {
                $unsetElement = true;
            }

            if (!is_array($i)) {
                $unsetElement = true;
            } else {
                foreach ($i as $ki => $ii) {
                    if (!is_string($ii)) {
                        $unsetElement = true;
                        break;
                    }
                }
            }

            if ($unsetElement) {
                unset($attrNoApplyTo[$k]);
            }

        }

        $attr = array_key_exists('attr', $config) ? $config['attr'] : [];
        $attr = is_array($attr) ? $attr : [];

        foreach ($attr as $k => $i) {

            $unsetElement = false;

            if (!is_string($k)) {
                $unsetElement = true;
            }

            if (!is_string($i)) {
                $unsetElement = true;
            }

            if ($unsetElement) {
                unset($attr[$k]);
            }

        }

        foreach ($attr as $k => $i) {

            $allowedTo = array_key_exists($k, $attrApplyTo) ? $attrApplyTo[$k] : null;
            $excludeTo = array_key_exists($k, $attrNoApplyTo) ? $attrNoApplyTo[$k] : null;

            if (is_array($allowedTo)) {

                $isAllowed = false;

                foreach ($allowedTo as $regexp) {

                    $regexp = str_replace('/', '\/', $regexp);
                    $isMatch = preg_match('/' . $regexp . '/i', $src) === 1;

                    if ($isMatch) {
                        $isAllowed = true;
                        break;
                    }

                }

                if (is_array($excludeTo)) {

                    foreach ($excludeTo as $regexp) {

                        $regexp = str_replace('/', '\/', $regexp);
                        $isMatch = preg_match('/' . $regexp . '/i', $src) === 1;

                        if ($isMatch) {
                            $isAllowed = false;
                            break;
                        }

                    }

                }

                if ($isAllowed) {
                    $currentAttr[$k] = $i;
                }

            }

        }

        return $currentAttr;

    };

    /**
     * @return string
     */
    $processElement = function (array $config, string $src, array $ingoreConfig = []) use ($processAttr) {

        $defaultConfig = [
            'rel' => [
                'outputName' => 'rel',
                'default' => 'stylesheet',
                'onAttribute' => 'rel',
            ],
            'base_url' => [
                'outputName' => 'baseURL',
                'default' => '',
            ],
            'custom_url' => [
                'outputName' => 'baseURL',
                'default' => '',
                'overwrite' => true,
            ],
        ];

        $configValues = [];
        $attributes = [];

        foreach ($defaultConfig as $configName => $configOptions) {

            $outputName = array_key_exists('outputName', $configOptions) ? $configOptions['outputName'] : $configName;
            $defaultValue = array_key_exists('default', $configOptions) ? $configOptions['default'] : null;
            $onAttribute = array_key_exists('onAttribute', $configOptions) ? $configOptions['onAttribute'] : null;
            $overwrite = array_key_exists('overwrite', $configOptions) ? $configOptions['overwrite'] : false;

            if (!in_array($configName, $ingoreConfig)) {

                $isConfigured = array_key_exists($outputName, $configValues);
                $exists = array_key_exists($configName, $config);
                $value = $exists ? $config[$configName] : $defaultValue;

                if (!$isConfigured || ($exists && $overwrite)) {

                    $configValues[$outputName] = $value;

                    if (is_string($onAttribute)) {
                        $attributes[$onAttribute] = $value;
                    }

                }

            }

        }

        $path = ($configValues['baseURL'] ?? '') . $src;
        $attributes['href'] = $path;

        $attributes = ($processAttr)($config, $attributes, $src);

        $attributesString = [];

        foreach ($attributes as $ka => $ia) {
            unset($attributes[$ka]);
            $attributesString[] = "{$ka}='{$ia}'";
        }

        $attributesString = implode(' ', $attributesString);
        $element = "<link {$attributesString}>";
        return $element;

    };

    foreach ($cssGlobal as $stylesheet) {
        $stylesheet = rtrim($stylesheet, '/');
        $stylesheet = add_static_version_to_url($stylesheet);
        $tag = ($processElement)($config, $stylesheet, [
            'custom_url',
        ]);
        echo $tag . "\n";
    }

    foreach ($cssCustom as $stylesheet) {
        $stylesheet = rtrim($stylesheet, '/');
        $stylesheet = add_static_version_to_url($stylesheet);
        $tag = ($processElement)($config, $stylesheet);
        echo $tag . "\n";
    }

}
/**
 * Imprime los link de fuentes cargados con las funciones auxiliares de assets
 *
 * @param array|array{
 *  base_url: string,
 *  custom_url: string,
 *  attr: array<string,string>,
 *  attrApplyTo: array<string,string[]>,
 *  attrNoApplyTo: array<string,string[]>,
 * } $config
 * @return void
 */
function load_font(array $config = [])
{
    $global_assets = get_config('global_assets');
    $custom_assets = get_config('custom_assets');

    ksort($global_assets['font']);
    ksort($custom_assets['font']);

    $fontGlobal = $global_assets['font'];
    $fontCustom = $custom_assets['font'];

    /**
     * @return array<string,string>
     */
    $processAttr = function (array $config, array $currentAttr, string $src) {

        $attrApplyTo = array_key_exists('attrApplyTo', $config) ? $config['attrApplyTo'] : [];
        $attrApplyTo = is_array($attrApplyTo) ? $attrApplyTo : [];

        foreach ($attrApplyTo as $k => $i) {

            $unsetElement = false;

            if (!is_string($k)) {
                $unsetElement = true;
            }

            if (!is_array($i)) {
                $unsetElement = true;
            } else {
                foreach ($i as $ki => $ii) {
                    if (!is_string($ii)) {
                        $unsetElement = true;
                        break;
                    }
                }
            }

            if ($unsetElement) {
                unset($attrApplyTo[$k]);
            }

        }

        $attrNoApplyTo = array_key_exists('attrNoApplyTo', $config) ? $config['attrNoApplyTo'] : [];
        $attrNoApplyTo = is_array($attrNoApplyTo) ? $attrNoApplyTo : [];

        foreach ($attrNoApplyTo as $k => $i) {

            $unsetElement = false;

            if (!is_string($k)) {
                $unsetElement = true;
            }

            if (!is_array($i)) {
                $unsetElement = true;
            } else {
                foreach ($i as $ki => $ii) {
                    if (!is_string($ii)) {
                        $unsetElement = true;
                        break;
                    }
                }
            }

            if ($unsetElement) {
                unset($attrNoApplyTo[$k]);
            }

        }

        $attr = array_key_exists('attr', $config) ? $config['attr'] : [];
        $attr = is_array($attr) ? $attr : [];

        foreach ($attr as $k => $i) {

            $unsetElement = false;

            if (!is_string($k)) {
                $unsetElement = true;
            }

            if (!is_string($i)) {
                $unsetElement = true;
            }

            if ($unsetElement) {
                unset($attr[$k]);
            }

        }

        foreach ($attr as $k => $i) {

            $allowedTo = array_key_exists($k, $attrApplyTo) ? $attrApplyTo[$k] : null;
            $excludeTo = array_key_exists($k, $attrNoApplyTo) ? $attrNoApplyTo[$k] : null;

            if (is_array($allowedTo)) {

                $isAllowed = false;

                foreach ($allowedTo as $regexp) {

                    $regexp = str_replace('/', '\/', $regexp);
                    $isMatch = preg_match('/' . $regexp . '/i', $src) === 1;

                    if ($isMatch) {
                        $isAllowed = true;
                        break;
                    }

                }

                if (is_array($excludeTo)) {

                    foreach ($excludeTo as $regexp) {

                        $regexp = str_replace('/', '\/', $regexp);
                        $isMatch = preg_match('/' . $regexp . '/i', $src) === 1;

                        if ($isMatch) {
                            $isAllowed = false;
                            break;
                        }

                    }

                }

                if ($isAllowed) {
                    $currentAttr[$k] = $i;
                }

            }

        }

        return $currentAttr;

    };

    /**
     * @return string
     */
    $processElement = function (array $config, string $src, array $ingoreConfig = []) use ($processAttr) {

        $defaultConfig = [
            'base_url' => [
                'outputName' => 'baseURL',
                'default' => '',
            ],
            'custom_url' => [
                'outputName' => 'baseURL',
                'default' => '',
                'overwrite' => true,
            ],
        ];

        $configValues = [];
        $attributes = [];

        foreach ($defaultConfig as $configName => $configOptions) {

            $outputName = array_key_exists('outputName', $configOptions) ? $configOptions['outputName'] : $configName;
            $defaultValue = array_key_exists('default', $configOptions) ? $configOptions['default'] : null;
            $onAttribute = array_key_exists('onAttribute', $configOptions) ? $configOptions['onAttribute'] : null;
            $overwrite = array_key_exists('overwrite', $configOptions) ? $configOptions['overwrite'] : false;

            if (!in_array($configName, $ingoreConfig)) {

                $isConfigured = array_key_exists($outputName, $configValues);
                $exists = array_key_exists($configName, $config);
                $value = $exists ? $config[$configName] : $defaultValue;

                if (!$isConfigured || ($exists && $overwrite)) {

                    $configValues[$outputName] = $value;

                    if (is_string($onAttribute)) {
                        $attributes[$onAttribute] = $value;
                    }

                }

            }

        }

        $path = ($configValues['baseURL'] ?? '') . $src;
        $attributes['href'] = $path;
        $attributes['as'] = 'style';

        $attributes = ($processAttr)($config, $attributes, $src);

        $attributesString = [];

        foreach ($attributes as $ka => $ia) {
            unset($attributes[$ka]);
            $attributesString[] = "{$ka}='{$ia}'";
        }

        $attributesString = implode(' ', $attributesString);
        $element = "<link {$attributesString}>";
        return $element;

    };

    foreach ($fontGlobal as $stylesheet) {
        $stylesheet = rtrim($stylesheet, '/');
        $stylesheet = add_static_version_to_url($stylesheet);
        $tag = ($processElement)($config, $stylesheet, [
            'custom_url',
        ]);
        echo $tag . "\n";
    }

    foreach ($fontCustom as $stylesheet) {
        $stylesheet = rtrim($stylesheet, '/');
        $stylesheet = add_static_version_to_url($stylesheet);
        $tag = ($processElement)($config, $stylesheet);
        echo $tag . "\n";
    }

}

/**
 * Verifica que el asset global solicitado exista, de ser así devuelve el índice en el array
 * de assets globales según el tipo que corresponda, si no existe devuelve false
 *
 * @param string $asset
 * @param string $type
 * @return int|false
 */
function has_global_asset(string $asset, string $type)
{

    $global_assets = get_config('global_assets');
    $assets = [];
    $index_asset = false;

    if ($type == 'js') {
        $assets = $global_assets[$type];
    } else if ($type == 'css') {
        $assets = $global_assets[$type];
    } else if ($type == 'font') {
        $assets = $global_assets[$type];
    }

    if ($type == 'js' || $type == 'css' || $type == 'font') {

        $index_asset = array_search($asset, $assets);

    }

    return $index_asset;
}

/**
 * Añade un asset global del tipo definido, devuelve true en caso de que la operación sea existosa, esto es; cuando
 * agrega el elemento o el elemento ya existe, false en caso contrario.
 *
 * @param string $asset
 * @param string $type
 * @return bool
 */
function add_global_asset(string $asset, string $type)
{
    $global_assets = get_config('global_assets');
    $exists = isset($global_assets[$type]) && in_array($asset, $global_assets[$type]);

    if (is_string($asset) && mb_strlen($asset) > 0 && ($type == "js" || $type == "css" || $type == "font")) {

        if (!$exists) {

            if ($type == "js") {

                //Al final, nunca en count(): tras quitar uno, count() es la clave de otro y lo pisaría (H803).
                $global_assets['js'][] = $asset;
                set_config('global_assets', $global_assets);

                return true;

            } else if ($type == "css") {

                $global_assets['css'][] = $asset;
                set_config('global_assets', $global_assets);

                return true;

            } else if ($type == "font") {

                $global_assets['font'][] = $asset;
                set_config('global_assets', $global_assets);

                return true;

            }

        }

        return true;

    } else {
        return false;
    }

}

/**
 * Verifica si existe el asset en los globales y si es de tipo requerido
 *
 * @param string $asset
 * @param string $type
 * @return bool
 */
function is_global_required_asset(string $asset, string $type)
{
    return index_global_required_asset($asset, $type) !== null;
}

/**
 * Busca el índice del asset global requerido del tipo que corresponda, si existe devuelve el índice,
 * de lo contrario devuelve null
 *
 * @param string $asset
 * @param string $type
 * @return int|null
 */
function index_global_required_asset(string $asset, string $type)
{
    $global_requireds_assets = get_config('global_requireds_assets');
    $index = null;

    if (is_array($global_requireds_assets) && mb_strlen($asset) > 0 && ($type == 'css' || $type == 'js' || $type == 'font')) {

        if (array_key_exists($type, $global_requireds_assets)) {

            $assets = $global_requireds_assets[$type];

            if (in_array($asset, $assets)) {
                $index = array_search($asset, $assets);
            }

        }

    }

    return $index;

}

/**
 * Añade un asset del tipo correspondiente a la lista de globales requeridos
 *
 * @param string $asset
 * @param string $type
 * @return void
 */
function add_global_required_asset(string $asset, string $type)
{
    $global_requireds_assets = get_config('global_requireds_assets');
    $global_requireds_assets = is_array($global_requireds_assets) ? $global_requireds_assets : [
        'css' => [],
        'js' => [],
        'font' => [],
    ];

    $add = add_global_asset($asset, $type);

    if ($add) {
        $global_requireds_assets[$type][] = $asset;
        set_config('global_requireds_assets', $global_requireds_assets);
    }

}

/**
 * Añade múltiples assets del tipo correspondiente a la lista de globales (itera sobre add_global_asset)
 *
 * @param string[] $custom_assets
 * @param string $type
 * @return void
 */
function add_global_assets(array $custom_assets, string $type)
{
    foreach ($custom_assets as $asset) {
        add_global_asset($asset, $type);
    }
}

/**
 * Añade múltiples assets del tipo correspondiente a la lista de globales requeridos (itera sobre add_global_required_asset)
 *
 * @param string[] $custom_assets
 * @param string $type
 * @return void
 */
function add_global_requireds_assets(array $custom_assets, string $type)
{
    foreach ($custom_assets as $asset) {
        add_global_required_asset($asset, $type);
    }
}

/**
 * Añade un elemento a la lista de los que se importan como módulos (JS)
 *
 * @param string $asset
 * @return void
 */
function add_as_module_asset(string $asset)
{
    $as_modules_assets = get_config('as_modules_assets');
    $as_modules_assets = is_array($as_modules_assets) ? $as_modules_assets : [];
    if (!in_array($asset, $as_modules_assets)) {
        $as_modules_assets[] = $asset;
    }
    set_config('as_modules_assets', $as_modules_assets);
}

/**
 * Añade múltiples elementos a la lista de los que se importan como módulos (JS)
 *
 * @param string[] $assets
 * @return void
 */
function add_as_module_assets(array $assets)
{
    foreach ($assets as $asset) {
        add_as_module_asset($asset);
    }
}

/**
 * Remueve un asset global, devuelve el índice si fue removido, devuelve false si no existe
 * o en caso de no removerse por ser requerido (para lo cual debe usarse remove_global_required_asset)
 *
 * @param string $asset
 * @param string $type
 * @return false|int
 */
function remove_global_asset(string $asset, string $type)
{

    if (!is_global_required_asset($asset, $type)) {

        $global_assets = get_config('global_assets');
        $index_asset = has_global_asset($asset, $type);

        if ($index_asset !== false) {
            unset($global_assets[$type][$index_asset]);
        }

        set_config('global_assets', $global_assets);

        return $index_asset;

    } else {
        return false;
    }

}

/**
 * Remueve un asset global requerido
 *
 * @param string $asset
 * @param string $type
 * @return void
 */
function remove_global_required_asset(string $asset, string $type)
{
    $index = index_global_required_asset($asset, $type);

    if ($index !== null) {
        $global_requireds_assets = get_config('global_requireds_assets');
        unset($global_requireds_assets[$type][$index]);
        //Guardado ANTES: remove_global_asset() se niega a quitar lo que siga figurando como requerido.
        set_config('global_requireds_assets', $global_requireds_assets);
        remove_global_asset($asset, $type);
    }

}

/**
 * Remueve un asset importado
 *
 * @param string $assetName
 * @return void
 */
function remove_imported_asset(string $assetName)
{

    $importedAssets = get_config('imported_assets');
    $defaultAssets = get_config('default_assets');
    if (array_key_exists($assetName, $defaultAssets) && array_key_exists($assetName, $importedAssets)) {

        $assetsSources = $defaultAssets[$assetName];
        $extractScalar = function ($array) use (&$extractScalar) {
            $scalars = [];
            foreach ($array as $element) {

                if (is_array($element)) {
                    $subScalars = ($extractScalar)($element);
                    foreach ($subScalars as $subElement) {
                        $scalars[] = $subElement;
                    }
                } else {
                    $scalars[] = $element;
                }

            }
            return $scalars;
        };

        $sourcesToRemove = array_unique(($extractScalar)($assetsSources));

        foreach ($sourcesToRemove as $source) {
            remove_global_required_asset($source, 'css');
            remove_global_required_asset($source, 'js');
            remove_global_required_asset($source, 'font');
            remove_global_asset($source, 'css');
            remove_global_asset($source, 'js');
            remove_global_asset($source, 'font');
        }
        unset($importedAssets[$assetName]);
        set_config('imported_assets', $importedAssets);
    }

}

/**
 * Define la lista de assets no globales, segun el tipo que corresponda.
 * Es una definición por fuerza bruta, cuide de pasar los valores adecuados.
 *
 * @param string[] $custom_assets
 * @param string $type
 * @return void
 */
function set_custom_assets(array $custom_assets, string $type)
{
    $custom_assets = array_filter($custom_assets, function ($item) {
        return is_string($item) && mb_strlen($item) > 0;
    });
    $_custom_assets = get_config('custom_assets');
    if ($type == "js") {
        $_custom_assets['js'] = $custom_assets;
        set_config('custom_assets', $_custom_assets);
    } else if ($type == "css") {
        $_custom_assets['css'] = $custom_assets;
        set_config('custom_assets', $_custom_assets);
    } else if ($type == "font") {
        $_custom_assets['font'] = $custom_assets;
        set_config('custom_assets', $_custom_assets);
    }
}

/**
 * Define la lista de assets globales, segun el tipo que corresponda.
 * Es una definición por fuerza bruta, cuide de pasar los valores adecuados.
 *
 * @param string[] $assets
 * @param string $type
 * @return void
 */
function set_global_assets(array $assets, string $type)
{
    $global_assets = get_config('global_assets');
    if ($type == "js") {
        $global_assets['js'] = $assets;
        set_config('global_assets', $global_assets);
    } else if ($type == "css") {
        $global_assets['css'] = $assets;
        set_config('global_assets', $global_assets);
    } else if ($type == "font") {
        $global_assets['font'] = $assets;
        set_config('global_assets', $global_assets);
    }
}

/**
 * Borra todos las librerías front importadas por import_front_library
 *
 * @return void
 */
function clear_assets_imports()
{

    $libraries = get_config('default_assets');
    $imported = get_config('imported_assets');
    $cssFiles = [];
    $jsFiles = [];
    $fontFiles = [];

    set_config('imported_assets', []);

    foreach ($imported as $name => $plugins) {

        $library = $libraries[$name];
        $library_css = is_array($library) && isset($library['css']) && is_array($library['css']) ? $library['css'] : [];
        $library_js = is_array($library) && isset($library['js']) && is_array($library['js']) ? $library['js'] : [];
        $library_font = is_array($library) && isset($library['font']) && is_array($library['font']) ? $library['font'] : [];
        $plugins = is_array($plugins) ? $plugins : [];

        foreach ($library_css as $i) {
            if (is_string($i) && mb_strlen($i) > 0) {
                $cssFiles[] = $i;
            }
        }

        foreach ($library_js as $i) {
            if (is_string($i) && mb_strlen($i) > 0) {
                $jsFiles[] = $i;
            }
        }

        foreach ($library_font as $i) {
            if (is_string($i) && mb_strlen($i) > 0) {
                $fontFiles[] = $i;
            }
        }

        foreach ($plugins as $plugin) {

            $plugin_data = $library['plugins'][$plugin];
            $plugin_css = is_array($plugin_data) && isset($plugin_data['css']) && is_array($plugin_data['css']) ? $plugin_data['css'] : [];
            $plugin_js = is_array($plugin_data) && isset($plugin_data['js']) && is_array($plugin_data['js']) ? $plugin_data['js'] : [];
            $plugin_font = is_array($plugin_data) && isset($plugin_data['font']) && is_array($plugin_data['font']) ? $plugin_data['font'] : [];

            foreach ($plugin_css as $i) {
                if (is_string($i) && mb_strlen($i) > 0) {
                    $cssFiles[] = $i;
                }
            }

            foreach ($plugin_js as $i) {
                if (is_string($i) && mb_strlen($i) > 0) {
                    $jsFiles[] = $i;
                }
            }

            foreach ($plugin_font as $i) {
                if (is_string($i) && mb_strlen($i) > 0) {
                    $fontFiles[] = $i;
                }
            }

        }

    }

    foreach ($cssFiles as $i) {
        remove_global_asset($i, 'css');
    }

    foreach ($jsFiles as $i) {
        remove_global_asset($i, 'js');
    }

    foreach ($fontFiles as $i) {
        remove_global_asset($i, 'font');
    }
}

/**
 * Borra todos las globales (front)
 *
 * @return void
 */
function clear_global_assets()
{

    $global_assets = get_config('global_assets');
    $global_assets = is_array($global_assets) ? $global_assets : [
        'css' => [],
        'js' => [],
        'font' => [],
    ];

    $css = isset($global_assets['css']) && is_array($global_assets['css']) ? $global_assets['css'] : [];
    $js = isset($global_assets['js']) && is_array($global_assets['js']) ? $global_assets['js'] : [];
    $font = isset($global_assets['font']) && is_array($global_assets['font']) ? $global_assets['font'] : [];

    foreach ($css as $i) {

        if (is_string($i) && mb_strlen($i) > 0) {
            remove_global_asset($i, 'css');
        }

    }

    foreach ($js as $i) {

        if (is_string($i) && mb_strlen($i) > 0) {
            remove_global_asset($i, 'js');
        }

    }

    foreach ($font as $i) {

        if (is_string($i) && mb_strlen($i) > 0) {
            remove_global_asset($i, 'font');
        }

    }

}

/**
 * Registra como assets globales la librería y los plugins definidos por parámetro
 *
 * @param string $name
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_front_library(string $name = '', array $plugins = ['calendar'], bool $all = false)
{
    $library_name = $name;

    $assets = get_config('default_assets');
    $library_exists = isset($assets[$library_name]);

    if ($library_exists) {
        $library = $assets[$library_name];
        $library_plugins = isset($library['plugins']) ? $library['plugins'] : [];

        $imported = get_config('imported_assets');
        $is_imported = isset($imported[$library_name]);

        if (!$is_imported) {
            $has_js = array_key_exists('js', $library);
            $has_css = array_key_exists('css', $library);
            $has_font = array_key_exists('font', $library);
            $has_as_modules = array_key_exists('asModules', $library);
            $was_imported = false;

            if ($has_js) {
                $js = $library['js'];

                if (is_array($js)) {
                    add_global_assets($js, 'js');
                    $was_imported = true;
                }
            }
            if ($has_css) {
                $css = $library['css'];

                if (is_array($css)) {
                    add_global_assets($css, 'css');
                    $was_imported = true;
                }
            }
            if ($has_font) {
                $font = $library['font'];

                if (is_array($font)) {
                    add_global_assets($font, 'font');
                    $was_imported = true;
                }
            }
            if ($has_as_modules) {
                $asModules = $library['asModules'];

                if (is_array($asModules)) {
                    add_as_module_assets($asModules);
                    $was_imported = true;
                }
            }
            if ($was_imported) {
                $imported[$library_name] = [];
                set_config('imported_assets', $imported);
            }
        }

        if ($all) {
            $plugins = array_keys($library_plugins);
        }

        foreach ($plugins as $plugin) {
            if (is_string($plugin)) {

                //Los plugins se guardan como VALORES y esto mira una CLAVE: no la encuentra, así que reimportar vuelve a pasar sus
                //archivos por add_global_assets(), que deduplica, y uno quitado a mano vuelve (lo fija core/import-front-library e1).
                $plugin_key_is_set = isset($imported[$library_name][$plugin]);

                if (!$plugin_key_is_set) {
                    if (array_key_exists($plugin, $library_plugins)) {

                        $_plugin = $library_plugins[$plugin];
                        $plugin_has_js = array_key_exists('js', $_plugin);
                        $plugin_has_css = array_key_exists('css', $_plugin);
                        $plugin_has_font = array_key_exists('font', $_plugin);
                        $plugin_was_imported = false;

                        if ($plugin_has_js) {
                            $_plugin_js = $_plugin['js'];

                            if (is_array($_plugin_js)) {
                                add_global_assets($_plugin_js, 'js');
                                $plugin_was_imported = true;
                            }
                        }

                        if ($plugin_has_css) {
                            $_plugin_css = $_plugin['css'];

                            if (is_array($_plugin_css)) {
                                add_global_assets($_plugin_css, 'css');
                                $plugin_was_imported = true;
                            }
                        }

                        if ($plugin_has_font) {
                            $_plugin_font = $_plugin['font'];

                            if (is_array($_plugin_font)) {
                                add_global_assets($_plugin_font, 'font');
                                $plugin_was_imported = true;
                            }
                        }

                        if ($plugin_was_imported) {
                            $imported[$library_name][] = $plugin;
                            set_config('imported_assets', $imported);
                        }
                    }
                }
            }
        }

        $imported = get_config('imported_assets');

        $plugins_importeds = isset($imported) && isset($imported[$library_name]) ? $imported[$library_name] : [];
        $plugins_to_delete = [];

        foreach ($plugins_importeds as $plugin_imported) {
            if (!in_array($plugin_imported, $plugins)) {
                $plugins_to_delete[] = $plugin_imported;
                unset($imported[$library_name][array_search($plugin_imported, $imported[$library_name])]);
            }
        }

        set_config('imported_assets', $imported);

        //Un archivo que sigue pidiendo un plugin importado, de cualquier librería, no se quita: adminStyle y baseStyle
        //comparten ui-pcs.css, y reimportar con baseStyle dejaba la página sin él (P173).
        $still_requested = ['css' => [], 'js' => [], 'font' => []];
        foreach (is_array($imported) ? $imported : [] as $imported_library => $imported_plugins) {
            $imported_definitions = $assets[$imported_library]['plugins'] ?? [];
            foreach (is_array($imported_plugins) ? $imported_plugins : [] as $imported_plugin) {
                $definition = is_string($imported_plugin) ? ($imported_definitions[$imported_plugin] ?? null) : null;
                foreach (array_keys($still_requested) as $type) {
                    if (is_array($definition) && isset($definition[$type]) && is_array($definition[$type])) {
                        $still_requested[$type] = array_merge($still_requested[$type], $definition[$type]);
                    }
                }
            }
        }

        foreach ($plugins_to_delete as $plugin_to_delete) {

            $plugin_files = $library['plugins'][$plugin_to_delete];
            $plugin_css_files = is_array($plugin_files) && isset($plugin_files['css']) ? $plugin_files['css'] : [];
            $plugin_js_files = is_array($plugin_files) && isset($plugin_files['js']) ? $plugin_files['js'] : [];
            $plugin_font_files = is_array($plugin_files) && isset($plugin_files['font']) ? $plugin_files['font'] : [];

            foreach ($plugin_css_files as $plugin_css_file) {
                if (!in_array($plugin_css_file, $still_requested['css'], true)) {
                    remove_global_asset($plugin_css_file, 'css');
                }
            }

            foreach ($plugin_js_files as $plugin_js_file) {
                if (!in_array($plugin_js_file, $still_requested['js'], true)) {
                    remove_global_asset($plugin_js_file, 'js');
                }
            }

            foreach ($plugin_font_files as $plugin_font_file) {
                if (!in_array($plugin_font_file, $still_requested['font'], true)) {
                    remove_global_asset($plugin_font_file, 'font');
                }
            }

        }

    }
}

/**
 * Registra jquery como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_jquery(array $plugins = [], bool $all = false)
{
    import_front_library('jquery', $plugins, $all);
}

/**
 * Registra jqueryui como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_jqueryui(array $plugins = [], bool $all = false)
{
    import_front_library('jqueryui', $plugins, $all);
}

/**
 * Registra semantic (el Fomantic UI 2.9.4 de antes del tema, src/statics/plugins/semantic/) como assets globales y los
 * plugins definidos por parámetro. El framework ya no lo carga en ninguna página.
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 * @deprecated 10.x: usa import_fomantic(); sale en la 11.0.0, con src/statics/plugins/semantic/
 */
function import_semantic(array $plugins = ['calendar'], bool $all = false)
{
    import_front_library('semantic', $plugins, $all);
}

/**
 * Registra el tema del framework (el Fomantic UI del tema piecesphp, copiado por bin/traer-tema: `fomantic-piecesphp`
 * en assets.php) como assets globales, y los plugins definidos por parámetro. Lo cargan el panel, el acceso y la zona
 * pública. No se combina con import_semantic() en la misma página: son dos Fomantic distintos.
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_fomantic(array $plugins = [], bool $all = false)
{
    import_front_library('fomantic-piecesphp', $plugins, $all);
}

/**
 * Carga componentes sueltos del tema SIN el Fomantic entero (P296), para una página con su propio estilo que solo necesita,
 * por ejemplo, un toast: `import_fomantic_components(['toast'])`. Lo que carga lo dice el mapa que distribuye el tema con su
 * compilación (statics/plugins/fomantic-piecesphp/dependencias.json, que trae bin/traer-tema; H208), no esta función:
 * - primero tokens.css y base-ui.css (`base.suelta` del mapa) EN LUGAR de reset y site: la base de base-ui va acotada a los
 *   componentes del tema y no toca html, body ni los títulos y párrafos de la página;
 * - después, por cada nombre en su orden, su `cargar` (sus dependencias ya resueltas por el tema, sin repetir): CSS de
 *   components/<nombre>.min.css o .css, y JS igual; un nombre sin archivo de un tipo se salta en ese tipo;
 * - jQuery (import_jquery()) solo si se añade algún JS: `button`, que no tiene, no lo carga.
 * Los opcionales del mapa (`api` en el desplegable, `icon` en el toast…) NO entran solos: se piden como un nombre más,
 * `['dropdown', 'api']`. Lo que va dentro del componente (`contenido`) lo carga quien lo pinta.
 * Límite medido por el tema: lo que mide en rem depende del font-size del html de la página; cuántos quedan idénticos al CSS
 * completo lo dice el mapa, en comprobacion.sueltoBaseUiMismoRem (la cifra cambia con cada versión del tema).
 * Idempotente: add_global_asset() no repite un archivo. Con el tema entero en la página (import_fomantic()) no añade nada:
 * el entero ya trae todos los componentes, y cargar los dos duplicaría las reglas. Llama a una u otra, no a las dos.
 * Las pruebas cambian la ruta del mapa con set_config('fomantic_components_map', <ruta relativa a basepath()>).
 *
 * @param string[] $components Nombres del tema: claves de `componentes` en dependencias.json (toast, button, dropdown…).
 * @return void
 * @throws \InvalidArgumentException Si un nombre no es un componente del tema (no se añade nada, tampoco los buenos).
 * @throws \RuntimeException Si el mapa falta, no es JSON, no es del formato 1 o nombra un componente sin su `cargar` (no se añade nada).
 */
function import_fomantic_components(array $components): void
{
    $imported = get_config('imported_assets');
    if (is_array($imported) && isset($imported['fomantic-piecesphp'])) {
        return;
    }
    $directory = 'statics/plugins/fomantic-piecesphp/';
    $mapPath = get_config('fomantic_components_map');
    $mapPath = is_string($mapPath) && $mapPath !== '' ? $mapPath : "{$directory}dependencias.json";
    static $maps = [];
    if (!isset($maps[$mapPath])) {
        $raw = is_file(basepath($mapPath)) ? file_get_contents(basepath($mapPath)) : false;
        try {
            $map = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException $e) {
            $map = null;
        }
        $valid = is_array($map) && ($map['formato'] ?? null) === 1 && is_array($map['componentes'] ?? null)
            && is_array($map['base']['css'] ?? null) && is_array($map['base']['suelta'] ?? null);
        if (!$valid) {
            throw new \RuntimeException("import_fomantic_components(): el mapa del tema {$mapPath} falta, no es JSON o no tiene la forma del formato 1 (formato, base.css, base.suelta, componentes); lo trae bin/traer-tema.");
        }
        $maps[$mapPath] = $map;
    }
    $map = $maps[$mapPath];
    $nameShape = '/^[a-z][a-z0-9-]*$/';
    //El nombre se valida ANTES de componer la ruta: viene del llamador o del mapa, y no puede salir de components/.
    $file = function (string $name, string $type) use ($directory, $nameShape, $mapPath): ?string {
        if (preg_match($nameShape, $name) !== 1) {
            throw new \RuntimeException("import_fomantic_components(): el mapa del tema {$mapPath} nombra «{$name}», que no es un nombre de componente.");
        }
        foreach (["{$name}.min.{$type}", "{$name}.{$type}"] as $candidate) {
            if (is_file(basepath("{$directory}components/{$candidate}"))) {
                return "{$directory}components/{$candidate}";
            }
        }
        return null;
    };
    //Primero se comprueban todos: un nombre malo no deja la página a medio cargar.
    foreach ($components as $name) {
        if (!is_string($name) || preg_match($nameShape, $name) !== 1 || !array_key_exists($name, $map['componentes'])) {
            $shown = is_string($name) ? $name : gettype($name);
            throw new \InvalidArgumentException("import_fomantic_components(): «{$shown}» no es un componente del tema (no está en {$mapPath}).");
        }
        //Está en el mapa pero sin lo que se carga: el mapa está roto, no el nombre (H211).
        if (!is_array($map['componentes'][$name]['cargar'] ?? null)) {
            throw new \RuntimeException("import_fomantic_components(): el mapa del tema {$mapPath} tiene «{$name}» sin su «cargar»; lo trae bin/traer-tema.");
        }
    }
    //reset y site no se cargan nunca: son las que estilizan la página entera; la base de los sueltos es base.suelta.
    $skip = ['css' => $map['base']['css'], 'js' => ['jquery']];
    $lists = ['css' => [], 'js' => []];
    foreach ($map['base']['suelta'] as $name) {
        $found = is_string($name) ? $file($name, 'css') : null;
        if ($found !== null) {
            $lists['css'][$found] = true;
        }
    }
    foreach ($components as $name) {
        foreach (['css', 'js'] as $type) {
            foreach ((array) ($map['componentes'][$name]['cargar'][$type] ?? []) as $needed) {
                if (!is_string($needed) || in_array($needed, $skip[$type], true)) {
                    continue;
                }
                $found = $file($needed, $type);
                if ($found !== null) {
                    $lists[$type][$found] = true;
                }
            }
        }
    }
    //jQuery delante del JS de los componentes: import_jquery() no repite si ya está importado.
    if ($lists['js'] !== []) {
        import_jquery();
    }
    foreach ($lists as $type => $files) {
        foreach (array_keys($files) as $asset) {
            add_global_asset($asset, $type);
        }
    }
}

/**
 * Registra datatables como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_datatables(array $plugins = [], bool $all = false)
{
    //Un plugin que no está en assets.php no carga nada, y sin esto se ignoraba en silencio.
    $known = get_config('default_assets')['datatables']['plugins'] ?? [];
    foreach ($plugins as $plugin) {
        if (is_string($plugin) && !array_key_exists($plugin, $known)) {
            log_exception(new \InvalidArgumentException("import_datatables(): el plugin «{$plugin}» no existe: no se carga. Los que hay: " . implode(', ', array_keys($known)) . '.'));
        }
    }
    import_front_library('datatables', $plugins, $all);
}

/**
 * Registra sweetalert2 como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_swal2(array $plugins = [], bool $all = false)
{
    import_front_library('sweetalert2', $plugins, $all);
}

/**
 * Registra cropper como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_cropper(array $plugins = [], bool $all = true)
{
    import_front_library('cropper', $plugins, $all);
}

/**
 * Registra apexcharts como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 * @deprecated 10.x: usa import_echarts(); sale en la 11.0.0
 */
function import_apexcharts(array $plugins = [], bool $all = true)
{
    import_front_library('apexcharts', $plugins, $all);
}

/**
 * Registra Apache ECharts como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_echarts(array $plugins = [], bool $all = true)
{
    import_front_library('echarts', $plugins, $all);
}

/**
 * Registra el editor por defecto como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_default_rich_editor(array $plugins = [], bool $all = true)
{
    import_front_library('defaultRichEditor', $plugins, $all);
}

/**
 * Registra app_front_libraries como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_app_front_libraries(array $plugins = [], bool $all = false)
{
    import_front_library('app_front_libraries', $plugins, $all);
}

/**
 * Registra app_libraries como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_app_libraries(array $plugins = [], bool $all = false)
{
    import_front_library('app_libraries', $plugins, $all);
}

/**
 * Registra simple_upload_placeholder como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_simple_upload_placeholder(array $plugins = [], bool $all = true)
{
    import_front_library('simple_upload_placeholder', $plugins, $all);
}

/**
 * Registra elfinder como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_elfinder(array $plugins = [], bool $all = true)
{
    import_front_library('elfinder', $plugins, $all);
}

/**
 * Registra google_captcha_v3_adapter como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_google_captcha_v3_adapter(array $plugins = [], bool $all = true)
{
    import_front_library('google_captcha_v3_adapter', $plugins, $all);
}

/**
 * Registra locations como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins Plugins disponibles: autoInit (statics/features/locations/js/locations-config.js, que inicia los
 *                       selects y el mapa de la pantalla que los tenga)
 * @param bool $all Todos los plugins, autoInit incluido (y, como autoInit, importa también mapbox con su adaptador)
 * @param bool $locationsPointBehavior Importa mapbox con su adaptador (import_mapbox([], true)); NO carga
 *                                     locations-config.js, que solo llega con autoInit o con $all
 * @return void
 */
function import_locations(array $plugins = [], bool $all = false, bool $locationsPointBehavior = false)
{
    if ($all || in_array('autoInit', $plugins)) {
        $locationsPointBehavior = true;
    }
    if ($locationsPointBehavior) {
        import_mapbox([], true);
    }
    import_front_library('locations', $plugins, $all);
}

/**
 * Registra mapbox como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins Plugins disponibles: mapBoxAdapter
 * @param bool $all
 * @return void
 */
function import_mapbox(array $plugins = [], bool $all = true)
{
    import_front_library('mapbox', $plugins, $all);
}

/**
 * Registra qrcodejs como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_qrcodejs(array $plugins = [], bool $all = true)
{
    import_front_library('qrcodejs', $plugins, $all);
}

/**
 * Registra indexeDB_adapter como assets globales y los plugins definidos por parámetro
 *
 * @param array $plugins
 * @param bool $all
 * @return void
 */
function import_indexeDB_adapter(array $plugins = [], bool $all = true)
{
    import_front_library('indexeDB_adapter', $plugins, $all);
}

/**
 * @param array $route
 * @param string $route[route]
 * @param string|callable $route[controller]
 * @param string|string[] $route[method]
 * @param string|null $route[name]
 * @param bool $route[require_login]
 * @param bool $route[renew_expired] Si la ruta renueva un token caducado; por omisión, false
 * @param array $route[roles_allowed]
 * @param array $route[parameters]
 * @param array<string|callable> $route[middlewares]
 * @param Router|RouteCollectorProxy $router
 * @return void
 */
function register_route(array $route, &$router)
{

    $container = get_router()->getDI();

    $routesSetted = get_config('_routes_');

    if ($routesSetted === false) {
        set_config('_routes_', []);
        $routesSetted = [];
    }

    /**
     * @var \PiecesPHP\Core\Route
     */
    $instanceRoute = \PiecesPHP\Core\Route::instanceFromArray($route);

    /**
     * @var string
     */
    $routeSegment = $instanceRoute->routeSegment();
    /**
     * @var string[]
     */
    $methods = $instanceRoute->method(null, true);
    $name = $instanceRoute->name();
    /**
     * @var string|callable
     */
    $controller = $instanceRoute->controller();
    $rolesAllowed = $instanceRoute->rolesAllowed();
    $middlewares = array_reverse($instanceRoute->middlewares());

    //Filtrar solo por roles registrados y actualizar ruta
    $rolesAllowed = array_filter($rolesAllowed, fn($role) => Roles::roleExists($role));
    $instanceRoute->rolesAllowed($rolesAllowed);

    if (is_string($name) && array_key_exists($name, $routesSetted)) {
        throw new RouteDuplicateNameException();
    }

    $settedRoute = null;

    if (is_string($name) && $name !== null && $name !== '') {
        $settedRoute = $router->map($methods, $routeSegment, $controller)->setName($name);
    } else {
        $settedRoute = $router->map($methods, $routeSegment, $controller);
    }

    if ($container !== null) {
        $foundHandler = $container->get('foundHandler');
        if (is_callable($foundHandler)) {
            $settedRoute->add($foundHandler);
        }
    }

    foreach ($middlewares as $mw) {
        $settedRoute = $settedRoute->add($mw);
    }

    if (is_string($name) && $name !== null && $name !== '') {

        $routesSetted[$name] = $instanceRoute->toArray();

        if (is_array($rolesAllowed)) {
            foreach ($rolesAllowed as $role) {
                if (Roles::roleExists($role)) {
                    Roles::addPermission($name, $role);
                }
            }
        }

        set_config('_routes_', $routesSetted);

    }

}

/**
 * Devuelve todas las rutas de la aplicación
 *
 * @return array
 */
function get_routes()
{
    return get_config('_routes_');
}

/**
 * Devuelve todas las rutas de la aplicación asociadas a un controlador
 *
 * @param string $name_controller Nombre del controlador
 * @param string $method Si se define este parámetro busca rutas asociadas a un método específico
 * @param array $params Array Clave:Valor con los nombre de los parámetros de las rutas que lo requieran
 * del controlador
 *
 * @return array
 */
function get_routes_by_controller(string $name_controller = '', ?string $method = null, ?array $params = null)
{

    $routes = get_config('_routes_');
    $controller_routes = [];

    foreach ($routes as $route) {

        if (!is_string($route['controller'])) {
            continue;
        }

        $controller = explode(':', $route['controller'])[0];
        $method_controller = explode(':', $route['controller'])[1];
        if ($controller == $name_controller) {
            if (is_string($method) && $method_controller == $method) {

                $tmp = $route;
                $has_params = preg_match('/\{.*\}/', $tmp['route']);

                if ($has_params === 1) {
                    if (is_array($params)) {

                        $route_with_params_values = $tmp['route'];

                        foreach ($params as $key => $value) {
                            $route_with_params_values = str_replace("{" . $key . "}", $value, $route_with_params_values);
                        }

                        $has_params = preg_match('/\{.*\}/', $route_with_params_values);

                        if ($has_params) {
                            $tmp['url'] = null;
                            $tmp['nota'] = 'Esta ruta requiere parámetros para mostrar la URL correctamente.';
                        } else {
                            $tmp['url'] = get_route($route['name'], $params);
                        }
                    } else {
                        $tmp['url'] = null;
                        $tmp['nota'] = 'Esta ruta requiere parámetros para mostrar la URL correctamente.';
                    }
                } else {

                    $tmp['url'] = get_route($route['name']);
                }

                $controller_routes = $tmp;
            } else if (!is_string($method)) {

                $tmp = $route;
                $has_params = preg_match('/\{.*\}/', $tmp['route']);

                if ($has_params === 1) {
                    if (is_array($params)) {

                        $route_with_params_values = $tmp['route'];

                        foreach ($params as $key => $value) {
                            $route_with_params_values = str_replace("{" . $key . "}", $value, $route_with_params_values);
                        }

                        $has_params = preg_match('/\{.*\}/', $route_with_params_values);

                        if ($has_params) {
                            $tmp['url'] = null;
                            $tmp['nota'] = 'Esta ruta requiere parámetros para mostrar la URL correctamente.';
                        } else {
                            $tmp['url'] = get_route($route['name'], $params);
                        }
                    } else {
                        $tmp['url'] = null;
                        $tmp['nota'] = 'Esta ruta requiere parámetros para mostrar la URL correctamente.';
                    }
                } else {

                    $tmp['url'] = get_route($route['name']);
                }

                $controller_routes[] = $tmp;
            }
        }
    }
    return $controller_routes;
}

/**
 * Devuelve la información de la ruta indicada
 *
 * @param string $name Nombre de la ruta
 * @return array La información de la ruta o null si no existe
 */
function get_route_info(string $name)
{
    $routes = get_routes();
    $route_info = isset($routes[$name]) ? $routes[$name] : null;
    return $route_info;
}

/**
 * Devuelve la URL correspondiente al nombre de ruta indicado.
 *
 * @param string $name Nombre de la ruta
 * @param array $params Array asociativo para los parámetros de la ruta.
 * @param bool $silentOnNotExists Si es true devuelve NULL en caso de que no exista o le falten parámetros; si no, Slim lanzará una excepción
 * @return string|null
 */
function get_route(string $name, array $params = [], bool $silentOnNotExists = false)
{

    $app = get_router();
    $exists = isset(get_routes()[$name]);
    if ($exists || !$silentOnNotExists) {

        if ($exists) {

            $route_info = get_routes()[$name];
            $parameters = $route_info['parameters'];

            foreach ($parameters as $param_name => $value) {
                if (!array_key_exists($param_name, $params) && !is_null($value)) {
                    $params[$param_name] = $value;
                } elseif (array_key_exists($param_name, $params) && is_null($params[$param_name])) {
                    unset($params[$param_name]);
                }
            }
        }

        try {
            $route = $app->getRouteCollector()->getRouteParser()->urlFor($name, $params);
        } catch (\InvalidArgumentException $e) {
            //Faltan parámetros de la ruta: en silencio es el mismo «no hay» que una ruta inexistente.
            if ($silentOnNotExists) {
                return null;
            }
            throw $e;
        }

        $app_base = appbase();
        $app_base_position = mb_strlen($app_base) > 0 ? mb_strpos($route, $app_base) : false;
        $app_base_length = mb_strlen($app_base);

        if ($app_base_position !== false) {
            $route = mb_substr($route, $app_base_position + $app_base_length);
        }

        $route = baseurl($route);
        $base_len = mb_strlen(baseurl());
        $route = mb_substr($route, $base_len);

        if (is_string($route) && mb_strlen($route) > 0 && $route[0] == '/') {
            $route = remove_first_char($route);
        }

        $route = baseurl($route);

        return $route;
    } else {
        return null;
    }
}

/**
 * Los nombres de los marcadores de un patrón de ruta, en orden de aparición y sin repetir, con el analizador de
 * FastRoute que usa Slim: cuenta los opcionales y los que llevan expresión, también con llaves dentro
 * (`{x:\d{2,4}}`).
 *
 * @param string $pattern Patrón de ruta, p. ej. `/user/{name}[/{id:[0-9]+}]`
 * @return string[]
 * @throws \FastRoute\BadRouteException Si FastRoute no puede analizar el patrón
 */
function get_route_pattern_placeholders(string $pattern): array
{
    return \PiecesPHP\Core\Routing\RouteAdapter::placeholderNames($pattern);
}

/**
 * La URL de muestra de una ruta: cada marcador de su patrón, opcionales incluidos, se rellena con su propio nombre
 * entre llaves (`/user/{name}/{id}`).
 *
 * Los marcadores salen del patrón que tiene Slim con RouteAdapter::placeholderNames(), como los parámetros declarados
 * de la ruta: también los que llevan expresión (`{x:...}`).
 *
 * @param string $name Nombre de la ruta
 * @param bool $silentOnNotExists Si es true, una ruta inexistente devuelve null sin avisos
 * @return string|null
 * @throws \RuntimeException Sin $silentOnNotExists y con una ruta inexistente: la misma que lanza get_route()
 */
function get_route_sample(string $name, bool $silentOnNotExists = false)
{
    try {
        $pattern = get_router()->getRouteCollector()->getNamedRoute($name)->getPattern();
    } catch (\RuntimeException $e) {
        if ($silentOnNotExists) {
            return null;
        }
        throw $e;
    }

    $parameters = [];
    foreach (get_route_pattern_placeholders($pattern) as $placeholder) {
        $parameters[$placeholder] = '{' . $placeholder . '}';
    }
    return get_route($name, $parameters, $silentOnNotExists);
}

/**
 * @return Router
 */
function get_router()
{
    return get_config('slim_app');
}

/**
 * @return ErrorMiddleware
 */
function get_error_middleware()
{
    return get_config('errorMiddleware');
}

/**
 * @param string $name
 * @param string $type
 * @return array
 */
function get_route_roles_allowed(string $name, string $type = 'code')
{
    $information = get_route_info($name);
    $roles_permissions = Roles::getRoles();
    $roles = UsersModel::getTypesUser();

    $roles_allowed = array_map(function ($e) use ($roles, $type, $name) {
        try {
            if ($type == 'name') {
                return $roles[$e];
            } elseif ($type == 'code') {
                return $e;
            }
        } catch (\Throwable $th) {
            throw new \Exception(sprintf("Error al obtener el rol [%s] de la ruta [%s]", $e, $name));
        }
    }, $information['roles_allowed']);

    foreach ($roles_permissions as $data) {
        //`$roleName`, no `$name`: llamarlo `$name` pisaba el parámetro de la función y la
        //comprobación de más abajo comparaba el NOMBRE de un rol contra una lista de CÓDIGOS.
        $roleName = $data['name'];
        $code = $data['code'];
        $all = $data['all'];
        $allowed_routes = $data['allowed_routes'];
        if ($all || in_array($information['name'], $allowed_routes)) {
            //Se compara lo mismo que se añade, o el rol entra otra vez y el código sale duplicado.
            $candidate = $type == 'name' ? $roleName : $code;
            if (($type == 'name' || $type == 'code') && !in_array($candidate, $roles_allowed)) {
                $roles_allowed[] = $candidate;
            }
        }
    }

    return $roles_allowed;
}

/**
 * Establece un mensaje flash
 *
 * @param string $name Nombre
 * @param mixed $value Valor
 * @param ?string $context Categoría de sesión
 * @return void
 */
function set_flash_message(string $name, $value, ?string $context = null)
{
    \PiecesPHP\Core\FlashMessages::addMessage($name, $value, $context);
}

/**
 * Obtiene todos los mensajes flash
 *
 * @param ?string $context Categoría de sesión
 * @return array
 */
function get_flash_messages(?string $context = null)
{
    return \PiecesPHP\Core\FlashMessages::getMessages($context);
}

/**
 * Moves the uploaded file to the upload directory and assigns it a unique name
 * to avoid overwriting an existing uploaded file.
 *
 * @param string $directory directory to which the file is moved
 * @param UploadedFileInterface $uploaded file uploaded file to move
 * @return string filename of moved file
 */
function move_uploaded_file_to($directory, UploadedFileInterface $uploadedFile, ?string $basename = null, ?string $extension = null)
{
    try {

        if (!file_exists($directory)) {
            make_directory($directory);
        }

        if (is_null($extension)) {
            $fileName = $uploadedFile->getClientFilename();
            if (is_string($fileName)) {
                $extension = pathinfo($fileName, PATHINFO_EXTENSION);
            }
            if (!is_string($extension)) {
                $extension = 'no-ext';
            }
        }

        if (is_null($basename)) {
            $basename = bin2hex(random_bytes(8)); // see http://php.net/manual/en/function.random-bytes.php
        }

        $filename = sprintf('%s.%0.8s', $basename, $extension);

        $uploadedFile->moveTo($directory . DIRECTORY_SEPARATOR . $filename);

        return $filename;
    } catch (\Throwable $e) {
        $handler = new \PiecesPHP\Core\CustomErrorsHandlers\GenericHandler($e);
        $handler->logging();
        return '';
    }
}

/**
 * @param Throwable $e
 * @param bool $plainLog
 * @return string El código de referencia del error (P56), también en la rama de mensaje único
 */
function log_exception(Throwable $e, bool $plainLog = true): string
{
    //TODO: Verificar para corregir
    $add = true;
    $addAsUnique = false;
    $message = $e->getMessage();
    $messagesToIgnore = [
        'Debe corregirse, en futuras versiones dará el error: Parámetro no aceptado en where()',
    ];
    foreach ($messagesToIgnore as $msg) {
        if (mb_strpos($message, $msg) !== false) {
            $addAsUnique = true;
            break;
        }
    }
    $handler = new \PiecesPHP\Core\CustomErrorsHandlers\GenericHandler($e);
    if ($add) {
        if ($addAsUnique) {
            $handler->loggingUniqueMessage();
        } else {
            $handler->logging($plainLog);
        }
    }
    return $handler->reference();
}

/**
 * Anota un error suave (ADR 0060): algo que falla y no impide seguir, como una integración caída o un dato que no
 * cuadra. NO aborta nunca, tampoco en local. Lo que vaya en $context lo verá root en Registros › Errores: nada de
 * contraseñas, tokens ni datos personales.
 *
 * @param string $message
 * @param array<mixed> $context
 * @return string La referencia de la entrada; '' si no se pudo anotar
 */
function log_soft_error(string $message, array $context = []): string
{
    $caller = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? [];
    $exception = new \ErrorException($message, 0, \E_USER_NOTICE, (string) ($caller['file'] ?? ''), (int) ($caller['line'] ?? 0));
    return \PiecesPHP\Core\CustomErrorsHandlers\GenericHandler::logSoft($exception, 'log_soft_error', $context);
}

/**
 * A partir de un string de fecha válido para \DateTime::__construct()
 * devuelve el nombre del mes en español
 *
 * @param string $date Fecha para formatear
 * @return string El nombre del mes en español
 */
function num_month_to_text(string $date)
{
    $date = date_create($date);
    $date = $date !== false ? date_format($date, 'd-m-Y') : '00-00-0000';

    $date_array = explode('-', $date);

    $langGroup = 'calendar';
    $month = '';

    if ($date_array[1] == "01") {
        $month = __($langGroup, 'Enero');
    }

    if ($date_array[1] == "02") {
        $month = __($langGroup, 'Febrero');
    }

    if ($date_array[1] == "03") {
        $month = __($langGroup, 'Marzo');
    }

    if ($date_array[1] == "04") {
        $month = __($langGroup, 'Abril');
    }

    if ($date_array[1] == "05") {
        $month = __($langGroup, 'Mayo');
    }

    if ($date_array[1] == "06") {
        $month = __($langGroup, 'Junio');
    }

    if ($date_array[1] == "07") {
        $month = __($langGroup, 'Julio');
    }

    if ($date_array[1] == "08") {
        $month = __($langGroup, 'Agosto');
    }

    if ($date_array[1] == "09") {
        $month = __($langGroup, 'Septiembre');
    }

    if ($date_array[1] == "10") {
        $month = __($langGroup, 'Octubre');
    }

    if ($date_array[1] == "11") {
        $month = __($langGroup, 'Noviembre');
    }

    if ($date_array[1] == "12") {
        $month = __($langGroup, 'Diciembre');
    }

    return is_string($month) ? $month : '';
}

/**
 * Una cadena para url amigables
 * @param string $string Cadena para formatear
 * @param int $maxWords Cantidad máxima de palabras
 * @return string Cadena formateada
 */
function friendly_url(string $string, ?int $maxWords = null)
{
    return StringManipulate::friendlyURLString($string, $maxWords);
}

/**
 * Aplica stripslashes seguido de addslashes
 *
 * @param string $str
 * @return string La cadena escapada
 */
function escapeString(string $str)
{
    return \addslashes(\stripslashes($str));
}

/**
 * Literal SQL de un valor del SERVIDOR (una etiqueta traducida, una constante), para que entre
 * DENTRO del texto de la consulta sin depender de `sql_mode`. Un valor de la PETICIÓN va por
 * marcador (WhereItem, HavingItem o los valores de PageQuery/prepare), no por aquí (ADR 0009).
 *
 * `CONVERT(X'<hex>' USING utf8mb4)` no interpreta el contenido: son bytes, no texto SQL, así
 * que ninguna comilla ni barra invertida puede cerrar la cadena ni escapar nada.
 *
 * @param string $str Cadena en UTF-8
 * @return string La expresión SQL, lista para pegar en el SELECT
 */
function sqlStringLiteral(string $str): string
{
    if ($str === '') {
        return "''";
    }
    return "CONVERT(X'" . bin2hex($str) . "' USING utf8mb4)";
}

/**
 * @param string $str
 * @param array $template
 * @return string
 */
function strReplaceTemplate(string $str, array $template)
{
    return str_replace(array_keys($template), array_values($template), $str);
}

/**
 * Devuelve el HTML del adaptador de CropperJS integrado
 *
 * @param array $data
 * @param bool $echo
 * @return string|void
 * @see project://src/app/view/panel/built-in/utilities/cropper/workspace.php
 */
function cropperAdapterWorkSpace(array $data = [], bool $echo = true)
{

    $lockAssets = get_config('lock_assets');

    if ($lockAssets == false) {
        set_config('lock_assets', true);
    }

    $controller = new BaseController();

    if ($lockAssets == false) {
        set_config('lock_assets', false);
    }

    return $controller->_render('panel/built-in/utilities/cropper/workspace.php', $data, $echo);
}

/**
 * Devuelve el HTML del adaptador de CropperJS integrado
 *
 * @param array $data
 * @param bool $echo
 * @return string|void
 * @see project://src/app/view/panel/built-in/utilities/simple-cropper/workspace.php
 */
function simpleCropperAdapterWorkSpace(array $data = [], bool $echo = true)
{

    $lockAssets = get_config('lock_assets');

    if ($lockAssets == false) {
        set_config('lock_assets', true);
    }

    $controller = new BaseController();

    if ($lockAssets == false) {
        set_config('lock_assets', false);
    }

    return $controller->_render('panel/built-in/utilities/simple-cropper/workspace.php', $data, $echo);
}

/**
 * Devuelve el HTML de la ficha de carga de imágenes
 *
 * @param array $data
 * @param bool $echo
 * @return string|void
 * @see project://src/app/view/panel/built-in/utilities/image-upload-card/workspace.php
 */
function imageUploaderForCropperAdminViews(array $data = [], bool $echo = true)
{

    $lockAssets = get_config('lock_assets');

    if ($lockAssets == false) {
        set_config('lock_assets', true);
    }

    $controller = new BaseController();

    if ($lockAssets == false) {
        set_config('lock_assets', false);
    }

    return $controller->_render('panel/built-in/utilities/image-upload-card/workspace.php', $data, $echo);
}

/**
 * Devuelve el HTML del modal que se activa con la ficha de carga de imágenes
 *
 * @param array $data
 * @param bool $echo
 * @return string|void
 * @see project://src/app/view/panel/built-in/utilities/modal-image-upload-card/workspace.php
 */
function modalImageUploaderForCropperAdminViews(array $data = [], bool $echo = true)
{

    $lockAssets = get_config('lock_assets');

    if ($lockAssets == false) {
        set_config('lock_assets', true);
    }

    $controller = new BaseController();

    if ($lockAssets == false) {
        set_config('lock_assets', false);
    }

    return $controller->_render('panel/built-in/utilities/modal-image-upload-card/workspace.php', $data, $echo);
}

/**
 * Devuelve el HTML del adaptador de SimpleUploadPlaceholder integrado
 *
 * @param array $data
 * @param bool $echo
 * @return string|void
 * @see project://src/app/view/panel/built-in/utilities/simple-upload-placeholder/workspace.php
 */
function simpleUploadPlaceholderWorkSpace(array $data = [], bool $echo = true)
{

    $lockAssets = get_config('lock_assets');

    if ($lockAssets == false) {
        set_config('lock_assets', true);
    }

    $controller = new BaseController();

    if ($lockAssets == false) {
        set_config('lock_assets', false);
    }

    return $controller->_render('panel/built-in/utilities/simple-upload-placeholder/workspace.php', $data, $echo);
}

/**
 * @param \PiecesPHP\Core\Routing\RequestRoute $request
 * @param array $extraData
 * @return \PiecesPHP\Core\Routing\ResponseRoute
 */
function throw403(\PiecesPHP\Core\Routing\RequestRoute $request, array $extraData = []): \PiecesPHP\Core\Routing\ResponseRoute
{
    $request = $request->withAttribute('information403', $extraData);
    $response = get_router()->getDI()->get('forbiddenHandler')(new HttpForbiddenException($request), true);
    if ($response instanceof \PiecesPHP\Core\Routing\ResponseRoute) {
        return $response;
    } else {
        return new \PiecesPHP\Core\Routing\ResponseRoute(StatusCode::HTTP_FORBIDDEN);
    }
}

/**
 * Genera una salida en la terminal
 *
 * @param string $text
 * @param boolean $newLine
 * @param string $newLineChars
 * @param string|null $color
 * @return void
 * @see https://misc.flogisoft.com/bash/tip_colors_and_formatting Colores para texto de terminal
 */
function echoTerminal(string $text, bool $newLine = true, string $newLineChars = "\r\n", ?string $color = null)
{
    $format = [
        'newLine' => $newLine,
        'newLineChars' => $newLineChars,
    ];

    if ($color !== null) {
        $format['color'] = $color;
    }

    systemOutFormatted($text, $format);
}

/**
 * Genera una salida en la terminal con formato (colores y estilos)
 *
 * @param string $text Texto a mostrar
 * @param array{
 *  color:?string|int,
 *  background:?string|int,
 *  bold:?bool|int,
 *  dim:?bool|int,
 *  italic:?bool|int,
 *  underline:?bool|int,
 *  blink:?bool|int,
 *  reverse:?bool|int,
 *  hidden:?bool|int,
 *  strike:?bool|int,
 *  newLine:?bool,
 *  newLineChars:?string
 * }|string[]|int[] $format Configuración: color, background, estilos, o lista de formatos (nombres o códigos ANSI)
 * @param bool|null $isTty Condición de terminal. `null` la DETECTA, que es lo de siempre.
 * @return string Texto formateado con secuencias ANSI
 * @see https://misc.flogisoft.com/bash/tip_colors_and_formatting
 */
function systemOutFormatted(string $text, array $format = [], ?bool $isTty = null): string
{
    return \PiecesPHP\Cli::systemOutFormatted($text, $format, $isTty);
}

/**
 * @return string
 */
function getCurrentProcessOwnerUser()
{
    $userInfo = posix_getpwuid(posix_getuid());
    return is_array($userInfo) ? $userInfo['name'] : '';
}

/**
 * @return string
 */
function getCurrentProcessOwnerGroup()
{
    $groupInfo = posix_getgrgid(posix_getgid());
    return is_array($groupInfo) ? $groupInfo['name'] : '';
}

/**
 * Devuelve el usuario que está conectado en el sistema de usuario actualmente
 * @param bool $reload Si es true consultará nuevamente la base de datos, si no recogerá el valor almacenado
 * @return UserDataPackage|null
 */
function getLoggedFrameworkUser(bool $reload = false)
{
    $currentUser = get_config('current_user');
    $storedCurrentUserKey = 'pcsphp_current_user_stored';
    $storedCurrentUser = get_config($storedCurrentUserKey);
    $hasStored = $storedCurrentUser instanceof UserDataPackage;

    if ($reload || !$hasStored) {
        if ($currentUser instanceof \stdClass) {
            try {
                $currentUser = new UserDataPackage($currentUser->id);
            } catch (\Exception $e) {
                $currentUser = null;
                log_exception($e);
            }
        } else {
            $currentUser = null;
        }
        set_config($storedCurrentUserKey, $currentUser);
    } else {
        $currentUser = $storedCurrentUser;
    }

    return $currentUser;
}

/**
 * Devuelve el usuario conectado, o lanza una excepción si no hay sesión.
 *
 * Complementa a `getLoggedFrameworkUser()`, que devuelve `UserDataPackage|null`. Esa
 * sigue existiendo y no cambia: úsala donde la ausencia de sesión sea un caso previsto
 * que haya que manejar.
 *
 * Esta otra es para el caso contrario, que es el mayoritario: código al que solo se
 * llega con sesión activa —típicamente rutas con `requireLogin = true`—, donde el null
 * no es un estado posible sino una violación del contrato.
 *
 * Encadenar sobre el resultado nulo emite `E_WARNING`, que es un error SUAVE (ADR 0060):
 * en local aborta, y fuera de local se anota y la ejecución SIGUE con el nulo. Esta
 * función, en cambio, lanza siempre: se ve que faltaba la sesión, que es la causa real,
 * y el código no continúa sin usuario.
 *
 * @param bool $reload Si es true consultará nuevamente la base de datos
 * @return UserDataPackage
 * @throws SessionRequiredException Si no hay un usuario conectado
 */
function getLoggedFrameworkUserOrFail(bool $reload = false): UserDataPackage
{
    $currentUser = getLoggedFrameworkUser($reload);

    if (!$currentUser instanceof UserDataPackage) {
        throw new SessionRequiredException(__(UserDataPackage::LANG_GROUP, 'No hay una sesión de usuario activa.'));
    }

    return $currentUser;
}

/**
 * Devuelve el html del breadcrumb a partir de un arreglo, con el texto y la url escapados
 *
 * El arreglo puede contener una cadena de texto simple o una llave (que se usará para el título mostrado) con un arreglo asignado que contenga un elemento llamado 'url'
 * @param array $breadcrumbs
 * @return string
 */
function get_breadcrumbs(array $breadcrumbs)
{
    $breadHtml = [];

    foreach ($breadcrumbs as $title => $bread) {
        if (is_array($bread)) {
            $url = $bread['url'];
            $breadHtml[] = '<a href="' . escape_html((string) $url) . '">' . escape_html((string) $title) . '</a>';
        } else {
            $breadHtml[] = escape_html((string) $bread);
        }
    }

    return implode('<i class="angle right icon"></i>', $breadHtml);
}

/**
 * Obtiene la colección de elementos de menú usada para el menú lateral del backend
 *
 * @return MenuGroupCollection
 */
function get_sidebar_menu()
{
    return get_config('menus')['sidebar'];
}

/**
 * Como var_dump, pero con estilos para mejor visualización
 */
function var_dump_pretty($data, $label = '', $return = false)
{

    $debug = debug_backtrace();
    $callingFile = $debug[0]['file'];
    $callingFileLine = $debug[0]['line'];

    ob_start();
    var_dump($data);
    $c = ob_get_contents();
    ob_end_clean();

    $processOrder = [
        /*1*/['preg_replace', ["/\r\n|\r/", "\n"], true],
        /*2*/['str_replace', ["]=>\n", '] = '], true],
        /*3*/['preg_replace', ['/= {2,}/', '= '], true],
        /*4*/['preg_replace', ["/\[\"(.*?)\"\] = /i", "[$1] = "], true],
        /*5*/['preg_replace', ['/  /', "    "], true],
        /*6*/['preg_replace', ["/\"\"(.*?)\"/i", "\"$1\""], true],
        /*7*/['preg_replace', ["/(int|float)\(([0-9\.]+)\)/i", "$1() <span class=\"number\">$2</span>"], true],
        //Syntax Highlighting of Strings. This seems cryptic, but it will also allow non-terminated strings to get parsed.
        /*8*/['preg_replace', ["/(\[[\w ]+\] = string\([0-9]+\) )\"(.*?)/sim", "$1<span class=\"string\">\""], true],
        /*9*/['preg_replace', ["/(\"\n{1,})( {0,}\})/sim", "$1</span>$2"], true],
        /*10*/['preg_replace', ["/(\"\n{1,})( {0,}\[)/sim", "$1</span>$2"], true],
        /*11*/['preg_replace', ["/(string\([0-9]+\) )\"(.*?)\"\n/sim", "$1<span class=\"string\">\"$2\"</span>\n"], true],
    ];

    $currentProcessPosition = -1;
    try {
        foreach ($processOrder as $index => $step) {
            $currentProcessPosition = $index;
            $fn = $step[0];
            $args = $step[1];
            $addC = $step[2] ?? false;
            if (is_callable($fn) && is_array($args) && is_bool($addC)) {
                if ($addC) {
                    $args[] = $c;
                }
                $c = call_user_func_array($fn, $args);
            }
        }
    } catch (\Throwable $e) {
        if (is_local()) {
            var_dump([
                'currentProcess' => $currentProcessPosition + 1,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
            ]);
            exit;
        }
    }

    $regex = [
        // Numberrs
        'numbers' => ['/(^|] = )(array|float|int|string|resource|object\(.*\)|\&amp;object\(.*\))\(([0-9\.]+)\)/i', '$1$2(<span class="number">$3</span>)'],
        // Keywords
        'null' => ['/(^|] = )(null)/i', '$1<span class="keyword">$2</span>'],
        'bool' => ['/(bool)\((true|false)\)/i', '$1(<span class="keyword">$2</span>)'],
        // Types
        'types' => ['/(of type )\((.*)\)/i', '$1(<span class="type">$2</span>)'],
        // Objects
        'object' => ['/(object|\&amp;object)\(([\w]+)\)/i', '$1(<span class="object">$2</span>)'],
        // Function
        'function' => ['/(^|] = )(array|string|int|float|bool|resource|object|\&amp;object)\(/i', '$1<span class="function">$2</span>('],
    ];

    foreach ($regex as $x) {
        if (is_string($c)) {
            $c = preg_replace($x[0], $x[1], $c);
        }
    }

    $style = '
    /* outside div - it will float and match the screen */
    .dumpr {
        margin: 2px;
        padding: 2px;
        background-color: #fbfbfb;
        float: left;
        clear: both;
    }
    /* font size and family */
    .dumpr pre {
        color: #000000;
        font-size: 9pt;
        font-family: "Courier New",Courier,Monaco,monospace;
        margin: 0px;
        padding-top: 5px;
        padding-bottom: 7px;
        padding-left: 9px;
        padding-right: 9px;
    }
    /* inside div */
    .dumpr div {
        background-color: #fcfcfc;
        border: 1px solid #d9d9d9;
        float: left;
        clear: both;
    }
    /* syntax highlighting */
    .dumpr span.string {color: #c40000;}
    .dumpr span.number {color: #ff0000;}
    .dumpr span.keyword {color: #007200;}
    .dumpr span.function {color: #0000c4;}
    .dumpr span.object {color: #ac00ac;}
    .dumpr span.type {color: #0072c4;}
    ';

    $style = preg_replace("/ {2,}/", "", $style);
    $style = preg_replace("/\t|\r\n|\r|\n/", "", $style);
    $style = preg_replace("/\/\*.*?\*\//i", '', $style);
    $style = str_replace('}', '} ', $style);
    $style = str_replace(' {', '{', $style);
    $style = trim($style);

    $c = is_string($c) ? trim($c) : "";
    $c = preg_replace("/\n<\/span>/", "</span>\n", $c);

    if ($label == '') {
        $line1 = '';
    } else {
        $line1 = "<strong>$label</strong> \n";
    }

    $out = "\n<!-- Dumpr Begin -->\n" .
        "<style type=\"text/css\">" . $style . "</style>\n" .
        "<div class=\"dumpr\">
        <div><pre>$line1 $callingFile : $callingFileLine \n$c\n</pre></div></div><div style=\"clear:both;\">&nbsp;</div>" .
        "\n<!-- Dumpr End -->\n";
    if ($return) {
        return $out;
    } else {
        echo $out;
    }
}

/**
 * Establece la cookie con las configuraciones definidas en cookies.php
 * @param string $name
 * @param ?string $value
 * @return void
 */
function setCookieByConfig(string $name, ?string $value = null)
{
    $cookiesConfig = get_config('cookies');
    setcookie($name, $value ?? '', cookie_options_by_config(is_array($cookiesConfig) ? $cookiesConfig : []));
}

/**
 * Las opciones de `setcookie()` a partir de `$config['cookies']`.
 *
 * `samesite` admite Lax, Strict o None; cualquier otro valor da Lax, y None sin `secure` también da Lax, porque el
 * navegador descarta una cookie SameSite=None que no sea segura.
 *
 * @param array<mixed> $cookiesConfig
 * @return array{expires:int,path:string,domain:string,secure:bool,httponly:bool,samesite:'Lax'|'Strict'|'None'}
 */
function cookie_options_by_config(array $cookiesConfig): array
{
    $lifetime = $cookiesConfig['lifetime'] ?? 0;
    $path = $cookiesConfig['path'] ?? '';
    $domain = $cookiesConfig['domain'] ?? '';
    $secure = ($cookiesConfig['secure'] ?? false) === true;
    $sameSite = match (is_string($cookiesConfig['samesite'] ?? null) ? mb_strtolower($cookiesConfig['samesite']) : '') {
        'strict' => 'Strict',
        'none' => $secure ? 'None' : 'Lax',
        default => 'Lax',
    };
    return [
        //Una duración en segundos, como la de la cookie de sesión: tal cual, la cookie nacía caducada.
        'expires' => is_int($lifetime) && $lifetime > 0 ? time() + $lifetime : 0,
        'path' => is_string($path) ? $path : '',
        'domain' => is_string($domain) ? $domain : '',
        'secure' => $secure,
        'httponly' => ($cookiesConfig['httponly'] ?? false) === true,
        'samesite' => $sameSite,
    ];
}

/**
 * El origen de una URL —esquema, host y puerto— en la forma en que lo manda un navegador en la cabecera `Origin`.
 *
 * El puerto por defecto del esquema se omite, como hace el navegador: `https://x:443` y `https://x` son el mismo
 * origen. Sin esquema o sin host devuelve la cadena vacía.
 *
 * @param string $url
 * @return string
 */
function url_origin(string $url): string
{
    $parts = parse_url(trim($url));
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
        return '';
    }
    $scheme = mb_strtolower($parts['scheme']);
    $host = mb_strtolower($parts['host']);
    $defaultPorts = ['http' => 80, 'https' => 443];
    $port = isset($parts['port']) && ($defaultPorts[$scheme] ?? null) !== $parts['port'] ? ':' . $parts['port'] : '';
    return "{$scheme}://{$host}{$port}";
}

/**
 * Si una petición viene del propio origen: por su `Origin`, por su `Referer` o, en local, sin pruebas de otro dominio.
 *
 * COMPARACIÓN EXACTA de esquema, host y puerto (url_origin()): nada de «empieza por». Sin origen propio solo vale el caso
 * local sin pruebas.
 *
 * @param string $currentOrigin El origen de la instalación para esta petición (url_origin()).
 * @param string $origin La cabecera `Origin`, o ''.
 * @param string $referer La cabecera `Referer`, o ''.
 * @param bool $isLocal is_local().
 * @return bool
 */
function same_domain_request(string $currentOrigin, string $origin, string $referer, bool $isLocal): bool
{
    $noEvidenceOfOtherDomain = $isLocal && $origin === '' && $referer === '';
    if ($currentOrigin === '') {
        return $noEvidenceOfOtherDomain;
    }
    $isSameOrigin = $origin !== '' && url_origin($origin) === $currentOrigin;
    $isSameReferer = $referer !== '' && url_origin($referer) === $currentOrigin;
    return $isSameOrigin || $isSameReferer || $noEvidenceOfOtherDomain;
}

/**
 * Si una petición CORS desde `$origin` puede llevar credenciales: solo el propio origen y los declarados.
 *
 * COMPARACIÓN EXACTA de esquema, host y puerto: nada de «contiene», «empieza por» ni comodines. Un `Origin` que no
 * está en su forma canónica (con ruta, con barra final…) no casa con nada. Si la lista trae algo que no sea una
 * cadena, cuenta como vacía: falla cerrado.
 *
 * @param string $origin El valor de la cabecera `Origin`.
 * @param array<mixed> $allowedOrigins `cors_credentials_origins`.
 * @param string $ownOrigin El origen de la instalación.
 * @return bool
 */
function cors_origin_allows_credentials(string $origin, array $allowedOrigins, string $ownOrigin): bool
{
    if ($origin === '' || url_origin($origin) !== $origin) {
        return false;
    }
    foreach ($allowedOrigins as $allowed) {
        if (!is_string($allowed)) {
            $allowedOrigins = [];
            break;
        }
    }
    $candidates = array_map(fn(string $allowed): string => url_origin($allowed), array_merge([$ownOrigin], $allowedOrigins));
    return in_array($origin, array_filter($candidates, fn(string $candidate): bool => $candidate !== ''), true);
}

/**
 * Devulve el valor o null si no existe
 * @param string $name
 * @param bool $jsonDecode
 * @param bool $jsonDecodeAsArray
 * @return \stdClass|array|string|null|int|double|bool
 */
function getCookie(string $name, bool $jsonDecode = false, bool $jsonDecodeAsArray = false)
{
    $exits = array_key_exists($name, $_COOKIE);
    $value = $exits ? $_COOKIE[$name] : null;
    if ($jsonDecode && is_string($value)) {
        $value = @json_decode($value, $jsonDecodeAsArray);
    }
    return $value;
}

/**
 * Obtiene el contenido del archivo con el nombre provisto dentro de la carpeta de llaves seguras
 *
 * @param string $name
 * @param string $fullDirectory Ruta absoluta de donde se encuentra la carpeta "secure-keys"
 * @return string
 */
function getKeyFromSecureKeys(string $name, ?string $fullDirectory = null)
{
    $key = '';
    $filePath = null;
    $fullDirectory = $fullDirectory !== null && mb_strlen($fullDirectory) > 1 ? $fullDirectory : null;
    try {

        //Carpeta relativa en donde están las llaves por defecto
        $relativePathFile = 'secure-keys' . \DIRECTORY_SEPARATOR . $name;

        //Opciones de carpetas padre inmediatamente arriba (..) o tipo HestiaCP (public_html/../private)
        $defaultDir = $fullDirectory !== null ? $fullDirectory : basepath() . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR;
        $privateDirHestiaLike = basepath() . \DIRECTORY_SEPARATOR . '..' . \DIRECTORY_SEPARATOR . 'private' . \DIRECTORY_SEPARATOR;
        $alternativesDirectories = [
            'defaultDir' => $defaultDir,
            'privateDirHestiaLike' => $privateDirHestiaLike,
        ];

        //Probar alternativas
        if ($fullDirectory !== null) {
            //Si se definió se busca directamente
            try {
                if (file_exists($fullDirectory)) {
                    $tmp = append_to_path_system($fullDirectory, $relativePathFile);
                    if (file_exists($tmp)) {
                        $filePath = $tmp;
                    }
                }
            } catch (\Throwable) {}
        } else {
            //Se validan en orden las alternativas disponibles
            foreach ($alternativesDirectories as $alternativeDirectory) {
                //Fuera de open_basedir, realpath() avisa en cada petición: esa alternativa se salta sin tocar el disco.
                if (!path_within_open_basedir($alternativeDirectory)) {
                    continue;
                }
                try {
                    $alternativeDirectory = realpath($alternativeDirectory);
                    if (file_exists($alternativeDirectory)) {
                        $tmp = append_to_path_system($alternativeDirectory, $relativePathFile);
                        if (file_exists($tmp)) {
                            $filePath = $tmp;
                            break;
                        }
                    }
                } catch (\Throwable) {}
            }
        }
        //Si existe finalmente el archivo, se devuelve el contenido
        if ($filePath !== null) {
            $ignoreFiles = [
                '.gitignore',
                '.htaccess',
                '.editorconfig',
            ];
            if (!in_array($name, $ignoreFiles)) {
                $content = file_get_contents($filePath);
                if (is_string($content)) {
                    $key = trim($content);
                }
            }
        }

        return $key;

    } catch (\Throwable) {
        return $key;
    }
}

/**
 * Pone en la configuración las claves que vienen de la carpeta de llaves seguras, una por entrada.
 *
 * Con `override`, la llave segura sustituye lo que ya hubiera; sin él, solo rellena una configuración vacía.
 *
 * @param array<int,array{configName?:string,fileKeyName?:string,override?:bool}> $keys
 * @param string $directory Ruta absoluta de la carpeta «secure-keys»; vacía, la de siempre.
 * @return void
 */
function set_configs_from_secure_keys(array $keys, string $directory = ''): void
{
    foreach ($keys as $key) {
        $configName = $key['configName'] ?? null;
        $fileKeyName = $key['fileKeyName'] ?? null;
        $override = $key['override'] ?? false;
        if (!is_null($configName) && !is_null($fileKeyName)) {
            $currentValue = get_config($configName);
            if ((!is_string($currentValue) || mb_strlen($currentValue) == 0) || $override) {
                $fileValue = getKeyFromSecureKeys($fileKeyName, $directory);
                set_config($configName, $fileValue);
                //Con valor del archivo, manda él: la fila de la base no lo pisa al cargar las opciones (P318).
                if ($fileValue !== '') {
                    \PiecesPHP\Core\ConfigHelpers\ConfigOptions::markFixedByFile($configName);
                }
            }
        }
    }
}

/**
 * Da su valor a cada configuración que aún no tiene uno (una cadena vacía cuenta como sin valor).
 *
 * @param array<int,array{configName:string,configValue:mixed}> $values
 * @return void
 */
function set_configs_if_empty(array $values): void
{
    foreach ($values as $value) {
        $currentValue = get_config($value['configName']);
        if (!is_string($currentValue) || mb_strlen($currentValue) == 0) {
            set_config($value['configName'], $value['configValue']);
        }
    }
}
