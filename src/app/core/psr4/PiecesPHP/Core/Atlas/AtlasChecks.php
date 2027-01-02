<?php

/**
 * AtlasChecks.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * AtlasChecks - Lo que la comprobación 74 coteja del índice de símbolos y del grafo de llamadas (ADR 0091, R2a): el censo
 * contra el índice por archivo, el índice contra la reflexión de lo ya cargado, las constantes de R1 contra el índice y
 * los canarios fijados por símbolo; de R3-R5, las tablas, las opciones y los textos (las traducciones cargadas contra los
 * diccionarios, sus canarios y su trinquete); y de R6a, las vistas contra lo vivo, sus canarios y su trinquete. Solo lee;
 * no carga ninguna clase, salvo las de src/app que refleja el cotejo de las vistas (sin instanciarlas).
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class AtlasChecks
{
    /**
     * Las opciones de una columna que coteja mapperTables(), con el valor por omisión del ORM (EntityMapper).
     */
    const FIELD_OPTIONS_COMPARED = ['type' => 'text', 'null' => false, 'primary_key' => false, 'reference_table' => null, 'reference_field' => null, 'meta' => false];

    /**
     * Los canarios: cada uno fija un símbolo de un tipo de entidad distinto y lo que el índice tiene que decir de él.
     */
    const CANARY_CLASS = 'PiecesPHP\\UserSystem\\UserIdentity';
    const CANARY_TRAIT = 'PiecesPHP\\Core\\LcTimeNamesTrait';
    const CANARY_ENUM = 'PiecesPHP\\Core\\Database\\Export\\Enums\\DataStyle';
    const CANARY_FUNCTION = '\\get_config';
    const CANARY_STATIC = 'PiecesPHP\\UserSystem\\UserIdentity::resolveByIdentifier';
    const CANARY_INHERITED_FROM = 'PiecesPHP\\UserSystem\\Controllers\\UserSystemFeaturesController::__construct';
    const CANARY_INHERITED_TO = 'PiecesPHP\\Core\\BaseController::setInstanceViewDir';
    const CANARY_MCP_FROM = 'PiecesPHP\\Core\\Mcp\\DevServer::routeExplain';
    const CANARY_MCP_TO = 'PiecesPHP\\Core\\Atlas\\Atlas::routeExplain';

    /**
     * R5 y R6a: los canarios de las peticiones de texto en PHP, uno por precisión, por el símbolo que pide (una vista, por
     * su archivo); el de «por vista», pintada además por un sitio de `viaFile`; el de «anotada», si se resuelve, lo dice.
     */
    const CANARY_TEXT_REQUESTS = [
        TextIndex::EXACT => ['symbol' => '\\num_month_to_text', 'group' => 'calendar', 'key' => 'Enero'],
        TextIndex::WRAPPER => ['symbol' => 'PiecesPHP\\Core\\Cache\\CacheControllersManager::__construct', 'group' => 'cache_manager_messages', 'key' => "No existe la clase '%s'.", 'via' => 'PiecesPHP\\Core\\Cache\\CacheControllersManager::__'],
        TextIndex::ANNOTATED => ['symbol' => 'app/classes/PiecesPHP/Settings/Views/panel/pages/app_configurations/logos-favicons.php', 'group' => 'appConfig', 'key' => 'Preferiblemente con fondo transparente · Se guarda como PNG'],
        TextIndex::VIEW => ['symbol' => 'app/classes/PiecesPHP/UserSystem/Views/panel/pages/list-usuarios.php', 'group' => 'usersModule', 'key' => 'Activos', 'viaFile' => 'app/classes/PiecesPHP/UserSystem/Controllers/UsersController.php'],
        TextIndex::DYNAMIC_GROUP => ['symbol' => 'Terminal\\Tasks\\ScanMissingLangTask::main', 'group' => null, 'key' => null],
        TextIndex::DYNAMIC_KEY => ['symbol' => 'PiecesPHP\\Core\\Roles::getRolesIdentifiers', 'group' => 'usersModule', 'key' => null],
    ];

    /**
     * R5: los canarios de las peticiones del JS, uno por precisión que hay en el árbol, por archivo, grupo y clave.
     */
    const CANARY_JS_REQUESTS = [
        JsTexts::EXACT => ['file' => 'statics/core/js/configurations.js', 'group' => 'semantic_calendar', 'key' => 'days'],
        JsTexts::WRAPPER => ['file' => 'statics/core/js/helpers-lib/confirmAction.js', 'group' => 'confirmAction', 'key' => 'Confirmación'],
        JsTexts::KEY_DYNAMIC => ['file' => 'statics/core/own-plugins/RichEditorAdapterComponent.js', 'group' => 'filemanager-lang', 'key' => null],
        JsTexts::DYNAMIC => ['file' => 'statics/core/js/configurations.js', 'group' => null, 'key' => null],
    ];

    /**
     * R5: los canarios de los diccionarios, uno por fuente de PHP y uno por forma del JS: (idioma, grupo, clave) y el
     * archivo que lo da. Las fuentes de proyecto y dinámica se miran por su carpeta y su JSON (ver textCanaries()).
     */
    const CANARY_TEXT_ENTRIES = [
        Dictionaries::SOURCE_FRAMEWORK => ['lang' => 'en', 'group' => 'lang', 'key' => 'es', 'file' => 'app/lang/en.php'],
        Dictionaries::SOURCE_MODULE => ['lang' => 'en', 'group' => 'user-system-features-lang', 'key' => 'Contraseña de un solo uso', 'file' => 'app/classes/PiecesPHP/UserSystem/lang/en.php'],
    ];

    const CANARY_JS_ENTRIES = [
        JsTexts::FORM_STATIC => ['lang' => 'en', 'group' => 'lang', 'key' => 'es', 'file' => 'statics/core/js/translations/en.js'],
        JsTexts::FORM_LOOP => ['lang' => 'en', 'group' => 'cropper', 'key' => 'Agregar imagen', 'file' => 'statics/core/own-plugins/CropperAdapterComponent.js'],
        JsTexts::FORM_ASSIGN => ['lang' => 'en', 'group' => 'semantic_form', 'key' => 'prompt', 'file' => 'statics/core/js/configurations.js'],
    ];

    /**
     * R6a: los canarios de las vistas, fijados por quien pinta (un símbolo o, desde una vista, su archivo): la familia, el
     * archivo al que llega y, si se fija, la clase del receptor. Los de Publications no aplican en un clon que lo retire.
     */
    const CANARY_VIEW_SITES = [
        'controlador' => ['symbol' => 'Publications\\Controllers\\PublicationsController::listView', 'family' => ViewIndex::FAMILY_RENDER, 'resolved' => 'app/classes/Publications/Views/publications/list.php', 'receiverClass' => 'Publications\\Controllers\\PublicationsController', 'precision' => ViewIndex::EXACT, 'module' => 'app/classes/Publications'],
        'parcial' => ['file' => 'app/classes/Publications/Views/publications/list.php', 'family' => ViewIndex::FAMILY_UNDERSCORE, 'resolved' => 'app/view/panel/built-in/content/page-header.php', 'module' => 'app/classes/Publications'],
        'función' => ['symbol' => '\\imageUploaderForCropperAdminViews', 'family' => ViewIndex::FAMILY_UNDERSCORE, 'resolved' => 'app/view/panel/built-in/utilities/image-upload-card/workspace.php'],
        'view' => ['file' => 'app/classes/PiecesPHP/Components/Views/publications/components.php', 'family' => ViewIndex::FAMILY_VIEW, 'resolved' => 'app/classes/Publications/Views/publications/public/util/components.php', 'receiverClass' => 'Publications\\Controllers\\PublicationsPublicController', 'module' => 'app/classes/Publications'],
    ];

    /**
     * R6b: el trinquete de eventos y activos (solo bajan). Un escuchador resuelto solo por lo vivo cuenta hasta que los
     * tokens lo vean (ADR 0091, precisión 12); las llamadas por nombre o dinámicas a una API de eventos van aparte.
     */
    const EVENT_ASSET_RATCHET_KEYS = ['eventsUnresolved' => 'los sitios de evento sin resolver por los tokens (dinámicos y vivos)', 'eventsNotSeen' => 'las llamadas por nombre o dinámicas a la API de eventos (no vistas)', 'assetsUnresolved' => 'los activos sin resolver'];

    /**
     * R6a: las cifras del trinquete de las vistas (solo bajan) y cómo se nombran en sus mensajes.
     */
    const VIEW_RATCHET_KEYS = ['viewSitesUnresolved' => 'los sitios de vista sin resolver', 'viewsUnrendered' => 'las vistas que nadie pinta', 'textsAmbiguous' => 'las llamadas de texto ambiguas (por nombre, compartido con un envoltorio)'];

    /**
     * R6a: el langGroup que la vista del canario «controlador» recibe, por la constante de su controlador.
     */
    const CANARY_VIEW_LANG_GROUP = ['view' => 'app/classes/Publications/Views/publications/list.php', 'constant' => 'Publications\\Controllers\\PublicationsController::LANG_GROUP', 'module' => 'app/classes/Publications'];

    /**
     * El censo contra el índice, archivo a archivo y por grupo: lo que no cuadre se nombra.
     *
     * @param AtlasStore $store
     * @return array{census:array<string,int>,indexed:array<string,int>,mismatches:string[]}
     */
    public static function census(AtlasStore $store): array
    {
        $store->refresh();
        $census = array_fill_keys(array_keys(SymbolCensus::GROUPS), 0);
        $indexed = $census;
        $mismatches = [];
        foreach ($store->extracted() as $file => $extracted) {
            $code = (string) @file_get_contents($store->absolute($file));
            $counted = SymbolCensus::count($code);
            $found = SymbolCensus::fromSymbols($extracted['symbols']);
            foreach ($counted as $group => $value) {
                $census[$group] += $value;
                $indexed[$group] += $found[$group];
                if ($value !== $found[$group]) {
                    $mismatches[] = "{$file}: {$group}, censo {$value} e índice {$found[$group]}";
                }
            }
        }
        return ['census' => $census, 'indexed' => $indexed, 'mismatches' => $mismatches];
    }

    /**
     * El índice contra la reflexión de las clases, interfaces, traits y enums de src/app YA CARGADAS: sus métodos (nombre,
     * líneas, visibilidad, static) y sus constantes (nombre y visibilidad). No carga nada.
     *
     * @param CallGraph $graph
     * @param string $appRoot La carpeta src/app.
     * @return array{compared:int,indexedTypes:int,skippedAnonymous:int,mismatches:string[]}
     */
    public static function reflection(CallGraph $graph, string $appRoot): array
    {
        $appRoot = rtrim(str_replace('\\', '/', $appRoot), '/') . '/';
        $src = dirname($appRoot) . '/';
        $loaded = array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits());
        $compared = 0;
        $anonymous = 0;
        $mismatches = [];
        foreach ($loaded as $name) {
            $reflection = new \ReflectionClass($name);
            $file = $reflection->getFileName();
            if (!is_string($file)) {
                continue;
            }
            $file = str_replace('\\', '/', $file);
            if (!str_starts_with($file, $appRoot) || array_filter(AtlasStore::APP_EXCLUDED, fn(string $part): bool => str_contains($file, $part)) !== []) {
                continue;
            }
            if ($reflection->isAnonymous()) {
                $anonymous++;
                continue;
            }
            $id = $graph->typeId($name);
            $symbol = $id !== null ? $graph->symbol($id) : null;
            $relative = mb_substr($file, mb_strlen($src));
            if ($symbol === null) {
                $mismatches[] = "{$name} ({$relative}:{$reflection->getStartLine()}) está cargada y no está en el índice";
                continue;
            }
            $compared++;
            if ($symbol['file'] !== $relative || $symbol['line'] !== $reflection->getStartLine() || $symbol['endLine'] !== $reflection->getEndLine()) {
                $mismatches[] = "{$name}: el índice dice {$symbol['file']}:{$symbol['line']}-{$symbol['endLine']} y la reflexión {$relative}:{$reflection->getStartLine()}-{$reflection->getEndLine()}";
            }
            $fromReflection = [];
            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $reflection->getName() || $method->getFileName() !== $reflection->getFileName()) {
                    continue;
                }
                $visibility = $method->isPrivate() ? 'private' : ($method->isProtected() ? 'protected' : 'public');
                $fromReflection[] = strtolower($method->getName()) . " {$method->getStartLine()}-{$method->getEndLine()} {$visibility}" . ($method->isStatic() ? ' static' : '');
            }
            $constants = [];
            foreach ($reflection->getReflectionConstants() as $constant) {
                if ($constant->getDeclaringClass()->getName() !== $reflection->getName()) {
                    continue;
                }
                $visibility = $constant->isPrivate() ? 'private' : ($constant->isProtected() ? 'protected' : 'public');
                $constants[] = "{$constant->getName()} {$visibility}";
            }
            $fromIndex = [];
            $indexConstants = [];
            foreach ($graph->membersOf((string) $id) as $member) {
                $data = $graph->symbol($member) ?? [];
                $modifiers = (array) ($data['modifiers'] ?? []);
                $visibility = in_array('private', $modifiers, true) ? 'private' : (in_array('protected', $modifiers, true) ? 'protected' : 'public');
                if (($data['kind'] ?? '') === SymbolIndex::KIND_METHOD) {
                    $fromIndex[] = strtolower((string) $data['name']) . " {$data['line']}-{$data['endLine']} {$visibility}" . (in_array('static', $modifiers, true) ? ' static' : '');
                } elseif (in_array($data['kind'] ?? '', [SymbolIndex::KIND_CONSTANT, SymbolIndex::KIND_CASE], true)) {
                    $indexConstants[] = "{$data['name']} {$visibility}";
                }
            }
            sort($fromReflection);
            sort($fromIndex);
            sort($constants);
            sort($indexConstants);
            if ($fromReflection !== $fromIndex) {
                $mismatches[] = "{$name}, métodos: solo en la reflexión [" . implode(', ', array_diff($fromReflection, $fromIndex)) . '], solo en el índice [' . implode(', ', array_diff($fromIndex, $fromReflection)) . ']';
            }
            if ($constants !== $indexConstants) {
                $mismatches[] = "{$name}, constantes: solo en la reflexión [" . implode(', ', array_diff($constants, $indexConstants)) . '], solo en el índice [' . implode(', ', array_diff($indexConstants, $constants)) . ']';
            }
        }
        $types = count(array_filter($graph->symbols(), fn(array $symbol): bool => in_array($symbol['kind'] ?? '', [SymbolIndex::KIND_CLASS, SymbolIndex::KIND_INTERFACE, SymbolIndex::KIND_TRAIT, SymbolIndex::KIND_ENUM], true)));
        return ['compared' => $compared, 'indexedTypes' => $types, 'skippedAnonymous' => $anonymous, 'mismatches' => $mismatches];
    }

    /**
     * R3: la tabla y las columnas que el índice de tablas lee por tokens, frente a lo que la reflexión da de $table y
     * $fields por defecto (sin instanciar: el constructor de un mapper conecta). Por columna, las opciones que enseña R3
     * salvo el valor por defecto (puede ir oculto). Un mapper sin tabla, o un ActiveRecord (sin $fields), no se coteja.
     *
     * @param TableIndex $tables
     * @return array{compared:int,mappers:int,mismatches:string[]}
     */
    public static function mapperTables(TableIndex $tables): array
    {
        $compared = 0;
        $mismatches = [];
        $mappers = $tables->mappers();
        foreach ($mappers as $mapper => $data) {
            $table = $data['table'];
            $columns = $tables->columnsOfMapper($mapper);
            if ($table === null || ($data['kind'] ?? 'mapper') !== 'mapper' || $columns === null || !class_exists($mapper)) {
                continue;
            }
            $defaults = (new \ReflectionClass($mapper))->getDefaultProperties();
            $compared++;
            if (($defaults['table'] ?? null) !== $table) {
                $mismatches[] = "{$mapper}: el índice da la tabla {$table} y la reflexión " . var_export($defaults['table'] ?? null, true);
                continue;
            }
            $fromReflection = is_array($defaults['fields'] ?? null) ? array_map('strval', array_keys($defaults['fields'])) : [];
            $fromIndex = array_map('strval', array_keys($columns));
            sort($fromReflection);
            sort($fromIndex);
            if ($fromReflection !== $fromIndex) {
                $mismatches[] = "{$mapper}, columnas: solo en la reflexión [" . implode(', ', array_diff($fromReflection, $fromIndex)) . '], solo en el índice [' . implode(', ', array_diff($fromIndex, $fromReflection)) . ']';
                continue;
            }
            foreach ((array) $defaults['fields'] as $column => $definition) {
                $definition = is_array($definition) ? $definition : [];
                foreach (self::FIELD_OPTIONS_COMPARED as $option => $ormDefault) {
                    $fromReflection = $definition[$option] ?? $ormDefault;
                    $fromIndex = $columns[$column][$option] ?? $ormDefault;
                    if (is_string($fromReflection) && is_string($fromIndex) ? strtolower($fromReflection) !== strtolower($fromIndex) : $fromReflection !== $fromIndex) {
                        $mismatches[] = "{$mapper}::{$column}, {$option}: el índice da " . var_export($fromIndex, true) . ' y la reflexión ' . var_export($fromReflection, true);
                    }
                }
            }
        }
        return ['compared' => $compared, 'mappers' => count($mappers), 'mismatches' => $mismatches];
    }

    /**
     * 74, R4: las opciones que el índice ve declaradas frente al catálogo vivo (ConfigOptions::all()). Falla una que el
     * índice declara y el catálogo no, o con otro dueño u otra forma; las del catálogo que el índice no localiza (nombre
     * calculado) solo se aceptan si el índice dice que hay declaraciones sin ver. Pura: recibe el catálogo.
     *
     * @param ConfigIndex $index
     * @param array<string,array{owner:string,shape:string|null}> $live
     * @return array{compared:int,mismatches:string[],notLocated:string[],undeclaredReads:string[],orphanReads:string[]}
     *               undeclaredReads: leídas y sin declarar; orphanReads, de esas, las que nadie escribe ni tienen valor de fábrica.
     */
    public static function configOptions(ConfigIndex $index, array $live): array
    {
        $compared = 0;
        $mismatches = [];
        $located = [];
        $undeclaredReads = [];
        $orphanReads = [];
        foreach ($index->options() as $name => $option) {
            $declared = $option['declared'] ?? null;
            if (!is_array($declared)) {
                if (!isset($live[$name]) && ($option['reads'] ?? []) !== []) {
                    $undeclaredReads[] = (string) $name;
                    if (($option['writes'] ?? []) === [] && ($option['defaults'] ?? []) === []) {
                        $orphanReads[] = (string) $name;
                    }
                }
                continue;
            }
            $compared++;
            $located[$name] = true;
            $where = $declared['file'] . ':' . $declared['line'];
            if (!isset($live[$name])) {
                $mismatches[] = "«{$name}» ({$where}): el índice la ve declarada y ConfigOptions::all() no la tiene";
            } elseif ($live[$name]['owner'] !== $declared['owner'] || $live[$name]['shape'] !== $declared['shape']) {
                $mismatches[] = "«{$name}» ({$where}): el índice dice {$declared['owner']} / " . var_export($declared['shape'], true) . " y ConfigOptions::all() {$live[$name]['owner']} / " . var_export($live[$name]['shape'], true);
            }
        }
        $notLocated = array_values(array_map('strval', array_keys(array_diff_key($live, $located))));
        $unseenDeclares = array_filter($index->unseen(), fn(array $item): bool => ($item['what'] ?? '') === 'declare');
        if ($notLocated !== [] && $unseenDeclares === []) {
            $mismatches[] = count($notLocated) . ' opción(es) de ConfigOptions::all() sin declaración en el índice y sin ninguna declaración sin ver que las explique: ' . implode(', ', $notLocated);
        }
        sort($undeclaredReads);
        sort($orphanReads);
        return ['compared' => $compared, 'mismatches' => $mismatches, 'notLocated' => $notLocated, 'undeclaredReads' => $undeclaredReads, 'orphanReads' => $orphanReads];
    }

    /**
     * 74, R5: las traducciones cargadas (`pcsphp_system_translations`) frente a las que el índice de diccionarios da por
     * ganadoras, por (idioma, grupo, clave) y valor. Falla un valor distinto, una del índice que no está cargada y una
     * cargada que no viene de ningún archivo del índice, salvo las de $explained (las de los tipos de usuario, que no se
     * indexan) y las de un inyector en petición (no se cargan al arrancar: se cuentan aparte). Pura: recibe lo cargado.
     *
     * @param array<string,mixed> $dictionaries Lo de Dictionaries::build().
     * @param array<mixed> $live idioma => grupo => clave => texto.
     * @param array<string,bool> $explained "idioma\0grupo\0clave" => true, lo cargado que viene de una fuente sin índice.
     * @return array{compared:int,equal:int,live:int,explained:int,skippedRequest:int,failures:string[]}
     */
    public static function texts(array $dictionaries, array $live, array $explained = []): array
    {
        $compare = Dictionaries::compareLive($dictionaries, $live);
        $failures = [];
        $different = $compare['compared'] - $compare['equal'] - $compare['missingLiveCount'];
        if ($different > 0) {
            $failures[] = "{$different} texto(s) cargados con otro valor que el que da el índice: " . implode('; ', array_map(fn(array $item): string => "{$item['lang']} › {$item['group']} › {$item['key']} ({$item['at']})", array_slice($compare['different'], 0, 5)));
        }
        if ($compare['missingLiveCount'] > 0) {
            $failures[] = "{$compare['missingLiveCount']} texto(s) del índice que no están cargados: " . implode('; ', array_map(fn(array $item): string => "{$item['lang']} › {$item['group']} › {$item['key']} ({$item['at']})", array_slice($compare['missingLive'], 0, 5)));
        }
        $expected = [];
        foreach (Dictionaries::winners($dictionaries) as $lang => $groups) {
            foreach ($groups as $group => $keys) {
                foreach (array_keys($keys) as $key) {
                    $expected[$lang . "\0" . $group . "\0" . $key] = true;
                }
            }
        }
        $total = 0;
        $byExplained = 0;
        $unknown = [];
        foreach ($live as $lang => $groups) {
            foreach (is_array($groups) ? $groups : [] as $group => $keys) {
                foreach (is_array($keys) ? $keys : [] as $key => $value) {
                    $total++;
                    $id = $lang . "\0" . $group . "\0" . $key;
                    if (isset($expected[$id])) {
                        continue;
                    }
                    if (isset($explained[$id])) {
                        $byExplained++;
                        continue;
                    }
                    $unknown[] = "{$lang} › {$group} › {$key}";
                }
            }
        }
        if ($unknown !== []) {
            $failures[] = count($unknown) . ' texto(s) cargados que no salen de ningún archivo del índice (¿pendientes en la base sin volcar a current-translations.json, que no se lee, o una fuente que el atlas no conoce?): ' . implode('; ', array_slice($unknown, 0, 5));
        }
        return ['compared' => $compare['compared'], 'equal' => $compare['equal'], 'live' => $total, 'explained' => $byExplained, 'skippedRequest' => $compare['skippedRequest'], 'failures' => $failures];
    }

    /**
     * 74, R5: los canarios de los textos. Los de PHP siempre; los del JS, si el escáner aplica; los de las fuentes de
     * proyecto y dinámica, si su carpeta o su JSON traen textos (en un clon pueden no traer: entonces no aplican).
     *
     * @param array<string,mixed> $requests Lo de TextIndex::build().
     * @param array<string,mixed> $dictionaries Lo de Dictionaries::build().
     * @param array<string,mixed> $js Lo de JsTexts::scan().
     * @param string $src La carpeta src/.
     * @return array{failures:string[],notApplicable:string[]}
     */
    public static function textCanaries(array $requests, array $dictionaries, array $js, string $src): array
    {
        $failures = [];
        $notApplicable = [];
        foreach (self::CANARY_TEXT_REQUESTS as $precision => $canary) {
            $found = array_filter((array) $requests['requests'], fn(array $request): bool => $request['symbol'] === $canary['symbol'] && $request['precision'] === $precision && $request['group'] === $canary['group'] && $request['key'] === $canary['key'] && (isset($canary['viaFile']) ? array_filter(is_array($request['via'] ?? null) ? $request['via'] : [], fn(mixed $via): bool => is_array($via) && str_starts_with((string) ($via['site'] ?? ''), $canary['viaFile'] . ':')) !== [] : ($request['via'] ?? null) === ($canary['via'] ?? null)));
            if ($found === []) {
                $resolvedNow = $precision === TextIndex::ANNOTATED ? array_filter((array) $requests['requests'], fn(array $request): bool => $request['symbol'] === $canary['symbol'] && $request['key'] === $canary['key'] && $request['precision'] !== TextIndex::ANNOTATED && in_array($request['precision'], TextIndex::RESOLVED, true)) : [];
                $failures[] = $resolvedNow !== []
                    ? "canario de texto «{$precision}»: " . $canary['symbol'] . ' › ' . var_export($canary['key'], true) . ' sale «' . (string) array_values($resolvedNow)[0]['precision'] . '»: el índice ya la resuelve: retira la marca y elige otra petición dinámica'
                    : "canario de texto «{$precision}»: " . $canary['symbol'] . ' tendría que pedir ' . var_export($canary['group'], true) . ' › ' . var_export($canary['key'], true) . ' con esa precisión, y el índice no lo da';
            }
        }
        $winners = Dictionaries::winners($dictionaries);
        $allowed = array_map('strval', (array) ($dictionaries['langs']['allowed'] ?? []));
        foreach (self::CANARY_TEXT_ENTRIES as $source => $canary) {
            if (self::langIsOff($canary['lang'], $allowed)) {
                $notApplicable[] = "canario de diccionario «{$source}»: NO APLICA, la instalación no ofrece el idioma «{$canary['lang']}» (allowed_langs)";
                continue;
            }
            $entry = $winners[$canary['lang']][$canary['group']][$canary['key']] ?? null;
            if ($entry === null || $entry['source'] !== $source || $entry['file'] !== $canary['file']) {
                $failures[] = "canario de diccionario «{$source}»: {$canary['lang']} › {$canary['group']} › {$canary['key']} tendría que ganar desde {$canary['file']}, y el índice da " . ($entry === null ? 'nada' : "{$entry['source']} en {$entry['file']}");
            }
        }
        $bySource = (array) ($dictionaries['coverage']['bySource'] ?? []);
        $root = rtrim(str_replace('\\', '/', $src), '/');
        $projectFiles = [];
        foreach ((array) ($dictionaries['langs']['allowed'] ?? []) as $lang) {
            foreach (glob($root . '/' . Dictionaries::PROJECT_DIR . '/' . $lang . '/*.php') ?: [] as $file) {
                if (is_file($file) && str_contains((string) @file_get_contents($file), '=>')) {
                    $projectFiles[] = $file;
                }
            }
        }
        if ($projectFiles === []) {
            $notApplicable[] = 'canario de diccionario «proyecto»: NO APLICA, ' . Dictionaries::PROJECT_DIR . ' no trae ningún <idioma>/<grupo>.php con textos';
        } elseif ((int) ($bySource[Dictionaries::SOURCE_PROJECT] ?? 0) === 0) {
            $failures[] = 'canario de diccionario «proyecto»: ' . count($projectFiles) . ' archivo(s) de ' . Dictionaries::PROJECT_DIR . ' con textos y el índice no da ninguna entrada de proyecto';
        }
        $dynamic = json_decode((string) @file_get_contents($root . '/' . Dictionaries::DYNAMIC_FILE), true);
        $dynamicTexts = 0;
        foreach (is_array($dynamic) && is_array($dynamic['data'] ?? null) ? $dynamic['data'] : [] as $groups) {
            foreach (is_array($groups) ? $groups : [] as $keys) {
                $dynamicTexts += is_array($keys) ? count($keys) : 0;
            }
        }
        if ($dynamicTexts === 0) {
            $notApplicable[] = 'canario de diccionario «dinamica»: NO APLICA, ' . Dictionaries::DYNAMIC_FILE . ' no trae textos';
        } elseif ((int) ($bySource[Dictionaries::SOURCE_DYNAMIC] ?? 0) === 0) {
            $failures[] = "canario de diccionario «dinamica»: " . Dictionaries::DYNAMIC_FILE . " trae {$dynamicTexts} texto(s) y el índice no da ninguna entrada dinámica";
        }
        if (($js['status'] ?? null) !== JsTexts::STATUS_APPLIES) {
            $notApplicable[] = 'canarios del JS: NO APLICA, el escáner da «' . (string) ($js['status'] ?? '') . '»: ' . (string) ($js['reason'] ?? '');
            return ['failures' => $failures, 'notApplicable' => $notApplicable];
        }
        foreach (self::CANARY_JS_REQUESTS as $precision => $canary) {
            $found = array_filter((array) $js['requests'], fn(array $request): bool => $request['file'] === $canary['file'] && $request['precision'] === $precision && $request['group'] === $canary['group'] && $request['key'] === $canary['key']);
            if ($found === []) {
                $failures[] = "canario de texto del JS «{$precision}»: {$canary['file']} tendría que pedir " . var_export($canary['group'], true) . ' › ' . var_export($canary['key'], true) . ' con esa precisión, y el escáner no lo da';
            }
        }
        foreach (self::CANARY_JS_ENTRIES as $form => $canary) {
            $found = array_filter((array) $js['entries'], fn(array $entry): bool => $entry['file'] === $canary['file'] && $entry['form'] === $form && $entry['lang'] === $canary['lang'] && $entry['group'] === $canary['group'] && $entry['key'] === $canary['key']);
            if ($found === []) {
                $failures[] = "canario de diccionario del JS «{$form}»: {$canary['file']} tendría que registrar {$canary['lang']} › {$canary['group']} › {$canary['key']}, y el escáner no lo da";
            }
        }
        return ['failures' => $failures, 'notApplicable' => $notApplicable];
    }

    /**
     * Si la instalación no ofrece ese idioma. Sin la lista de idiomas, no: el canario se busca y cae.
     *
     * @param string $lang
     * @param string[] $allowed
     * @return bool
     */
    private static function langIsOff(string $lang, array $allowed): bool
    {
        return $allowed !== [] && !in_array($lang, $allowed, true);
    }

    /**
     * R5: las cifras del trinquete de los textos de PHP (el JS no entra: en un clon sin node no aplica). Resueltas: las de
     * TextIndex::RESOLVED (exacta, envoltorio, anotada y, desde R6a, por vista); sin resolver ni anotar, el resto del
     * universo (grupo dinámico, clave dinámica y no visto).
     *
     * @param array<string,mixed> $requests Lo de TextIndex::build().
     * @return array{universe:int,resolved:int,textsDynamicUnannotated:int,textsUnresolvedGroup:int,textsResolvedPercent:float}
     */
    public static function textCoverage(array $requests): array
    {
        $coverage = (array) ($requests['coverage'] ?? []);
        $universe = (int) ($requests['universe'] ?? 0);
        $resolved = array_sum(array_map(fn(string $precision): int => (int) ($coverage[$precision] ?? 0), TextIndex::RESOLVED));
        return [
            'universe' => $universe,
            'resolved' => $resolved,
            'textsDynamicUnannotated' => $universe - $resolved,
            'textsUnresolvedGroup' => (int) ($coverage[TextIndex::DYNAMIC_GROUP] ?? 0),
            'textsResolvedPercent' => $universe > 0 ? floor(10000 * $resolved / $universe) / 100 : 0.0,
        ];
    }

    /**
     * R5: el trinquete de textCoverage() contra la línea base decodificada: los fallos (sube alguna de las dos cuentas, o
     * falta la cifra); $notice dice si mejora (se guarda en el commit que lo mejora). El porcentaje se informa y no falla.
     *
     * @param array{textsDynamicUnannotated:int,textsUnresolvedGroup:int,textsResolvedPercent:float} $coverage
     * @param mixed $baseline
     * @param string $baselinePath
     * @param string|null $notice
     * @return string[]
     */
    public static function textRatchet(array $coverage, mixed $baseline, string $baselinePath, ?string &$notice = null): array
    {
        $dynamic = is_array($baseline) && is_int($baseline['textsDynamicUnannotated'] ?? null) ? $baseline['textsDynamicUnannotated'] : null;
        $group = is_array($baseline) && is_int($baseline['textsUnresolvedGroup'] ?? null) ? $baseline['textsUnresolvedGroup'] : null;
        $percent = is_array($baseline) && is_numeric($baseline['textsResolvedPercent'] ?? null) ? (float) $baseline['textsResolvedPercent'] : null;
        if ($dynamic === null || $group === null || $percent === null) {
            return ["{$baselinePath} no tiene «textsDynamicUnannotated», «textsUnresolvedGroup» o «textsResolvedPercent»: sin línea base no hay trinquete de los textos (bin/censo-atlas --guardar)"];
        }
        $failures = [];
        if ($coverage['textsDynamicUnannotated'] > $dynamic) {
            $failures[] = "las peticiones de texto sin resolver ni anotar suben de {$dynamic} a {$coverage['textsDynamicUnannotated']}: da el grupo con una constante o anótala con su marca de texto";
        }
        if ($coverage['textsUnresolvedGroup'] > $group) {
            $failures[] = "las peticiones de texto con grupo dinámico suben de {$group} a {$coverage['textsUnresolvedGroup']}";
        }
        //El porcentaje no falla al bajar: quitar peticiones resueltas lo baja sin empeorar nada.
        if ($failures === [] && ($coverage['textsDynamicUnannotated'] < $dynamic || $coverage['textsUnresolvedGroup'] < $group || $coverage['textsResolvedPercent'] > $percent)) {
            $notice = "los textos mejoran (sin resolver {$coverage['textsDynamicUnannotated']}, línea base {$dynamic}; grupo dinámico {$coverage['textsUnresolvedGroup']}, línea base {$group}; resueltas {$coverage['textsResolvedPercent']} %, línea base {$percent} %): bin/censo-atlas --guardar en el commit que lo mejora.";
        }
        return $failures;
    }

    /**
     * 74, R6a: las vistas contra lo vivo (la carpeta global, quién declara cada cargador, las constantes de los prefijos y
     * que todo sitio resuelto llegue a un archivo), sus canarios y, en el repositorio, su trinquete. Recibe las vistas y la
     * carpeta viva; solo refleja clases de src/app, sin instanciar.
     *
     * @param array<string,mixed> $views Lo de ViewIndex::build().
     * @param array<string,mixed> $requests Lo de TextIndex::build() (de él, `ambiguous`).
     * @param string $liveDir La de BaseController::getViewDir().
     * @param string $src La carpeta src/.
     * @param bool $ratchet Si se aplica el trinquete (en el repositorio; en un clon, no).
     * @param mixed $baseline La línea base decodificada.
     * @param string $baselinePath Para los mensajes.
     * @param string|null $notice Si el trinquete mejora, qué guardar.
     * @return array{failures:string[],info:string[]}
     */
    public static function viewChecks(array $views, array $requests, string $liveDir, string $src, bool $ratchet, mixed $baseline, string $baselinePath, ?string &$notice = null): array
    {
        $failures = self::viewDir($views, $liveDir, $src);
        $declarers = self::viewDeclarers($views, $src);
        $prefixes = self::viewPrefixConstants($views, $src);
        $canaries = self::viewCanaries($views, $src);
        array_push($failures, ...$declarers['mismatches'], ...$prefixes['mismatches'], ...self::viewTargets($views, $src), ...$canaries['failures']);
        if ($declarers['compared'] === 0) {
            $failures[] = 'ninguna clase de un sitio de vista se cotejó con la reflexión: el cotejo de los cargadores no miró nada';
        }
        $prefixed = array_filter((array) ($views['sites'] ?? []), fn(array $site): bool => ($site['via'] ?? []) !== [] && ($site['prefix']['value'] ?? '') !== '');
        if ($prefixed !== [] && $prefixes['compared'] === 0) {
            $failures[] = count($prefixed) . ' sitio(s) con prefijo y ninguna constante de prefijo cotejada con la reflexión: el cotejo no miró nada';
        }
        $coverage = self::viewCoverage($views, $requests);
        $families = (array) ($views['coverage']['families'] ?? []);
        $info = [
            "74 vistas: {$coverage['viewSites']} sitios (" . implode(' · ', array_map(fn(int|string $family, mixed $count): string => $family . ' ' . (int) ($count['resolved'] ?? 0) . ' de ' . (int) ($count['total'] ?? 0), array_keys($families), $families)) . "); {$coverage['viewSitesUnresolved']} sin resolver; " . ($coverage['viewsUniverse'] - $coverage['viewsUnrendered']) . " de {$coverage['viewsUniverse']} vistas pintadas.",
            "74 vistas contra lo vivo: la carpeta global (" . (string) ($views['globalDir']['value'] ?? '?') . "); {$declarers['compared']} cargadores por reflexión ({$declarers['skipped']} fuera de src/app o sin cargar); {$prefixes['compared']} constantes de prefijo ({$prefixes['skipped']} sin clase que reflejar).",
            "74 vistas, variables sin atar (INFO, sin trinquete): {$coverage['unboundVariables']} en {$coverage['unboundViews']} vistas pintadas; {$coverage['textsAmbiguous']} llamadas de texto ambiguas.",
            ...array_map(fn(string $item): string => '74 ' . $item, $canaries['notApplicable']),
        ];
        if ($ratchet) {
            array_push($failures, ...self::viewRatchet($coverage, $baseline, $baselinePath, $notice));
            $info[] = "74 trinquete de vistas: {$coverage['viewSitesUnresolved']} sitios sin resolver, {$coverage['viewsUnrendered']} vistas sin pintar, {$coverage['textsAmbiguous']} textos ambiguos; falla solo si empeora (si mejora, lo dice bin/censo-atlas --trinquete).";
        }
        return ['failures' => $failures, 'info' => $info];
    }

    /**
     * 74, R6a: la carpeta global de vistas que lee el índice (bootstrap.php) es la que tiene BaseController en vivo.
     *
     * @param array<string,mixed> $views Lo de ViewIndex::build().
     * @param string $liveDir La de BaseController::getViewDir().
     * @param string $src La carpeta src/.
     * @return string[]
     */
    public static function viewDir(array $views, string $liveDir, string $src): array
    {
        $root = rtrim(str_replace('\\', '/', $src), '/');
        $indexed = $views['globalDir']['value'] ?? null;
        if (!is_string($indexed) || $indexed === '') {
            return ['el índice de vistas no lee la carpeta global (' . ViewIndex::BOOTSTRAP_FILE . '): sin ella no se resuelve ningún render() sin carpeta propia'];
        }
        $fromIndex = realpath($root . '/' . trim($indexed, '/'));
        $live = realpath($liveDir);
        $fromIndex = $fromIndex !== false ? $fromIndex : $root . '/' . trim($indexed, '/');
        $live = $live !== false ? $live : rtrim(str_replace('\\', '/', $liveDir), '/');
        if (rtrim($fromIndex, '/') !== rtrim($live, '/')) {
            return ["la carpeta global de vistas del índice ({$indexed}, " . (string) ($views['globalDir']['at'] ?? '?') . ') no es la de BaseController::getViewDir() en vivo (' . mb_substr($live, mb_strlen($root) + 1) . ')'];
        }
        return [];
    }

    /**
     * 74, R6a: para cada clase de un sitio, la clase que DECLARA su cargador según la reflexión (sin instanciar; solo
     * clases de src/app) es la que cree el índice: BaseController en una llamada directa a render() o _render(); y, en
     * una que pasa por una plantilla, la dueña de la plantilla, también para el receptor si hereda de ella.
     *
     * @param array<string,mixed> $views Lo de ViewIndex::build().
     * @param string $src La carpeta src/.
     * @return array{compared:int,skipped:int,mismatches:string[]}
     */
    public static function viewDeclarers(array $views, string $src): array
    {
        //"clase::método" => [la clase que lo declara según el índice, el sitio, si solo se coteja cuando hereda de ella]
        $expected = [];
        foreach ((array) ($views['sites'] ?? []) as $site) {
            $class = is_string($site['receiverClass'] ?? null) ? ltrim($site['receiverClass'], '\\') : '';
            $via = is_array($site['via'] ?? null) ? array_values($site['via']) : [];
            $id = (string) ($site['id'] ?? '?');
            if ($via === []) {
                if ($class !== '' && in_array($site['family'] ?? null, [ViewIndex::FAMILY_RENDER, ViewIndex::FAMILY_UNDERSCORE], true)) {
                    $expected[strtolower($class . '::' . $site['family'])] ??= [$class, (string) $site['family'], ViewIndex::BASE_CONTROLLER, $id, false];
                }
                continue;
            }
            $template = explode('::', ltrim((string) $via[0], '\\'), 2);
            if (count($template) !== 2) {
                continue;
            }
            [$owner, $method] = $template;
            $expected[strtolower($owner . '::' . $method)] ??= [$owner, $method, $owner, $id, false];
            if ($class !== '' && strcasecmp($class, $owner) !== 0) {
                $expected[strtolower($class . '::' . $method . '<' . $owner)] ??= [$class, $method, $owner, $id, true];
            }
        }
        $compared = 0;
        $skipped = 0;
        $mismatches = [];
        foreach ($expected as [$class, $method, $declarer, $id, $onlyIfSubclass]) {
            $reflection = self::appClass($class, $src);
            if ($reflection === null) {
                $skipped++;
                continue;
            }
            if ($onlyIfSubclass && !$reflection->isSubclassOf($declarer)) {
                continue;
            }
            $compared++;
            if (!$reflection->hasMethod($method)) {
                $mismatches[] = "{$class}::{$method}: el índice la cree declarada en {$declarer} ({$id}) y la clase no tiene ese método";
                continue;
            }
            $live = $reflection->getMethod($method)->getDeclaringClass()->getName();
            if (strcasecmp($live, $declarer) !== 0) {
                $mismatches[] = "{$class}::{$method}: el índice la cree declarada en {$declarer} ({$id}) y la reflexión dice {$live}";
            }
        }
        return ['compared' => $compared, 'skipped' => $skipped, 'mismatches' => $mismatches];
    }

    /**
     * 74, R6a: cada constante del cargador interno de una plantilla con prefijo (`self::BASE_VIEW_DIR . '/' . …`), leída
     * en vivo con la reflexión, está en el prefijo que el índice resolvió. Una constante con nombre de secreto ni se evalúa
     * (cuenta como no cotejada); un valor o un prefijo con forma de credencial no se enseña.
     *
     * @param array<string,mixed> $views Lo de ViewIndex::build().
     * @param string $src La carpeta src/.
     * @return array{compared:int,skipped:int,mismatches:string[]}
     */
    public static function viewPrefixConstants(array $views, string $src): array
    {
        $root = rtrim(str_replace('\\', '/', $src), '/');
        //"archivo:línea" del cargador interno => dueño de la plantilla => prefijo => sitio
        $byAt = [];
        foreach ((array) ($views['sites'] ?? []) as $site) {
            $via = is_array($site['via'] ?? null) ? array_values($site['via']) : [];
            $at = $site['prefix']['at'] ?? null;
            $prefix = $site['prefix']['value'] ?? null;
            if ($via === [] || !is_string($at) || !is_string($prefix) || $prefix === '') {
                continue;
            }
            $owner = ltrim(explode('::', (string) end($via))[0], '\\');
            $byAt[$at][$owner][$prefix] ??= (string) ($site['id'] ?? '?');
        }
        $compared = 0;
        $skipped = 0;
        $mismatches = [];
        foreach ($byAt as $at => $owners) {
            $cut = strrpos($at, ':');
            $file = $cut !== false ? substr($at, 0, $cut) : $at;
            $line = $cut !== false ? (int) substr($at, $cut + 1) : 0;
            $constants = self::constantsAtLine((string) @file_get_contents($root . '/' . $file), $line);
            foreach ($owners as $owner => $prefixes) {
                $ownerReflection = self::appClass((string) $owner, $src);
                if ($ownerReflection === null) {
                    $skipped++;
                    continue;
                }
                foreach ($constants as [$written, $name]) {
                    $class = match (strtolower($written)) {
                        'self', 'static' => $ownerReflection,
                        'parent' => ($ownerReflection->getParentClass() ?: null),
                        default => str_starts_with($written, '\\') ? self::appClass($written, $src) : (self::appClass($ownerReflection->getNamespaceName() . '\\' . $written, $src) ?? self::appClass($written, $src)),
                    };
                    //Una constante con nombre de secreto ni se evalúa: no se coteja.
                    if ($class === null || !$class->hasConstant($name) || AtlasSecrets::constantName($name)) {
                        $skipped++;
                        continue;
                    }
                    $value = (new \ReflectionClassConstant($class->getName(), $name))->getValue();
                    $compared++;
                    foreach ($prefixes as $prefix => $id) {
                        $inPrefix = is_string($value) && (trim($value, '/') === '' || str_contains('/' . trim((string) $prefix, '/') . '/', '/' . trim($value, '/') . '/'));
                        if (!$inPrefix) {
                            $mismatches[] = "{$at}: el índice da el prefijo " . (AtlasSecrets::credentialLike((string) $prefix) ? '«…»' : var_export((string) $prefix, true)) . " ({$id}) y {$class->getName()}::{$name} vale en vivo " . (AtlasSecrets::credentialLike($value) ? '«…»' : var_export($value, true));
                        }
                    }
                }
            }
        }
        return ['compared' => $compared, 'skipped' => $skipped, 'mismatches' => $mismatches];
    }

    /**
     * 74, R6a: todo sitio que el índice resuelve llega a un archivo que existe.
     *
     * @param array<string,mixed> $views Lo de ViewIndex::build().
     * @param string $src La carpeta src/.
     * @return string[]
     */
    public static function viewTargets(array $views, string $src): array
    {
        $root = rtrim(str_replace('\\', '/', $src), '/');
        $missing = [];
        foreach ((array) ($views['sites'] ?? []) as $site) {
            $resolved = $site['resolved'] ?? null;
            if (is_string($resolved) && !is_file($root . '/' . $resolved)) {
                $missing[] = "{$site['file']}:{$site['line']} → {$resolved}";
            }
        }
        return $missing === [] ? [] : [count($missing) . ' sitio(s) de vista resueltos a un archivo que no existe: ' . implode('; ', array_slice($missing, 0, 5))];
    }

    /**
     * 74, R6a: los canarios de las vistas (CANARY_VIEW_SITES y CANARY_VIEW_LANG_GROUP), y la familia tabla: el árbol no
     * tiene ningún sitio de ella hoy (NO APLICA, lo cubre la suite con su corpus); si los tiene, todos llegan a un archivo.
     *
     * @param array<string,mixed> $views Lo de ViewIndex::build().
     * @param string $src La carpeta src/.
     * @return array{failures:string[],notApplicable:string[]}
     */
    public static function viewCanaries(array $views, string $src): array
    {
        $root = rtrim(str_replace('\\', '/', $src), '/');
        $sites = (array) ($views['sites'] ?? []);
        $failures = [];
        $notApplicable = [];
        foreach (self::CANARY_VIEW_SITES as $name => $canary) {
            if (isset($canary['module']) && !is_dir($root . '/' . $canary['module'])) {
                $notApplicable[] = "canario de vista «{$name}»: NO APLICA, {$canary['module']} no está en el árbol";
                continue;
            }
            $found = array_filter($sites, fn(array $site): bool => (isset($canary['symbol']) ? ($site['symbol'] ?? null) === $canary['symbol'] : ($site['file'] ?? null) === ($canary['file'] ?? null)) && ($site['family'] ?? null) === $canary['family'] && ($site['resolved'] ?? null) === $canary['resolved'] && ($site['exists'] ?? false) === true && (!isset($canary['receiverClass']) || ($site['receiverClass'] ?? null) === $canary['receiverClass']) && (!isset($canary['precision']) || ($site['precision'] ?? null) === $canary['precision']));
            if ($found === []) {
                $failures[] = "canario de vista «{$name}»: " . ($canary['symbol'] ?? $canary['file'] ?? '?') . " tendría que pintar con {$canary['family']} {$canary['resolved']}" . (isset($canary['receiverClass']) ? " sobre {$canary['receiverClass']}" : '') . ', y el índice no lo da';
            }
        }
        $langGroup = self::CANARY_VIEW_LANG_GROUP;
        if (!is_dir($root . '/' . $langGroup['module'])) {
            $notApplicable[] = "canario del langGroup de una vista: NO APLICA, {$langGroup['module']} no está en el árbol";
        } else {
            [$class, $constant] = explode('::', $langGroup['constant'], 2);
            $reflection = self::appClass($class, $src);
            $live = $reflection !== null && $reflection->hasConstant($constant) ? $reflection->getConstant($constant) : null;
            $entries = (array) ($views['bound'][$langGroup['view']]['$langGroup'] ?? []);
            $found = array_filter($entries, fn(mixed $entry): bool => is_array($entry) && ($entry['symbol'] ?? null) === $langGroup['constant'] && is_string($live) && ($entry['value'] ?? null) === $live);
            if ($found === []) {
                $failures[] = "canario del langGroup de una vista: {$langGroup['view']} tendría que recibir \$langGroup = {$langGroup['constant']} (" . var_export($live, true) . ' en vivo), y el índice no lo da';
            }
        }
        $tables = array_filter($sites, fn(array $site): bool => ($site['family'] ?? null) === ViewIndex::FAMILY_TABLE);
        if ($tables === []) {
            $notApplicable[] = 'canario de la familia tabla: NO APLICA, el árbol no tiene ningún sitio de tabla (lo cubren UnitTest-AtlasViews y UnitTest-AtlasViewChecks con su corpus)';
        } else {
            foreach ($tables as $site) {
                if (!is_string($site['resolved'] ?? null) || ($site['exists'] ?? false) !== true) {
                    $failures[] = "canario de la familia tabla: {$site['file']}:{$site['line']} no llega a un archivo que exista";
                }
            }
        }
        return ['failures' => $failures, 'notApplicable' => $notApplicable];
    }

    /**
     * R6a: las cifras de las vistas. viewSitesUnresolved, los sitios sin archivo resuelto (precisión dinámica);
     * viewsUnrendered, las vistas del universo que ningún sitio pinta; textsAmbiguous, las llamadas «por nombre» que
     * comparten nombre con un envoltorio de texto (TextIndex `ambiguous`). Solo INFO: las variables que una vista pintada
     * usa y nadie le da.
     *
     * @param array<string,mixed> $views Lo de ViewIndex::build().
     * @param array<string,mixed> $requests Lo de TextIndex::build().
     * @return array{viewSites:int,viewSitesUnresolved:int,viewsUniverse:int,viewsUnrendered:int,textsAmbiguous:int,unboundVariables:int,unboundViews:int}
     */
    public static function viewCoverage(array $views, array $requests): array
    {
        $sites = (array) ($views['sites'] ?? []);
        $universe = (int) ($views['coverage']['views']['universe'] ?? 0);
        $rendered = (int) ($views['coverage']['views']['rendered'] ?? 0);
        $unbound = 0;
        $unboundViews = 0;
        foreach ((array) ($views['views'] ?? []) as $file => $view) {
            if (!is_array($view) || ($view['renderedBy'] ?? []) === []) {
                continue;
            }
            $missing = array_diff((array) ($view['uses'] ?? []), array_map('strval', array_keys((array) ($views['bound'][$file] ?? []))));
            $unbound += count($missing);
            $unboundViews += $missing !== [] ? 1 : 0;
        }
        return [
            'viewSites' => count($sites),
            'viewSitesUnresolved' => count(array_filter($sites, fn(mixed $site): bool => is_array($site) && ($site['resolved'] ?? null) === null)),
            'viewsUniverse' => $universe,
            'viewsUnrendered' => $universe - $rendered,
            'textsAmbiguous' => count((array) ($requests['ambiguous'] ?? [])),
            'unboundVariables' => $unbound,
            'unboundViews' => $unboundViews,
        ];
    }

    /**
     * R6a: el trinquete de viewCoverage() contra la línea base: las tres cuentas (VIEW_RATCHET_KEYS) solo bajan. Fallos si
     * sube alguna o falta su cifra; $notice dice si mejora (se guarda en el commit que lo mejora).
     *
     * @param array<string,int> $coverage
     * @param mixed $baseline
     * @param string $baselinePath
     * @param string|null $notice
     * @return string[]
     */
    public static function viewRatchet(array $coverage, mixed $baseline, string $baselinePath, ?string &$notice = null): array
    {
        $floors = [];
        foreach (self::VIEW_RATCHET_KEYS as $key => $label) {
            if (!is_array($baseline) || !is_int($baseline[$key] ?? null)) {
                return ["{$baselinePath} no tiene «" . implode('», «', array_keys(self::VIEW_RATCHET_KEYS)) . '»: sin línea base no hay trinquete de las vistas (bin/censo-atlas --guardar)'];
            }
            $floors[$key] = $baseline[$key];
        }
        $failures = [];
        $better = [];
        foreach (self::VIEW_RATCHET_KEYS as $key => $label) {
            $now = (int) ($coverage[$key] ?? 0);
            if ($now > $floors[$key]) {
                $failures[] = "{$label} suben de {$floors[$key]} a {$now}";
            } elseif ($now < $floors[$key]) {
                $better[] = "{$label} {$now} (línea base {$floors[$key]})";
            }
        }
        if ($failures === [] && $better !== []) {
            $notice = 'las vistas mejoran (' . implode('; ', $better) . '): bin/censo-atlas --guardar en el commit que lo mejora.';
        }
        return $failures;
    }

    /**
     * R6b: las cifras de eventos y activos que guarda el trinquete y las que solo se informan (eventos sin escuchador,
     * variables reservadas).
     *
     * @param array<string,mixed> $events EventIndex::build()
     * @param array<string,mixed> $assets AssetIndex::build()
     * @param array<string,mixed> $reserved ViewReserved::build()
     * @return array{eventsUnresolved:int,eventsNotSeen:int,assetsUnresolved:int,eventsLive:int,pairsWithoutListeners:int,reservedViews:int,reservedSites:int}
     */
    public static function eventAssetCoverage(array $events, array $assets, array $reserved): array
    {
        $live = 0;
        foreach ([...(array) ($events['emitters'] ?? []), ...(array) ($events['listeners'] ?? [])] as $site) {
            if (is_array($site) && ($site['precision'] ?? null) === EventIndex::LIVE) {
                $live++;
            }
        }
        $withoutListeners = 0;
        foreach ((array) ($events['pairs'] ?? []) as $pair) {
            if (is_array($pair) && ($pair['emitters'] ?? []) !== [] && ($pair['listeners'] ?? []) === []) {
                $withoutListeners++;
            }
        }
        return [
            'eventsUnresolved' => count((array) ($events['unresolved'] ?? [])) + $live,
            'eventsNotSeen' => count((array) ($events['notSeen'] ?? [])),
            'assetsUnresolved' => count((array) ($assets['unresolved'] ?? [])),
            'eventsLive' => $live,
            'pairsWithoutListeners' => $withoutListeners,
            'reservedViews' => count((array) ($reserved['views'] ?? [])),
            'reservedSites' => count((array) ($reserved['sites'] ?? [])),
        ];
    }

    /**
     * 74, R6b: los eventos, la cola, las tareas y los activos contra lo vivo, sus canarios y, en el repositorio, su
     * trinquete (falla si empeora; la mejora la avisa bin/censo-atlas). Las variables reservadas de render, solo INFO.
     *
     * @param array<string,mixed> $events EventIndex::build()
     * @param array<string,mixed> $eventsLive EventIndex::live()
     * @param array<string,mixed> $assets AssetIndex::build()
     * @param mixed $assetsLive get_config('default_assets')
     * @param array<string,mixed> $reserved ViewReserved::build()
     * @param string|null $queueName La cola de prueba del canario, si su clase existe.
     * @param string[]|null $configuredMappers Los mappers de SystemApprovals/Util/configurations.php, si se leyeron.
     * @param bool $ratchet
     * @param mixed $baseline
     * @param string $baselinePath
     * @param (callable(string):?string)|null $canarySubjectOff Del símbolo de un canario, el módulo apagado del que es (H716)
     * @return array{failures:string[],info:string[]}
     */
    public static function eventAssetChecks(array $events, array $eventsLive, array $assets, mixed $assetsLive, array $reserved, ?string $queueName, ?array $configuredMappers, bool $ratchet, mixed $baseline, string $baselinePath, ?callable $canarySubjectOff = null): array
    {
        $eventResult = EventIndex::failures($events, $eventsLive);
        $failures = [...$eventResult['failures'], ...EventIndex::canaryFailures($events, $queueName, $configuredMappers, $eventsLive)];
        $info = $eventResult['info'];
        foreach (EventIndex::canariesNotApplicable($eventsLive) as $name => $reason) {
            $info[] = "74 eventos: canario {$name}: {$reason}";
        }
        $problems = AssetIndex::problems($assets, is_array($assetsLive) ? $assetsLive : []);
        foreach ((array) $problems['missing'] as $missing) {
            $failures[] = 'un activo se resuelve a algo que no existe: ' . (string) json_encode($missing, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        }
        foreach ((array) $problems['librariesDiffer'] as $differ) {
            $failures[] = 'una librería de default_assets no cuadra con lo vivo: ' . (string) json_encode($differ, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        }
        foreach ((array) $problems['liveEmpty'] as $empty) {
            $info[] = '74 activos: entrada vacía en lo vivo (no falla): ' . (string) json_encode($empty, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        }
        foreach (AssetIndex::canaries($assets) as $name => $canary) {
            if (!$canary['ok']) {
                //Un sujeto de un módulo apagado no se sirve: el canario no aplica, y se dice.
                $offModule = $canarySubjectOff !== null ? $canarySubjectOff((string) $canary['expected']['symbol']) : null; //@pcsphp-llama \Terminal\Tasks\VerifyIntegrityTask::canarySubjectOff
                if ($offModule !== null) {
                    $info[] = "74 canario de activos «{$name}»: NO APLICA, " . $canary['expected']['symbol'] . " es del módulo apagado {$offModule}";
                    continue;
                }
                $failures[] = "canario de activos «{$name}»: " . $canary['expected']['symbol'] . ' ' . $canary['expected']['function'] . '(' . $canary['expected']['written'] . ') tendría que dar ' . $canary['expected']['precision'] . ' y el índice da ' . ($canary['found'] === null ? 'nada' : (string) $canary['found']['precision']);
            }
        }
        $coverage = self::eventAssetCoverage($events, $assets, $reserved);
        $eventCoverage = (array) ($events['coverage'] ?? []);
        $assetCoverage = (array) ($assets['coverage'] ?? []);
        $info[] = '74 eventos: ' . (int) ($eventCoverage['total'] ?? 0) . ' sitios (' . (int) ($eventCoverage['resolved'] ?? 0) . ' resueltos, ' . $coverage['eventsLive'] . ' por lo vivo); ' . count((array) ($events['pairs'] ?? [])) . ' pares, ' . $coverage['pairsWithoutListeners'] . ' sin escuchador (INFO); cola ' . count((array) ($events['queues'] ?? [])) . ', tareas ' . count((array) ($events['cronjobs'] ?? [])) . '.';
        $info[] = '74 activos: ' . (int) ($assetCoverage['sites'] ?? 0) . ' sitios, ' . (int) ($assetCoverage['resolved'] ?? 0) . ' resueltos; ' . (int) (($assetCoverage['existence'] ?? [])['exist'] ?? 0) . ' de ' . (int) (($assetCoverage['existence'] ?? [])['checked'] ?? 0) . ' existen; ' . (int) (($assetCoverage['libraries'] ?? [])['total'] ?? 0) . ' librerías.';
        $reservedLines = [];
        foreach ([...(array) ($reserved['views'] ?? []), ...(array) ($reserved['sites'] ?? [])] as $item) {
            if (is_array($item)) {
                $reservedLines[] = (string) ($item['at'] ?? ($item['file'] ?? '') . ':' . ($item['line'] ?? '')) . ' ' . (string) ($item['variable'] ?? $item['key'] ?? '');
            }
        }
        $info[] = '74 variables reservadas de render (INFO, sin trinquete): ' . $coverage['reservedViews'] . ' vista(s) que asignan $mode o $format y ' . $coverage['reservedSites'] . ' sitio(s) que pasan la clave' . ($reservedLines === [] ? '.' : ': ' . implode(', ', $reservedLines) . '.');
        if ($ratchet) {
            foreach (self::EVENT_ASSET_RATCHET_KEYS as $key => $label) {
                if (!is_array($baseline) || !is_int($baseline[$key] ?? null)) {
                    $failures[] = "{$baselinePath} no tiene «{$key}»: sin línea base no hay trinquete de eventos y activos (bin/censo-atlas --guardar)";
                    continue;
                }
                if ($coverage[$key] > $baseline[$key]) {
                    $failures[] = "{$label} suben de {$baseline[$key]} a {$coverage[$key]}";
                }
            }
        }
        return ['failures' => $failures, 'info' => $info];
    }

    /**
     * Las constantes de clase que indexa R1 (TokenIndex) están en el índice de símbolos con la misma línea: dos
     * instrumentos, una verdad.
     *
     * @param CallGraph $graph
     * @return string[]
     */
    public static function r1Constants(CallGraph $graph): array
    {
        $mismatches = [];
        foreach (TokenIndex::get()->allConstants() as $symbol => $declared) {
            $found = $graph->symbol($symbol);
            if ($found === null || ($found['file'] ?? null) !== $declared['file'] || ($found['line'] ?? null) !== $declared['line']) {
                $mismatches[] = "{$symbol}: R1 la ve en {$declared['file']}:{$declared['line']} y el índice " . ($found === null ? 'no la tiene' : "en {$found['file']}:{$found['line']}");
            }
        }
        return $mismatches;
    }

    /**
     * Los canarios por símbolo: cada uno dice lo que el índice tendría que dar y lo que da.
     *
     * @param CallGraph $graph
     * @param string $src La carpeta src/.
     * @return string[]
     */
    public static function canaries(CallGraph $graph, string $src): array
    {
        $failures = [];
        //1. Una clase: su línea es la de `final class UserIdentity` en el archivo (leída aparte, con una expresión).
        $class = $graph->symbol(self::CANARY_CLASS);
        $text = $class !== null ? (string) @file_get_contents(rtrim($src, '/') . '/' . $class['file']) : '';
        $line = preg_match('/^final class UserIdentity\b/m', $text, $match, \PREG_OFFSET_CAPTURE) === 1 ? substr_count(substr($text, 0, (int) $match[0][1]), "\n") + 1 : null;
        if ($class === null || $class['kind'] !== SymbolIndex::KIND_CLASS || !in_array('final', (array) $class['modifiers'], true) || $class['line'] !== $line) {
            $failures[] = 'canario de clase: ' . self::CANARY_CLASS . ' tendría que ser una clase final en la línea ' . var_export($line, true) . ' y el índice da ' . self::show($class, ['kind', 'modifiers', 'line']);
        }
        //2. Un trait: lo usan BaseModel y BaseEntityMapper.
        $trait = $graph->symbol(self::CANARY_TRAIT);
        $users = $trait !== null ? $graph->subtypes(self::CANARY_TRAIT)['usesTrait'] : [];
        if ($trait === null || $trait['kind'] !== SymbolIndex::KIND_TRAIT || array_diff(['PiecesPHP\\Core\\BaseModel', 'PiecesPHP\\Core\\BaseEntityMapper'], $users) !== []) {
            $failures[] = 'canario de trait: ' . self::CANARY_TRAIT . ' tendría que ser un trait que usan BaseModel y BaseEntityMapper, y el índice da ' . self::show($trait, ['kind']) . ' usado por ' . implode(', ', $users);
        }
        //3. Un enum respaldado por string, con su caso INSERT.
        $enum = $graph->symbol(self::CANARY_ENUM);
        $case = $graph->symbol(self::CANARY_ENUM . '::INSERT');
        if ($enum === null || $enum['kind'] !== SymbolIndex::KIND_ENUM || ($enum['backingType'] ?? null) !== 'string' || $case === null || $case['kind'] !== SymbolIndex::KIND_CASE) {
            $failures[] = 'canario de enum: ' . self::CANARY_ENUM . ' tendría que ser un enum de string con el caso INSERT, y el índice da ' . self::show($enum, ['kind', 'backingType']) . ' y ' . self::show($case, ['kind']);
        }
        //4. Una función global con muchos llamantes exactos.
        $function = $graph->symbol(self::CANARY_FUNCTION);
        $exactCallers = count(array_filter($graph->callers(self::CANARY_FUNCTION), fn(array $edge): bool => $edge['precision'] === CallGraph::EXACT));
        if ($function === null || $function['kind'] !== SymbolIndex::KIND_FUNCTION || $function['file'] !== 'app/core/AppHelpers.php' || $exactCallers < 100) {
            $failures[] = 'canario de función: ' . self::CANARY_FUNCTION . ' tendría que declararse en app/core/AppHelpers.php con más de 100 llamantes exactos, y el índice da ' . self::show($function, ['kind', 'file']) . " con {$exactCallers}";
        }
        //5. Un método estático con llamantes conocidos: el acceso y la ayuda del OTP; y el MCP llama a routeExplain.
        $callers = array_column(array_filter($graph->callers(self::CANARY_STATIC), fn(array $edge): bool => $edge['precision'] === CallGraph::EXACT), 'from');
        $expected = ['PiecesPHP\\UserSystem\\Controllers\\UsersController::login', 'PiecesPHP\\UserSystem\\Authentication\\OTPHandler::getUserDataByUsername'];
        if (array_diff($expected, $callers) !== []) {
            $failures[] = 'canario de método estático: ' . self::CANARY_STATIC . ' tendría entre sus llamantes exactos ' . implode(' y ', $expected) . ', y tiene ' . implode(', ', $callers);
        }
        $mcp = array_filter($graph->callers(self::CANARY_MCP_TO), fn(array $edge): bool => $edge['precision'] === CallGraph::EXACT && $edge['from'] === self::CANARY_MCP_FROM);
        if ($mcp === []) {
            $failures[] = 'canario de método estático: ' . self::CANARY_MCP_FROM . ' tendría que llamar a ' . self::CANARY_MCP_TO . ' con precisión exacta';
        }
        //6. Una llamada por nombre con candidatos: $statement->execute( en resolveByIdentifier (no se sabe de qué clase es $statement).
        $byName = array_filter($graph->callees(self::CANARY_STATIC), fn(array $edge): bool => $edge['written'] === '$statement->execute' && $edge['precision'] === CallGraph::BY_NAME && ($edge['candidateCount'] ?? 0) >= 1 && in_array('PiecesPHP\\Terminal\\CliActions::execute', (array) ($edge['candidates'] ?? []), true));
        if ($byName === []) {
            $failures[] = 'canario de llamada por nombre: $statement->execute en ' . self::CANARY_STATIC . ' tendría que ir «por nombre» con CliActions::execute entre sus candidatos';
        }
        //7. Un $this->metodo( heredado: el constructor llama a setInstanceViewDir de BaseController, por la herencia.
        $inherited = array_filter($graph->callees(self::CANARY_INHERITED_FROM), fn(array $edge): bool => $edge['written'] === '$this->setInstanceViewDir' && $edge['precision'] === CallGraph::EXACT && $edge['to'] === self::CANARY_INHERITED_TO);
        if ($inherited === []) {
            $failures[] = 'canario de herencia: $this->setInstanceViewDir en ' . self::CANARY_INHERITED_FROM . ' tendría que resolverse, exacta, a ' . self::CANARY_INHERITED_TO;
        }
        return $failures;
    }

    /**
     * La reflexión de una clase de src/app (fuera de vendor), sin instanciarla; null si no existe o es de fuera. Solo se
     * autocarga una que el grafo declara en un archivo de app/ que existe bajo $src: lo de fuera nunca se carga.
     *
     * @param string $class
     * @param string $src La carpeta src/.
     * @return \ReflectionClass<object>|null
     */
    private static function appClass(string $class, string $src): ?\ReflectionClass
    {
        $class = ltrim($class, '\\');
        if ($class === '') {
            return null;
        }
        $loaded = class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false) || enum_exists($class, false);
        if (!$loaded) {
            $graph = AtlasStore::app()->graph();
            $id = $graph->typeId($class);
            $file = $id !== null ? ($graph->symbol($id)['file'] ?? null) : null;
            if (!is_string($file) || !str_starts_with($file, 'app/') || str_contains($file, '/vendor/') || !is_file(rtrim(str_replace('\\', '/', $src), '/') . '/' . $file)) {
                return null;
            }
            if (!(class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class))) {
                return null;
            }
        }
        $reflection = new \ReflectionClass($class);
        $app = realpath(rtrim(str_replace('\\', '/', $src), '/') . '/app');
        $file = $reflection->getFileName();
        if ($app === false || !is_string($file)) {
            return null;
        }
        $file = str_replace('\\', '/', $file);
        return str_starts_with($file, str_replace('\\', '/', $app) . '/') && !str_contains($file, '/vendor/') ? $reflection : null;
    }

    /**
     * Las constantes de clase (`Clase::CONSTANTE`, `self::`, `static::`, `parent::`) escritas en una línea de un código.
     *
     * @param string $code
     * @param int $line
     * @return array<int,array{0:string,1:string}> [como se escribe la clase, nombre de la constante]
     */
    private static function constantsAtLine(string $code, int $line): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), fn(\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
        $constants = [];
        foreach ($tokens as $i => $token) {
            if ($token->line !== $line || !$token->is([T_STRING, T_STATIC, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
                continue;
            }
            $colon = $tokens[$i + 1] ?? null;
            $name = $tokens[$i + 2] ?? null;
            $after = $tokens[$i + 3] ?? null;
            if ($colon !== null && $colon->is(T_DOUBLE_COLON) && $name !== null && $name->is(T_STRING) && ($after === null || $after->text !== '(')) {
                $constants[] = [$token->text, $name->text];
            }
        }
        return $constants;
    }

    /**
     * @param array<string,mixed>|null $symbol
     * @param string[] $keys
     * @return string
     */
    private static function show(?array $symbol, array $keys): string
    {
        if ($symbol === null) {
            return 'nada (no está en el índice)';
        }
        return (string) json_encode(array_intersect_key($symbol, array_flip($keys)), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }
}
