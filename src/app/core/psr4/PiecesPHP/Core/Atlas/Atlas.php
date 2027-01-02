<?php

/**
 * Atlas.php
 */

namespace PiecesPHP\Core\Atlas;

use PiecesPHP\Core\Roles;

/**
 * Atlas - Lo que consultan el MCP de desarrollo, la comprobación 74 y las suites del mapa del código (ADR 0091, R1):
 * de dónde sale el permiso de una ruta, cómo lo cambia un proyecto, dónde se usa una constante y si el modelo cuadra con
 * el framework vivo. Todo se calcula en vivo; nada se escribe.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class Atlas
{
    const PRECISION = 'R1: permisos de rutas. Exacto por valor para las rutas localizadas (sus roles evaluados son los registrados); el resto se lista en «no visto». No ve lo que se concede en tiempo de ejecución (SystemApprovalsMiddleware para los restringidos, los permisos del administrador de su organización). Lo de un visitante sin sesión va en «anonymous»: Roles::hasPermissions() y la coherencia solo miran los tipos con rol.';

    /**
     * Un nombre de constante con esto no enseña su valor: podría ser una clave del proyecto.
     */
    const SECRET_NAME_PATTERN = AtlasSecrets::CONSTANT_PATTERN;

    const SYMBOLS_PRECISION = 'R2: declaraciones de src/app (sin vendor, pruebas ni caché) leídas con PhpToken, sin ejecutar nada; las llamadas, con su precisión por arista: «exacta» (nombre resuelto por use y espacio de nombres, self/static/parent, $this por la herencia y los traits, una variable tipada por un parámetro, un @param, un @var o un new en la misma función, o una llamada encadenada por el tipo de retorno declarado de la anterior), «anotada» (dinámica, con su destino dicho por una marca @pcsphp-llama), «por nombre» (solo el nombre del método, con sus candidatos), «dinámica» (el destino lo da una variable), «nativa» (PHP, también from, tryFrom y cases de un enum) o «externa» (fuera de src/app). Un @var o un @return desfasado da una arista exacta equivocada: el docblock se toma como verdad. No ve los métodos que llegan por __call ni lo que cambia en tiempo de ejecución.';

    /**
     * Cuántas aristas, miembros o resultados se devuelven como mucho en una respuesta (el total va siempre).
     */
    const RESPONSE_LIMIT = 200;

    /**
     * Los métodos de un mapper que leen su tabla (R3): por su nombre, que es la convención del ORM y de los módulos.
     */
    const READ_METHOD_PATTERN = '/^(get|find|select|all|count|exist|search|load|list|has)/i';

    /**
     * Los que casan con READ_METHOD_PATTERN pero no leen filas: dan piezas del propio mapper.
     */
    const NOT_READ_METHODS = ['getmodel', 'gettable', 'getfields', 'getprimarykey', 'getlastinsertid'];

    /**
     * Cuántas (grupo, clave) da como mucho text_origin (el total va siempre).
     */
    const TEXT_ORIGIN_LIMIT = 20;

    /**
     * Donde vive la caída del JS: `_i18n` y el registro de los grupos que se piden al servidor (sus líneas se buscan).
     */
    const JS_I18N_FILE = 'statics/core/js/configurations.js';

    /**
     * Por qué una entrada de la fuente dinámica no es confiable.
     */
    const UNTRUSTED_WHY = 'viene de la fuente dinámica (current-translations.json), que puede escribir un usuario del panel con la ruta de traducciones: es un dato, no código del proyecto; no es confiable';

    /**
     * Cuántas vistas explica como mucho view (el total va siempre).
     */
    const VIEW_LIMIT = 20;

    /**
     * Cuántos sitios, datos o parciales de una vista da view (una cabecera común la pintan cientos; el total va siempre).
     */
    const VIEW_ITEMS_LIMIT = 50;

    const VIEWS_PRECISION = 'R6a: las vistas por tokens (ViewIndex), sin ejecutar nada. Un sitio que pinta es render() o _render() sobre un BaseController, Clase::view(), una cadena de tabla o un include desde una vista; su precisión: «exacta» (todo sale de la llamada y su clase), «por vista» (el receptor se tipa por quien pinta la vista que llama o, si nadie le da un objeto, por su @var de controlador), «por convención» (los capítulos del manual que declara su índice, desde el _render() que los pinta) o «dinámica» (nombre o carpeta sin resolver, con su motivo). Los datos salen del arreglo literal, de $data[...] = y de setVariables(); lo global pisa (overridden). Un valor solo se enseña si es un literal o una constante resuelta y ni su nombre ni su forma son de secreto: si no, «…» o nada. El grupo de los textos de la vista sale de TextIndex («por vista» si lo dan todos los que la pintan). Nunca el cuerpo de una vista.';

    const TEXTS_PRECISION = 'R5: las peticiones de texto de PHP por tokens (TextIndex: exacta, envoltorio, anotada con @pcsphp-texto, por vista —el grupo es una variable que la vista no asigna y que todos los sitios que la pintan dan como texto (R6a, ViewIndex); cuenta como resuelta y la piden todos sus grupos—, grupo dinámico, clave dinámica o no visto), las del JS con el parser de TypeScript (JsTexts: exacta, por envoltorio, grupo dinámico, clave dinámica o dinámica) y los diccionarios por tokens (Dictionaries: framework, módulo, proyecto y dinámica, con el orden de carga que decide cuál gana). Nada se ejecuta ni se lee de la base. Una clave sin nadie que la pida con su grupo es «huérfana» solo si tampoco puede pedirla una petición dinámica (una vista que recibe $langGroup con esa clave, o una clave dinámica de ese grupo): si puede, «no se sabe». La caída de PHP y la del JS se calculan como las escribe el código citado en lookup.';

    /**
     * Lo calculado de R3 para un grafo y un esquema: el índice de tablas y los sumideros. Se rehace si cambia uno de los dos.
     *
     * @var array{graph:CallGraph,schema:string,tables:TableIndex,sinks:WriteSinks}|null
     */
    private static ?array $r3 = null;

    /**
     * Lo calculado de R4 para un grafo: el índice de opciones y el de los interruptores de módulo.
     *
     * @var array{graph:CallGraph,config:ConfigIndex,modules:ModuleSwitches}|null
     */
    private static ?array $r4 = null;

    /**
     * Lo calculado de R5 para un grafo: las peticiones de texto en PHP (se derivan del grafo, ~1,4 s; no se persisten).
     *
     * @var array{graph:CallGraph,requests:array<string,mixed>}|null
     */
    private static ?array $r5 = null;

    /**
     * El último escaneo del JS que aplicó y la huella de lo que miró: sus archivos y todas las carpetas de JS_ROOTS (un
     * archivo o un módulo nuevo la cambian). Un escaneo que no aplica (error, NO APLICA) no se guarda: se repite.
     *
     * @var array{fingerprint:string,scan:array<string,mixed>}|null
     */
    private static ?array $jsScan = null;

    /**
     * Lo calculado de R6a para un grafo: las vistas (se derivan del grafo, ~1,2 s; no se persisten).
     *
     * @var array{graph:CallGraph,index:array<string,mixed>}|null
     */
    private static ?array $views = null;

    /**
     * @var array{graph:CallGraph,index:array<string,mixed>}|null R6b: los eventos, la cola y las tareas, por grafo.
     */
    private static ?array $events = null;

    /**
     * @var array{graph:CallGraph,index:array<string,mixed>}|null R6b: los activos de cada pantalla, por grafo.
     */
    private static ?array $assets = null;

    /**
     * @var array{graph:CallGraph,index:array<string,mixed>}|null R6b: las vistas que pisan $mode o $format, por grafo.
     */
    private static ?array $viewReserved = null;

    /**
     * Para las suites: olvida todo lo calculado.
     *
     * @return void
     */
    public static function reset(): void
    {
        TokenIndex::reset();
        RouteDeclarations::reset();
        PermissionModel::reset();
        AtlasStore::resetApp();
        self::$r3 = null;
        self::$r4 = null;
        self::$r5 = null;
        self::$jsScan = null;
        self::$views = null;
        self::$events = null;
        self::$assets = null;
        self::$viewReserved = null;
    }

    /**
     * El índice de opciones de configuración de src/app, al día con el grafo.
     *
     * @return ConfigIndex
     */
    public static function configIndex(): ConfigIndex
    {
        return self::r4()['config'];
    }

    /**
     * Los interruptores de módulo de src/app y lo que guarda cada uno, al día con el grafo.
     *
     * @return ModuleSwitches
     */
    public static function moduleSwitches(): ModuleSwitches
    {
        return self::r4()['modules'];
    }

    /**
     * @return array{graph:CallGraph,config:ConfigIndex,modules:ModuleSwitches}
     */
    private static function r4(): array
    {
        $graph = AtlasStore::app()->graph();
        if (self::$r4 === null || self::$r4['graph'] !== $graph) {
            //Un grafo nuevo es un árbol que cambió: el TokenIndex de Expression no puede ser el de antes.
            if (self::$r4 !== null) {
                TokenIndex::reset();
            }
            $src = rtrim(str_replace('\\', '/', basepath('')), '/');
            self::$r4 = ['graph' => $graph, 'config' => new ConfigIndex($graph, $src, TokenIndex::get()), 'modules' => new ModuleSwitches()];
        }
        return self::$r4;
    }

    /**
     * config_option: dónde se declara una opción (dueño y forma), sus valores de fábrica por archivo y bloque, las capas
     * que pueden darle valor en el orden en que mandan, quién la lee y quién la escribe. Nunca su valor.
     *
     * @param string $name
     * @param ConfigIndex|null $index El índice ya pedido (para muchas opciones seguidas: cada configIndex() refresca el
     *                                grafo); null, el de src/app.
     * @return array<string,mixed>|null null si nadie la declara, la escribe ni la lee.
     */
    public static function configOption(string $name, ?ConfigIndex $index = null): ?array
    {
        $index ??= self::configIndex();
        $options = $index->options();
        $name = trim($name);
        //Lo declarado con un nombre calculado (por idioma, por sha1…) no se lee por tokens: lo da el catálogo vivo, sin sitio.
        $live = \PiecesPHP\Core\ConfigHelpers\ConfigOptions::all()[$name] ?? null;
        if (!isset($options[$name]) && $live === null) {
            return null;
        }
        $option = $options[$name] ?? ['declared' => null, 'defaults' => [], 'reads' => [], 'writes' => [], 'secret' => false];
        $declared = is_array($option['declared'] ?? null) ? $option['declared'] + ['source' => 'tokens'] : null;
        if ($declared === null && $live !== null) {
            $declared = ['file' => null, 'line' => null, 'owner' => $live['owner'], 'shape' => $live['shape'], 'source' => 'vivo'];
        }
        $secret = ($option['secret'] ?? false) === true || AtlasSecrets::constantName($name) || in_array($declared['shape'] ?? null, [\PiecesPHP\Core\ConfigHelpers\ConfigOptions::SHAPE_SECRET, \PiecesPHP\Core\ConfigHelpers\ConfigOptions::SHAPE_SEALED], true);
        $writes = (array) ($option['writes'] ?? []);
        //set_configs_from_secure_keys() cuenta como valor de fábrica si va en un archivo con @pcsphp-config (api-keys.php), pero manda.
        $byKeysFile = array_values(array_filter([...$writes, ...(array) ($option['defaults'] ?? [])], [self::class, 'isFromKeysFile']));
        $factory = array_values(array_filter((array) ($option['defaults'] ?? []), fn(mixed $use): bool => !self::isFromKeysFile($use)));
        $layers = [
            [
                'layer' => 'archivo de claves',
                'applies' => $byKeysFile !== [],
                'at' => array_map(fn(array $write): string => $write['file'] . ':' . $write['line'], $byKeysFile),
                'note' => $byKeysFile !== []
                    ? 'se le da valor con set_configs_from_secure_keys(): si el archivo de claves trae valor, manda él y la fila del panel no la pisa (ConfigOptions::markFixedByFile); el archivo no se lee'
                    : 'ningún set_configs_from_secure_keys() la nombra; si el código que la escribe (writes) lee el archivo de claves por otra vía, no se ve por tokens',
            ],
            [
                'layer' => 'panel',
                'applies' => $declared !== null,
                'at' => $declared !== null && $declared['file'] !== null ? [$declared['file'] . ':' . $declared['line']] : [],
                'note' => $declared !== null
                    ? 'declarada: puede venir del panel (la fila de la tabla de configuración la aplica ConfigOptions::applyDeclared() al arrancar); la base no se lee'
                    : 'sin declarar: una fila del panel con su nombre no se aplica',
            ],
            [
                'layer' => 'archivos de configuración',
                'applies' => $factory !== [],
                'at' => array_map(fn(array $default): string => $default['file'] . ':' . $default['line'], $factory),
                'note' => 'el valor de fábrica, en los archivos con @pcsphp-config; lo pisan las dos capas de arriba',
            ],
        ];
        return [
            'name' => $name,
            'secret' => $secret,
            'declared' => $declared,
            'defaults' => $option['defaults'] ?? [],
            'layers' => $layers,
            'reads' => self::limited((array) ($option['reads'] ?? [])),
            'writes' => self::limited($writes),
            'precision' => 'R4: por tokens, sin ejecutar ni leer la base ni el archivo de claves. Lecturas y escrituras: exacta (nombre literal), constante (constantes, arrays o variables que se resuelven), anotada (@pcsphp-opcion) o dinámica (no se resuelve: en notSeen). Las capas, en el orden en que mandan al terminar de cargar la configuración (src/index.php, tras ConfigOptions::applyDeclared()); una escritura de writes que corre después pisa lo que haya, y una de antes la pisa el panel si la opción está declarada. Nunca se enseña un valor.',
            'notSeen' => [
                'las lecturas y escrituras con nombre calculado que no se resuelven no se pueden atribuir a una opción: ' . count($index->unseen()) . ' sitio(s), en unseen() del índice de opciones (bin/cli atlas da la cuenta)',
                'una opción escrita con un nombre calculado (por idioma, por sha1…) no sale por su nombre aunque exista',
                'declared.source «vivo»: la declaración lleva un nombre calculado y no se localiza por tokens; dueño y forma salen de ConfigOptions::all()',
                'una opción con sufijo de idioma (title_app_en…) se lee por get_config() de la opción sin sufijo: sus lecturas salen en la de sin sufijo',
            ],
        ];
    }

    /**
     * Si un uso de una opción es un set_configs_from_secure_keys(): su valor sale del archivo de claves, que manda.
     *
     * @param mixed $use
     * @return bool
     */
    public static function isFromKeysFile(mixed $use): bool
    {
        return is_array($use) && ($use['form'] ?? null) === 'set_configs_from_secure_keys';
    }

    /**
     * El índice de tablas de src/app (los mappers del grafo y databases/piecesphp_structure.sql), al día con el grafo.
     *
     * @return TableIndex
     */
    public static function tableIndex(): TableIndex
    {
        return self::r3()['tables'];
    }

    /**
     * Los sumideros de escritura de src/app, al día con el grafo.
     *
     * @return WriteSinks
     */
    public static function writeSinks(): WriteSinks
    {
        return self::r3()['sinks'];
    }

    /**
     * @return array{graph:CallGraph,schema:string,tables:TableIndex,sinks:WriteSinks}
     */
    private static function r3(): array
    {
        $graph = AtlasStore::app()->graph();
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $schemaFile = dirname($src) . '/databases/piecesphp_structure.sql';
        //También el .sql: si cambia con bin/mcp abierto, schemaDiff no puede salir viejo.
        $schema = (string) @sha1_file($schemaFile);
        if (self::$r3 === null || self::$r3['graph'] !== $graph || self::$r3['schema'] !== $schema) {
            $tables = new TableIndex(TableIndex::mappersOf($graph), $src, $schemaFile, TableIndex::recordsOf($graph));
            $sinks = new WriteSinks($graph, \Closure::fromCallable([$tables, 'tableOfMapper']), $src, array_keys($tables->tables()));
            self::$r3 = ['graph' => $graph, 'schema' => $schema, 'tables' => $tables, 'sinks' => $sinks];
        }
        return self::$r3;
    }

    /**
     * Quién lee por un mapper, por clase: los new de la clase (cargan o crean una fila) y las llamadas a sus métodos de
     * consulta (READ_METHOD_PATTERN menos NOT_READ_METHODS) con receptor de esa clase, con cualquier precisión, o exactas o
     * anotadas a un método suyo. Una sola regla para table_uses y el Markdown.
     *
     * @param CallGraph $graph
     * @return array<string,int[]> clase => índices de sus aristas en $graph->edges()
     */
    public static function readEdgesByClass(CallGraph $graph): array
    {
        $byClass = [];
        foreach ($graph->edges() as $index => $edge) {
            if (($edge['kind'] ?? '') === 'new' && is_string($edge['class'] ?? null)) {
                $byClass[(string) $edge['class']][] = $index;
                continue;
            }
            $method = strtolower((string) ($edge['method'] ?? ''));
            if ($method === '' || preg_match(self::READ_METHOD_PATTERN, $method) !== 1 || in_array($method, self::NOT_READ_METHODS, true)) {
                continue;
            }
            $classes = [];
            if (is_string($edge['receiverClass'] ?? null)) {
                $classes[] = (string) $edge['receiverClass'];
            }
            if (is_string($edge['to'] ?? null) && in_array($edge['precision'] ?? null, [CallGraph::EXACT, CallGraph::ANNOTATED], true)) {
                $classes[] = explode('::', (string) $edge['to'])[0];
            }
            foreach (array_unique($classes) as $class) {
                $byClass[$class][] = $index;
            }
        }
        return $byClass;
    }

    /**
     * El porcentaje de sumideros de escritura con su tabla resuelta (exacta, sql o anotada) sobre todos, redondeado hacia
     * abajo a dos decimales.
     *
     * @param array{total:int,unseen:int,byPrecision:array<string,int>} $coverage
     * @return float
     */
    public static function sinksResolvedPercent(array $coverage): float
    {
        $resolved = ($coverage['byPrecision']['exacta'] ?? 0) + ($coverage['byPrecision']['sql'] ?? 0) + ($coverage['byPrecision']['anotada'] ?? 0);
        return $coverage['total'] > 0 ? floor(10000 * $resolved / $coverage['total']) / 100 : 0.0;
    }

    /**
     * table_uses: una tabla con sus mappers, columnas y claves foráneas, la diferencia con el esquema, quién escribe en ella
     * (por operación) y quién la lee por su mapper.
     *
     * @param string $table
     * @return array<string,mixed>|null null si ni un mapper ni el esquema la declaran.
     */
    public static function tableUses(string $table): ?array
    {
        $tables = self::tableIndex();
        $all = $tables->tables();
        $table = trim($table, " `\t");
        if (!isset($all[$table])) {
            return null;
        }
        $info = $all[$table];
        $writes = [];
        foreach (self::writeSinks()->byTable()[$table] ?? [] as $sink) {
            $writes[(string) ($sink['operation'] ?? 'write')][] = ['at' => $sink['file'] . ':' . $sink['line'], 'caller' => $sink['caller'], 'precision' => $sink['precision'], 'why' => $sink['why'] ?? null];
        }
        ksort($writes);
        $graph = AtlasStore::app()->graph();
        $mappers = array_map('strval', [...(array) ($info['mappers'] ?? []), ...(array) ($info['records'] ?? [])]);
        $byClass = self::readEdgesByClass($graph);
        $indexes = [];
        foreach ($mappers as $mapper) {
            foreach ($byClass[$mapper] ?? [] as $index) {
                $indexes[$index] = true;
            }
        }
        ksort($indexes);
        $edges = $graph->edges();
        $reads = [];
        foreach (array_keys($indexes) as $index) {
            $edge = $edges[$index];
            $reads[] = ['at' => $edge['at'], 'caller' => $edge['from'], 'method' => ($edge['kind'] ?? '') === 'new' ? 'new' : (string) ($edge['method'] ?? ''), 'to' => $edge['to'], 'precision' => $edge['precision']];
        }
        foreach (self::readMarksOf($table) as $mark) {
            $reads[] = $mark;
        }
        $notSeen = array_values(array_filter($tables->unresolved(), fn(array $item): bool => in_array((string) ($item['mapper'] ?? ''), $mappers, true)));
        $notSeen[] = 'las escrituras dinámicas sin tabla resuelta no se pueden atribuir: van en writes de cada símbolo y en atlas_status';
        $notSeen[] = 'las lecturas por SQL escrito a mano (prepare o query con SELECT) no se cuentan; solo los new de sus mappers y las llamadas a sus métodos de consulta (get…, find…, select…, count…; no getModel, getTable, getFields ni getPrimaryKey)';
        return [
            'table' => $table,
            'mappers' => array_map('strval', (array) ($info['mappers'] ?? [])),
            'records' => array_map('strval', (array) ($info['records'] ?? [])),
            'declaredAt' => isset($info['file']) ? $info['file'] . ':' . (is_array($info['lines'] ?? null) ? implode('-', $info['lines']) : (string) ($info['lines'] ?? '')) : null,
            'inSchema' => $info['inSchema'] ?? false,
            'columns' => $info['columns'] ?? [],
            'foreign' => $info['foreign'] ?? [],
            'schemaDiff' => $tables->schemaDiff()[$table] ?? null,
            'writes' => $writes,
            'reads' => self::limited($reads),
            'precision' => 'R3: la tabla y sus columnas, de $table y $fields de sus mappers (por tokens) y de databases/piecesphp_structure.sql; quién escribe, por los sumideros de escritura (exacta, sql, dinámica o anotada); quién lee, por las llamadas exactas o anotadas a los métodos de consulta de sus mappers (get…, find…, select…, count…) y por las marcas @pcsphp-lee.',
            'notSeen' => $notSeen,
        ];
    }

    /**
     * module_off: lo que se apaga con un interruptor de módulo: su origen (el define y su línea), las rutas que declara su
     * clase *Routes, cada sitio guardado con lo que hay dentro, y lo que no ve.
     *
     * @param string $target La clave del interruptor (`PUBLICATIONS_MODULE`, `Clase::ENABLE`) o el nombre del módulo
     *                       (`Publications`, `PublicationsRoutes`).
     * @param ModuleSwitches|null $switches Los ya pedidos (para muchos seguidos); null, los de src/app.
     * @return array<string,mixed>|null null si no casa con ninguno; con varios, {target, candidates}.
     */
    public static function moduleOff(string $target, ?ModuleSwitches $switches = null): ?array
    {
        $switches ??= self::moduleSwitches();
        $modules = $switches->modules();
        $target = trim($target);
        $key = isset($modules[$target]) ? $target : null;
        if ($key === null) {
            $candidates = [];
            $wanted = strtolower(preg_replace('/Routes$/i', '', ltrim($target, '\\')) ?? '');
            foreach ($modules as $name => $module) {
                $class = is_string($module['routesClass'] ?? null) ? $module['routesClass'] : '';
                $short = strtolower(preg_replace('/Routes$/', '', substr((string) strrchr('\\' . $class, '\\'), 1)) ?? '');
                if (strcasecmp((string) $name, $target) === 0 || ($wanted !== '' && ($short === $wanted || strtolower(preg_replace('/Routes$/', '', $class) ?? '') === $wanted))) {
                    $candidates[] = (string) $name;
                }
            }
            if ($candidates === []) {
                return null;
            }
            if (count($candidates) > 1) {
                return ['target' => $target, 'candidates' => $candidates];
            }
            $key = $candidates[0];
        }
        $module = $modules[$key];
        $sites = (array) ($module['sites'] ?? []);
        $unseen = array_values(array_filter($switches->unseen(), fn(array $item): bool => ($item['constant'] ?? null) === $key));
        return [
            'switch' => $key,
            'routesClass' => $module['routesClass'] ?? null,
            'declaredAt' => $module['declaredAt'] ?? null,
            'origin' => $module['origin'] ?? null,
            'enabled' => $module['enabled'] ?? null,
            'alsoOff' => $module['alsoOff'] ?? [],
            'accessors' => $module['accessors'] ?? [],
            'routes' => self::limited((array) ($module['routes'] ?? [])),
            'registered' => is_array($module['registered'] ?? null) ? self::limited($module['registered']) : null,
            'sites' => self::limited($sites),
            'unseen' => $unseen,
            'genericReads' => $switches->genericReads(),
            'precision' => 'R4: por tokens, sin ejecutar. Un sitio es un if (y su else), una condición con && o ||, un ternario o un return temprano que lee el interruptor (el define, una Clase::ENABLE que lo copia o un método que lo devuelve); polaridad «encendido» o «apagado»: se ejecuta SOLO si. Las rutas: las de la carpeta de su clase *Routes y las de sus sitios; registered, las registradas que PermissionModel une con esa clase. swapEnabledForTesting no cambia las rutas registradas: se registran al arrancar.',
            'notSeen' => [
                'las lecturas del interruptor que no se clasifican (una variable que lo guarda, constant(\'…\'), un argumento de una llamada desconocida) van en unseen',
                'constant() con un nombre calculado («{$clase}::ENABLE») no se ve',
                'los subinterruptores (ENABLE_* de APIRoutes) no son módulos: no salen aquí',
                'genericReads: las lecturas de la ENABLE de una clase calculada (constant("{$clase}::ENABLE")) pueden ser de este interruptor o de cualquier otro',
            ],
        ];
    }

    /**
     * Las lecturas anotadas con `@pcsphp-lee <tabla>` (o `tabla.columna`), bien formadas, como lecturas de table_uses.
     *
     * @param string $table
     * @param array<string,array<int,array<string,mixed>>>|null $marks archivo => sus marcas; null, las de src/app.
     * @return array<int,array{at:string,caller:?string,method:string,to:null,precision:string}>
     */
    public static function readMarksOf(string $table, ?array $marks = null): array
    {
        $reads = [];
        foreach ($marks ?? AtlasMarks::collect(AtlasStore::app()) as $file => $fileMarks) {
            foreach ($fileMarks as $mark) {
                if (($mark['type'] ?? '') !== 'lee' || ($mark['error'] ?? null) !== null) {
                    continue;
                }
                foreach ((array) ($mark['values'] ?? []) as $value) {
                    if (explode('.', (string) $value, 2)[0] === $table) {
                        $symbol = $mark['symbol'] ?? null;
                        $reads[] = ['at' => $file . ':' . (int) ($mark['line'] ?? 0), 'caller' => is_string($symbol) ? $symbol : null, 'method' => '@pcsphp-lee ' . $value, 'to' => null, 'precision' => CallGraph::ANNOTATED];
                    }
                }
            }
        }
        return $reads;
    }

    /**
     * writes: lo que escribe un símbolo (y lo que llama, por aristas exactas o anotadas) o, para una ruta, todo lo que escribe
     * su árbol hasta profundidad 3, también por los eventos que emite y lo que encola. Las closures que atienden un evento,
     * una cola o una tarea no son de quien las registra; cada sitio sale una vez por tabla y operación.
     *
     * @param string $target Un id de símbolo o un nombre de ruta.
     * @return array<string,mixed>|null null si no es ninguna de las dos cosas.
     */
    public static function writes(string $target): ?array
    {
        $graph = AtlasStore::app()->graph();
        $notSeen = [];
        $route = null;
        $start = $graph->canonicalId($target) ?? $graph->canonicalId('\\' . ltrim($target, '\\'));
        $depth = 4;
        if ($start === null) {
            $registry = get_routes();
            if (!is_array($registry) || !isset($registry[$target])) {
                return null;
            }
            $route = $target;
            $depth = 3;
            $start = self::routeHandler($registry[$target]['controller'] ?? null, $notSeen);
        }
        //Una clase no escribe: lo hacen sus métodos. Se recorre cada uno (si no, solo saldría lo de sus closures).
        $starts = $start === null ? [] : [$start];
        $startSymbol = $start !== null ? $graph->symbol($start) : null;
        if ($startSymbol !== null && in_array($startSymbol['kind'] ?? '', SymbolIndex::TYPE_KINDS, true)) {
            $starts = array_values(array_filter($graph->membersOf($start), fn(string $member): bool => ($graph->symbol($member)['kind'] ?? '') === SymbolIndex::KIND_METHOD));
        }
        $callbacks = Flow::callbackIds(self::flowSources());
        $sinks = [];
        foreach ($starts as $one) {
            array_push($sinks, ...self::writeSinks()->writesFrom($one, $depth, $callbacks));
        }
        $byTable = [];
        $taken = [];
        $direct = [];
        foreach ($sinks as $sink) {
            $at = $sink['file'] . ':' . $sink['line'];
            foreach (is_array($sink['tables'] ?? null) && $sink['tables'] !== [] ? $sink['tables'] : [$sink['table'] ?? WriteSinks::NO_TABLE] as $sinkTable) {
                if (isset($taken[$at . '|' . $sink['operation'] . '|' . $sinkTable])) {
                    continue;
                }
                $taken[$at . '|' . $sink['operation'] . '|' . $sinkTable] = true;
                $direct[$at . '|' . $sink['operation']] = true;
                $byTable[(string) $sinkTable][] = ['at' => $at, 'operation' => $sink['operation'], 'precision' => $sink['precision'], 'caller' => $sink['caller'], 'via' => $sink['via'] ?? [], 'why' => $sink['why'] ?? null, 'through' => Flow::VIA_CALL];
            }
        }
        ksort($byTable);
        $unseen = [];
        //Lo sin ver de todo lo visitado (con sus closures), no solo de los que escriben.
        $visited = [];
        foreach ($starts as $one) {
            $visited += array_flip(self::writeSinks()->visitedFrom($one, $depth, $callbacks));
        }
        foreach (self::writeSinks()->unseen() as $item) {
            if (isset($visited[(string) ($item['caller'] ?? '')])) {
                $unseen[] = $item;
            }
        }
        //R6b: una ruta escribe también lo que hacen los escuchadores de sus eventos y los manejadores de su cola.
        //Por escritura (sitio y operación), como Flow, no por fila de tabla.
        $throughWrites = [];
        if ($route !== null) {
            $flowWrites = Flow::writesThroughEvents($route, self::flowSources());
            foreach ((array) ($flowWrites['tables'] ?? []) as $table => $rows) {
                foreach ((array) $rows as $row) {
                    if (!is_array($row) || ($row['through'] ?? Flow::VIA_CALL) === Flow::VIA_CALL) {
                        continue;
                    }
                    $key = (string) ($row['at'] ?? '') . '|' . (string) ($row['operation'] ?? '');
                    if (isset($taken[$key . '|' . $table])) {
                        continue;
                    }
                    $taken[$key . '|' . $table] = true;
                    if (!isset($direct[$key])) {
                        $throughWrites[$key] = true;
                    }
                    $byTable[(string) $table][] = ['at' => $row['at'] ?? null, 'operation' => $row['operation'] ?? null, 'precision' => $row['precision'] ?? null, 'caller' => $row['caller'] ?? null, 'via' => [], 'why' => $row['why'] ?? null, 'through' => $row['through']];
                }
            }
            ksort($byTable);
            foreach ((array) ($flowWrites['notSeen'] ?? []) as $item) {
                if (is_string($item) && str_contains($item, Flow::CUT_EVENT)) {
                    $notSeen[] = $item;
                }
            }
        }
        $throughEvents = count($throughWrites);
        $notSeen[] = 'llamadas por nombre o dinámicas del camino no se siguen: lo que escriban por ahí no sale (ver symbol de cada método)';
        if ($unseen !== []) {
            $notSeen[] = count($unseen) . ' escritura(s) posibles sin ver en los símbolos que escriben (receptor o SQL que no se resuelven): van en unseen';
        }
        if ($route === null) {
            $notSeen[] = 'las closures que atienden un evento, una cola o una tarea no son de quien las registra: lo que escriben sale en flow del evento (o en writes de una ruta que lo emite)';
        }
        return [
            'target' => $target,
            'route' => $route,
            'start' => $start,
            'depth' => $depth,
            'tables' => $byTable,
            'total' => count($direct) + $throughEvents,
            'throughEvents' => $throughEvents,
            'unseen' => $unseen,
            'precision' => 'R3: los sumideros de escritura del símbolo y de lo que llama por aristas exactas o anotadas (y sus closures, salvo las que atienden un evento, una cola o una tarea); «via» da el camino. Una ruta sigue además los eventos que emite y lo que encola (R6b, Flow): «through» dice si cada escritura llega por una llamada, un evento, la cola o una tarea, y cada sitio sale una vez por tabla y operación. Precisión de cada uno: exacta (método del mapper), sql (INSERT, UPDATE, DELETE, REPLACE o TRUNCATE con tabla resuelta), dinámica (tabla sin resolver) o anotada (@pcsphp-escribe).',
            'notSeen' => $notSeen,
        ];
    }

    /**
     * El id del método o de la closure que atiende una ruta, o null con el motivo en $notSeen.
     *
     * @param mixed $controller
     * @param string[] $notSeen
     * @return string|null
     */
    private static function routeHandler(mixed $controller, array &$notSeen): ?string
    {
        $graph = AtlasStore::app()->graph();
        if (is_string($controller) && preg_match('/^([\w\\\\]+)::?(\w+)$/', $controller, $match) === 1) {
            $id = $graph->canonicalId($match[1] . '::' . $match[2]);
            if ($id === null) {
                $typeID = $graph->typeId($match[1]);
                $id = $typeID !== null ? $graph->findMethod($typeID, $match[2]) : null;
            }
            if ($id === null) {
                $notSeen[] = 'el método que atiende la ruta no está en el índice: ' . $controller;
            }
            return $id;
        }
        if ($controller instanceof \Closure) {
            //Reflexión sobre la closure ya registrada: archivo y línea, sin ejecutarla.
            $reflection = new \ReflectionFunction($controller);
            $src = rtrim(str_replace('\\', '/', basepath('')), '/');
            $file = str_replace('\\', '/', (string) $reflection->getFileName());
            $id = str_starts_with($file, $src . '/') ? $graph->canonicalId(mb_substr($file, mb_strlen($src) + 1) . ':' . $reflection->getStartLine()) : null;
            if ($id === null) {
                $notSeen[] = 'la closure que atiende la ruta no está en el índice: ' . $file . ':' . $reflection->getStartLine();
            }
            return $id;
        }
        $notSeen[] = 'el controlador de la ruta no es «Clase:metodo» ni una closure';
        return null;
    }

    /**
     * Antes de contestar (el MCP vive mucho): pone el índice al día con el disco y, si algo cambió, olvida lo calculado
     * por R1 (sus líneas saldrían viejas). Devuelve lo que hizo la pasada.
     *
     * @param array<string,string>|null $current El sha1 del árbol ya medido en esta pregunta; null, se mide.
     * @return array<string,mixed>
     */
    public static function freshen(?array $current = null): array
    {
        $run = AtlasStore::app()->refresh(false, $current);
        if ($run['reindexed'] > 0 || $run['removed'] > 0) {
            TokenIndex::reset();
            RouteDeclarations::reset();
            PermissionModel::reset();
        }
        return $run;
    }

    /**
     * route_explain: de dónde sale el permiso de una ruta para uno o todos los tipos con rol, y cómo se cambia.
     *
     * @param string $route
     * @param int|string|null $userType Número o nombre de rol; null, todos.
     * @return array<string,mixed>|null null si la ruta no existe.
     */
    public static function routeExplain(string $route, int|string|null $userType = null): ?array
    {
        $registry = get_routes();
        if (!is_array($registry) || !isset($registry[$route])) {
            return null;
        }
        $entry = $registry[$route];
        $located = RouteDeclarations::get()->located($route);
        $notSeen = [];
        if ($located === null) {
            $notSeen[] = 'la declaración: ' . (RouteDeclarations::get()->notLocated()[$route] ?? 'no se localizó');
        } elseif (!$located['verified']) {
            $notSeen[] = 'los roles de la declaración no se pudieron evaluar (' . (string) $located['roles']['reason'] . '): la unión es por nombre, sin verificar por valor';
        }
        if ($located !== null && $located['symbolVerified'] === false) {
            $notSeen[] = 'la constante de los roles: ' . (string) $located['symbolNote'] . '; el sitio que se da es el de la declaración';
        }
        $roles = null;
        if ($located !== null) {
            $symbol = $located['roles']['symbol'];
            $roles = [
                'text' => $located['roles']['text'],
                'kind' => $located['roles']['kind'],
                'symbol' => $symbol,
                'at' => $located['roles']['at']['file'] . ':' . $located['roles']['at']['line'],
                'value' => $located['roles']['value'],
                'usedByRoutes' => $symbol !== null ? self::routesUsing($symbol) : null,
            ];
        }
        $codes = [];
        if ($userType === null) {
            $codes = array_map(fn(array $role): int => (int) $role['code'], Roles::getRoles());
        } else {
            $role = Roles::getRole(is_string($userType) && ctype_digit($userType) ? (int) $userType : $userType);
            if (!is_array($role)) {
                return ['route' => $route, 'error' => "no hay ningún tipo de usuario con rol «{$userType}»"];
            }
            $codes = [(int) $role['code']];
        }
        $types = [];
        foreach ($codes as $code) {
            $explained = PermissionModel::explain($route, $code);
            if ($explained === null) {
                continue;
            }
            $role = Roles::getRole($code);
            $types[] = [
                'userType' => $code,
                'name' => is_array($role) ? $role['name'] : null,
                'granted' => $explained['granted'],
                'ways' => $explained['ways'],
                'changePoints' => ChangePoints::for($route, $code, $explained),
            ];
        }
        $method = $entry['method'] ?? null;
        $requireLogin = (bool) ($entry['require_login'] ?? false);
        $anonymous = $requireLogin
            ? ['enters' => false, 'detail' => 'require_login: sin sesión, el acceso la deniega antes de mirar los roles']
            : ['enters' => true, 'detail' => ($entry['roles_allowed'] ?? []) === [] ? 'ruta pública' : 'sin require_login: rolesAllowed concede a esos tipos, pero no restringe; un visitante sin sesión entra (a menos que el controlador lo frene)'];
        return [
            'route' => $route,
            'method' => is_array($method) ? implode('|', $method) : $method,
            'pattern' => $entry['route'] ?? null,
            'requireLogin' => $requireLogin,
            'anonymous' => $anonymous,
            'rolesRegistered' => RouteDeclarations::filteredRoles($entry['roles_allowed'] ?? []),
            'declaration' => $located !== null ? ['at' => $located['file'] . ':' . $located['line'], 'class' => $located['class'], 'joinedBy' => $located['via'], 'verifiedByValue' => $located['verified'], 'verifiedBySymbol' => $located['symbolVerified']] : null,
            'roles' => $roles,
            'types' => $types,
            'narrowings' => PermissionModel::narrowings($route),
            'precision' => self::PRECISION,
            'notSeen' => $notSeen,
        ];
    }

    /**
     * symbol_uses (R1: constantes de clase): dónde se declara, su valor, su comentario, sus usos y las rutas que la usan.
     *
     * @param string $symbol `Clase\Completa::NOMBRE`
     * @return array<string,mixed>|null null si no es una constante de clase conocida.
     */
    public static function symbolUses(string $symbol): ?array
    {
        return self::constantUses($symbol) ?? self::symbolUsesOfCode($symbol);
    }

    /**
     * symbol_uses de una constante de clase (R1).
     *
     * @param string $symbol `Clase\Completa::NOMBRE`
     * @return array<string,mixed>|null null si no es una constante de clase conocida.
     */
    private static function constantUses(string $symbol): ?array
    {
        $symbol = ltrim(trim($symbol), '\\');
        if (preg_match('/^([\w\\\\]+)::(\w+)$/', $symbol, $match) !== 1) {
            return null;
        }
        //Solo lo que src/app declara o ya está cargado: un nombre recibido no se autocarga, porque cargar un archivo es ejecutarlo.
        $index = TokenIndex::get();
        if (!$index->declaresClass($match[1]) && !class_exists($match[1], false) && !interface_exists($match[1], false) && !enum_exists($match[1], false)) {
            return null;
        }
        if (!class_exists($match[1]) && !interface_exists($match[1]) && !enum_exists($match[1])) {
            return null;
        }
        try {
            $reflection = new \ReflectionClassConstant($match[1], $match[2]);
        } catch (\ReflectionException) {
            return null;
        }
        $symbol = $reflection->getDeclaringClass()->getName() . '::' . $match[2];
        $declared = $index->constant($symbol);
        ['value' => $value, 'note' => $valueNote] = self::constantValueShown($reflection, $index);
        $routes = [];
        foreach (RouteDeclarations::get()->allLocated() as $name => $entry) {
            if ($entry['roles']['symbol'] === $symbol) {
                $routes[] = ['route' => $name, 'at' => $entry['file'] . ':' . $entry['line']];
            }
        }
        //También los escritos a través de una subclase (`Hija::NOMBRE`, `self::NOMBRE` en la hija): la constante es la misma.
        $declaring = $reflection->getDeclaringClass()->getName();
        $uses = [];
        foreach ($index->constantUsesByName($match[2]) as $class => $classUses) {
            $same = $class === $declaring || ($index->declaresClass($class) && is_subclass_of($class, $declaring));
            foreach ($same ? $classUses : [] as $use) {
                $uses[] = ['at' => $use['file'] . ':' . $use['line'], 'context' => $use['context'], 'writtenAs' => $class . '::' . $match[2]];
            }
        }
        return [
            'symbol' => $symbol,
            'declaredAt' => $declared !== null ? $declared['file'] . ':' . $declared['line'] : null,
            'owner' => $declared !== null ? ChangePoints::owner($declared['file']) : null,
            'value' => $value,
            'valueNote' => $valueNote,
            'comment' => $declared['comment'] ?? '',
            'uses' => $uses,
            'routes' => $routes,
            'precision' => 'usos escritos como Clase::NOMBRE, self:: o static:: en src/app sin vendor, pruebas ni caché; las rutas, las localizadas cuyos roles salen de esta constante (también a través de una variable). No ve constant() ni nombres construidos.',
        ];
    }

    /**
     * El valor de una constante de clase como lo enseña symbol_uses, o por qué no se enseña: no se declara en el índice,
     * su nombre es de secreto, su valor escrito nombra un secreto (`= self::API_KEY`) o tiene forma de credencial. Lo que se
     * esconde por la declaración no se evalúa (getValue() ejecuta el inicializador).
     *
     * @param \ReflectionClassConstant $reflection
     * @param TokenIndex $index
     * @return array{value:mixed,note:?string}
     */
    public static function constantValueShown(\ReflectionClassConstant $reflection, TokenIndex $index): array
    {
        $name = $reflection->getName();
        $declared = $index->constant($reflection->getDeclaringClass()->getName() . '::' . $name);
        if ($declared === null) {
            return ['value' => null, 'note' => 'no se enseña: la constante no se declara en src/app'];
        }
        if (AtlasSecrets::constantName($name)) {
            return ['value' => null, 'note' => 'no se enseña: su nombre parece el de un secreto'];
        }
        if (Expression::declarationNamesSecret($index->file($declared['file'])['tokens'] ?? [], $declared['line'], $name)) {
            return ['value' => null, 'note' => 'no se enseña: su valor escrito nombra una constante con nombre de secreto'];
        }
        $value = $reflection->getValue();
        return AtlasSecrets::credentialLike($value) ? ['value' => null, 'note' => 'no se enseña: tiene forma de credencial'] : ['value' => $value, 'note' => null];
    }

    /**
     * symbol: la declaración entera de un símbolo, sus miembros si es un tipo, quién lo llama y a quién llama.
     *
     * @param string $id `Clase\Completa`, `Clase::metodo`, `Clase::$propiedad`, `Clase::CONSTANTE`, `\funcion` o
     * `archivo:línea` para lo anónimo.
     * @return array<string,mixed>|null null si no se indexa.
     */
    public static function symbol(string $id): ?array
    {
        $graph = AtlasStore::app()->graph();
        $canonical = $graph->canonicalId($id) ?? $graph->canonicalId('\\' . ltrim($id, '\\'));
        if ($canonical === null) {
            return null;
        }
        $symbol = $graph->symbol($canonical) ?? [];
        $members = [];
        foreach ($graph->membersOf($canonical) as $member) {
            $data = $graph->symbol($member) ?? [];
            $members[] = ['id' => $member, 'kind' => $data['kind'] ?? null, 'at' => ($data['file'] ?? '') . ':' . ($data['line'] ?? ''), 'modifiers' => $data['modifiers'] ?? [], 'summary' => $data['summary'] ?? ''];
        }
        $callers = $graph->callers($canonical);
        $callees = $graph->callees($canonical);
        $notSeen = [];
        $dynamic = count(array_filter($callees, fn(array $edge): bool => $edge['precision'] === CallGraph::DYNAMIC));
        if ($dynamic > 0) {
            $notSeen[] = "{$dynamic} llamada(s) dinámica(s) desde aquí: su destino lo da una variable";
        }
        if (($symbol['kind'] ?? '') === SymbolIndex::KIND_METHOD) {
            $notSeen[] = 'las llamadas «por nombre» que lo tienen de candidato van en callers con su número de candidatos: pueden ir a otro método con el mismo nombre';
        }
        $declaration = $symbol;
        unset($declaration['file']);
        return [
            'id' => $canonical,
            'at' => ($symbol['file'] ?? '') . ':' . ($symbol['line'] ?? ''),
            'endAt' => ($symbol['file'] ?? '') . ':' . ($symbol['endLine'] ?? ''),
            'owner' => isset($symbol['file']) ? ChangePoints::owner((string) $symbol['file']) : null,
            'declaration' => $declaration,
            'members' => self::limited($members),
            'subtypes' => in_array($symbol['kind'] ?? '', SymbolIndex::TYPE_KINDS, true) ? $graph->subtypes($canonical) : null,
            'callers' => self::limited(array_map([self::class, 'edgeView'], $callers)),
            'callees' => self::limited(array_map([self::class, 'edgeView'], $callees)),
            'precision' => self::SYMBOLS_PRECISION,
            'notSeen' => $notSeen,
        ];
    }

    /**
     * search: los símbolos cuyo id o resumen del docblock contiene el texto (sin distinguir mayúsculas).
     *
     * @param string $text
     * @param string|null $kind Un tipo de entidad (class, method, function…) para acotar.
     * @return array<string,mixed>
     */
    public static function search(string $text, ?string $kind = null): array
    {
        $needle = mb_strtolower(trim($text));
        $found = [];
        $total = 0;
        foreach (AtlasStore::app()->graph()->symbols() as $id => $symbol) {
            if ($kind !== null && ($symbol['kind'] ?? null) !== $kind) {
                continue;
            }
            if (!str_contains(mb_strtolower((string) $id), $needle) && !str_contains(mb_strtolower((string) ($symbol['summary'] ?? '')), $needle)) {
                continue;
            }
            $total++;
            if (count($found) < self::RESPONSE_LIMIT) {
                $found[] = ['id' => $id, 'kind' => $symbol['kind'] ?? null, 'at' => ($symbol['file'] ?? '') . ':' . ($symbol['line'] ?? ''), 'summary' => $symbol['summary'] ?? ''];
            }
        }
        return ['query' => $text, 'kind' => $kind, 'total' => $total, 'limit' => self::RESPONSE_LIMIT, 'truncated' => $total > count($found), 'results' => $found, 'precision' => 'subcadena sin distinguir mayúsculas sobre los ids y la primera frase del docblock de src/app (sin vendor, pruebas ni caché)'];
    }

    /**
     * atlas_status: la cobertura, la fecha y el commit de la última pasada guardada, y si estaban al día con el disco lo
     * guardado y la memoria de este proceso (después, los dos lo están).
     *
     * @return array<string,mixed>
     */
    public static function status(): array
    {
        $store = AtlasStore::app();
        //Una sola pasada de sha1: lo de antes, el refresco y lo guardado después miran el mismo árbol.
        $current = $store->currentHashes();
        $before = $store->check($current);
        //Lo guardado puede estar al día (otro proceso lo escribió) y la memoria no: se refresca como antes de toda respuesta.
        $run = self::freshen($current);
        $graph = $store->graph();
        $coverage = $graph->coverage();
        return [
            'upToDateBeforeAsking' => $before['upToDate'] && $run['reindexed'] === 0 && $run['removed'] === 0,
            'staleBeforeAsking' => ['changed' => $before['changed'], 'added' => $before['added'], 'removed' => $before['removed'], 'analyzerChanged' => $before['analyzerChanged'], 'reindexedInMemory' => $run['reindexed'], 'removedInMemory' => $run['removed']],
            'lastRun' => $store->lastRun(),
            'saved' => $store->check($current),
            'symbols' => $coverage['symbols'],
            'calls' => $coverage['calls'],
            'exactPercent' => self::exactPercent($coverage['calls']),
            'unindexed' => $graph->unindexed(),
            'precision' => self::SYMBOLS_PRECISION,
        ];
    }

    /**
     * El porcentaje de llamadas exactas o anotadas sobre las que tienen destino en src/app o podrían tenerlo (exactas,
     * anotadas, por nombre y dinámicas): las nativas y las externas no se pueden resolver más.
     *
     * @param array<string,int> $calls
     * @return float
     */
    public static function exactPercent(array $calls): float
    {
        //Una anotada (@pcsphp-llama) tiene su destino conocido: cuenta como resuelta.
        $resolved = ($calls[CallGraph::EXACT] ?? 0) + ($calls[CallGraph::ANNOTATED] ?? 0);
        $resolvable = $resolved + ($calls[CallGraph::BY_NAME] ?? 0) + ($calls[CallGraph::DYNAMIC] ?? 0);
        return $resolvable > 0 ? floor(10000 * $resolved / $resolvable) / 100 : 0.0;
    }

    /**
     * symbol_uses de un método, una función o una clase (lo de constantes es el de R1, idéntico).
     *
     * @param string $symbol
     * @return array<string,mixed>|null
     */
    private static function symbolUsesOfCode(string $symbol): ?array
    {
        $graph = AtlasStore::app()->graph();
        $id = $graph->canonicalId($symbol) ?? $graph->canonicalId('\\' . ltrim($symbol, '\\'));
        $data = $id !== null ? $graph->symbol($id) : null;
        if ($id === null || $data === null || !in_array($data['kind'] ?? '', [...SymbolIndex::TYPE_KINDS, SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION], true)) {
            return null;
        }
        $result = [
            'symbol' => $id,
            'kind' => $data['kind'],
            'declaredAt' => ($data['file'] ?? '') . ':' . ($data['line'] ?? ''),
            'owner' => ChangePoints::owner((string) ($data['file'] ?? '')),
        ];
        if (in_array($data['kind'], SymbolIndex::TYPE_KINDS, true)) {
            $edges = $graph->classEdges($id);
            $result['new'] = self::limited(array_map([self::class, 'edgeView'], array_values(array_filter($edges, fn(array $edge): bool => $edge['kind'] === 'new'))));
            $result['staticCalls'] = self::limited(array_map([self::class, 'edgeView'], array_values(array_filter($edges, fn(array $edge): bool => $edge['kind'] !== 'new'))));
            $constantUses = [];
            foreach ($graph->membersOf($id) as $member) {
                $memberData = $graph->symbol($member) ?? [];
                if (in_array($memberData['kind'] ?? '', [SymbolIndex::KIND_CONSTANT, SymbolIndex::KIND_CASE], true)) {
                    foreach (TokenIndex::get()->constantUses($member) as $use) {
                        $constantUses[] = ['constant' => $member, 'at' => $use['file'] . ':' . $use['line'], 'context' => $use['context']];
                    }
                }
            }
            $result['constantUses'] = self::limited($constantUses);
            $result['subtypes'] = $graph->subtypes($id);
        } else {
            $result['callers'] = self::limited(array_map([self::class, 'edgeView'], $graph->callers($id)));
        }
        $result['precision'] = self::SYMBOLS_PRECISION . ' Para una clase: sus new, sus Clase::metodo( (con self y static resueltos), los usos de sus constantes y casos, quién la extiende, la implementa o usa el trait.';
        return $result;
    }

    /**
     * Una arista tal como la ve quien consulta.
     *
     * @param array<string,mixed> $edge
     * @return array<string,mixed>
     */
    private static function edgeView(array $edge): array
    {
        $view = ['from' => $edge['from'], 'to' => $edge['to'], 'at' => $edge['at'], 'precision' => $edge['precision'], 'written' => $edge['written']];
        foreach (['candidateCount', 'candidates', 'reason', 'callable', 'targets', 'brokenMark'] as $key) {
            if (isset($edge[$key])) {
                $view[$key] = $edge[$key];
            }
        }
        return $view;
    }

    /**
     * Una lista con tope: los primeros RESPONSE_LIMIT, el total y si se cortó.
     *
     * @param array<int,mixed> $items
     * @param int $limit
     * @return array{total:int,limit:int,truncated:bool,items:array<int,mixed>}
     */
    private static function limited(array $items, int $limit = self::RESPONSE_LIMIT): array
    {
        return ['total' => count($items), 'limit' => $limit, 'truncated' => count($items) > $limit, 'items' => array_slice($items, 0, $limit)];
    }

    /**
     * Cuántas rutas localizadas toman sus roles de esa constante.
     *
     * @param string $symbol
     * @return int
     */
    public static function routesUsing(string $symbol): int
    {
        return count(array_filter(RouteDeclarations::get()->allLocated(), fn(array $entry): bool => $entry['roles']['symbol'] === $symbol));
    }

    /**
     * Las peticiones de texto de PHP de src/app (TextIndex), al día con el grafo.
     *
     * @return array<string,mixed>
     */
    public static function textRequests(): array
    {
        $graph = AtlasStore::app()->graph();
        if (self::$r5 === null || self::$r5['graph'] !== $graph) {
            //Un grafo nuevo es un árbol que cambió: el TokenIndex de Expression no puede ser el de antes (como r4()).
            if (self::$r5 !== null) {
                TokenIndex::reset();
            }
            $src = rtrim(str_replace('\\', '/', basepath('')), '/');
            //Las vistas dan el grupo de lo que piden con $langGroup («por vista», R6a).
            $views = self::views();
            self::$r5 = ['graph' => $graph, 'requests' => TextIndex::build($graph, $src, TokenIndex::get(), $views)];
        }
        return self::$r5['requests'];
    }

    /**
     * Las vistas de src/app (ViewIndex: quién pinta cada una y con qué), al día con el grafo. Se derivan del grafo (~1,2 s);
     * no se persisten.
     *
     * @return array<string,mixed>
     */
    public static function views(): array
    {
        $graph = AtlasStore::app()->graph();
        if (self::$views === null || self::$views['graph'] !== $graph) {
            //Como r4(): con un grafo nuevo, el TokenIndex de antes describe otro árbol.
            if (self::$views !== null) {
                TokenIndex::reset();
            }
            $src = rtrim(str_replace('\\', '/', basepath('')), '/');
            self::$views = ['graph' => $graph, 'index' => ViewIndex::build($graph, $src, TokenIndex::get())];
        }
        return self::$views['index'];
    }

    /**
     * R6b: las fuentes en caché de este proceso para Flow y el manual, para no rehacer ningún índice.
     *
     * @return array<string,mixed>
     */
    public static function flowSources(): array
    {
        return [
            'graph' => AtlasStore::app()->graph(),
            'tokens' => TokenIndex::get(),
            'views' => self::views(),
            'texts' => self::textRequests(),
            'events' => self::events(),
            'assets' => self::assets(),
            'config' => self::configIndex(),
            'writes' => self::writeSinks(),
        ];
    }

    /**
     * R6b, flow: el recorrido de una ruta, un símbolo, un evento o un flujo (Flow::trace), con las fuentes en caché.
     *
     * @param string $kind route, symbol, event o flujo.
     * @param string $target
     * @param int $depth
     * @return array<string,mixed>
     */
    public static function flow(string $kind, string $target, int $depth = Flow::DEFAULT_DEPTH): array
    {
        return Flow::trace($kind, $target, $depth, self::flowSources());
    }

    /**
     * R6b: las páginas del manual del código (AtlasManual), relativas a manual/.
     *
     * @return array<string,string>
     */
    public static function manualPages(): array
    {
        return AtlasManual::build(AtlasManual::collect(self::flowSources()));
    }

    /**
     * R6b: los emisores y escuchadores del despachador, la cola y las tareas programadas (EventIndex), con lo registrado al
     * arrancar leído sin invocar nada. Se deriva del grafo y se guarda por grafo.
     *
     * @return array<string,mixed>
     */
    public static function events(): array
    {
        $graph = AtlasStore::app()->graph();
        if (self::$events === null || self::$events['graph'] !== $graph) {
            if (self::$events !== null) {
                TokenIndex::reset();
            }
            $src = rtrim(str_replace('\\', '/', basepath('')), '/');
            self::$events = ['graph' => $graph, 'index' => EventIndex::build($graph, $src, TokenIndex::get(), EventIndex::live())];
        }
        return self::$events['index'];
    }

    /**
     * R6b: los activos que carga cada pantalla (AssetIndex), cotejados con las rutas registradas. Por grafo.
     *
     * @return array<string,mixed>
     */
    public static function assets(): array
    {
        $graph = AtlasStore::app()->graph();
        if (self::$assets === null || self::$assets['graph'] !== $graph) {
            if (self::$assets !== null) {
                TokenIndex::reset();
            }
            $src = rtrim(str_replace('\\', '/', basepath('')), '/');
            $routes = get_routes();
            self::$assets = ['graph' => $graph, 'index' => AssetIndex::build($graph, $src, TokenIndex::get(), is_array($routes) ? $routes : null)];
        }
        return self::$assets['index'];
    }

    /**
     * R6b: las vistas que asignan $mode o $format y los sitios que pasan esas claves (ViewReserved, solo INFO). Por grafo.
     *
     * @return array<string,mixed>
     */
    public static function viewReserved(): array
    {
        $graph = AtlasStore::app()->graph();
        if (self::$viewReserved === null || self::$viewReserved['graph'] !== $graph) {
            self::$viewReserved = ['graph' => $graph, 'index' => ViewReserved::build(self::views())];
        }
        return self::$viewReserved['index'];
    }

    /**
     * view: una vista del índice (por su archivo), las que pinta `render('nombre')` en una clase indexada (por su nombre y
     * su clase, como lo escribe quien llama) o las que pinta el método que atiende una ruta por el grafo (con sus
     * parciales). Para cada una: quién la pinta, con qué datos, qué usa sin atar, sus @var, sus parciales, el grupo de sus
     * textos y lo no visto. Solo archivos del índice y clases indexadas: nada se carga ni se autocarga.
     *
     * @param string|null $file
     * @param string|null $name Con $class.
     * @param string|null $class
     * @param string|null $route
     * @param array<string,mixed>|null $index Lo de views(); null, el de src/app.
     * @param array<string,mixed>|null $requests Lo de textRequests(); null, el de src/app.
     * @return array<string,mixed> Con `error` si la entrada no es del índice.
     */
    public static function view(?string $file = null, ?string $name = null, ?string $class = null, ?string $route = null, ?array $index = null, ?array $requests = null): array
    {
        $index ??= self::views();
        $graph = AtlasStore::app()->graph();
        $views = (array) $index['views'];
        $found = [];
        $notSeen = [];
        $query = ['file' => $file, 'name' => $name, 'class' => $class, 'route' => $route];
        if ($file !== null) {
            $wanted = ltrim(str_replace('\\', '/', trim($file)), '/');
            $wanted = str_starts_with($wanted, 'src/') ? mb_substr($wanted, 4) : $wanted;
            if (!isset($views[$wanted])) {
                return ['query' => $query, 'error' => "«{$file}» no es una vista del índice (app/view, las carpetas Views/ y lo que algún sitio pinta); solo se contesta sobre archivos del índice."];
            }
            $found[$wanted] = ['depth' => 0, 'via' => []];
        } elseif ($name !== null && $class !== null) {
            //Solo una clase que src/app declara, por el grafo: nada se autocarga.
            $type = $graph->typeId($class);
            if ($type === null) {
                return ['query' => $query, 'error' => "«{$class}» no es un tipo que declare src/app; solo se contesta sobre clases indexadas (nada se carga)."];
            }
            $wantedName = trim($name);
            foreach ((array) $index['sites'] as $site) {
                $owner = explode('::', (string) $site['symbol'])[0];
                $sameName = in_array((string) $site['name'], [$wantedName, $wantedName . '.php'], true) || str_ends_with((string) ($site['resolved'] ?? ''), '/' . ltrim($wantedName, '/') . '.php');
                if ($sameName && (strcasecmp((string) ($site['receiverClass'] ?? ''), $type) === 0 || strcasecmp($owner, $type) === 0)) {
                    if (is_string($site['resolved']) && isset($views[$site['resolved']])) {
                        $found[$site['resolved']] ??= ['depth' => 0, 'via' => []];
                        $found[$site['resolved']]['via'][] = $site['id'];
                    } else {
                        $notSeen[] = (string) $site['file'] . ':' . (string) $site['line'] . ': ' . (string) ($site['reason'] ?? 'la vista no se resuelve');
                    }
                }
            }
            if ($found === [] && $notSeen === []) {
                return ['query' => $query, 'error' => "Ningún sitio de {$type} (ni con ese receptor) pinta «{$wantedName}»."];
            }
        } elseif ($route !== null) {
            $registry = get_routes();
            if (!is_array($registry) || !isset($registry[$route])) {
                return ['query' => $query, 'error' => "No hay ninguna ruta registrada con el nombre «{$route}»."];
            }
            $handler = self::routeHandler($registry[$route]['controller'] ?? null, $notSeen);
            if ($handler !== null) {
                foreach (self::sitesFrom($graph, $index, $handler) as $site) {
                    if (is_string($site['resolved']) && isset($views[$site['resolved']])) {
                        $found[$site['resolved']] ??= ['depth' => 0, 'via' => []];
                        $found[$site['resolved']]['via'][] = $site['id'];
                    } else {
                        $notSeen[] = (string) $site['file'] . ':' . (string) $site['line'] . ': ' . (string) ($site['reason'] ?? 'la vista no se resuelve');
                    }
                }
            }
            $notSeen[] = 'las vistas que pinta lo que el método llama por nombre o de forma dinámica no salen (se siguen las aristas exactas y anotadas hasta profundidad ' . AtlasMarkdown::TREE_DEPTH . ')';
        } else {
            return ['query' => $query, 'error' => 'Pide «file», «name» con «class», o «route».'];
        }
        $requests ??= self::textRequests();
        $results = [];
        foreach (array_slice($found, 0, self::VIEW_LIMIT, true) as $viewFile => $how) {
            $results[] = ['file' => (string) $viewFile, 'reachedBy' => array_values(array_unique($how['via']))] + self::viewExplain($index, (string) $viewFile, $requests);
        }
        //Lo que pintan a su vez, sin explicar (cada una se pide con «file»): una cabecera común pesa cientos de sitios.
        $nested = [];
        foreach (array_diff_key(self::withPartials($index, $found), $found) as $viewFile => $how) {
            $nested[] = ['file' => (string) $viewFile, 'depth' => $how['depth'], 'reachedBy' => array_values(array_unique($how['via']))];
        }
        return [
            'query' => $query,
            'total' => count($found),
            'limit' => self::VIEW_LIMIT,
            'truncated' => count($found) > self::VIEW_LIMIT,
            'views' => $results,
            'nested' => self::limited($nested, self::VIEW_ITEMS_LIMIT),
            'precision' => self::VIEWS_PRECISION,
            'notSeen' => [...array_values(array_unique($notSeen)), 'los sitios dinámicos de toda la app: ' . count((array) $index['unresolved']) . ' (con su motivo en cada vista que los tiene)'],
        ];
    }

    /**
     * Los sitios que pintan desde un símbolo y lo que alcanza por aristas exactas o anotadas (y sus closures).
     *
     * @param CallGraph $graph
     * @param array<string,mixed> $index
     * @param string $start
     * @return array<int,array<string,mixed>>
     */
    private static function sitesFrom(CallGraph $graph, array $index, string $start): array
    {
        $seen = [$start => true];
        $level = [$start];
        for ($depth = 0; $depth < AtlasMarkdown::TREE_DEPTH && $level !== []; $depth++) {
            $next = [];
            foreach ($level as $one) {
                foreach ($graph->callees($one) as $edge) {
                    if (!in_array($edge['precision'] ?? null, [CallGraph::EXACT, CallGraph::ANNOTATED], true)) {
                        continue;
                    }
                    $targets = is_array($edge['targets'] ?? null) && $edge['targets'] !== [] ? array_map('strval', $edge['targets']) : (is_string($edge['to'] ?? null) ? [$edge['to']] : []);
                    foreach ($targets as $to) {
                        if (!isset($seen[$to]) && $graph->symbol($to) !== null) {
                            $seen[$to] = true;
                            $next[] = $to;
                        }
                    }
                }
            }
            $level = $next;
        }
        $ranges = [];
        foreach (array_keys($seen) as $id) {
            $symbol = $graph->symbol((string) $id);
            //Una arista a una clase (un `new` sin constructor) no la recorre entera: solo cuentan los cuerpos que se ejecutan.
            if ($symbol !== null && in_array($symbol['kind'] ?? null, [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION, SymbolIndex::KIND_CLOSURE], true)) {
                $ranges[(string) $symbol['file']][] = [(int) $symbol['line'], (int) ($symbol['endLine'] ?? $symbol['line'])];
            }
        }
        $sites = [];
        foreach ((array) $index['sites'] as $site) {
            $inside = isset($seen[(string) $site['symbol']]);
            //Una closure dentro de un método visitado pinta desde él.
            foreach ($ranges[(string) $site['file']] ?? [] as [$from, $to]) {
                $inside = $inside || ((int) $site['line'] >= $from && (int) $site['line'] <= $to);
            }
            if ($inside) {
                $sites[] = $site;
            }
        }
        return $sites;
    }

    /**
     * Añade a las vistas halladas sus parciales e include resueltos, con su profundidad, hasta ViewIndex::MAX_DEPTH.
     *
     * @param array<string,mixed> $index
     * @param array<string,array{depth:int,via:string[]}> $found
     * @return array<string,array{depth:int,via:string[]}>
     */
    private static function withPartials(array $index, array $found): array
    {
        $byFile = [];
        foreach ((array) $index['sites'] as $site) {
            $byFile[(string) $site['file']][] = $site;
        }
        $level = array_keys($found);
        for ($depth = 1; $depth <= ViewIndex::MAX_DEPTH && $level !== []; $depth++) {
            $next = [];
            foreach ($level as $file) {
                foreach ($byFile[$file] ?? [] as $site) {
                    $resolved = $site['resolved'];
                    if (!is_string($resolved) || !isset($index['views'][$resolved])) {
                        continue;
                    }
                    if (!isset($found[$resolved])) {
                        $found[$resolved] = ['depth' => $depth, 'via' => []];
                        $next[] = $resolved;
                    }
                    if ($found[$resolved]['depth'] > 0) {
                        $found[$resolved]['via'][] = (string) $site['id'];
                    }
                }
            }
            $level = $next;
        }
        return $found;
    }

    /**
     * Lo que view dice de una vista del índice: quién la pinta, con qué datos (el valor solo si es un literal o una constante
     * resuelta y no tiene nombre ni forma de secreto), qué usa sin atar, sus @var, sus parciales, el grupo de sus textos y lo
     * no visto. Nunca su cuerpo.
     *
     * @param array<string,mixed> $index Lo de views().
     * @param string $file Una clave de $index['views'].
     * @param array<string,mixed> $requests Lo de textRequests().
     * @return array<string,mixed>
     */
    public static function viewExplain(array $index, string $file, array $requests): array
    {
        $view = (array) ($index['views'][$file] ?? []);
        $sitesById = [];
        foreach ((array) $index['sites'] as $site) {
            $sitesById[(string) $site['id']] = $site;
        }
        $renderedBy = [];
        foreach (array_unique(array_map('strval', (array) ($view['renderedBy'] ?? []))) as $id) {
            $site = $sitesById[$id] ?? null;
            if ($site === null) {
                continue;
            }
            $renderedBy[] = array_filter([
                'site' => $id,
                'at' => $site['file'] . ':' . $site['line'],
                'symbol' => $site['symbol'],
                'family' => $site['family'],
                'precision' => $site['precision'],
                'receiverClass' => $site['receiverClass'] ?? null,
                'written' => $site['name'] ?? null,
                'alternative' => $site['resolved'] !== $file ? 'la vista que llama la pintan varios: este archivo es una de sus resoluciones' : null,
                'via' => $site['via'] ?? null,
                'dataReason' => $site['dataReason'] ?? null,
            ], fn(mixed $value): bool => $value !== null);
        }
        $data = [];
        foreach ((array) ($index['bound'][$file] ?? []) as $variable => $entries) {
            foreach ((array) $entries as $entry) {
                $one = ['variable' => (string) $variable, 'from' => $entry['from'] ?? null, 'at' => $entry['at'] ?? null, 'site' => $entry['site'] ?? null];
                if (array_key_exists('value', (array) $entry)) {
                    $one['value'] = self::viewValue((string) $variable, $entry['value']);
                }
                foreach (['symbol', 'class', 'overridden', 'conditional'] as $key) {
                    if (isset($entry[$key])) {
                        $one[$key] = $entry[$key];
                    }
                }
                $data[] = $one;
            }
        }
        $bound = array_map('strval', array_keys((array) ($index['bound'][$file] ?? [])));
        $unbound = array_values(array_diff(array_map('strval', (array) ($view['uses'] ?? [])), $bound));
        $partials = [];
        foreach ((array) ($view['partials'] ?? []) as $id) {
            $site = $sitesById[(string) $id] ?? null;
            if ($site !== null) {
                $partials[] = array_filter(['at' => $site['file'] . ':' . $site['line'], 'family' => $site['family'], 'written' => $site['name'] ?? null, 'resolved' => $site['resolved'], 'exists' => $site['exists'], 'precision' => $site['precision'], 'reason' => $site['reason'] ?? null], fn(mixed $value): bool => $value !== null);
            }
        }
        $texts = ['byGroup' => [], 'dynamic' => []];
        foreach ((array) ($requests['requests'] ?? []) as $request) {
            if (($request['file'] ?? null) !== $file) {
                continue;
            }
            $key = is_string($request['key'] ?? null) ? $request['key'] : null;
            if (in_array($request['precision'], TextIndex::RESOLVED, true) && is_string($request['group'] ?? null)) {
                foreach ((array) ($request['groups'] ?? [$request['group']]) as $group) {
                    $texts['byGroup'][(string) $group][] = array_filter(['key' => $key ?? (!empty($request['whole']) ? '(el grupo entero)' : null), 'line' => $request['line'], 'precision' => $request['precision']], fn(mixed $value): bool => $value !== null);
                }
            } else {
                $texts['dynamic'][] = ['line' => $request['line'], 'key' => $key, 'precision' => $request['precision'], 'reason' => $request['reason'] ?? null];
            }
        }
        ksort($texts['byGroup'], \SORT_STRING);
        $texts['byGroup'] = array_map(fn(array $items): array => self::limited($items, self::VIEW_ITEMS_LIMIT), $texts['byGroup']);
        $texts['dynamic'] = self::limited($texts['dynamic'], self::VIEW_ITEMS_LIMIT);
        $viewNotSeen = [];
        foreach ([...(array) $index['notSeen'], ...(array) $index['unresolved']] as $item) {
            if (($item['file'] ?? null) === $file) {
                $viewNotSeen[] = ($item['file'] ?? '') . ':' . ($item['line'] ?? '') . ': ' . (string) ($item['reason'] ?? '');
            }
        }
        foreach ((array) $index['dynamicData'] as $item) {
            if (in_array($item['id'] ?? null, (array) ($view['renderedBy'] ?? []), true)) {
                $viewNotSeen[] = 'los datos de ' . ($item['file'] ?? '') . ':' . ($item['line'] ?? '') . ': ' . (string) ($item['reason'] ?? '');
            }
        }
        if ($renderedBy === []) {
            $viewNotSeen[] = 'nadie la pinta de forma visible: puede pintarla un sitio dinámico (sin resolver) o nadie';
        }
        return [
            'kind' => $view['kind'] ?? null,
            'owner' => ChangePoints::owner($file),
            'renderedBy' => self::limited($renderedBy, self::VIEW_ITEMS_LIMIT),
            'data' => self::limited($data, self::VIEW_ITEMS_LIMIT),
            'unbound' => $unbound,
            'docVars' => (array) ($view['docVars'] ?? []),
            'partials' => self::limited($partials, self::VIEW_ITEMS_LIMIT),
            'texts' => $texts,
            'notSeen' => array_values(array_unique($viewNotSeen)),
        ];
    }

    /**
     * El valor de una variable de una vista tal como se enseña: el de ViewIndex (literal o constante resuelta), salvo que
     * su nombre o su forma sean de secreto.
     *
     * @param string $variable
     * @param mixed $value
     * @return mixed
     */
    private static function viewValue(string $variable, mixed $value): mixed
    {
        $name = ltrim($variable, '$');
        if (AtlasSecrets::constantName($name) || AtlasSecrets::parameterName($name, false) || AtlasSecrets::credentialLike($value) || (!is_scalar($value) && !is_array($value) && $value !== null)) {
            return Expression::HIDDEN;
        }
        return $value;
    }

    /**
     * Los textos del JS de src (JsTexts): se vuelve a escanear si cambia algún archivo que miró o alguna carpeta de sus
     * raíces, o si el último escaneo no aplicó.
     *
     * @return array<string,mixed>
     */
    public static function jsTexts(): array
    {
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        if (self::$jsScan !== null && self::jsFingerprint(self::$jsScan['scan'], $src) === self::$jsScan['fingerprint']) {
            return self::$jsScan['scan'];
        }
        $scan = JsTexts::scan($src);
        self::$jsScan = ($scan['status'] ?? null) === JsTexts::STATUS_APPLIES ? ['fingerprint' => self::jsFingerprint($scan, $src), 'scan' => $scan] : null;
        return $scan;
    }

    /**
     * La huella de lo que miró un escaneo del JS: ruta y sha1 del contenido de cada archivo (una edición que conserva
     * fecha y tamaño también la cambia), y la fecha de cada carpeta de las raíces que recorre el escáner (JsTexts::ROOTS),
     * también las que aún no tienen JS (un módulo nuevo con su Statics/js; un archivo nuevo cambia la de su carpeta).
     *
     * @param array<string,mixed> $scan
     * @param string $src
     * @return string
     */
    private static function jsFingerprint(array $scan, string $src): string
    {
        $files = is_array($scan['universe']['files'] ?? null) ? $scan['universe']['files'] : [];
        $parts = [(string) ($scan['status'] ?? '')];
        foreach ($files as $file) {
            $path = $src . '/' . (string) $file;
            $parts[] = $file . '|' . (string) @sha1_file($path);
        }
        foreach (JsTexts::ROOTS as $root) {
            $pending = [$src . '/' . $root];
            while ($pending !== []) {
                $folder = (string) array_pop($pending);
                $parts[] = $folder . '|' . (int) @filemtime($folder);
                foreach (is_dir($folder) && !is_link($folder) ? (scandir($folder) ?: []) : [] as $entry) {
                    if ($entry !== '.' && $entry !== '..' && is_dir($folder . '/' . $entry) && !is_link($folder . '/' . $entry)) {
                        $pending[] = $folder . '/' . $entry;
                    }
                }
            }
        }
        return sha1(implode("\n", $parts));
    }

    /**
     * Todo lo que R5 necesita, de una vez: las peticiones de PHP y del JS, los diccionarios (se rehacen: ~150 ms), los
     * idiomas permitidos y el base, y dónde vive cada caída.
     *
     * @return array{requests:array<string,mixed>,dictionaries:array<string,mixed>,js:array<string,mixed>,allowed:string[],baseLang:string,lookup:array<string,mixed>}
     */
    public static function textSources(): array
    {
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $dictionaries = Dictionaries::build($src);
        $lines = @file($src . '/' . self::JS_I18N_FILE, \FILE_IGNORE_NEW_LINES);
        $lookupLine = null;
        $serverLine = null;
        foreach (is_array($lines) ? $lines : [] as $number => $line) {
            $lookupLine ??= str_starts_with($line, 'function _i18n(') ? $number + 1 : null;
            $serverLine ??= str_starts_with($line, 'function registerDynamicLocalizationMessages(') ? $number + 1 : null;
        }
        $base = get_config('default_lang');
        return [
            'requests' => self::textRequests(),
            'dictionaries' => $dictionaries,
            'js' => self::jsTexts(),
            'allowed' => array_values(array_map('strval', (array) ($dictionaries['langs']['allowed'] ?? []))),
            'baseLang' => is_string($base) ? $base : '',
            'lookup' => [
                'php' => ['at' => $dictionaries['precedence']['lookup']['at'] ?? null, 'what' => 'PHP, __() y Config::i18n(): el idioma actual, después «default» y, si no está, la clave'],
                'js' => ['at' => $lookupLine !== null ? self::JS_I18N_FILE . ':' . $lookupLine : null, 'what' => 'JS, _i18n(): el idioma actual, después el idioma base (defaultLang, el atributo dlang de <html>, que da default_lang) y, si no está, la clave'],
                'jsServer' => ['at' => $serverLine !== null ? self::JS_I18N_FILE . ':' . $serverLine : null, 'what' => 'registerDynamicLocalizationMessages(): un grupo pedido al servidor añade al JS los textos de PHP de cada idioma que el grupo tenga, y «default» donde falten; lo que el JS ya tenga para esa clave e idioma NO se pisa'],
            ],
        ];
    }

    /**
     * text_origin: de dónde sale un texto de la interfaz. Busca el texto en las claves y en los valores de los diccionarios
     * de PHP y del JS y en las claves pedidas (igual, sin distinguir mayúsculas; si nada es igual, lo que lo contiene), o
     * toma un grupo y una clave dados. Para cada (grupo, clave): quién lo pide, sus entradas por idioma y fuente, qué
     * resuelve cada idioma en PHP y en el JS, si es huérfana o está sin traducir, y cómo lo cambia un proyecto.
     *
     * @param string|null $text
     * @param string|null $group Con $key, o solo, todas las claves del grupo.
     * @param string|null $key
     * @param string|null $lang Acota las coincidencias de valor y las resoluciones a ese idioma.
     * @param array<string,mixed>|null $sources Lo de textSources(); null, las de src/app.
     * @return array<string,mixed>|null null si nada casa.
     */
    public static function textOrigin(?string $text, ?string $group = null, ?string $key = null, ?string $lang = null, ?array $sources = null): ?array
    {
        $sources ??= self::textSources();
        $maps = self::textMaps($sources);
        $match = 'grupo y clave';
        if ($group !== null) {
            $keys = self::textKeysOf($maps, $group);
            $pairs = $key === null ? $keys : (in_array($key, array_column($keys, 1), true) ? [[$group, $key, []]] : []);
        } else {
            [$pairs, $match] = self::textSearch($maps, (string) $text, $lang);
        }
        if ($pairs === []) {
            return null;
        }
        $total = count($pairs);
        $results = [];
        foreach (array_slice($pairs, 0, self::TEXT_ORIGIN_LIMIT) as [$pairGroup, $pairKey, $matchedBy]) {
            $results[] = self::textExplain($maps, $sources, $pairGroup, $pairKey, $lang) + ['matchedBy' => $matchedBy];
        }
        return [
            'query' => ['text' => $text, 'group' => $group, 'key' => $key, 'lang' => $lang],
            'match' => $match,
            'total' => $total,
            'limit' => self::TEXT_ORIGIN_LIMIT,
            'truncated' => $total > self::TEXT_ORIGIN_LIMIT,
            'baseLang' => $sources['baseLang'],
            'allowed' => $sources['allowed'],
            'lookup' => $sources['lookup'],
            'precedence' => ['rule' => $sources['dictionaries']['precedence']['rule'] ?? null, 'verified' => $sources['dictionaries']['precedence']['verified'] ?? null, 'changeHint' => $sources['dictionaries']['precedence']['changeHint'] ?? null],
            'results' => $results,
            'precision' => self::TEXTS_PRECISION,
            'notSeen' => self::textNotSeen($maps, $sources),
        ];
    }

    /**
     * Los índices de R5 para consultar por (grupo, clave): entradas de PHP y del JS, ganadoras, peticiones resueltas y las
     * dinámicas que podrían pedir cada clave. Lo usan text_origin y el Markdown.
     *
     * @param array<string,mixed> $sources Lo de textSources().
     * @return array<string,mixed>
     */
    public static function textMaps(array $sources): array
    {
        $maps = ['php' => [], 'js' => [], 'phpRequests' => [], 'phpWhole' => [], 'phpDynamicGroup' => [], 'phpDynamicKey' => [], 'jsRequests' => [], 'jsDynamicKey' => [], 'jsDynamicGroup' => [], 'jsDynamic' => [], 'serverGroups' => [], 'serverDynamic' => [], 'noWinner' => []];
        $dictionaries = $sources['dictionaries'];
        foreach ((array) $dictionaries['entries'] as $entry) {
            $maps['php'][(string) $entry['group']][(string) $entry['key']][] = $entry;
        }
        $maps['winners'] = Dictionaries::winners($dictionaries);
        foreach ((array) $dictionaries['overlaps'] as $overlap) {
            if ($overlap['winner'] === null) {
                $maps['noWinner'][$overlap['lang'] . "\0" . $overlap['group'] . "\0" . $overlap['key']] = true;
            }
        }
        foreach ((array) $sources['requests']['requests'] as $request) {
            $precision = $request['precision'];
            $group = $request['group'];
            $key = $request['key'];
            if (in_array($precision, TextIndex::RESOLVED, true) && is_string($group)) {
                //«por vista»: la piden con cada grupo que dan los que pintan la vista.
                foreach (array_unique(array_map('strval', (array) ($request['groups'] ?? [$group]))) as $one) {
                    if (is_string($key)) {
                        $maps['phpRequests'][$one][$key][] = $request;
                    } elseif (!empty($request['whole'])) {
                        $maps['phpWhole'][$one][] = $request;
                    }
                }
            } elseif ($precision === TextIndex::DYNAMIC_GROUP && is_string($key)) {
                $maps['phpDynamicGroup'][$key][] = $request;
            } elseif ($precision === TextIndex::DYNAMIC_KEY && is_string($group)) {
                $maps['phpDynamicKey'][$group][] = $request;
            }
        }
        $js = $sources['js'];
        foreach ((array) ($js['entries'] ?? []) as $entry) {
            $maps['js'][(string) $entry['group']][(string) $entry['key']][] = $entry;
        }
        foreach ((array) ($js['requests'] ?? []) as $request) {
            $group = $request['group'];
            $key = $request['key'];
            if (is_string($group) && is_string($key)) {
                $maps['jsRequests'][$group][$key][] = $request;
            } elseif (is_string($group)) {
                $maps['jsDynamicKey'][$group][] = $request;
            } elseif (is_string($key)) {
                $maps['jsDynamicGroup'][$key][] = $request;
            } else {
                $maps['jsDynamic'][] = $request;
            }
        }
        foreach ((array) ($js['serverGroups'] ?? []) as $site) {
            if (is_string($site['group'] ?? null)) {
                $maps['serverGroups'][$site['group']][] = $site;
            } else {
                $maps['serverDynamic'][] = $site;
            }
        }
        $groups = array_keys($maps['php'] + $maps['js'] + $maps['phpRequests'] + $maps['jsRequests'] + $maps['phpWhole']);
        $groups = array_map('strval', $groups);
        sort($groups, \SORT_STRING);
        $maps['groups'] = $groups;
        return $maps;
    }

    /**
     * Las claves de un grupo que conoce R5 (de un diccionario o pedidas), en orden, como pares para textExplain().
     *
     * @param array<string,mixed> $maps Lo de textMaps().
     * @param string $group
     * @return array<int,array{0:string,1:string,2:array<int,array<string,string>>}>
     */
    public static function textKeysOf(array $maps, string $group): array
    {
        $keys = array_keys(($maps['php'][$group] ?? []) + ($maps['js'][$group] ?? []) + ($maps['phpRequests'][$group] ?? []) + ($maps['jsRequests'][$group] ?? []));
        $keys = array_map('strval', $keys);
        sort($keys, \SORT_STRING);
        return array_map(fn(string $key): array => [$group, $key, []], $keys);
    }

    /**
     * Las (grupo, clave) cuyo texto es $text (sin distinguir mayúsculas) en una clave, un valor de PHP o del JS o una clave
     * pedida; si ninguna es igual, las que lo contienen. Con $lang, los valores solo de ese idioma.
     *
     * @param array<string,mixed> $maps
     * @param string $text
     * @param string|null $lang
     * @return array{0:array<int,array{0:string,1:string,2:array<int,array<string,string>>}>,1:string}
     */
    public static function textSearch(array $maps, string $text, ?string $lang): array
    {
        $needle = mb_strtolower(trim($text));
        if ($needle === '') {
            return [[], 'igual'];
        }
        $found = ['igual' => [], 'contiene' => []];
        foreach (['php' => 'PHP', 'js' => 'JS'] as $side => $label) {
            foreach ($maps[$side] as $group => $keys) {
                foreach ($keys as $key => $entries) {
                    self::textSearchNote($found, $needle, (string) $group, (string) $key, (string) $key, ['en' => 'clave']);
                    foreach ($entries as $entry) {
                        if (($lang === null || $entry['lang'] === $lang) && is_string($entry['value'] ?? null)) {
                            self::textSearchNote($found, $needle, (string) $group, (string) $key, $entry['value'], ['en' => "valor {$label}", 'lang' => (string) $entry['lang'], 'at' => $entry['file'] . ':' . $entry['line']]);
                        }
                    }
                }
            }
        }
        foreach (['phpRequests' => 'PHP', 'jsRequests' => 'JS'] as $side => $label) {
            foreach ($maps[$side] as $group => $keys) {
                foreach (array_keys($keys) as $key) {
                    self::textSearchNote($found, $needle, (string) $group, (string) $key, (string) $key, ['en' => "clave pedida ({$label})"]);
                }
            }
        }
        $kind = $found['igual'] !== [] ? 'igual' : 'contiene';
        $pairs = [];
        foreach ($found[$kind] as $id => $why) {
            [$group, $key] = explode("\0", (string) $id, 2);
            $pairs[] = [$group, $key, array_values(array_unique($why, \SORT_REGULAR))];
        }
        usort($pairs, fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return [$pairs, $kind];
    }

    /**
     * Apunta en $found una (grupo, clave) si $haystack es igual a $needle o lo contiene (los dos en minúsculas).
     *
     * @param array{igual:array<string,array<int,array<string,string>>>,contiene:array<string,array<int,array<string,string>>>} $found
     * @param string $needle
     * @param string $group
     * @param string $key
     * @param string $haystack
     * @param array<string,string> $why
     * @return void
     */
    private static function textSearchNote(array &$found, string $needle, string $group, string $key, string $haystack, array $why): void
    {
        $lower = mb_strtolower($haystack);
        $kind = $lower === $needle ? 'igual' : (str_contains($lower, $needle) ? 'contiene' : null);
        if ($kind !== null) {
            $found[$kind][$group . "\0" . $key][] = $why;
        }
    }

    /**
     * Lo que text_origin y el Markdown dicen de una (grupo, clave): quién la pide (y quién podría), sus entradas por idioma
     * y fuente, qué resuelve cada idioma en PHP y en el JS, su estado y cómo la cambia un proyecto. Los valores salen solo
     * de los diccionarios, y uno con forma de credencial no se enseña.
     *
     * @param array<string,mixed> $maps Lo de textMaps().
     * @param array<string,mixed> $sources Lo de textSources().
     * @param string $group
     * @param string $key
     * @param string|null $lang Solo ese idioma en las resoluciones; null, los permitidos.
     * @return array<string,mixed>
     */
    public static function textExplain(array $maps, array $sources, string $group, string $key, ?string $lang = null): array
    {
        $base = (string) $sources['baseLang'];
        $langs = $lang !== null ? [$lang] : (array) $sources['allowed'];
        $phpRequests = array_map(fn(array $request): array => array_filter(['at' => $request['file'] . ':' . $request['line'], 'symbol' => $request['symbol'], 'precision' => $request['precision'], 'form' => $request['form'], 'via' => $request['via'] ?? null], fn(mixed $value): bool => $value !== null), $maps['phpRequests'][$group][$key] ?? []);
        $jsRequests = array_map(fn(array $request): array => array_filter(['at' => $request['file'] . ':' . $request['line'], 'precision' => $request['precision'], 'wrapperAt' => $request['wrapperAt'] ?? null], fn(mixed $value): bool => $value !== null), $maps['jsRequests'][$group][$key] ?? []);
        $whole = array_map(fn(array $request): string => $request['file'] . ':' . $request['line'], $maps['phpWhole'][$group] ?? []);
        $possible = [
            'phpDynamicGroup' => array_map(fn(array $request): string => $request['file'] . ':' . $request['line'], $maps['phpDynamicGroup'][$key] ?? []),
            'phpDynamicKey' => array_map(fn(array $request): string => $request['file'] . ':' . $request['line'], $maps['phpDynamicKey'][$group] ?? []),
            'jsDynamicKey' => array_map(fn(array $request): string => $request['file'] . ':' . $request['line'], $maps['jsDynamicKey'][$group] ?? []),
            'jsDynamicGroup' => array_map(fn(array $request): string => $request['file'] . ':' . $request['line'], $maps['jsDynamicGroup'][$key] ?? []),
        ];
        $phpEntries = [];
        foreach ($maps['php'][$group][$key] ?? [] as $entry) {
            $winner = $maps['winners'][$entry['lang']][$group][$key] ?? null;
            $phpEntries[] = [
                'lang' => $entry['lang'],
                'value' => self::textValue($entry['value']),
                'source' => $entry['source'],
                'step' => $entry['step'],
                'at' => $entry['file'] . ':' . $entry['line'],
                'wins' => $winner !== null && $winner['file'] === $entry['file'] && $winner['line'] === $entry['line'],
            ] + self::textSwitchNote($entry) + self::untrustedNote($entry);
        }
        $jsEntries = array_map(fn(array $entry): array => ['lang' => $entry['lang'], 'value' => is_string($entry['value']) ? self::textValue($entry['value']) : null, 'form' => $entry['form'], 'at' => $entry['file'] . ':' . $entry['line']], $maps['js'][$group][$key] ?? []);
        $resolves = [];
        $untranslated = ['php' => [], 'js' => []];
        $server = isset($maps['serverGroups'][$group]);
        foreach ($langs as $one) {
            $php = self::textResolvePhp($maps, $group, $key, $one);
            $js = self::textResolveJs($maps, $group, $key, $one, $base, $server);
            $resolves[$one] = ['php' => $php, 'js' => $js];
            //Sin traducir solo donde se pide o se traduce: una clave solo del JS no está «sin traducir» en PHP.
            if ($one !== $base && $php['from'] === 'clave' && ($phpRequests !== [] || $whole !== [] || $phpEntries !== [])) {
                $untranslated['php'][] = $one;
            }
            if ($one !== $base && $js['from'] === 'clave' && ($jsRequests !== [] || $jsEntries !== [])) {
                $untranslated['js'][] = $one;
            }
        }
        $requested = $phpRequests !== [] || $jsRequests !== [] || $whole !== [];
        $possibleCount = array_sum(array_map('count', $possible));
        if ($requested) {
            $status = 'pedida';
            $why = 'la pide al menos una petición resuelta con su grupo';
        } elseif ($possibleCount > 0) {
            $status = 'no se sabe';
            $why = "nadie la pide con su grupo resuelto, pero {$possibleCount} petición(es) dinámicas podrían (ver possible): una vista que recibe \$langGroup de quien la pinta, o una clave que se calcula";
        } else {
            $status = 'huérfana';
            $why = 'nadie la pide con su grupo, ni en PHP ni en el JS, y ninguna petición dinámica podría';
        }
        $overriddenBy = [];
        foreach ($maps['php'][$group][$key] ?? [] as $entry) {
            if ($entry['source'] === Dictionaries::SOURCE_DYNAMIC) {
                $overriddenBy[] = ['at' => $entry['file'] . ':' . $entry['line'], 'lang' => $entry['lang'], 'what' => 'la traducción dinámica (current-translations.json) se carga después que project-translations: la pisa'];
            }
        }
        foreach ((array) ($sources['dictionaries']['precedence']['exceptions'] ?? []) as $exception) {
            if (($exception['group'] ?? null) === $group) {
                $overriddenBy[] = ['at' => $exception['injector'], 'lang' => null, 'what' => $exception['what']];
            }
        }
        //Un par que solo trae la fuente dinámica lo escribió un usuario del panel: también su grupo y su clave son datos.
        $onlyDynamic = $phpEntries !== [] && $jsEntries === [] && !$requested && array_filter($phpEntries, fn(array $entry): bool => $entry['source'] !== Dictionaries::SOURCE_DYNAMIC) === [];
        $shownGroup = $onlyDynamic ? self::textValue($group) : $group;
        $shownKey = self::textValue($key);
        if ($onlyDynamic) {
            foreach ($resolves as $one => $both) {
                foreach (['php', 'js'] as $side) {
                    if ($both[$side]['from'] === 'clave') {
                        $resolves[$one][$side] += self::untrustedNote(['source' => Dictionaries::SOURCE_DYNAMIC]);
                    }
                }
            }
        }
        $jsNote = match (true) {
            $jsEntries !== [] => 'en el navegador manda la entrada del JS (' . implode(', ', array_column($jsEntries, 'at')) . '): project-translations no la cambia ahí',
            $server => 'el JS pide este grupo al servidor (' . implode(', ', array_map(fn(array $site): string => $site['file'] . ':' . $site['line'], $maps['serverGroups'][$group])) . '): lo que cambie project-translations llega también al navegador',
            $jsRequests !== [] => 'el JS la pide pero no tiene diccionario ni pide el grupo al servidor: en el navegador sale la clave',
            default => 'el JS no la pide',
        };
        return [
            'group' => $shownGroup,
            'key' => $onlyDynamic ? $shownKey : $key,
            'status' => $status,
            'why' => $why,
            'untranslated' => $untranslated,
            'requests' => ['php' => self::limited($phpRequests), 'js' => self::limited($jsRequests), 'wholeGroup' => $whole, 'possible' => array_map([self::class, 'limited'], array_filter($possible))],
            'entries' => ['php' => $phpEntries, 'js' => $jsEntries, 'noEntry' => $phpEntries === [] && $jsEntries === []],
            'resolves' => $resolves,
            'change' => [
                'project' => array_map(fn(string $one): string => Dictionaries::PROJECT_DIR . "/{$one}/{$shownGroup}.php", (array) $sources['allowed']),
                'what' => "En un proyecto: la clave «{$shownKey}» en " . Dictionaries::PROJECT_DIR . "/<idioma>/{$shownGroup}.php; se carga después del framework y de los módulos y gana sobre ellos (precedence.rule).",
                'overriddenBy' => $overriddenBy,
                'js' => $jsNote,
            ],
        ] + ($onlyDynamic ? self::untrustedNote(['source' => Dictionaries::SOURCE_DYNAMIC]) : []);
    }

    /**
     * Lo que resuelve __() para un idioma: el idioma, después «default», después la clave (lookup.php).
     *
     * @param array<string,mixed> $maps
     * @param string $group
     * @param string $key
     * @param string $lang
     * @return array{value:?string,from:string,at:?string}
     */
    private static function textResolvePhp(array $maps, string $group, string $key, string $lang): array
    {
        foreach ([$lang, 'default'] as $one) {
            if (isset($maps['noWinner'][$one . "\0" . $group . "\0" . $key])) {
                return ['value' => null, 'from' => "sin ganador por tokens en {$one}: dos inyectores en una fase sin orden conocido", 'at' => null];
            }
            $entry = $maps['winners'][$one][$group][$key] ?? null;
            if ($entry !== null) {
                return ['value' => self::textValue($entry['value']), 'from' => $one === $lang ? 'idioma' : 'default', 'at' => $entry['file'] . ':' . $entry['line']] + self::textSwitchNote($entry) + self::untrustedNote($entry);
            }
        }
        return ['value' => self::textValue($key), 'from' => 'clave', 'at' => null];
    }

    /**
     * Si una entrada de diccionario depende de un interruptor de módulo: `onlyWith`, «solo con X encendido» (y si está
     * apagado, que no se carga). Nada si no depende de ninguno.
     *
     * @param array<string,mixed> $entry
     * @return array{onlyWith?:string}
     */
    private static function textSwitchNote(array $entry): array
    {
        $switches = array_values(array_filter((array) ($entry['switches'] ?? []), 'is_array'));
        if ($switches === []) {
            return [];
        }
        $names = implode(' y ', array_map(fn(array $switch): string => (string) $switch['constant'], $switches));
        $off = array_filter($switches, fn(array $switch): bool => ($switch['enabled'] ?? null) === false);
        $unknown = array_filter($switches, fn(array $switch): bool => !is_bool($switch['enabled'] ?? null));
        return ['onlyWith' => "solo con {$names} encendido" . match (true) {
            $off !== [] => ': ' . implode(' y ', array_column($off, 'constant')) . ' está apagado en este árbol, no se carga',
            $unknown !== [] => ' (su valor no se lee por tokens)',
            default => '',
        }];
    }

    /**
     * Lo que resuelve _i18n() para un idioma: el idioma y después el base; en cada uno, la entrada del JS y, si el grupo
     * se pide al servidor y el grupo tiene textos de PHP en ese idioma, la de PHP o la de «default»; si nada, la clave.
     *
     * @param array<string,mixed> $maps
     * @param string $group
     * @param string $key
     * @param string $lang
     * @param string $base
     * @param bool $server
     * @return array{value:?string,from:string,at:?string}
     */
    private static function textResolveJs(array $maps, string $group, string $key, string $lang, string $base, bool $server): array
    {
        foreach (array_values(array_unique([$lang, $base])) as $one) {
            foreach ($maps['js'][$group][$key] ?? [] as $entry) {
                if ($entry['lang'] === $one) {
                    return ['value' => is_string($entry['value']) ? self::textValue($entry['value']) : null, 'from' => $one === $lang ? 'JS, idioma' : 'JS, idioma base', 'at' => $entry['file'] . ':' . $entry['line']];
                }
            }
            if ($server && isset($maps['winners'][$one][$group])) {
                $entry = $maps['winners'][$one][$group][$key] ?? $maps['winners']['default'][$group][$key] ?? null;
                if ($entry !== null) {
                    return ['value' => self::textValue($entry['value']), 'from' => ($one === $lang ? 'servidor, idioma' : 'servidor, idioma base') . ($entry['lang'] === 'default' ? ' (default)' : ''), 'at' => $entry['file'] . ':' . $entry['line']] + self::untrustedNote($entry);
                }
            }
        }
        return ['value' => self::textValue($key), 'from' => 'clave', 'at' => null];
    }

    /**
     * Una entrada de la fuente dinámica va marcada: la escribe un usuario del panel, no el código (`#3576` H6).
     *
     * @param array<string,mixed> $entry
     * @return array{untrusted?:true,untrustedWhy?:string}
     */
    private static function untrustedNote(array $entry): array
    {
        return ($entry['source'] ?? null) === Dictionaries::SOURCE_DYNAMIC ? ['untrusted' => true, 'untrustedWhy' => self::UNTRUSTED_WHY] : [];
    }

    /**
     * Un texto de diccionario tal como se enseña: el que tiene forma de credencial, no.
     *
     * @param string $value
     * @return string
     */
    private static function textValue(string $value): string
    {
        return AtlasSecrets::credentialLike($value) ? '… (forma de credencial: no se enseña)' : $value;
    }

    /**
     * Lo que text_origin no ve, con su cuenta.
     *
     * @param array<string,mixed> $maps
     * @param array<string,mixed> $sources
     * @return string[]
     */
    public static function textNotSeen(array $maps, array $sources): array
    {
        $js = $sources['js'];
        $coverage = (array) $sources['requests']['coverage'];
        $notSeen = [
            ($coverage[TextIndex::VIEW] ?? 0) . ' petición(es) de PHP «por vista»: su grupo lo dan los sitios que pintan la vista (R6a); si alguno de esos sitios no lo da como texto, o la vista no la pinta nadie de forma visible, la petición queda con grupo dinámico (ver view)',
            ($coverage[TextIndex::DYNAMIC_GROUP] ?? 0) . ' petición(es) de PHP con grupo dinámico y ' . ($coverage[TextIndex::DYNAMIC_KEY] ?? 0) . ' con clave dinámica: por eso una clave sin peticiones resueltas puede salir «no se sabe»',
            ($coverage[TextIndex::NOT_SEEN] ?? 0) . ' petición(es) de PHP no vistas (argumentos desplegados, NotificationMessage con posicionales)',
            count((array) ($sources['requests']['ambiguous'] ?? [])) . ' llamada(s) «por nombre» que comparten nombre con un envoltorio: fuera del universo',
            'la base no se lee: lo pendiente en ella que aún no está en current-translations.json no sale',
            'los textos de los tipos de usuario (UserTypes::injectTranslations) no se indexan',
        ];
        if (($js['status'] ?? null) !== JsTexts::STATUS_APPLIES) {
            $notSeen[] = 'el JS: ' . (string) ($js['status'] ?? '') . ' — ' . (string) ($js['reason'] ?? '');
        } else {
            $notSeen[] = count($maps['jsDynamic']) . ' petición(es) del JS con grupo y clave dinámicos y ' . count($maps['serverDynamic']) . ' grupo(s) pedidos al servidor con nombre calculado: pueden ser cualquiera';
        }
        foreach ((array) ($sources['dictionaries']['precedence']['exceptions'] ?? []) as $exception) {
            $notSeen[] = 'el grupo «' . $exception['group'] . '» se inyecta en petición (' . $exception['injector'] . '): no se carga al arrancar';
        }
        foreach ((array) ($sources['dictionaries']['switchedOff'] ?? []) as $off) {
            $notSeen[] = 'el inyector ' . $off['injector'] . ' no se carga: ' . $off['constant'] . ' está apagado (' . $off['at'] . '); sus ' . $off['entries'] . ' texto(s) no cuentan';
        }
        return $notSeen;
    }

    /**
     * La parte de R5 de la comprobación 74: las traducciones cargadas contra el índice, los canarios, el JS y, en el
     * repositorio, el trinquete. No escribe nada.
     *
     * @param bool $ratchet Si se aplica el trinquete (en el repositorio; en un clon, no).
     * @param mixed $baseline La línea base decodificada (un null o algo que no la tenga, con $ratchet, falla).
     * @param string $baselinePath Para los mensajes.
     * @return array{failures:string[],info:string[]}
     */
    public static function textChecks(bool $ratchet, mixed $baseline, string $baselinePath): array
    {
        $sources = self::textSources();
        $live = get_config('pcsphp_system_translations');
        $live = is_array($live) ? $live : [];
        $explained = [];
        $userTypeKeys = array_fill_keys(\PiecesPHP\UserSystem\UserTypes::labels(), true);
        foreach (\PiecesPHP\UserSystem\UserTypes::codes() as $code) {
            $description = \PiecesPHP\UserSystem\UserTypes::description((int) $code);
            if ($description !== null) {
                $userTypeKeys[$description] = true;
            }
        }
        foreach ($live as $lang => $groups) {
            foreach ((array) ($groups[\PiecesPHP\UserSystem\ORM\UsersModel::LANG_GROUP] ?? []) as $key => $value) {
                if (isset($userTypeKeys[(string) $key])) {
                    $explained[$lang . "\0" . \PiecesPHP\UserSystem\ORM\UsersModel::LANG_GROUP . "\0" . $key] = true;
                }
            }
        }
        $cotejo = AtlasChecks::texts($sources['dictionaries'], $live, $explained);
        $failures = $cotejo['failures'];
        if ($cotejo['compared'] === 0) {
            $failures[] = 'el índice de diccionarios no da ningún texto ganador: el cotejo no miró nada';
        }
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $canaries = AtlasChecks::textCanaries($sources['requests'], $sources['dictionaries'], $sources['js'], $src);
        array_push($failures, ...$canaries['failures']);
        $js = $sources['js'];
        if (($js['status'] ?? null) === JsTexts::STATUS_ERROR) {
            $failures[] = 'el escáner de textos del JS falló: ' . (string) ($js['reason'] ?? '');
        }
        $coverage = AtlasChecks::textCoverage($sources['requests']);
        $requests = $sources['requests'];
        $bySource = (array) ($sources['dictionaries']['coverage']['bySource'] ?? []);
        $info = [
            "74 textos: {$cotejo['equal']} de {$cotejo['compared']} textos ganadores del índice iguales a los cargados; {$cotejo['live']} cargados, {$cotejo['explained']} de los tipos de usuario (sin índice), {$cotejo['skippedRequest']} de inyectores en petición sin cotejar (no se cargan al arrancar).",
            '74 textos PHP: ' . implode(' · ', array_map(fn(int|string $precision, mixed $count): string => $precision . ' ' . (int) $count, array_keys((array) $requests['coverage']), (array) $requests['coverage'])) . " de {$requests['universe']} peticiones; resueltas {$coverage['textsResolvedPercent']} %.",
            '74 diccionarios: ' . count((array) $sources['dictionaries']['entries']) . ' entradas · ' . implode(' · ', array_map(fn(int|string $source, mixed $count): string => $source . ' ' . (int) $count, array_keys($bySource), $bySource)) . '.',
            ($js['status'] ?? null) === JsTexts::STATUS_APPLIES
                ? '74 textos del JS: ' . count((array) $js['requests']) . ' peticiones (' . implode(' · ', array_map(fn(int|string $precision, mixed $count): string => $precision . ' ' . (int) $count, array_keys((array) ($js['counts']['requests'] ?? [])), (array) ($js['counts']['requests'] ?? []))) . '), ' . count((array) $js['entries']) . ' entradas, ' . count((array) $js['serverGroups']) . ' grupos pedidos al servidor.'
                : '74 textos del JS: ' . (string) ($js['status'] ?? '') . ' — ' . (string) ($js['reason'] ?? ''),
            ...array_map(fn(string $item): string => '74 ' . $item, $canaries['notApplicable']),
        ];
        if ($ratchet) {
            //Sin aviso al mejorar: aquí hay clases cargadas cuyas estáticas Expression ya lee, y bin/censo-atlas, no.
            array_push($failures, ...AtlasChecks::textRatchet($coverage, $baseline, $baselinePath));
            $info[] = "74 trinquete de textos: {$coverage['textsDynamicUnannotated']} sin resolver ni anotar, {$coverage['textsUnresolvedGroup']} con grupo dinámico, {$coverage['textsResolvedPercent']} % resueltas; falla solo si suben las sin resolver o las de grupo dinámico (si mejora, lo dice bin/censo-atlas --trinquete).";
        }
        return ['failures' => $failures, 'info' => $info];
    }

    /**
     * La parte de R5 de la comprobación 78: las marcas de texto nombran un grupo o una clave de los diccionarios y anotan
     * alguna petición dinámica.
     *
     * @return string[]
     */
    public static function textMarkFailures(): array
    {
        $marks = (array) self::textRequests()['marks'];
        $dictionaries = Dictionaries::build();
        $failures = self::textMarkFailuresOf($marks, (array) $dictionaries['entries']);
        $offLangs = array_map('strval', (array) ($dictionaries['langs']['notAllowed'] ?? []));
        //Un grupo puede tener su texto solo en un idioma que la instalación no ofrece: se busca también en esos archivos.
        return $failures === [] || $offLangs === [] ? $failures : self::textMarkFailuresOf($marks, (array) Dictionaries::build(null, $offLangs)['entries']);
    }

    /**
     * Lo de textMarkFailures() sobre unas marcas y unas entradas dadas: las de AtlasMarks::textMarks() y, además, cada
     * marca que TextIndex::parseMark() no entiende y la gramática de SymbolIndex sí (las que no entiende ninguna ya fallan
     * como mal formadas). Pura.
     *
     * @param array<int,array<string,mixed>> $marks Las de TextIndex::build() (file, line, text, error…).
     * @param array<int,array<string,mixed>> $entries Las de Dictionaries::build().
     * @return string[]
     */
    public static function textMarkFailuresOf(array $marks, array $entries): array
    {
        $failures = AtlasMarks::textMarks($marks, $entries);
        foreach ($marks as $mark) {
            $error = $mark['error'] ?? null;
            if (!is_string($error) || (SymbolIndex::parseMarkLine((string) ($mark['text'] ?? ''))['error'] ?? null) !== null) {
                continue;
            }
            $where = SymbolIndex::printable((string) ($mark['file'] ?? '')) . ':' . (is_int($mark['line'] ?? null) ? $mark['line'] : 0);
            $failures[] = "{$where}: la marca de texto no se entiende (" . SymbolIndex::printable($error) . '): ' . SymbolIndex::printable((string) ($mark['text'] ?? ''));
        }
        return $failures;
    }

    /**
     * La coherencia (comprobación 74, C1): para toda ruta registrada y todo tipo con rol, lo que concede el modelo frente a
     * Roles::hasPermissions($ruta, $rol, true).
     *
     * @return array{cells:int,mismatches:array<int,array{route:string,userType:int,model:bool,framework:bool}>}
     */
    public static function coherence(): array
    {
        $registry = get_routes();
        $cells = 0;
        $mismatches = [];
        foreach (is_array($registry) ? array_keys($registry) : [] as $route) {
            foreach (Roles::getRoles() as $role) {
                $code = (int) $role['code'];
                $model = PermissionModel::explain((string) $route, $code)['granted'] ?? false;
                $framework = Roles::hasPermissions((string) $route, $code, true);
                $cells++;
                if ($model !== $framework) {
                    $mismatches[] = ['route' => (string) $route, 'userType' => $code, 'model' => $model, 'framework' => $framework];
                }
            }
        }
        return ['cells' => $cells, 'mismatches' => $mismatches];
    }
}
