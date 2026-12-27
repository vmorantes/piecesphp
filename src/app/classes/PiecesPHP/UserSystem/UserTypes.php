<?php

/**
 * UserTypes.php
 */

namespace PiecesPHP\UserSystem;

use PiecesPHP\Core\Config;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * UserTypes.
 *
 * El registro de los tipos de usuario: cuáles hay, cómo se llaman, su prioridad y lo que cada uno
 * necesita. Los de fábrica son las constantes CORE_*; el proyecto añade, ajusta o retira en
 * `src/app/config/user-types.php` (ADR 0078 y 0090), que se lee al primer uso. Lo que falla en el archivo no se
 * aplica: cada tipo afectado se queda en su última versión buena, guardada en una foto (ADR 0093), y el error queda en
 * errors().
 *
 * Las listas `TYPES_*` y `ARE_AUTO_APPROVAL` de `UsersModel` son alias en desuso de estas constantes:
 * una constante no puede leer el archivo del proyecto, y estos métodos sí lo leen.
 *
 * @phpstan-type UserTypeDefinition array{label:?string,priority:int,organization:bool,profile:bool,externalLogin:bool,authorityOverSameType:bool,autoApproval:bool,creatable:bool,permissions:string,routes:string[],translations:array<string,string>,description:?string,descriptionTranslations:array<string,string>}
 * @phpstan-type UserTypesSnapshot array{savedAt:string,fileHash:string,types:array<int,UserTypeDefinition>,retired:int[]}
 * @phpstan-type UserTypesState array{types:array<int,UserTypeDefinition>,retired:int[],errors:string[],warnings:string[],setAside:array<int,array{errors:string[],source:string}>,ignored:string[],whole:?string,snapshotDate:?string,fileHash:?string,notes:string[],inversions:string[]}
 *
 * @package     PiecesPHP\UserSystem
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class UserTypes
{

    /**
     * Las etiquetas de los tipos de fábrica, que son también los nombres de sus roles.
     *
     * Google Play (50) queda fuera a propósito: no tiene rol ni se ofrece en ningún formulario.
     *
     * @var array<int,string>
     */
    const CORE_LABELS = [
        UsersModel::TYPE_USER_ROOT => 'Principal',
        UsersModel::TYPE_USER_ADMIN_GRAL => 'Administrador general',
        UsersModel::TYPE_USER_ADMIN_ORG => 'Administrador de organización',
        UsersModel::TYPE_USER_GENERAL => 'Usuario general',
        UsersModel::TYPE_USER_INSTITUCIONAL => 'Institucional',
        UsersModel::TYPE_USER_COMUNICACIONES => 'Comunicaciones',
    ];

    /**
     * La prioridad de cada tipo de fábrica. No basta para administrar a otro: ver UsersModel::hasAuthorityOver().
     *
     * @var array<int,int>
     */
    const CORE_PRIORITY = [
        UsersModel::TYPE_USER_ROOT => 500,
        UsersModel::TYPE_USER_ADMIN_GRAL => 400,
        UsersModel::TYPE_USER_ADMIN_ORG => 1,
        UsersModel::TYPE_USER_GENERAL => 1,
        UsersModel::TYPE_USER_INSTITUCIONAL => 100,
        UsersModel::TYPE_USER_COMUNICACIONES => 2,
        UsersModel::TYPE_USER_GOOGLE_PLAY => -50,
    ];

    /**
     * Los tipos que no tienen autoridad sobre otros usuarios de su mismo tipo.
     *
     * @var int[]
     */
    const CORE_NO_AUTHORITY_OVER_SAME_TYPE = [
        UsersModel::TYPE_USER_ADMIN_ORG,
    ];

    /**
     * Los tipos que no pertenecen a ninguna organización.
     *
     * @var int[]
     */
    const CORE_NO_ORGANIZATION = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
        UsersModel::TYPE_USER_GOOGLE_PLAY,
    ];

    /**
     * Los tipos que deberían tener perfil.
     *
     * @var int[]
     */
    const CORE_PROFILE = [
        UsersModel::TYPE_USER_ADMIN_ORG,
        UsersModel::TYPE_USER_GENERAL,
    ];

    /**
     * Los tipos que pueden entrar con un proveedor externo.
     *
     * @var int[]
     */
    const CORE_EXTERNAL_LOGIN = [
        UsersModel::TYPE_USER_GENERAL,
        UsersModel::TYPE_USER_GOOGLE_PLAY,
    ];

    /**
     * Los tipos que no pasan por aprobación.
     *
     * @var int[]
     */
    const CORE_AUTO_APPROVAL = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
        UsersModel::TYPE_USER_INSTITUCIONAL,
        UsersModel::TYPE_USER_COMUNICACIONES,
    ];

    /**
     * Los tipos que un proyecto no puede retirar.
     *
     * @var int[]
     */
    const PROTECTED = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];

    /**
     * Los códigos que un proyecto no puede usar para un tipo propio: el de sistema y el de Google Play.
     *
     * @var int[]
     */
    const RESERVED = [
        UsersModel::TYPE_USER_SYSTEM,
        UsersModel::TYPE_USER_GOOGLE_PLAY,
    ];

    /**
     * Las claves que admite un tipo propio en `user-types.php`, y uno de fábrica que se puede retirar (ADR 0090).
     */
    const TYPE_KEYS = ['id', 'label', 'translations', 'description', 'descriptionTranslations', 'priority', 'organization', 'profile', 'externalLogin', 'authorityOverSameType', 'autoApproval', 'creatable', 'permissions', 'routes'];

    /**
     * Las únicas que admiten root y la administración general: lo que añade. Su prioridad, su organización, su
     * aprobación, su acceso externo, su segmento y su autoridad quedan fijos: administran la instalación (ADR 0090).
     */
    const PROTECTED_TYPE_KEYS = ['id', 'label', 'translations', 'description', 'descriptionTranslations', 'creatable', 'profile', 'routes'];

    /**
     * Las tres listas de rutas de `roles.php` con las que puede empezar un tipo propio.
     */
    const SEGMENTS = ['generals', 'administratives', 'superiors'];

    /**
     * La prioridad de root: ningún tipo propio llega a ella.
     */
    const PRIORITY_LIMIT = 500;

    /**
     * Desde aquí, un tipo queda al nivel de la administración general: uno propio se avisa; uno de fábrica es error,
     * porque puede llegar por el alta pública (ADR 0090, precisión 3).
     */
    const PRIORITY_WARNING = 400;

    /**
     * El idioma en que se escriben las etiquetas y las descripciones (la guía «Los tipos de usuario»).
     */
    const LABEL_LANG = 'es';

    /**
     * Qué módulo asigna cada tipo retirable, para avisar si se retira con el módulo encendido (ADR 0078 §3.2). La
     * constante cuenta encendida a true, salvo API_PUBLIC_SIGNUP, que además exige que el alta dé ese tipo
     * (publicSignupGives()). Los autores de Publicaciones no van aquí: se filtran por los vigentes (authorWarnings()).
     *
     * @var array<int,array<string,string>> tipo => constante del módulo => qué hace con él
     */
    const MODULE_ASSIGNMENTS = [
        UsersModel::TYPE_USER_GENERAL => [
            'API_PUBLIC_SIGNUP' => 'el alta pública por API lo da por omisión',
            'DATA_IMPORT_EXPORT_MODULE' => 'la importación de usuarios solo crea este tipo',
        ],
        UsersModel::TYPE_USER_ADMIN_ORG => [
            'API_PUBLIC_SIGNUP' => 'el alta pública por API lo da a quien crea su organización',
            'ORGANIZATIONS_MODULE' => 'las organizaciones lo usan como administrador',
        ],
    ];

    /**
     * La foto de la última versión buena del archivo y la huella de los errores ya anotados (ADR 0093). Viven en la
     * carpeta del estado generado (`src/app/cache/`), que no se versiona.
     */
    const SNAPSHOT_FILE = 'user-types-last-good.json';
    const REPORTED_FILE = 'user-types-errors-reported.txt';

    /**
     * Los tipos efectivos, en su orden, con sus errores y avisos; null hasta el primer uso.
     *
     * @var UserTypesState|null
     */
    private static ?array $state = null;

    /**
     * Si ya se anotó en el registro lo de este estado; las anotaciones esperan a que exista log_soft_error().
     */
    private static bool $reported = false;

    /**
     * Las rutas de las suites (useFiles()); null es la instalación.
     */
    private static ?string $fileOverride = null;
    private static ?string $cacheDirectoryOverride = null;

    /**
     * @var bool|null Solo las pruebas lo ponen (swapOrganizationsForTesting); null es el interruptor real.
     */
    private static ?bool $organizationsForTesting = null;

    /**
     * El archivo del proyecto.
     *
     * @return string
     */
    public static function file(): string
    {
        return self::$fileOverride ?? dirname(__DIR__, 3) . '/config/user-types.php';
    }

    /**
     * Aplica un contenido como si fuera el del archivo, con las mismas reglas y la foto de cacheDirectory(). Solo para
     * las suites: no escribe la foto ni anota nada.
     *
     * @param array<mixed> $data
     * @return void
     */
    public static function fromArray(array $data): void
    {
        self::$state = self::build($data, self::readSnapshot());
        self::$reported = true;
    }

    /**
     * Olvida lo aplicado: el próximo uso vuelve a leer el archivo. Solo para las suites.
     *
     * @return void
     */
    public static function reload(): void
    {
        self::$state = null;
        self::$reported = false;
    }

    /**
     * Lee el archivo y guarda la foto en otras rutas; con null, las de la instalación. Solo para las suites, que así no
     * tocan el archivo ni la foto reales. Olvida lo aplicado.
     *
     * @param string|null $file
     * @param string|null $cacheDirectory
     * @return void
     */
    public static function useFiles(?string $file, ?string $cacheDirectory): void
    {
        self::$fileOverride = $file;
        self::$cacheDirectoryOverride = $cacheDirectory;
        self::reload();
    }

    /**
     * La carpeta de la foto.
     *
     * @return string
     */
    public static function cacheDirectory(): string
    {
        return self::$cacheDirectoryOverride ?? dirname(__DIR__, 3) . '/cache';
    }

    /**
     * Los errores del archivo, un texto por error y nombrando el tipo. Lo que falla no se aplica: fallbacks() dice qué
     * rige en su lugar.
     *
     * @return string[]
     */
    public static function errors(): array
    {
        return self::state()['errors'];
    }

    /**
     * Lo que se aplica pero conviene revisar: una prioridad desde 400, o un ajuste que choca con un módulo encendido
     * (ADR 0090 §6). Lo del módulo se evalúa al pedirlo, como moduleConflicts(): al leer el archivo aún no existen sus
     * constantes.
     *
     * @return string[]
     */
    public static function warnings(): array
    {
        $warnings = array_merge(self::state()['warnings'], self::moduleWarnings(defined('ORGANIZATIONS_MODULE') && constant('ORGANIZATIONS_MODULE') === true));
        if (\Publications\PublicationsRoutes::ENABLE) {
            return array_merge($warnings, self::authorWarnings(true));
        }
        return $warnings;
    }

    /**
     * El aviso de Publicaciones encendido sin ningún tipo vigente que pueda ser autor: nadie podría firmar. Retirar uno
     * de los autores no avisa mientras quede otro. Aparte de warnings() para probarlo con el módulo encendido y apagado.
     *
     * @param bool $publicationsModule
     * @return string[]
     */
    private static function authorWarnings(bool $publicationsModule): array
    {
        if (!$publicationsModule || !class_exists(\Publications\Controllers\PublicationsController::class) || \Publications\Controllers\PublicationsController::authorTypes() !== []) {
            return [];
        }
        $declared = implode(', ', \Publications\Controllers\PublicationsController::AUTHOR_TYPES);
        return ["ningún tipo de autor de Publicaciones ({$declared}) está vigente y PUBLICATIONS_MODULE está encendido: nadie puede ser autor de una publicación"];
    }

    /**
     * Los avisos de un ajuste que choca con un módulo: el administrador de organización sin organización, con el módulo
     * de organizaciones encendido. Aparte de warnings() para que la suite lo pruebe con el módulo encendido y apagado.
     *
     * @param bool $organizationsModule
     * @return string[]
     */
    private static function moduleWarnings(bool $organizationsModule): array
    {
        $code = UsersModel::TYPE_USER_ADMIN_ORG;
        $type = self::state()['types'][$code] ?? null;
        if ($organizationsModule && $type !== null && !$type['organization']) {
            return ["el tipo {$code} no pertenece a una organización (organization false) y ORGANIZATIONS_MODULE está encendido: " . self::MODULE_ASSIGNMENTS[$code]['ORGANIZATIONS_MODULE']];
        }
        return [];
    }

    /**
     * Los códigos retirados por el archivo.
     *
     * @return int[]
     */
    public static function retired(): array
    {
        return self::state()['retired'];
    }

    /**
     * Los códigos de los tipos con etiqueta, en su orden.
     *
     * @return int[]
     */
    public static function codes(): array
    {
        return array_keys(self::labels());
    }

    /**
     * Los códigos que se pueden dar a un usuario al crearlo o editarlo: los de codes() que tienen rol en esta
     * instalación. Sin el módulo de organizaciones, sin el administrador de organización (roles() no le da rol).
     *
     * @return int[]
     */
    public static function assignableCodes(): array
    {
        return array_values(array_filter(self::codes(), fn (int $code): bool => !self::withoutRole($code)));
    }

    /**
     * Código => etiqueta, sin traducir: la etiqueta es también el nombre del rol.
     *
     * @return array<int,string>
     */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::state()['types'] as $code => $type) {
            if ($type['label'] !== null) {
                $labels[$code] = $type['label'];
            }
        }
        return $labels;
    }

    /**
     * Código => prioridad, también de los tipos sin etiqueta.
     *
     * @return array<int,int>
     */
    public static function priorities(): array
    {
        return array_map(fn(array $type): int => $type['priority'], self::state()['types']);
    }

    /**
     * La prioridad de un tipo, o null si no tiene.
     *
     * @param int $type
     * @return int|null
     */
    public static function priority(int $type): ?int
    {
        return self::priorities()[$type] ?? null;
    }

    /**
     * Si el tipo pertenece a una organización. Un tipo desconocido, sí: es lo seguro.
     *
     * @param int $type
     * @return bool
     */
    public static function requiresOrganization(int $type): bool
    {
        return self::state()['types'][$type]['organization'] ?? true;
    }

    /**
     * Si el tipo debería tener perfil.
     *
     * @param int $type
     * @return bool
     */
    public static function shouldHaveProfile(int $type): bool
    {
        return in_array($type, self::profileTypes(), true);
    }

    /**
     * Los tipos que deberían tener perfil.
     *
     * @return int[]
     */
    public static function profileTypes(): array
    {
        return array_keys(array_filter(self::state()['types'], fn(array $type): bool => $type['profile']));
    }

    /**
     * Si el tipo puede entrar con un proveedor externo.
     *
     * @param int $type
     * @return bool
     */
    public static function hasExternalLogin(int $type): bool
    {
        return self::state()['types'][$type]['externalLogin'] ?? false;
    }

    /**
     * Si el tipo es de fábrica (también ajustado o retirado), no uno que declara el proyecto.
     *
     * @param int $type
     * @return bool
     */
    public static function isCore(int $type): bool
    {
        return array_key_exists($type, self::CORE_PRIORITY);
    }

    /**
     * Si el tipo tiene autoridad sobre otros usuarios de su mismo tipo.
     *
     * @param int $type
     * @return bool
     */
    public static function hasAuthorityOverSameType(int $type): bool
    {
        return self::state()['types'][$type]['authorityOverSameType'] ?? true;
    }

    /**
     * Si el tipo no pasa por aprobación.
     *
     * @param int $type
     * @return bool
     */
    public static function isAutoApproval(int $type): bool
    {
        return self::state()['types'][$type]['autoApproval'] ?? false;
    }

    /**
     * Si el tipo se ofrece al crear un usuario. Uno sin etiqueta (sin rol), nunca.
     *
     * @param int $type
     * @return bool
     */
    public static function isCreatable(int $type): bool
    {
        $entry = self::state()['types'][$type] ?? null;
        return $entry !== null && $entry['label'] !== null && $entry['creatable'];
    }

    /**
     * La descripción declarada en el archivo, sin traducir, o null: entonces la pantalla usa la suya.
     *
     * @param int $type
     * @return string|null
     */
    public static function description(int $type): ?string
    {
        return self::state()['types'][$type]['description'] ?? null;
    }

    /**
     * Si el tipo no se puede retirar.
     *
     * @param int $type
     * @return bool
     */
    public static function isProtected(int $type): bool
    {
        return in_array($type, self::PROTECTED, true);
    }

    /**
     * Las entradas de `$config['roles']['types']`: cada tipo con etiqueta, con su nombre de rol y las rutas de su
     * segmento (más las suyas, si las declara). Sin el módulo de organizaciones, el administrador de organización no
     * tiene rol.
     *
     * Las claves son las posiciones de antes (los de fábrica, de 0 a 6 en el orden de sus prioridades; los propios,
     * detrás): no se reindexan.
     *
     * @param array{generals:string[],administratives:string[],superiors:string[]} $segments
     * @return array<int,array{code:int,name:string,all:bool,allowed_routes:string[]}>
     */
    public static function roles(array $segments): array
    {
        //La posición de cada uno de fábrica es fija, aunque se retire otro; los propios van detrás, en su orden.
        $corePositions = array_flip(array_keys(self::CORE_PRIORITY));
        $nextPosition = count(self::CORE_PRIORITY);
        $roles = [];
        foreach (self::state()['types'] as $code => $type) {
            $index = $corePositions[$code] ?? $nextPosition++;
            if ($type['label'] === null) {
                continue;
            }
            if (self::withoutRole($code)) {
                continue;
            }
            $routes = $segments[$type['permissions']];
            if ($type['routes'] !== []) {
                $routes = array_values(array_unique(array_merge($routes, $type['routes'])));
            }
            $roles[$index] = [
                'code' => $code,
                'name' => $type['label'],
                'all' => false,
                'allowed_routes' => $routes,
            ];
        }
        return $roles;
    }

    /**
     * Pone las traducciones declaradas: las etiquetas y las descripciones, en el grupo de los usuarios. Se llama en
     * `final-configurations.php`, después de los inyectores de idioma.
     *
     * @return void
     */
    public static function injectTranslations(): void
    {
        foreach (self::state()['types'] as $type) {
            if ($type['label'] !== null) {
                foreach ($type['translations'] as $lang => $text) {
                    Config::addLangMessage($lang, UsersModel::LANG_GROUP, $type['label'], $text);
                }
            }
            if ($type['description'] !== null) {
                foreach ($type['descriptionTranslations'] as $lang => $text) {
                    Config::addLangMessage($lang, UsersModel::LANG_GROUP, $type['description'], $text);
                }
            }
        }
    }

    /**
     * Las etiquetas y descripciones declaradas que no tienen traducción a alguno de esos idiomas (el de las etiquetas
     * no cuenta). Es un aviso: sin traducción, se ven en español.
     *
     * @param string[] $langs
     * @return string[]
     */
    public static function missingTranslations(array $langs): array
    {
        $missing = [];
        foreach (self::state()['types'] as $code => $type) {
            $relabeled = $type['label'] !== null && ($type['label'] !== (self::CORE_LABELS[$code] ?? null));
            foreach ($langs as $lang) {
                if ($lang === self::LABEL_LANG) {
                    continue;
                }
                if ($relabeled && !isset($type['translations'][$lang])) {
                    $missing[] = "el tipo {$code}: la etiqueta «{$type['label']}» no tiene traducción a «{$lang}»";
                }
                if ($type['description'] !== null && !isset($type['descriptionTranslations'][$lang])) {
                    $missing[] = "el tipo {$code}: la descripción no tiene traducción a «{$lang}»";
                }
            }
        }
        return $missing;
    }

    /**
     * Los tipos retirados que un módulo encendido sigue asignando. Se evalúa cuando ya existen las constantes de los
     * módulos (después del arranque): un aviso para root y un fallo de `verify-integrity`, nunca una negativa al arrancar.
     *
     * @return string[]
     */
    public static function moduleConflicts(): array
    {
        $conflicts = [];
        foreach (self::retired() as $code) {
            foreach (self::MODULE_ASSIGNMENTS[$code] ?? [] as $constant => $what) {
                if (self::assignedBy($constant, $code)) {
                    $conflicts[] = "el tipo {$code} está retirado y {$constant} está encendido: {$what}";
                }
            }
        }
        return $conflicts;
    }

    /**
     * Si el módulo de MODULE_ASSIGNMENTS asigna hoy ese tipo: su constante a true; el alta pública, además, solo con las
     * rutas de usuarios de la API (APIRoutes::ENABLE_USERS) y si da ese tipo.
     *
     * @param string $constant
     * @param int $code
     * @return bool
     */
    private static function assignedBy(string $constant, int $code): bool
    {
        if ($constant !== 'API_PUBLIC_SIGNUP') {
            return defined($constant) && constant($constant) === true;
        }
        if (!(defined('API_PUBLIC_SIGNUP') && constant('API_PUBLIC_SIGNUP') === true && defined('API_USERS') && constant('API_USERS') === true)) {
            return false;
        }
        return \Organizations\OrganizationsRoutes::enabled() ? self::publicSignupGives($code, true) : self::publicSignupGives($code, false);
    }

    /**
     * Si el alta pública, encendida, puede dar ese tipo: el que da por omisión o el que acepta si se lo piden
     * (publicSignupType()). Aparte de assignedBy() para probarlo, porque de fábrica el alta viene apagada.
     *
     * @param int $code
     * @param bool $organizationsEnabled
     * @return bool
     */
    private static function publicSignupGives(int $code, bool $organizationsEnabled): bool
    {
        if (!class_exists(\API\Controllers\APIController::class)) {
            return false;
        }
        return \API\Controllers\APIController::publicSignupType(null, $organizationsEnabled) === $code || \API\Controllers\APIController::publicSignupType((string) $code, $organizationsEnabled) === $code;
    }

    /**
     * Las rutas reservadas a root que algún tipo con rol, distinto de root, trae en `routes`: se las daría a quien no
     * es root (ADR 0090, precisión 4). Se evalúa con las rutas ya registradas, como moduleConflicts(); sin registro,
     * nada (verify-integrity lo comprueba aparte). Reservada es la que tiene como roles admitidos solo a root en el
     * registro de rutas (`get_routes()`). Los tipos sin rol se saltan porque sus `routes` no conceden nada: los mismos
     * que salta roles().
     *
     * @return string[]
     */
    public static function rootOnlyRoutes(): array
    {
        $registered = get_routes();
        if (!is_array($registered)) {
            return [];
        }
        $withRole = array_column(self::roles(['generals' => [], 'administratives' => [], 'superiors' => []]), 'code');
        $found = [];
        foreach (self::state()['types'] as $code => $type) {
            if ($code === UsersModel::TYPE_USER_ROOT || !in_array($code, $withRole, true)) {
                continue;
            }
            foreach (array_unique($type['routes']) as $name) {
                $roles = $registered[$name]['roles_allowed'] ?? null;
                if (is_array($roles) && array_values(array_unique(array_map('intval', $roles))) === [UsersModel::TYPE_USER_ROOT]) {
                    $found[] = "el tipo {$code} trae en routes «{$name}», que es solo de root";
                }
            }
        }
        return $found;
    }

    /**
     * Qué rige en lugar de lo que falla, para la alerta de root (ADR 0093 §3): una línea por tipo apartado, con sus
     * errores y si rige su última versión buena (con su fecha), la de fábrica o ninguna; y una por error que no se
     * aplica sin apartar un tipo.
     *
     * @return string[]
     */
    public static function fallbacks(): array
    {
        $state = self::state();
        $good = "rige su última versión buena, del {$state['snapshotDate']}";
        if ($state['whole'] !== null) {
            return [implode('; ', $state['errors']) . ': ' . ($state['whole'] === 'snapshot' ? "rige entera la última versión buena del archivo, del {$state['snapshotDate']}" : 'rigen los tipos de fábrica')];
        }
        $lines = [];
        foreach ($state['setAside'] as $code => $aside) {
            $lines[] = "el tipo {$code} no se aplica (" . implode('; ', $aside['errors']) . '): ' . match ($aside['source']) {
                'snapshot' => $good,
                'snapshotRetired' => "{$good}, en la que está retirado",
                'factory' => 'rige el de fábrica',
                default => 'no rige ninguna versión, así que el tipo no existe',
            };
        }
        foreach ($state['ignored'] as $error) {
            $lines[] = "{$error}: no se aplica";
        }
        return $lines;
    }

    /**
     * Los nombres de `routes` que no existen en el registro de rutas: un aviso, no un error (ADR 0093 §4). Se evalúa
     * con las rutas ya registradas, como rootOnlyRoutes(); sin registro, nada. Se saltan los tipos sin rol, que no
     * conceden nada: el de organización con su módulo apagado traería rutas que entonces no se registran.
     *
     * @return string[]
     */
    public static function unknownRoutes(): array
    {
        $registered = get_routes();
        if (!is_array($registered)) {
            return [];
        }
        $withRole = array_column(self::roles(['generals' => [], 'administratives' => [], 'superiors' => []]), 'code');
        $found = [];
        foreach (self::state()['types'] as $code => $type) {
            if (!in_array($code, $withRole, true)) {
                continue;
            }
            foreach (array_unique($type['routes']) as $name) {
                if (!array_key_exists($name, $registered)) {
                    $found[] = "el tipo {$code} trae en routes «{$name}», que no existe";
                }
            }
        }
        return $found;
    }

    /**
     * Los pares de tipos cuya autoridad se invierte por la mezcla: uno rige con su versión buena y otro con lo del archivo,
     * y el orden de sus prioridades no es el que el archivo pide (ADR 0093, H547). Un aviso: lo que rige no cambia.
     *
     * @return string[]
     */
    public static function authorityInversions(): array
    {
        return self::state()['inversions'];
    }

    /**
     * Lo efectivo, leído del archivo la primera vez y memorizado. Lo que haya que anotar en el registro espera a que
     * exista log_soft_error(): la primera lectura llega desde roles.php, antes que AppHelpers.php.
     *
     * @return UserTypesState
     */
    private static function state(): array
    {
        if (self::$state === null) {
            self::$state = self::load();
        }
        if (!self::$reported && function_exists('log_soft_error') && function_exists('is_local')) {
            self::$reported = true;
            self::report((bool) is_local(), fn(string $message): string => \PiecesPHP\Core\CustomErrorsHandlers\GenericHandler::logSoft(new \ErrorException($message, 0, \E_USER_NOTICE, __FILE__, __LINE__), self::softType($message)));
        }
        return self::$state;
    }

    /**
     * Lee el archivo y lo aplica sobre la foto de la última versión buena; si se aplica sin errores y su huella (la de
     * su contenido) cambió, guarda la foto nueva.
     *
     * @return UserTypesState
     */
    private static function load(): array
    {
        $file = self::file();
        if (!is_file($file)) {
            return self::build([], null);
        }
        $snapshot = self::readSnapshot();
        $data = null;
        $readError = null;
        try {
            //Solo datos: el archivo devuelve un array y se lee antes que las traducciones y los módulos.
            $data = (static function (string $path): mixed {
                return require $path;
            })($file);
        } catch (\Throwable $e) {
            $readError = 'el archivo no se pudo leer (' . get_class($e) . ': ' . $e->getMessage() . ')';
        }
        $state = is_array($data) ? self::build($data, $snapshot) : self::whole([$readError ?? 'el archivo no devuelve un array'], $snapshot);
        //La huella es la de lo que devolvió require, no la de los bytes del disco: con opcache rancio, require da la
        //versión anterior, y una huella del disco guardaría esos datos con la huella nueva y no se corregiría nunca.
        $hash = is_array($data) ? sha1(serialize($data)) : null;
        $state['fileHash'] = $hash;
        //Con el archivo bueno, la marca de errores ya anotados sobra: si el mismo error vuelve, se anota otra vez.
        $marker = self::cacheDirectory() . '/' . self::REPORTED_FILE;
        if ($state['errors'] === [] && is_file($marker) && !@unlink($marker)) {
            $state['notes'][] = "no se pudo borrar la huella de los errores ya anotados de src/app/config/user-types.php en {$marker}";
        }
        if ($state['errors'] === [] && $hash !== null && ($snapshot['fileHash'] ?? null) !== $hash) {
            $failure = self::writeSnapshot($state['types'], $state['retired'], $hash);
            if ($failure !== null) {
                $state['notes'][] = $failure;
            }
        }
        return $state;
    }

    /**
     * Anota en el registro de errores lo que no se pudo guardar y, fuera de local, una línea por error del archivo, una
     * vez por huella. En local los errores no se anotan: el arranque ya lanza (final-configurations.php).
     *
     * @param bool $local
     * @param callable(string):mixed $log
     * @return int Las líneas anotadas.
     */
    private static function report(bool $local, callable $log): int
    {
        $state = self::state();
        $lines = $state['notes'];
        $marker = self::cacheDirectory() . '/' . self::REPORTED_FILE;
        $key = $state['fileHash'] ?? sha1(implode('|', $state['errors']));
        if (!$local && $state['errors'] !== [] && (is_file($marker) ? @file_get_contents($marker) : null) !== $key) {
            foreach ($state['errors'] as $error) {
                $lines[] = "src/app/config/user-types.php: {$error}";
            }
            if (!self::writeAtomically($marker, $key)) {
                $lines[] = "no se pudo guardar la huella de los errores ya anotados de src/app/config/user-types.php en {$marker}: se anotarán en cada petición";
            }
        }
        foreach ($lines as $line) {
            $log($line);
        }
        return count($lines);
    }

    /**
     * El tipo con que se anota cada línea. El registro agrupa los suaves por tipo, archivo y línea, no por mensaje: con
     * un tipo fijo, todas saldrían de esta misma llamada y solo quedaría la primera del día.
     *
     * @param string $message
     * @return string
     */
    private static function softType(string $message): string
    {
        return 'user-types:' . substr(sha1($message), 0, 12);
    }

    /**
     * Escribe un archivo de la caché sin dejarlo a medias: un temporal y rename, que no depende del dueño del archivo
     * anterior sino de la carpeta (la terminal y el servidor web pueden ser usuarios distintos).
     *
     * @param string $path
     * @param string $content
     * @return bool
     */
    private static function writeAtomically(string $path, string $content): bool
    {
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (!is_dir(dirname($path)) || @file_put_contents($temporary, $content, \LOCK_EX) === false || !@rename($temporary, $path)) {
            if (is_file($temporary)) {
                //RETORNO-IGNORADO: un temporal que no se borra no cambia nada; el archivo anterior sigue entero.
                @unlink($temporary);
            }
            return false;
        }
        return true;
    }

    /**
     * Guarda la foto sin dejarla a medias (un temporal y rename). Si no puede, lo dice y la petición sigue.
     *
     * @param array<int,UserTypeDefinition> $types
     * @param int[] $retired
     * @param string $hash
     * @return string|null Lo que falló, o null.
     */
    private static function writeSnapshot(array $types, array $retired, string $hash): ?string
    {
        $path = self::cacheDirectory() . '/' . self::SNAPSHOT_FILE;
        $list = [];
        foreach ($types as $code => $type) {
            $list[] = ['code' => $code] + $type;
        }
        try {
            $json = json_encode(['savedAt' => date('Y-m-d H:i:s'), 'fileHash' => $hash, 'types' => $list, 'retired' => array_values($retired)], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return "no se pudo guardar la última versión buena de src/app/config/user-types.php: {$e->getMessage()}";
        }
        if (!self::writeAtomically($path, $json . "\n")) {
            return "no se pudo guardar la última versión buena de src/app/config/user-types.php en {$path}";
        }
        return null;
    }

    /**
     * La foto, o null si no hay o no vale: una foto que no cumple la forma o que cambia lo fijo de root y de la
     * administración general no se usa (y se reescribe con el próximo archivo bueno).
     *
     * @return UserTypesSnapshot|null
     */
    private static function readSnapshot(): ?array
    {
        $path = self::cacheDirectory() . '/' . self::SNAPSHOT_FILE;
        $raw = is_file($path) ? @file_get_contents($path) : false;
        if (!is_string($raw)) {
            return null;
        }
        try {
            $data = json_decode($raw, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data) || !is_string($data['savedAt'] ?? null) || !is_string($data['fileHash'] ?? null) || !is_array($data['types'] ?? null) || !array_is_list($data['types']) || !is_array($data['retired'] ?? null) || !array_is_list($data['retired'])) {
            return null;
        }
        $factory = self::factory();
        $types = [];
        foreach ($data['types'] as $entry) {
            $read = is_array($entry) ? self::snapshotType($entry, $factory) : null;
            if ($read === null || isset($types[$read[0]])) {
                return null;
            }
            $types[$read[0]] = $read[1];
        }
        $retired = [];
        foreach ($data['retired'] as $code) {
            if (!is_int($code) || $code < 0 || isset($types[$code]) || in_array($code, self::PROTECTED, true) || in_array($code, self::RESERVED, true) || in_array($code, $retired, true)) {
                return null;
            }
            $retired[] = $code;
        }
        //Root y la administración general nunca faltan: whole() los dejaría fuera, y la alerta solo la ve root.
        foreach (self::PROTECTED as $code) {
            if (!isset($types[$code])) {
                return null;
            }
        }
        //Ninguna etiqueta se repite: whole() registraría dos roles con el mismo nombre y el arranque caería.
        $labels = [];
        foreach ($types as $type) {
            if ($type['label'] !== null) {
                $labels[] = mb_strtolower($type['label']);
            }
        }
        if (count($labels) !== count(array_unique($labels))) {
            return null;
        }
        return ['savedAt' => $data['savedAt'], 'fileHash' => $data['fileHash'], 'types' => $types, 'retired' => $retired];
    }

    /**
     * Un tipo de la foto, comprobado campo a campo, o null.
     *
     * @param array<mixed> $entry
     * @param array<int,UserTypeDefinition> $factory
     * @return array{0:int,1:UserTypeDefinition}|null
     */
    private static function snapshotType(array $entry, array $factory): ?array
    {
        $code = $entry['code'] ?? null;
        $keys = array_keys($entry);
        $expected = array_merge(['code'], array_keys(self::customDefault()));
        sort($keys);
        sort($expected);
        if (!is_int($code) || $code < 0 || $code === UsersModel::TYPE_USER_SYSTEM || $keys !== $expected) {
            return null;
        }
        $texts = function (mixed $value): ?array {
            if (!is_array($value)) {
                return null;
            }
            $valid = [];
            foreach ($value as $lang => $text) {
                if (!is_string($lang) || $lang === '' || !is_string($text) || trim($text) === '') {
                    return null;
                }
                $valid[$lang] = $text;
            }
            return $valid;
        };
        $routes = $entry['routes'];
        $validRoutes = is_array($routes) && array_is_list($routes);
        $routeNames = [];
        foreach ($validRoutes ? $routes : [] as $route) {
            $validRoutes = $validRoutes && is_string($route) && trim($route) !== '';
            $routeNames[] = is_string($route) ? $route : '';
        }
        $translations = $texts($entry['translations']);
        $descriptionTranslations = $texts($entry['descriptionTranslations']);
        $label = $entry['label'];
        $description = $entry['description'];
        $priority = $entry['priority'];
        $permissions = $entry['permissions'];
        $flags = ['organization', 'profile', 'externalLogin', 'authorityOverSameType', 'autoApproval', 'creatable'];
        foreach ($flags as $flag) {
            if (!is_bool($entry[$flag])) {
                return null;
            }
        }
        if (
            !$validRoutes || $translations === null || $descriptionTranslations === null
                || !($label === null || (is_string($label) && trim($label) !== ''))
                || !($description === null || (is_string($description) && trim($description) !== ''))
                || !is_int($priority) || ($code === UsersModel::TYPE_USER_ROOT ? $priority !== self::PRIORITY_LIMIT : $priority >= self::PRIORITY_LIMIT)
                || !is_string($permissions) || !in_array($permissions, self::SEGMENTS, true)
        ) {
            return null;
        }
        $type = [
            'label' => $label,
            'priority' => $priority,
            'organization' => (bool) $entry['organization'],
            'profile' => (bool) $entry['profile'],
            'externalLogin' => (bool) $entry['externalLogin'],
            'authorityOverSameType' => (bool) $entry['authorityOverSameType'],
            'autoApproval' => (bool) $entry['autoApproval'],
            'creatable' => (bool) $entry['creatable'],
            'permissions' => $permissions,
            'routes' => $routeNames,
            'translations' => $translations,
            'description' => $description,
            'descriptionTranslations' => $descriptionTranslations,
        ];
        //Lo fijo de root y de la administración general no lo cambia una foto, como no lo cambia el archivo.
        $isProtected = in_array($code, self::PROTECTED, true);
        if ($isProtected) {
            foreach (['priority', 'organization', 'externalLogin', 'authorityOverSameType', 'autoApproval', 'permissions'] as $key) {
                if ($type[$key] !== $factory[$code][$key]) {
                    return null;
                }
            }
        }
        //Y nada que el archivo rechazaría: la foto se declara como una entrada y pasa la misma validación. Sin etiqueta
        //solo puede estar uno de fábrica tal cual (el 50 apagado): declararlo exige etiqueta.
        if ($type['label'] === null) {
            return isset($factory[$code]) && $factory[$code] === $type ? [$code, $type] : null;
        }
        $declared = ['id' => $code];
        foreach ($isProtected ? self::PROTECTED_TYPE_KEYS : self::TYPE_KEYS as $key) {
            if ($key !== 'id' && array_key_exists($key, $type) && $type[$key] !== null) {
                $declared[$key] = $type[$key];
            }
        }
        $validated = self::validateEntry($code, $declared, $factory);
        if ($validated['errors'] !== [] || $validated['type'] !== $type) {
            return null;
        }
        return [$code, $type];
    }

    /**
     * Los tipos de fábrica, en el orden de sus prioridades. El 50 va sin etiqueta: apagado.
     *
     * @return array<int,UserTypeDefinition>
     */
    private static function factory(): array
    {
        $types = [];
        foreach (self::CORE_PRIORITY as $code => $priority) {
            $types[$code] = [
                'label' => self::CORE_LABELS[$code] ?? null,
                'priority' => $priority,
                'organization' => !in_array($code, self::CORE_NO_ORGANIZATION, true),
                'profile' => in_array($code, self::CORE_PROFILE, true),
                'externalLogin' => in_array($code, self::CORE_EXTERNAL_LOGIN, true),
                'authorityOverSameType' => !in_array($code, self::CORE_NO_AUTHORITY_OVER_SAME_TYPE, true),
                'autoApproval' => in_array($code, self::CORE_AUTO_APPROVAL, true),
                'creatable' => true,
                'permissions' => match ($code) {
                    UsersModel::TYPE_USER_ROOT => 'superiors',
                    UsersModel::TYPE_USER_ADMIN_GRAL => 'administratives',
                    default => 'generals',
                },
                'routes' => [],
                'translations' => [],
                'description' => null,
                'descriptionTranslations' => [],
            ];
        }
        return $types;
    }

    /**
     * Un tipo propio antes de aplicarle lo que declara.
     *
     * @return UserTypeDefinition
     */
    private static function customDefault(): array
    {
        return [
            'label' => null,
            'priority' => 0,
            'organization' => true,
            'profile' => false,
            'externalLogin' => false,
            'authorityOverSameType' => true,
            'autoApproval' => false,
            'creatable' => true,
            'permissions' => 'generals',
            'routes' => [],
            'translations' => [],
            'description' => null,
            'descriptionTranslations' => [],
        ];
    }

    /**
     * La versión buena de un tipo: la de la foto; sin foto (o sin el tipo en ella), la de fábrica; si no es de fábrica,
     * ninguna. Un tipo de fábrica siempre fue válido, así que nunca se queda sin versión.
     *
     * @param int $code
     * @param UserTypesSnapshot|null $snapshot
     * @param array<int,UserTypeDefinition> $factory
     * @return array{0:string,1:UserTypeDefinition|null} El origen (snapshot, snapshotRetired, factory o none) y el tipo.
     */
    private static function goodVersion(int $code, ?array $snapshot, array $factory): array
    {
        if ($snapshot !== null && isset($snapshot['types'][$code])) {
            return ['snapshot', $snapshot['types'][$code]];
        }
        if ($snapshot !== null && in_array($code, $snapshot['retired'], true)) {
            return ['snapshotRetired', null];
        }
        return isset($factory[$code]) ? ['factory', $factory[$code]] : ['none', null];
    }

    /**
     * Rige entero lo bueno de antes: la foto o, sin ella, los de fábrica. Para lo que impide saber de qué tipo es cada
     * cosa (el archivo no se lee, no es un array o su forma no es la de types y retire).
     *
     * @param string[] $errors
     * @param UserTypesSnapshot|null $snapshot
     * @return UserTypesState
     */
    private static function whole(array $errors, ?array $snapshot): array
    {
        return [
            'types' => $snapshot['types'] ?? self::factory(),
            'retired' => $snapshot['retired'] ?? [],
            'errors' => $errors,
            'warnings' => [],
            'setAside' => [],
            'ignored' => [],
            'whole' => $snapshot !== null ? 'snapshot' : 'factory',
            'snapshotDate' => $snapshot['savedAt'] ?? null,
            'fileHash' => null,
            'notes' => [],
            'inversions' => [],
        ];
    }

    /**
     * Valida el contenido del archivo y lo aplica sobre los de fábrica, tipo a tipo (ADR 0093): lo que falla se aparta y
     * ese tipo se queda en su versión buena (goodVersion()); lo demás se aplica.
     *
     * @param array<mixed> $data
     * @param UserTypesSnapshot|null $snapshot
     * @return UserTypesState
     */
    private static function build(array $data, ?array $snapshot): array
    {
        $factory = self::factory();

        $structural = [];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, ['types', 'retire'], true)) {
                $structural[] = "clave desconocida «{$key}»: el archivo solo lleva types y retire";
            }
        }
        $declared = $data['types'] ?? [];
        $retire = $data['retire'] ?? [];
        if (!is_array($declared) || !array_is_list($declared)) {
            $structural[] = 'types tiene que ser una lista de tipos';
        }
        if (!is_array($retire) || !array_is_list($retire)) {
            $structural[] = 'retire tiene que ser una lista de códigos';
        }
        if ($structural !== [] || !is_array($declared) || !is_array($retire)) {
            return self::whole($structural, $snapshot);
        }

        $errors = [];
        //Los errores que no apartan un tipo: una entrada sin id válido, o una retirada que no se puede hacer.
        $ignored = [];
        /** @var array<int,array<int,array{type:UserTypeDefinition,errors:string[],warnings:string[],priorityValid:bool}>> $candidates */
        $candidates = [];
        foreach ($declared as $position => $entry) {
            if (!is_array($entry)) {
                $errors[] = $ignored[] = "types[{$position}] no es un tipo (un array con su id)";
                continue;
            }
            $id = $entry['id'] ?? null;
            if (!is_int($id) || $id < 0) {
                $errors[] = $ignored[] = "types[{$position}]: id tiene que ser un entero no negativo";
                continue;
            }
            $candidates[$id][] = self::validateEntry($id, $entry, $factory);
        }
        $lostEntries = $ignored !== [];

        /** @var array<int,array{errors:string[],source:string}> $setAside */
        $setAside = [];
        /** @var array<int,array{type:UserTypeDefinition,errors:string[],warnings:string[],priorityValid:bool}> $applied */
        $applied = [];
        foreach ($candidates as $id => $entries) {
            $entryErrors = count($entries) > 1 ? ["el tipo {$id} está declarado dos veces"] : [];
            foreach ($entries as $candidate) {
                $entryErrors = array_merge($entryErrors, $candidate['errors']);
            }
            if ($entryErrors === []) {
                $applied[$id] = $entries[0];
            } else {
                $setAside[$id] = ['errors' => $entryErrors, 'source' => ''];
                $errors = array_merge($errors, $entryErrors);
            }
        }

        $retired = [];
        $lostRetirement = false;
        foreach ($retire as $position => $id) {
            if (!is_int($id) || $id < 0) {
                $errors[] = $ignored[] = "retire[{$position}] no es un código de tipo";
                $lostRetirement = true;
            } elseif (in_array($id, self::PROTECTED, true)) {
                $errors[] = $ignored[] = "el tipo {$id} está protegido: no se retira";
                $lostRetirement = true;
            } elseif (in_array($id, self::RESERVED, true)) {
                $errors[] = $ignored[] = "el tipo {$id} está reservado: no se retira";
                $lostRetirement = true;
            } elseif (isset($candidates[$id])) {
                //Ni el tipo de types ni su retirada: se queda como estaba.
                $errors[] = "el tipo {$id} está en types y en retire a la vez";
                unset($applied[$id]);
                $setAside[$id] = ['errors' => array_merge($setAside[$id]['errors'] ?? [], ["el tipo {$id} está en types y en retire a la vez"]), 'source' => ''];
            } elseif (!in_array($id, $retired, true)) {
                $retired[] = $id;
            }
        }

        $types = $factory;
        $toGoodVersion = function (int $id) use (&$types, &$retired, &$setAside, $snapshot, $factory): void {
            [$source, $good] = self::goodVersion($id, $snapshot, $factory);
            if ($good !== null) {
                $types[$id] = $good;
            } else {
                unset($types[$id]);
            }
            if ($source === 'snapshotRetired' && !in_array($id, $retired, true)) {
                $retired[] = $id;
            }
            $setAside[$id] = ['errors' => $setAside[$id]['errors'] ?? [], 'source' => $source];
        };
        foreach (array_keys($candidates) as $id) {
            if (isset($applied[$id])) {
                $types[$id] = $applied[$id]['type'];
            } else {
                $toGoodVersion($id);
            }
        }
        foreach ($retired as $id) {
            unset($types[$id]);
        }
        //Una retirada que no se pudo aplicar pudo ser la de cualquier tipo: los retirados de la versión buena que el archivo
        //no nombra siguen retirados, en vez de volver con su definición de fábrica.
        if ($lostRetirement && $snapshot !== null) {
            foreach ($snapshot['retired'] as $id) {
                if (!isset($candidates[$id]) && !in_array($id, $retired, true)) {
                    $setAside[$id] = ['errors' => ['una retirada de retire no se pudo aplicar y este tipo está retirado en la versión buena'], 'source' => ''];
                    $toGoodVersion($id);
                }
            }
        }
        //Una entrada sin id pudo ser la de cualquier tipo que el archivo ya no nombra: esos se quedan en su versión buena.
        if ($lostEntries && $snapshot !== null) {
            foreach (array_merge(array_keys($snapshot['types']), $snapshot['retired']) as $id) {
                if (isset($candidates[$id]) || in_array($id, $retired, true)) {
                    continue;
                }
                [, $good] = self::goodVersion($id, $snapshot, $factory);
                if (($types[$id] ?? null) !== $good) {
                    $setAside[$id] = ['errors' => ['el archivo ya no lo nombra y una entrada de types no se pudo atribuir a un tipo'], 'source' => ''];
                    $toGoodVersion($id);
                }
            }
        }

        //La etiqueta es el nombre del rol: no puede repetirse, tampoco con otra mayúscula ni contra las de fábrica. Se
        //apartan las entradas aplicadas cuya etiqueta no es la de su versión buena, y se vuelve a mirar.
        for ($round = 0; $round <= count($types); $round++) {
            $byLabel = [];
            foreach ($types as $code => $type) {
                if ($type['label'] !== null) {
                    $byLabel[mb_strtolower($type['label'])][] = $code;
                }
            }
            $repeated = array_filter($byLabel, fn(array $codes): bool => count($codes) > 1);
            if ($repeated === []) {
                break;
            }
            $changed = false;
            foreach ($repeated as $codes) {
                $error = 'la etiqueta «' . $types[$codes[0]]['label'] . '» se repite (tipos ' . implode(' y ', $codes) . '): es el nombre del rol';
                $errors[] = $error;
                foreach ($codes as $code) {
                    if (isset($applied[$code]) && (self::goodVersion($code, $snapshot, $factory)[1]['label'] ?? null) !== $types[$code]['label']) {
                        unset($applied[$code]);
                        $setAside[$code] = ['errors' => [$error], 'source' => ''];
                        $toGoodVersion($code);
                        $changed = true;
                    }
                }
            }
            if (!$changed) {
                //No se resuelve tipo a tipo (la versión buena de uno choca con lo nuevo que no se puede apartar).
                return self::whole($errors, $snapshot);
            }
        }

        $warnings = [];
        foreach ($applied as $candidate) {
            $warnings = array_merge($warnings, $candidate['warnings']);
        }
        //La mezcla puede invertir quién tiene autoridad sobre quién: se compara el orden que pide el archivo con el que rige.
        $inversions = [];
        foreach ($setAside as $kept => $aside) {
            $wanted = count($candidates[$kept] ?? []) === 1 && $candidates[$kept][0]['priorityValid'] ? $candidates[$kept][0]['type']['priority'] : null;
            if ($wanted === null || !isset($types[$kept])) {
                continue;
            }
            foreach ($applied as $code => $candidate) {
                if (isset($types[$code]) && ($wanted <=> $candidate['type']['priority']) !== ($types[$kept]['priority'] <=> $types[$code]['priority'])) {
                    $inversions[] = "el tipo {$kept} rige con su versión buena (prioridad {$types[$kept]['priority']}) y el tipo {$code} con la del archivo ({$types[$code]['priority']}): el archivo pide {$wanted} para el {$kept}, y el orden de autoridad entre los dos no es el que pide";
                }
            }
        }
        return [
            'types' => $types,
            'retired' => $retired,
            'errors' => $errors,
            'warnings' => $warnings,
            'setAside' => $setAside,
            'ignored' => $ignored,
            'whole' => null,
            'snapshotDate' => $snapshot['savedAt'] ?? null,
            'fileHash' => null,
            'notes' => [],
            'inversions' => $inversions,
        ];
    }

    /**
     * Valida una entrada de types y la aplica sobre su tipo de fábrica (o uno propio vacío).
     *
     * @param int $id
     * @param array<mixed> $entry
     * @param array<int,UserTypeDefinition> $factory
     * @return array{type:UserTypeDefinition,errors:string[],warnings:string[],priorityValid:bool}
     */
    private static function validateEntry(int $id, array $entry, array $factory): array
    {
        $errors = [];
        $warnings = [];
        $where = "el tipo {$id}";
        $type = $factory[$id] ?? self::customDefault();
        if ($id === UsersModel::TYPE_USER_SYSTEM) {
            return ['type' => $type, 'errors' => ["{$where} es el del usuario del sistema: está reservado"], 'warnings' => [], 'priorityValid' => false];
        }
        $isCore = array_key_exists($id, $factory);
        $isProtected = in_array($id, self::PROTECTED, true);
        foreach (array_keys($entry) as $key) {
            if (!in_array($key, $isProtected ? self::PROTECTED_TYPE_KEYS : self::TYPE_KEYS, true)) {
                $errors[] = $isProtected
                    ? "{$where} está protegido y solo admite " . implode(', ', array_slice(self::PROTECTED_TYPE_KEYS, 1)) . " («{$key}»)"
                    : "{$where}: clave desconocida «{$key}»";
            }
        }

        //El 50 sin etiqueta está apagado: declararlo es encenderlo, así que la necesita, como un tipo propio.
        $needsLabel = !$isCore || $type['label'] === null;
        if (array_key_exists('label', $entry) || $needsLabel) {
            $label = $entry['label'] ?? null;
            if (!is_string($label) || trim($label) === '') {
                $errors[] = "{$where}: label tiene que ser un texto no vacío";
            } elseif (is_numeric(trim($label))) {
                $errors[] = "{$where}: label no puede ser un número («{$label}»): es el nombre de su rol";
            } else {
                $type['label'] = trim($label);
            }
        }
        foreach (['translations', 'descriptionTranslations'] as $key) {
            if (!array_key_exists($key, $entry)) {
                continue;
            }
            $texts = $entry[$key];
            $valid = is_array($texts);
            $clean = [];
            foreach (is_array($texts) ? $texts : [] as $lang => $text) {
                $valid = $valid && is_string($lang) && $lang !== '' && is_string($text) && trim($text) !== '';
                if (is_string($lang) && is_string($text)) {
                    $clean[$lang] = $text;
                }
            }
            if ($valid) {
                $type[$key] = $clean;
            } else {
                $errors[] = "{$where}: {$key} tiene que ser idioma => texto, p. ej. ['en' => '…']";
            }
        }
        if (array_key_exists('description', $entry)) {
            if (is_string($entry['description']) && trim($entry['description']) !== '') {
                $type['description'] = trim($entry['description']);
            } else {
                $errors[] = "{$where}: description tiene que ser un texto no vacío";
            }
        }
        if (array_key_exists('creatable', $entry)) {
            if (is_bool($entry['creatable'])) {
                $type['creatable'] = $entry['creatable'];
            } else {
                $errors[] = "{$where}: creatable tiene que ser true o false";
            }
        }

        //Uno propio necesita su prioridad; uno de fábrica que se puede retirar la cambia si la declara (ADR 0090).
        $priorityValid = true;
        if (!$isProtected && (!$isCore || array_key_exists('priority', $entry))) {
            $priority = $entry['priority'] ?? null;
            $priorityValid = is_int($priority) && $priority < self::PRIORITY_LIMIT && (!$isCore || $priority < self::PRIORITY_WARNING);
            if (!is_int($priority)) {
                $errors[] = $isCore ? "{$where}: priority tiene que ser entera" : "{$where}: priority es obligatoria y entera";
            } elseif ($priority >= self::PRIORITY_LIMIT) {
                $errors[] = "{$where}: priority tiene que ser menor que " . self::PRIORITY_LIMIT . " (la de root), y es {$priority}";
            } elseif ($isCore && $priority >= self::PRIORITY_WARNING) {
                $errors[] = "{$where}: priority tiene que ser menor que " . self::PRIORITY_WARNING . " en un tipo de fábrica, y es {$priority}: quedaría al nivel de la administración general";
            } else {
                $type['priority'] = $priority;
                if ($priority >= self::PRIORITY_WARNING) {
                    $warnings[] = "{$where}: priority {$priority} lo pone al nivel de la administración general";
                }
            }
        }
        //Un protegido solo puede añadir: el perfil y rutas. Lo demás ya es un error de clave, arriba.
        $flags = $isProtected ? ['profile'] : ['organization', 'profile', 'externalLogin', 'authorityOverSameType', 'autoApproval'];
        foreach ($flags as $key) {
            if (array_key_exists($key, $entry)) {
                if (is_bool($entry[$key])) {
                    $type[$key] = $entry[$key];
                } else {
                    $errors[] = "{$where}: {$key} tiene que ser true o false";
                }
            }
        }
        if (!$isProtected && array_key_exists('permissions', $entry)) {
            if (is_string($entry['permissions']) && in_array($entry['permissions'], self::SEGMENTS, true)) {
                $type['permissions'] = $entry['permissions'];
            } else {
                $errors[] = "{$where}: permissions tiene que ser generals, administratives o superiors";
            }
        }
        if (array_key_exists('routes', $entry)) {
            $routes = $entry['routes'];
            $valid = is_array($routes) && array_is_list($routes);
            $names = [];
            foreach ($valid && is_array($routes) ? $routes : [] as $route) {
                $valid = $valid && is_string($route) && trim($route) !== '';
                if (is_string($route)) {
                    $names[] = $route;
                }
            }
            if ($valid) {
                $type['routes'] = $names;
            } else {
                $errors[] = "{$where}: routes tiene que ser una lista de nombres de ruta";
            }
        }
        return ['type' => $type, 'errors' => $errors, 'warnings' => $warnings, 'priorityValid' => $priorityValid];
    }

    /**
     * Si un tipo con etiqueta se queda sin rol en esta instalación: roles() lo salta y assignableCodes() no lo ofrece.
     *
     * @param int $code
     * @return bool
     */
    private static function withoutRole(int $code): bool
    {
        $withOrganizations = self::$organizationsForTesting
            ?? (defined('CRITICAL_CONSTANTS') && is_array(CRITICAL_CONSTANTS) && (bool) (CRITICAL_CONSTANTS['ORGANIZATIONS_MODULE'] ?? false));
        return $code === UsersModel::TYPE_USER_ADMIN_ORG && !$withOrganizations;
    }

    /**
     * Solo para las pruebas: el módulo de organizaciones encendido o apagado para withoutRole(); null, el real.
     * Devuelve el valor anterior, para reponerlo.
     *
     * @param bool|null $enabled
     * @return bool|null
     */
    public static function swapOrganizationsForTesting(?bool $enabled): ?bool
    {
        $previous = self::$organizationsForTesting;
        self::$organizationsForTesting = $enabled;
        return $previous;
    }

}
