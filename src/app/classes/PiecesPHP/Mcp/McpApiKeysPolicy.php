<?php

/**
 * McpApiKeysPolicy.php
 */

namespace PiecesPHP\Mcp;

use EventsLog\LogsRoutes;
use EventsLog\Mappers\LogsMapper;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;

/**
 * McpApiKeysPolicy - La política de las claves de API de la entrada externa del MCP (ADR 0097, P470): qué tipos de
 * usuario pueden crearse una clave y, por tipo, qué herramientas puede llevar.
 *
 * Se guarda en la opción `mcp_api_keys_policy`, un JSON: {"creators": [tipos], "grantable": {"<tipo>": ["clave", …]},
 * "maxUploadMegabytes": n, "ticketTtlMinutes": n}. Los dos topes de las subidas (ADR 0102 §3) no conceden nada: sin ellos,
 * o si no valen, rigen sus valores por omisión, recortados a lo que admite PHP.
 *
 * Falla CERRADA (DE20, DE25). Solo SIN NADA GUARDADO (la opción no existe: false, null o el texto vacío) rige lo de
 * fábrica: crea solo root (P530), y cada tipo puede llevar lo que sus permisos le den. Guardada, manda
 * tal cual y lo que no dice no se concede, también si es un objeto vacío: un tipo ausente de `grantable`, o con la lista
 * vacía, no lleva ninguna herramienta; sin `creators`, nadie crea.
 *
 * Lo que no vale no concede nada, por partes, y se anota en el registro de errores una vez por proceso, como
 * AIGateway::settingsFor(): el JSON entero inválido, nadie crea y nada se concede; `creators` inválida, nadie crea;
 * `grantable` inválido, nada se concede; una entrada de `grantable` inválida, ese tipo, nada.
 *
 * current() lee la opción en cada llamada (las pruebas la cambian con set_config en el mismo proceso). Quien pinta la
 * matriz la calcula una vez y la pasa a effectiveFor() y a McpApiKeys::grantableTools().
 *
 * @package     PiecesPHP\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class McpApiKeysPolicy
{
    const CONFIG_NAME = 'mcp_api_keys_policy';

    /**
     * Quién crea claves mientras no haya una política guardada. Solo se mira al crear: una clave ya emitida sigue valiendo.
     */
    const DEFAULT_CREATORS = [UsersModel::TYPE_USER_ROOT];

    const LOG_SAVED = 'MCP_API_KEYS_POLICY_SAVED';

    /**
     * El tope de cada archivo de una subida por ticket, en MB de 1000 × 1000 bytes (los de FileValidator); el campo de la
     * puerta puede ser menor. Nunca por encima de phpUploadCeilingMegabytes().
     */
    const DEFAULT_MAX_UPLOAD_MEGABYTES = 64;
    const MIN_MAX_UPLOAD_MEGABYTES = 1;

    /**
     * Cuánto vive un ticket de subida sin gastarse, en minutos.
     */
    const DEFAULT_TICKET_TTL_MINUTES = 30;
    const MIN_TICKET_TTL_MINUTES = 5;
    const MAX_TICKET_TTL_MINUTES = 1440;
    const LOG_RESET = 'MCP_API_KEYS_POLICY_RESET';

    /**
     * Lo ya anotado en este proceso, por campo: el aviso no se repite en cada lectura.
     *
     * @var array<string,true>
     */
    private static $invalidLogged = [];

    /**
     * La política efectiva. `factory`: no hay nada guardado y rige lo de fábrica (en ella `grantable` no resta nada).
     *
     * @return array{factory:bool, creators:list<int>, grantable:array<int,list<string>>, maxUploadMegabytes:int, ticketTtlMinutes:int}
     */
    public static function current(): array
    {
        $saved = self::normalize(get_config(self::CONFIG_NAME));
        $limits = self::uploadLimits(is_array($saved) ? $saved : []);
        if ($saved === null) {
            return ['factory' => true, 'creators' => self::DEFAULT_CREATORS, 'grantable' => []] + $limits;
        }
        $policy = ['factory' => false, 'creators' => [], 'grantable' => []] + $limits;
        if (!is_array($saved) || ($saved !== [] && array_is_list($saved))) {
            self::logInvalid('', 'un objeto JSON con «creators» y «grantable»');
            return $policy;
        }
        $known = UserTypes::codes();
        if (array_key_exists('creators', $saved)) {
            $list = $saved['creators'];
            //Como en AIGateway::merge(): una lista con algo que no es un tipo conocido se descarta ENTERA.
            $valid = is_array($list) && array_is_list($list) && count(array_filter($list, fn($type): bool => !is_int($type) || !in_array($type, $known, true))) === 0;
            if ($valid) {
                $policy['creators'] = array_values(array_unique($list));
            } else {
                self::logInvalid('creators', 'una lista de tipos de usuario existentes (vacía: nadie)');
            }
        }
        if (array_key_exists('grantable', $saved)) {
            $grantable = $saved['grantable'];
            //Sin exigir que no sea lista: los tipos son 0, 1, 2…, y {"0": […], "1": […]} llega decodificado como lista. Una
            //lista de verdad (["clave", …]) cae entrada a entrada, porque cada una no es una lista de herramientas.
            if (!is_array($grantable)) {
                self::logInvalid('grantable', 'un objeto con una lista de herramientas por tipo de usuario');
                return $policy;
            }
            foreach ($grantable as $type => $tools) {
                $typeCode = is_int($type) || (is_string($type) && preg_match('/^\d+$/D', $type) === 1) ? (int) $type : null;
                $validTools = is_array($tools) && array_is_list($tools) && count(array_filter($tools, fn($key): bool => !is_string($key) || preg_match(McpTool::KEY_PATTERN, $key) !== 1)) === 0;
                if ($typeCode === null || !in_array($typeCode, $known, true) || !$validTools) {
                    self::logInvalid('grantable.' . mb_substr((string) $type, 0, 20), 'un tipo de usuario existente con una lista de claves de herramienta');
                    continue;
                }
                $policy['grantable'][$typeCode] = array_values(array_unique($tools));
            }
        }
        return $policy;
    }

    /**
     * El tope de cada archivo de una subida por ticket, en MB, ya recortado a lo que admite PHP.
     *
     * @return int
     */
    public static function maxUploadMegabytes(): int
    {
        return self::current()['maxUploadMegabytes'];
    }

    /**
     * Cuánto vive un ticket de subida, en minutos.
     *
     * @return int
     */
    public static function ticketTtlMinutes(): int
    {
        return self::current()['ticketTtlMinutes'];
    }

    /**
     * El techo que ponen upload_max_filesize y post_max_size de ESTE proceso, en MB enteros de 1000 × 1000 bytes; el del
     * servidor web (por ejemplo, client_max_body_size) no se ve desde PHP.
     *
     * @return int Al menos MIN_MAX_UPLOAD_MEGABYTES
     */
    public static function phpUploadCeilingMegabytes(): int
    {
        $limits = array_filter([self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size')], fn(int $bytes): bool => $bytes > 0);
        $bytes = $limits !== [] ? min($limits) : \PHP_INT_MAX;
        return max(self::MIN_MAX_UPLOAD_MEGABYTES, intdiv($bytes, 1000 * 1000));
    }

    /**
     * Un tamaño de php.ini en bytes («64M», «1G», «0»: sin límite, 0).
     *
     * @param string $option
     * @return int
     */
    public static function iniBytes(string $option): int
    {
        $value = trim((string) ini_get($option));
        if (preg_match('/^(\d+)\s*([kmg]?)$/iD', $value, $matches) !== 1) {
            return 0;
        }
        $factor = match (mb_strtolower($matches[2])) {
            'k' => 1024,
            'm' => 1024 * 1024,
            'g' => 1024 * 1024 * 1024,
            default => 1,
        };
        return (int) min(\PHP_INT_MAX, (float) $matches[1] * $factor);
    }

    /**
     * Si un usuario de ese tipo puede crearse una clave.
     *
     * @param int $userType
     * @return bool
     */
    public static function canCreate(int $userType): bool
    {
        return in_array($userType, self::current()['creators'], true);
    }

    /**
     * Si la política deja a ese tipo llevar esa herramienta en una clave. De fábrica, sí (deciden sus permisos); con una
     * política guardada, solo si está en la lista de su tipo.
     *
     * @param int $userType
     * @param string $toolKey
     * @return bool
     */
    public static function allowsTool(int $userType, string $toolKey): bool
    {
        return self::allowsToolIn(self::current(), $userType, $toolKey);
    }

    /**
     * allowsTool() sobre una política ya calculada (current() o candidate()), sin leer la opción.
     *
     * @param array{factory?:bool, creators?:list<int>, grantable:array<int,list<string>>} $policy
     * @param int $userType
     * @param string $toolKey
     * @return bool
     */
    public static function allowsToolIn(array $policy, int $userType, string $toolKey): bool
    {
        return ($policy['factory'] ?? false) === true || in_array($toolKey, $policy['grantable'][$userType] ?? [], true);
    }

    /**
     * Lo que rige para un tipo: si crea claves y qué herramientas puede llevar de verdad (permisos y política; de
     * fábrica, lo que sus permisos le den).
     *
     * @param int $userType
     * @param array{factory?:bool, creators?:list<int>, grantable:array<int,list<string>>}|null $policy Ya calculada; null: current()
     * @return array{canCreate:bool, tools:list<string>}
     */
    public static function effectiveFor(int $userType, ?array $policy = null): array
    {
        $policy = $policy ?? self::current();
        return [
            'canCreate' => in_array($userType, $policy['creators'] ?? [], true),
            'tools' => array_map(fn(McpTool $tool): string => $tool->key(), McpApiKeys::grantableTools($userType, $policy)),
        ];
    }

    /**
     * Si la política concede hoy lo mismo que la de fábrica: crean los mismos tipos, cada tipo lleva las mismas
     * herramientas (effectiveFor(), con sus permisos y el catálogo de hoy) y rigen los mismos topes de subida. Solo
     * informa: una guardada sigue mandando aunque sea igual (lo que aparezca después no se concede solo).
     *
     * @param array{factory:bool, creators:list<int>, grantable:array<int,list<string>>, maxUploadMegabytes:int, ticketTtlMinutes:int}|null $policy Ya calculada; null: current()
     * @return bool
     */
    public static function equalsFactory(?array $policy = null): bool
    {
        $policy = $policy ?? self::current();
        if ($policy['factory']) {
            return true;
        }
        $factory = ['factory' => true, 'creators' => self::DEFAULT_CREATORS, 'grantable' => []] + self::uploadLimits([]);
        if ($policy['maxUploadMegabytes'] !== $factory['maxUploadMegabytes'] || $policy['ticketTtlMinutes'] !== $factory['ticketTtlMinutes']) {
            return false;
        }
        foreach (UserTypes::codes() as $type) {
            $saved = self::effectiveFor($type, $policy);
            $expected = self::effectiveFor($type, $factory);
            sort($saved['tools']);
            sort($expected['tools']);
            if ($saved !== $expected) {
                return false;
            }
        }
        return true;
    }

    /**
     * La política que quedaría al guardar lo enviado, con la forma de current() (sin guardar nada): para el cálculo
     * previo de McpApiKeys::liveKeysLosingTools(). Valida como save().
     *
     * @param array<mixed> $creators
     * @param array<mixed> $grantable
     * @return array{factory:bool, creators:list<int>, grantable:array<int,list<string>>}
     * @throws \InvalidArgumentException si un tipo o una herramienta no vale
     */
    public static function candidate(array $creators, array $grantable): array
    {
        $stored = self::toStore($creators, $grantable);
        $known = UserTypes::codes();
        $policy = ['factory' => false, 'creators' => $stored['creators'], 'grantable' => []];
        foreach ($stored['grantable'] as $type => $tools) {
            if (in_array($type, $known, true)) {
                $policy['grantable'][$type] = $tools;
            }
        }
        return $policy;
    }

    /**
     * Guarda la matriz ENTERA que manda el formulario: un tipo conocido que no llega no lleva ninguna herramienta.
     * Conserva lo guardado de herramientas que hoy no están en el catálogo y de tipos que hoy no existen en `grantable`.
     *
     * @param array<mixed> $creators Los tipos que crean claves
     * @param array<mixed> $grantable Tipo => claves de herramientas externas del catálogo
     * @param mixed $maxUploadMegabytes null: el que rige hoy
     * @param mixed $ticketTtlMinutes null: el que rige hoy
     * @return void
     * @throws \InvalidArgumentException si la opción la fija el archivo, o un tipo, una herramienta o un tope no vale
     * @throws \RuntimeException si no se puede guardar
     */
    public static function save(array $creators, array $grantable, mixed $maxUploadMegabytes = null, mixed $ticketTtlMinutes = null): void
    {
        self::assertEditable();
        $stored = self::toStore($creators, $grantable);
        $current = self::current();
        $value = (object) [
            'creators' => $stored['creators'],
            'grantable' => (object) $stored['grantable'],
            'maxUploadMegabytes' => $maxUploadMegabytes === null ? $current['maxUploadMegabytes'] : self::validMaxUploadMegabytes($maxUploadMegabytes),
            'ticketTtlMinutes' => $ticketTtlMinutes === null ? $current['ticketTtlMinutes'] : self::validTicketTtlMinutes($ticketTtlMinutes),
        ];
        if (!SettingsModel::setConfigValue(self::CONFIG_NAME, $value, true)) {
            throw new \RuntimeException('No se pudo guardar la política de las claves de API del MCP.');
        }
        $labels = UserTypes::labels();
        $creatorNames = array_map(fn(int $type): string => (string) ($labels[$type] ?? $type), $stored['creators']);
        self::log(self::LOG_SAVED, [
            '%creators%' => $creatorNames !== [] ? implode(', ', $creatorNames) : '-',
            '%tools%' => (string) array_sum(array_map('count', $stored['grantable'])),
        ]);
    }

    /**
     * Vuelve a lo de fábrica BORRANDO la fila de la opción: la ausencia es lo de fábrica (DE25); guardar la política de
     * fábrica como valor la congelaría.
     *
     * @return bool Si el borrado se ejecutó (también cuando no había fila)
     * @throws \InvalidArgumentException si la opción la fija el archivo
     */
    public static function resetToFactory(): bool
    {
        self::assertEditable();
        $deleted = SettingsModel::deleteConfigValue(self::CONFIG_NAME);
        if ($deleted) {
            //get_config() guarda lo leído al arrancar: sin esto, el resto de la petición seguiría con lo de antes.
            set_config(self::CONFIG_NAME, null);
            self::log(self::LOG_RESET, []);
        }
        return $deleted;
    }

    /**
     * Declara en el registro de eventos los tipos de guardar y volver a fábrica, si el módulo está encendido y no están ya.
     *
     * @return void
     */
    public static function registerLogMessages(): void
    {
        if (!LogsRoutes::enabled()) {
            return;
        }
        $messages = [
            self::LOG_SAVED => 'MCP: %username% guardó la política de las claves de API (crean claves: %creators%; herramientas concedidas en total: %tools%).',
            self::LOG_RESET => 'MCP: %username% devolvió la política de las claves de API a lo de fábrica.',
        ];
        foreach ($messages as $code => $text) {
            if (!array_key_exists($code, LogsMapper::messages())) {
                LogsMapper::registerMessage($code, $text);
            }
        }
    }

    /**
     * El tope de archivo enviado, validado: un entero de MIN_MAX_UPLOAD_MEGABYTES a phpUploadCeilingMegabytes().
     *
     * @param mixed $value
     * @return int
     * @throws \InvalidArgumentException
     */
    public static function validMaxUploadMegabytes(mixed $value): int
    {
        $ceiling = self::phpUploadCeilingMegabytes();
        $number = self::integerValue($value);
        if ($number === null || $number < self::MIN_MAX_UPLOAD_MEGABYTES || $number > $ceiling) {
            throw new \InvalidArgumentException(strReplaceTemplate(__(McpLang::LANG_GROUP, 'El tamaño máximo de cada archivo tiene que ser un número entero de MB entre %min% y %max% (el límite de PHP de esta instalación).'), ['%min%' => (string) self::MIN_MAX_UPLOAD_MEGABYTES, '%max%' => (string) $ceiling]));
        }
        return $number;
    }

    /**
     * La vida de un ticket enviada, validada: un entero de MIN_TICKET_TTL_MINUTES a MAX_TICKET_TTL_MINUTES.
     *
     * @param mixed $value
     * @return int
     * @throws \InvalidArgumentException
     */
    public static function validTicketTtlMinutes(mixed $value): int
    {
        $number = self::integerValue($value);
        if ($number === null || $number < self::MIN_TICKET_TTL_MINUTES || $number > self::MAX_TICKET_TTL_MINUTES) {
            throw new \InvalidArgumentException(strReplaceTemplate(__(McpLang::LANG_GROUP, 'La vida de un enlace de subida tiene que ser un número entero de minutos entre %min% y %max%.'), ['%min%' => (string) self::MIN_TICKET_TTL_MINUTES, '%max%' => (string) self::MAX_TICKET_TTL_MINUTES]));
        }
        return $number;
    }

    /**
     * Los dos topes de las subidas de lo guardado; lo que falta o no vale, su valor por omisión (anotado una vez). El de
     * archivo, siempre recortado al techo de PHP: un php.ini que baja después no deja un tope que PHP no cumple.
     *
     * @param array<mixed> $saved
     * @return array{maxUploadMegabytes:int, ticketTtlMinutes:int}
     */
    private static function uploadLimits(array $saved): array
    {
        $ceiling = self::phpUploadCeilingMegabytes();
        $megabytes = min(self::DEFAULT_MAX_UPLOAD_MEGABYTES, $ceiling);
        if (array_key_exists('maxUploadMegabytes', $saved)) {
            $number = self::integerValue($saved['maxUploadMegabytes']);
            if ($number !== null && $number >= self::MIN_MAX_UPLOAD_MEGABYTES) {
                $megabytes = min($number, $ceiling);
            } else {
                self::logInvalid('maxUploadMegabytes', 'un número entero de MB, al menos ' . self::MIN_MAX_UPLOAD_MEGABYTES);
            }
        }
        $minutes = self::DEFAULT_TICKET_TTL_MINUTES;
        if (array_key_exists('ticketTtlMinutes', $saved)) {
            $number = self::integerValue($saved['ticketTtlMinutes']);
            if ($number !== null && $number >= self::MIN_TICKET_TTL_MINUTES && $number <= self::MAX_TICKET_TTL_MINUTES) {
                $minutes = $number;
            } else {
                self::logInvalid('ticketTtlMinutes', 'un número entero de minutos de ' . self::MIN_TICKET_TTL_MINUTES . ' a ' . self::MAX_TICKET_TTL_MINUTES);
            }
        }
        return ['maxUploadMegabytes' => $megabytes, 'ticketTtlMinutes' => $minutes];
    }

    /**
     * Un entero de un JSON o de un formulario («64»); null si no lo es.
     *
     * @param mixed $value
     * @return int|null
     */
    private static function integerValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        return is_string($value) && preg_match('/^\d{1,9}$/D', trim($value)) === 1 ? (int) trim($value) : null;
    }

    /**
     * @return void
     * @throws \InvalidArgumentException
     */
    private static function assertEditable(): void
    {
        if (ConfigOptions::isFixedByFile(self::CONFIG_NAME)) {
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'La política de claves la fija el archivo de configuración: no se puede cambiar desde aquí.'));
        }
    }

    /**
     * El código de un tipo de usuario que existe.
     *
     * @param mixed $value
     * @param array<int> $known
     * @return int
     * @throws \InvalidArgumentException si no es un tipo que existe
     */
    private static function typeCode(mixed $value, array $known): int
    {
        $type = is_int($value) || (is_string($value) && preg_match('/^\d{1,9}$/D', $value) === 1) ? (int) $value : null;
        if ($type === null || !in_array($type, $known, true)) {
            $name = is_scalar($value) ? mb_substr((string) $value, 0, 20) : gettype($value);
            throw new \InvalidArgumentException(strReplaceTemplate(__(McpLang::LANG_GROUP, 'El tipo de usuario «%type%» no existe.'), ['%type%' => $name]));
        }
        return $type;
    }

    /**
     * Lo enviado, validado, junto con lo guardado que se conserva (save()). Los tipos de `creators` que hoy no existen NO
     * se conservan: current() descarta entera una lista con un tipo desconocido y nadie podría crear.
     *
     * @param array<mixed> $creators
     * @param array<mixed> $grantable
     * @return array{creators:list<int>, grantable:array<int,list<string>>}
     * @throws \InvalidArgumentException
     */
    private static function toStore(array $creators, array $grantable): array
    {
        $known = UserTypes::codes();
        $catalog = array_map(fn(McpTool $tool): string => $tool->key(), McpApiKeys::externalTools());

        $validCreators = [];
        foreach ($creators as $value) {
            $type = self::typeCode($value, $known);
            $validCreators[$type] = $type;
        }
        $validGrantable = array_fill_keys($known, []);
        foreach ($grantable as $typeKey => $tools) {
            $type = self::typeCode($typeKey, $known);
            if (!is_array($tools)) {
                throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'Las herramientas de cada tipo de usuario tienen que ser una lista.'));
            }
            foreach ($tools as $key) {
                if (!is_string($key) || preg_match(McpTool::KEY_PATTERN, $key) !== 1 || !in_array($key, $catalog, true)) {
                    $name = is_scalar($key) ? mb_substr((string) $key, 0, 64) : gettype($key);
                    throw new \InvalidArgumentException(strReplaceTemplate(__(McpLang::LANG_GROUP, 'La herramienta «%tool%» no existe o no es para programas externos.'), ['%tool%' => $name]));
                }
                $validGrantable[$type][$key] = $key;
            }
        }

        //Lo guardado que el formulario no puede enseñar: herramientas fuera del catálogo de hoy (un módulo apagado) y
        //tipos que hoy no existen. Solo si la forma vale: lo que no se lee no se conserva.
        $saved = self::normalize(get_config(self::CONFIG_NAME));
        $savedGrantable = is_array($saved) && is_array($saved['grantable'] ?? null) ? $saved['grantable'] : [];
        foreach ($savedGrantable as $typeKey => $tools) {
            $isType = is_int($typeKey) || (is_string($typeKey) && preg_match('/^\d{1,9}$/D', $typeKey) === 1);
            if (!$isType || !is_array($tools) || !array_is_list($tools)) {
                continue;
            }
            $typeKey = (int) $typeKey;
            $knownType = in_array($typeKey, $known, true);
            if (!$knownType) {
                $validGrantable[$typeKey] = $validGrantable[$typeKey] ?? [];
            }
            foreach ($tools as $key) {
                if (is_string($key) && preg_match(McpTool::KEY_PATTERN, $key) === 1 && (!$knownType || !in_array($key, $catalog, true))) {
                    $validGrantable[$typeKey][$key] = $key;
                }
            }
        }

        return [
            'creators' => array_values($validCreators),
            'grantable' => array_map(fn(array $tools): array => array_values($tools), $validGrantable),
        ];
    }

    /**
     * Nunca la política entera: quién y un resumen.
     *
     * @param string $type
     * @param array<string,string> $variables
     * @return void
     */
    private static function log(string $type, array $variables): void
    {
        try {
            self::registerLogMessages();
            if (LogsRoutes::enabled()) {
                $actor = getLoggedFrameworkUser();
                $variables['%username%'] = $actor !== null ? (string) $actor->username : __(McpLang::LANG_GROUP, 'el sistema');
                LogsMapper::addLogSafe($type, $variables);
            }
        } catch (\Throwable $e) {
            //Anotar no puede deshacer lo que ya se guardó.
            log_exception($e);
        }
    }

    /**
     * Lo guardado tal como llega (la fila viene decodificada como objeto; set_config puede dar un array; un archivo, un
     * JSON en texto), en array; null solo si no hay nada (false, null o el texto vacío); lo demás, tal cual.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function normalize(mixed $value): mixed
    {
        if ($value === false || $value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = $decoded === null ? $value : $decoded;
        } elseif (is_object($value)) {
            try {
                $value = json_decode(json_encode($value, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                //Un número que desborda a INF no se puede volver a escribir: lo que no se lee no concede nada.
                return false;
            }
        }
        return $value;
    }

    /**
     * @param string $path
     * @param string $expected
     * @return void
     */
    private static function logInvalid(string $path, string $expected): void
    {
        if (isset(self::$invalidLogged[$path])) {
            return;
        }
        self::$invalidLogged[$path] = true;
        $field = self::CONFIG_NAME . ($path !== '' ? " › {$path}" : '');
        log_exception(new \UnexpectedValueException("El campo «{$field}» no es válido y no concede nada. Se admite {$expected}."));
    }
}
