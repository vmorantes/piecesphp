<?php

/**
 * TableIndex.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * TableIndex - Las tablas del mapa del código (ADR 0091, R3): de cada mapper (clase que hereda de EntityMapper), su
 * tabla y las columnas de su `$fields`, y de cada ActiveRecord (WriteSinks::RECORD_BASES), su tabla, leídas por tokens
 * sin cargar ni instanciar nada (su constructor conecta); y el esquema de `databases/piecesphp_structure.sql`, leído como
 * texto, para cotejarlos.
 *
 * API:
 *  - tables(): tabla => {mappers, records, file, lines, columns, columnsFrom, foreign, inSchema, schema, notSeen}. Entran
 *    las tablas de los mappers, las de los ActiveRecord (`records`) y las que solo están en el .sql (estas con `mappers`
 *    y `records` vacíos y `columns` vacío; su detalle, en `schema`).
 *    - columns: nombre => {type, null, default, primary_key, reference_table, reference_field, mapper, meta, line,
 *      notSeen}; lo que el mapper no escribe toma el valor por omisión del ORM (`type` text, `null` false, `default`
 *      null…); el `default` de una columna con nombre de secreto (AtlasSecrets::parameterName) sale «…». `columnsFrom`:
 *      `mapper` (el `$fields` del primer mapper), `schema` (un ActiveRecord no declara `$fields`: las del .sql) o null.
 *    - foreign: [{column, table, field, sources}], con `sources` ⊆ [mapper, sql].
 *    - schema: {file, line, columns: nombre => {type, base, null, default}, primaryKey, foreign} o null.
 *    - notSeen: lo que cambia la tabla o los campos en ejecución (`$this->table =`, `$this->fields[...] =`).
 *  - tableOfMapper(string $fqcn): la tabla del mapper o del ActiveRecord, o null (sin resolver o desconocido).
 *  - columnsOfMapper(string $fqcn): las columnas de ESE mapper (su `$fields`, aunque comparta tabla con otro), o las del
 *    .sql si es un ActiveRecord; null si no tiene tabla o su `$fields` no se lee.
 *  - mappers(): fqcn => {kind (mapper|record), table, file, lines, reason}.
 *  - schemaDiff(): por tabla con mapper, solo si difiere (o si falta en el .sql; sin `$fields` leído no se compara):
 *    {inSchema, onlyMapper, onlySchema, types, foreign}. Las
 *    columnas `meta` (no existen en la tabla) no cuentan. `types`: [{column, mapper, sql, kind}], `kind` «familia»
 *    (tipos de familias distintas) o «ancho» (misma familia, otro tipo: int frente a bigint, varchar frente a text);
 *    las equivalencias están en TYPE_EQUIVALENCES y SQL_FAMILIES.
 *  - unresolved(): [{mapper, file, line, what, reason}] con `what` tabla, campos, columna o esquema.
 *  - mappersOf(CallGraph) y recordsOf(CallGraph): las listas que espera el constructor, desde el índice de símbolos.
 *
 * Los valores se evalúan por tokens (literales, arrays, concatenación, `Clase::class` y `Clase::CONSTANTE` solo de las
 * clases de los archivos leídos, que están bajo la raíz; sin reflexión, que dependería de lo ya cargado). No se enseña
 * el valor de una constante con nombre de secreto (AtlasSecrets::constantName) ni el texto crudo de un valor que nombra
 * un secreto. Expression no sirve aquí porque lee del TokenIndex de src/app y por reflexión.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class TableIndex
{
    const ENTITY_MAPPER = 'PiecesPHP\\Core\\Database\\EntityMapper';

    const MAX_DEPTH = 12;

    /**
     * Lo que el ORM pone a una opción que el campo no escribe (EntityMapper::$defaultFieldOptionsValues; `mapper` va
     * null aquí porque su «\stdClass» solo cuenta con `reference_table`).
     */
    const FIELD_DEFAULTS = ['type' => 'text', 'null' => false, 'default' => null, 'primary_key' => false, 'reference_table' => null, 'reference_field' => null, 'mapper' => null, 'meta' => false];

    /**
     * El tipo del mapper => los tipos base del .sql que le casan exactamente. Uno de su misma familia es «ancho».
     */
    const TYPE_EQUIVALENCES = [
        //SchemeCreator escribe `double` para un campo `float`.
        'int' => ['int', 'tinyint', 'smallint', 'mediumint'],
        'bigint' => ['bigint'],
        'float' => ['float', 'double'],
        'double' => ['double', 'decimal'],
        'varchar' => ['varchar', 'char'],
        'text' => ['text', 'tinytext'],
        'mediumtext' => ['mediumtext'],
        'longtext' => ['longtext'],
        'json' => ['longtext', 'json', 'text', 'mediumtext'],
        'serialized_object' => ['longtext', 'text', 'mediumtext'],
        'datetime' => ['datetime', 'timestamp'],
        'date' => ['date'],
    ];

    /**
     * Las familias de tipos (los del mapper y los del .sql).
     */
    const SQL_FAMILIES = [
        'entero' => ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'],
        'decimal' => ['float', 'double', 'decimal'],
        'texto' => ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json', 'serialized_object'],
        'fecha-hora' => ['datetime', 'timestamp'],
        'fecha' => ['date'],
    ];

    /**
     * Las opciones de un campo del ORM (EntityMapper::$defaultFieldOptionsValues): su nombre no es un secreto.
     */
    const FIELD_OPTIONS = ['type', 'length', 'null', 'empty', 'default', 'raw', 'primary_key', 'auto_increment', 'reference_table', 'reference_field', 'reference_primary_key', 'human_readable_reference_field', 'has_many', 'mapper', 'representation_on_select_statement', 'meta'];

    const SECRET_TEXT = '(texto omitido: nombra un secreto)';

    /**
     * @var array<int,array{id:string,file:string,line:int,endLine:int}>
     */
    private array $mapperList;

    /**
     * @var array<int,array{id:string,file:string,line:int,endLine:int}>
     */
    private array $recordList;

    /**
     * @var array<string,array<string,array<string,mixed>>|null> clase en minúsculas => sus columnas
     */
    private array $mapperColumns = [];

    private string $root;

    private string $schemaFile;

    private bool $built = false;

    /**
     * @var array<string,array{tokens:\PhpToken[],match:array<int,int>}>
     */
    private array $files = [];

    /**
     * @var array<string,array{name:string,file:string,start:int,end:int,parent:?string,namespace:string,uses:array<string,string>,constants:array<string,array{start:int,end:int}>,table:?array{start:int,end:int,line:int},fields:?array{start:int,end:int,line:int},runtime:string[]}>
     */
    private array $classes = [];

    /**
     * @var array<string,mixed> `clase::NOMBRE` en minúsculas => resultado de evaluar la constante
     */
    private array $constantCache = [];

    /**
     * @var array<string,true>
     */
    private array $evaluating = [];

    /**
     * @var array<string,array{kind:string,table:?string,file:string,lines:array{0:int,1:int},reason:?string}>
     */
    private array $mappers = [];

    /**
     * @var array<string,array<string,mixed>>
     */
    private array $tables = [];

    /**
     * @var array<string,array{file:string,line:int,columns:array<string,array{type:string,base:string,null:bool,default:?string}>,primaryKey:string[],foreign:array<int,array{column:string,table:string,field:string}>}>
     */
    private array $schema = [];

    /**
     * @var array<int,array{mapper:?string,file:string,line:int,what:string,reason:string}>
     */
    private array $unresolved = [];

    /**
     * @param array<int,array{id:string,file:string,line:int,endLine:int}> $mappers Las clases que heredan de EntityMapper; `file` relativo a $root.
     * @param string $root La raíz de los archivos (src/ en la app).
     * @param string $schemaFile La ruta del .sql.
     * @param array<int,array{id:string,file:string,line:int,endLine:int}> $records Las clases que heredan de un ActiveRecord.
     */
    public function __construct(array $mappers, string $root, string $schemaFile, array $records = [])
    {
        $this->mapperList = $mappers;
        $this->recordList = $records;
        $this->root = rtrim($root, '/');
        $this->schemaFile = $schemaFile;
    }

    /**
     * Los mappers del índice: los tipos cuya cadena `extends` llega a EntityMapper.
     *
     * @param CallGraph $graph
     * @return array<int,array{id:string,file:string,line:int,endLine:int}>
     */
    public static function mappersOf(CallGraph $graph): array
    {
        return self::descendantsOf($graph, [self::ENTITY_MAPPER]);
    }

    /**
     * Los ActiveRecord del índice: los tipos cuya cadena `extends` llega a una de WriteSinks::RECORD_BASES.
     *
     * @param CallGraph $graph
     * @return array<int,array{id:string,file:string,line:int,endLine:int}>
     */
    public static function recordsOf(CallGraph $graph): array
    {
        return self::descendantsOf($graph, WriteSinks::RECORD_BASES);
    }

    /**
     * @param CallGraph $graph
     * @param string[] $bases
     * @return array<int,array{id:string,file:string,line:int,endLine:int}>
     */
    private static function descendantsOf(CallGraph $graph, array $bases): array
    {
        $parents = [];
        $types = [];
        foreach ($graph->symbols() as $id => $symbol) {
            if (!in_array($symbol['kind'] ?? '', SymbolIndex::TYPE_KINDS, true) || !is_string($symbol['extends'] ?? null)) {
                continue;
            }
            $parents[strtolower(ltrim($id, '\\'))] = strtolower(ltrim($symbol['extends'], '\\'));
            $types[] = [
                'id' => ltrim($id, '\\'),
                'file' => is_string($symbol['file'] ?? null) ? $symbol['file'] : '',
                'line' => is_int($symbol['line'] ?? null) ? $symbol['line'] : 0,
                'endLine' => is_int($symbol['endLine'] ?? null) ? $symbol['endLine'] : 0,
            ];
        }
        $targets = array_map(fn(string $base): string => strtolower($base), $bases);
        $mappers = [];
        foreach ($types as $type) {
            $current = strtolower($type['id']);
            for ($step = 0; $step < self::MAX_DEPTH && isset($parents[$current]); $step++) {
                $current = $parents[$current];
                if (in_array($current, $targets, true)) {
                    $mappers[] = $type;
                    break;
                }
            }
        }
        return $mappers;
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public function tables(): array
    {
        $this->build();
        return $this->tables;
    }

    /**
     * @param string $fqcn
     * @return string|null
     */
    public function tableOfMapper(string $fqcn): ?string
    {
        $this->build();
        return $this->mappers[strtolower(ltrim($fqcn, '\\'))]['table'] ?? null;
    }

    /**
     * @param string $fqcn
     * @return array<string,array<string,mixed>>|null
     */
    public function columnsOfMapper(string $fqcn): ?array
    {
        $this->build();
        return $this->mapperColumns[strtolower(ltrim($fqcn, '\\'))] ?? null;
    }

    /**
     * @return array<string,array{kind:string,table:?string,file:string,lines:array{0:int,1:int},reason:?string}>
     */
    public function mappers(): array
    {
        $this->build();
        $named = [];
        foreach ($this->mappers as $key => $mapper) {
            $named[$this->classes[$key]['name'] ?? $key] = $mapper;
        }
        return $named;
    }

    /**
     * @return array<int,array{mapper:?string,file:string,line:int,what:string,reason:string}>
     */
    public function unresolved(): array
    {
        $this->build();
        return $this->unresolved;
    }

    /**
     * @return array<string,array{inSchema:bool,onlyMapper:string[],onlySchema:string[],types:array<int,array{column:string,mapper:string,sql:string,kind:string}>,foreign:array<int,array{column:string,mapper:?string,sql:?string}>}>
     */
    public function schemaDiff(): array
    {
        $this->build();
        $diff = [];
        foreach ($this->tables as $table => $entry) {
            if ($entry['mappers'] === [] && $entry['records'] === []) {
                continue;
            }
            $schema = $this->schema[$table] ?? null;
            if ($schema === null) {
                $diff[$table] = ['inSchema' => false, 'onlyMapper' => [], 'onlySchema' => [], 'types' => [], 'foreign' => []];
                continue;
            }
            if ($entry['columnsFrom'] !== 'mapper') {
                //Sin $fields leído (o un ActiveRecord, cuyas columnas son las del .sql) no hay nada que comparar.
                continue;
            }
            /** @var array<string,array<string,mixed>> $all */
            $all = $entry['columns'];
            $columns = array_filter($all, fn(array $column): bool => $column['meta'] !== true);
            $onlyMapper = array_values(array_diff(array_keys($columns), array_keys($schema['columns'])));
            $onlySchema = array_values(array_diff(array_keys($schema['columns']), array_keys($columns)));
            $types = [];
            $foreign = [];
            $sqlForeign = [];
            foreach ($schema['foreign'] as $key) {
                $sqlForeign[$key['column']] = $key['table'] . '.' . $key['field'];
            }
            foreach ($columns as $name => $column) {
                $sql = $schema['columns'][$name] ?? null;
                if ($sql === null) {
                    continue;
                }
                //Un tipo sin resolver no se compara: ya está en el notSeen de la columna.
                $type = is_string($column['type']) ? strtolower($column['type']) : null;
                $kind = $type !== null ? self::typeMismatch($type, $sql['base']) : null;
                if ($kind !== null) {
                    $types[] = ['column' => $name, 'mapper' => $type, 'sql' => $sql['type'], 'kind' => $kind];
                }
                $mapperForeign = is_string($column['reference_table']) ? $column['reference_table'] . '.' . (is_string($column['reference_field']) ? $column['reference_field'] : '?') : null;
                $sqlKey = $sqlForeign[$name] ?? null;
                if ($mapperForeign !== $sqlKey) {
                    $foreign[] = ['column' => $name, 'mapper' => $mapperForeign, 'sql' => $sqlKey];
                }
            }
            if ($onlyMapper !== [] || $onlySchema !== [] || $types !== [] || $foreign !== []) {
                $diff[$table] = ['inSchema' => true, 'onlyMapper' => $onlyMapper, 'onlySchema' => $onlySchema, 'types' => $types, 'foreign' => $foreign];
            }
        }
        ksort($diff);
        return $diff;
    }

    /**
     * Null si casan; «ancho» si son de la misma familia; «familia» si no.
     *
     * @param string $mapperType
     * @param string $sqlBase
     * @return string|null
     */
    public static function typeMismatch(string $mapperType, string $sqlBase): ?string
    {
        if (in_array($sqlBase, self::TYPE_EQUIVALENCES[$mapperType] ?? [], true)) {
            return null;
        }
        $mapperFamily = null;
        $sqlFamily = null;
        foreach (self::SQL_FAMILIES as $family => $members) {
            if (in_array($mapperType, $members, true)) {
                $mapperFamily = $family;
            }
            if (in_array($sqlBase, $members, true)) {
                $sqlFamily = $family;
            }
        }
        return $mapperFamily !== null && $mapperFamily === $sqlFamily ? 'ancho' : 'familia';
    }

    //──── Construcción ─────────────────────────────────────────────────────────────────────────────

    private function build(): void
    {
        if ($this->built) {
            return;
        }
        $this->built = true;
        foreach (array_merge($this->mapperList, $this->recordList) as $mapper) {
            $this->tokenizeMapperFile($mapper['file']);
        }
        $this->readSchema();
        //Los mappers antes: si un ActiveRecord comparte tabla con uno, las columnas son las del `$fields`.
        foreach ($this->mapperList as $mapper) {
            $this->readMapper($mapper, 'mapper');
        }
        foreach ($this->recordList as $record) {
            $this->readMapper($record, 'record');
        }
        foreach ($this->schema as $table => $schema) {
            if (!isset($this->tables[$table])) {
                $this->tables[$table] = ['mappers' => [], 'records' => [], 'file' => null, 'lines' => null, 'columns' => [], 'columnsFrom' => null, 'foreign' => [], 'inSchema' => true, 'schema' => $schema, 'notSeen' => []];
            }
        }
        foreach ($this->tables as $table => $entry) {
            /** @var array<string,array<string,mixed>> $columns */
            $columns = $entry['columns'];
            $this->tables[$table]['foreign'] = $this->mergeForeign($entry['columnsFrom'] === 'mapper' ? $columns : [], $this->schema[$table]['foreign'] ?? []);
        }
        ksort($this->tables);
    }

    /**
     * @param array{id:string,file:string,line:int,endLine:int} $mapper
     * @param string $kind mapper o record
     */
    private function readMapper(array $mapper, string $kind): void
    {
        $key = strtolower(ltrim($mapper['id'], '\\'));
        $lines = [$mapper['line'], $mapper['endLine']];
        $class = $this->classes[$key] ?? null;
        if ($class === null) {
            $this->mappers[$key] = ['kind' => $kind, 'table' => null, 'file' => $mapper['file'], 'lines' => $lines, 'reason' => 'la clase no se encontró en su archivo'];
            $this->unresolved[] = ['mapper' => ltrim($mapper['id'], '\\'), 'file' => $mapper['file'], 'line' => $mapper['line'], 'what' => 'tabla', 'reason' => 'la clase no se encontró en su archivo'];
            return;
        }
        $name = $class['name'];

        //La tabla: la propiedad de la clase o la de la clase leída más cercana que la declare.
        $owner = $this->declaring($key, 'table');
        $table = null;
        $reason = 'la propiedad $table no se leyó';
        if ($owner === null) {
            $reason = 'no declara $table ni la hereda de una clase leída';
        } else {
            $declared = $this->classes[$owner]['table'];
            if ($declared !== null) {
                $value = $this->evaluate($owner, $declared['start'], $declared['end'], 0);
                $positions = $this->significant($this->classes[$owner]['file'], $declared['start'], $declared['end']);
                if (!$value['resolved']) {
                    $reason = '$table no se resuelve: ' . $this->safe($this->classes[$owner]['file'], $positions, $value['reason']);
                } elseif (!is_string($value['value']) || $value['value'] === '') {
                    $reason = '$table no es una cadena: ' . $this->safe($this->classes[$owner]['file'], $positions, $value['text']);
                } else {
                    $table = $value['value'];
                    $reason = null;
                }
            }
        }
        $this->mappers[$key] = ['kind' => $kind, 'table' => $table, 'file' => $mapper['file'], 'lines' => $lines, 'reason' => $reason];
        if ($table === null) {
            $this->mapperColumns[$key] = null;
            $this->unresolved[] = ['mapper' => $name, 'file' => $mapper['file'], 'line' => $mapper['line'], 'what' => 'tabla', 'reason' => (string) $reason];
            return;
        }

        $notSeen = [];
        foreach ($this->ancestry($key) as $ancestor) {
            foreach ($this->classes[$ancestor]['runtime'] as $note) {
                $notSeen[] = $note;
            }
        }
        $seen = false;
        if ($kind === 'mapper') {
            [$columns, $seen] = $this->readFields($key, $name, $mapper);
            $this->mapperColumns[$key] = $seen ? $columns : null;
        } else {
            $columns = $this->schemaColumns($table);
            $this->mapperColumns[$key] = isset($this->schema[$table]) ? $columns : null;
        }
        $group = $kind === 'mapper' ? 'mappers' : 'records';
        if (isset($this->tables[$table])) {
            $this->tables[$table][$group][] = $name;
            $this->tables[$table]['notSeen'][] = "otra clase con la misma tabla: {$name} ({$mapper['file']}:{$mapper['line']}); sus columnas, en columnsOfMapper()";
            foreach ($notSeen as $note) {
                //La nota de un padre común ya está.
                if (!in_array($note, $this->tables[$table]['notSeen'], true)) {
                    $this->tables[$table]['notSeen'][] = $note;
                }
            }
            return;
        }
        $this->tables[$table] = [
            'mappers' => $kind === 'mapper' ? [$name] : [],
            'records' => $kind === 'record' ? [$name] : [],
            'file' => $mapper['file'],
            'lines' => $lines,
            'columns' => $columns,
            'columnsFrom' => $kind === 'mapper' ? ($seen ? 'mapper' : null) : (isset($this->schema[$table]) ? 'schema' : null),
            'foreign' => [],
            'inSchema' => isset($this->schema[$table]),
            'schema' => $this->schema[$table] ?? null,
            'notSeen' => $notSeen,
        ];
    }

    /**
     * Las columnas del .sql con la forma de las de un mapper (para un ActiveRecord, que no declara `$fields`).
     *
     * @param string $table
     * @return array<string,array<string,mixed>>
     */
    private function schemaColumns(string $table): array
    {
        $schema = $this->schema[$table] ?? null;
        if ($schema === null) {
            return [];
        }
        $foreign = [];
        foreach ($schema['foreign'] as $key) {
            $foreign[$key['column']] = $key;
        }
        $columns = [];
        foreach ($schema['columns'] as $name => $column) {
            $columns[$name] = [
                'type' => $column['base'],
                'null' => $column['null'],
                'default' => $column['default'],
                'primary_key' => in_array($name, $schema['primaryKey'], true),
                'reference_table' => $foreign[$name]['table'] ?? null,
                'reference_field' => $foreign[$name]['field'] ?? null,
                'mapper' => null,
                'meta' => false,
                'line' => $schema['line'],
                'notSeen' => ['del .sql: el ActiveRecord no declara $fields'],
            ];
        }
        return $columns;
    }

    /**
     * Las columnas del `$fields` que rige el mapper, y si se pudo leer.
     *
     * @param string $key
     * @param string $name
     * @param array{id:string,file:string,line:int,endLine:int} $mapper
     * @return array{0:array<string,array<string,mixed>>,1:bool}
     */
    private function readFields(string $key, string $name, array $mapper): array
    {
        $owner = $this->declaring($key, 'fields');
        if ($owner === null) {
            $this->unresolved[] = ['mapper' => $name, 'file' => $mapper['file'], 'line' => $mapper['line'], 'what' => 'campos', 'reason' => 'no declara $fields ni lo hereda de un mapper leído'];
            return [[], false];
        }
        $class = $this->classes[$owner];
        $file = $class['file'];
        /** @var array{start:int,end:int,line:int} $declared */
        $declared = $class['fields'];
        $tokens = $this->files[$file]['tokens'];
        $positions = $this->significant($file, $declared['start'], $declared['end']);
        $array = $this->arrayElements($file, $positions);
        if ($array === null) {
            $this->unresolved[] = ['mapper' => $name, 'file' => $file, 'line' => $declared['line'], 'what' => 'campos', 'reason' => '$fields no es un array literal: ' . $this->safe($file, $positions, $this->text($file, $positions))];
            return [[], false];
        }
        $columns = [];
        foreach ($array as [$keyPositions, $valuePositions]) {
            $line = $tokens[$valuePositions[0] ?? $keyPositions[0] ?? 0]->line;
            $columnName = $keyPositions !== [] ? $this->evaluate($owner, $keyPositions[0], end($keyPositions) + 1, 0) : null;
            if ($columnName === null || !$columnName['resolved'] || !is_string($columnName['value'])) {
                $this->unresolved[] = ['mapper' => $name, 'file' => $file, 'line' => $line, 'what' => 'columna', 'reason' => 'el nombre de la columna no se resuelve: ' . ($columnName !== null ? $this->safe($file, $keyPositions, $columnName['text']) : '(sin clave)')];
                continue;
            }
            $secret = self::isSecretName($columnName['value']);
            $column = self::FIELD_DEFAULTS + ['line' => $line, 'notSeen' => []];
            $options = $this->arrayElements($file, $valuePositions);
            if ($options === null) {
                $column['notSeen'][] = 'la definición no es un array literal: ' . ($secret ? self::SECRET_TEXT : $this->safe($file, $valuePositions, $this->text($file, $valuePositions)));
                $this->unresolved[] = ['mapper' => $name, 'file' => $file, 'line' => $line, 'what' => 'columna', 'reason' => "la definición de «{$columnName['value']}» no es un array literal"];
                $columns[$columnName['value']] = $column;
                continue;
            }
            foreach ($options as [$optionKey, $optionValue]) {
                $option = $optionKey !== [] ? $this->evaluate($owner, $optionKey[0], end($optionKey) + 1, 0) : null;
                if ($option === null || !$option['resolved'] || !is_string($option['value'])) {
                    $column['notSeen'][] = 'una opción con clave sin resolver: ' . ($option !== null ? $this->safe($file, $optionKey, $option['text']) : '(sin clave)');
                    continue;
                }
                if (!array_key_exists($option['value'], self::FIELD_DEFAULTS)) {
                    continue;
                }
                $optionName = $option['value'];
                $value = $optionName === 'mapper' ? $this->mapperClass($owner, $optionValue) : null;
                $value ??= $this->evaluate($owner, $optionValue[0] ?? 0, $optionValue === [] ? 0 : end($optionValue) + 1, 0);
                if ($value['resolved']) {
                    $column[$optionName] = $value['value'];
                } else {
                    $column[$optionName] = null;
                    $detail = $secret && $optionName === 'default' ? self::SECRET_TEXT : $this->safe($file, $optionValue, "{$value['reason']} ({$value['text']})");
                    $column['notSeen'][] = "{$optionName}: no se resuelve: {$detail}";
                }
            }
            if ($column['default'] !== null && $secret) {
                $column['default'] = '…';
            }
            $columns[$columnName['value']] = $column;
        }
        return [$columns, true];
    }

    /**
     * `X::class` o `new X(...)` en la opción `mapper`: el nombre de la clase; si no, null (se evalúa como cualquiera).
     *
     * @param string $owner
     * @param int[] $positions
     * @return array{resolved:bool,value:mixed,text:string,reason:string}|null
     */
    private function mapperClass(string $owner, array $positions): ?array
    {
        $file = $this->classes[$owner]['file'];
        $tokens = $this->files[$file]['tokens'];
        $text = $this->text($file, $positions);
        $nameAt = null;
        if (count($positions) === 3 && $tokens[$positions[1]]->is(T_DOUBLE_COLON) && $tokens[$positions[2]]->is(T_CLASS)) {
            $nameAt = $positions[0];
        } elseif (count($positions) >= 2 && $tokens[$positions[0]]->is(T_NEW)) {
            $nameAt = $positions[1];
        }
        if ($nameAt === null || !$tokens[$nameAt]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC])) {
            return null;
        }
        $class = $this->className($owner, $tokens[$nameAt]->text);
        return $class !== null ? ['resolved' => true, 'value' => $class, 'text' => $text, 'reason' => ''] : null;
    }

    /**
     * La clase de la cadena (empezando por ella) que declara la propiedad, o null.
     *
     * @param string $key
     * @param string $property table o fields
     * @return string|null
     */
    private function declaring(string $key, string $property): ?string
    {
        foreach ($this->ancestry($key) as $class) {
            if ($this->classes[$class][$property] !== null) {
                return $class;
            }
        }
        return null;
    }

    /**
     * La clase y sus padres leídos, en orden.
     *
     * @param string $key
     * @return string[]
     */
    private function ancestry(string $key): array
    {
        $chain = [];
        $current = $key;
        while (isset($this->classes[$current]) && !in_array($current, $chain, true) && count($chain) < self::MAX_DEPTH) {
            $chain[] = $current;
            $parent = $this->classes[$current]['parent'];
            if ($parent === null) {
                break;
            }
            $current = strtolower($parent);
        }
        return $chain;
    }

    /**
     * Las claves foráneas de los dos lados, unidas por columna y destino.
     *
     * @param array<string,array<string,mixed>> $columns
     * @param array<int,array{column:string,table:string,field:string}> $schemaForeign
     * @return array<int,array{column:string,table:string,field:string,sources:string[]}>
     */
    private function mergeForeign(array $columns, array $schemaForeign): array
    {
        $merged = [];
        foreach ($columns as $name => $column) {
            if (is_string($column['reference_table']) && $column['meta'] !== true) {
                $field = is_string($column['reference_field']) ? $column['reference_field'] : '?';
                $merged["{$name}>{$column['reference_table']}.{$field}"] = ['column' => $name, 'table' => $column['reference_table'], 'field' => $field, 'sources' => ['mapper']];
            }
        }
        foreach ($schemaForeign as $key) {
            $id = "{$key['column']}>{$key['table']}.{$key['field']}";
            if (isset($merged[$id])) {
                $merged[$id]['sources'][] = 'sql';
            } else {
                $merged[$id] = $key + ['sources' => ['sql']];
            }
        }
        return array_values($merged);
    }

    //──── Lectura de los archivos ──────────────────────────────────────────────────────────────────

    private function tokenizeMapperFile(string $file): void
    {
        if (isset($this->files[$file])) {
            return;
        }
        $code = is_file($this->root . '/' . $file) ? file_get_contents($this->root . '/' . $file) : false;
        $tokens = $code !== false ? \PhpToken::tokenize($code) : [];
        $match = [];
        $stack = [];
        foreach ($tokens as $i => $token) {
            if (self::isChar($token, '(') || self::isChar($token, '[') || self::isChar($token, '{') || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $stack[] = $i;
            } elseif ((self::isChar($token, ')') || self::isChar($token, ']') || self::isChar($token, '}')) && $stack !== []) {
                $open = array_pop($stack);
                $match[$open] = $i;
                $match[$i] = $open;
            }
        }
        $this->files[$file] = ['tokens' => $tokens, 'match' => $match];

        $namespace = '';
        $uses = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->is(T_NAMESPACE)) {
                $next = TokenIndex::nextSignificant($tokens, $i);
                $namespace = $next !== null && $tokens[$next]->is([T_STRING, T_NAME_QUALIFIED]) ? $tokens[$next]->text : '';
                $uses = [];
            } elseif ($token->is(T_USE)) {
                TokenIndex::readUseStatement($tokens, $i, $uses);
            } elseif ($token->is(T_CLASS)) {
                $previous = TokenIndex::previousSignificant($tokens, $i);
                $nameAt = TokenIndex::nextSignificant($tokens, $i);
                if (($previous !== null && $tokens[$previous]->is([T_DOUBLE_COLON, T_NEW])) || $nameAt === null || !$tokens[$nameAt]->is(T_STRING)) {
                    continue;
                }
                $i = $this->readClass($file, $nameAt, $namespace, $uses);
            }
        }
    }

    /**
     * Una clase: su padre, sus constantes, `$table` y `$fields`, y lo que los cambia en ejecución.
     *
     * @param string $file
     * @param int $nameAt
     * @param string $namespace
     * @param array<string,string> $uses
     * @return int El índice del cierre de la clase.
     */
    private function readClass(string $file, int $nameAt, string $namespace, array $uses): int
    {
        $tokens = $this->files[$file]['tokens'];
        $match = $this->files[$file]['match'];
        $count = count($tokens);
        $parent = null;
        $open = null;
        for ($j = $nameAt + 1; $j < $count; $j++) {
            if (self::isChar($tokens[$j], '{')) {
                $open = $j;
                break;
            }
            if ($tokens[$j]->is(T_EXTENDS)) {
                $parentAt = TokenIndex::nextSignificant($tokens, $j);
                $parent = $parentAt !== null ? TokenIndex::resolveClass($tokens[$parentAt]->text, $namespace, $uses) : null;
            }
        }
        if ($open === null || !isset($match[$open])) {
            return $count;
        }
        $close = $match[$open];
        $name = ltrim($namespace . '\\' . $tokens[$nameAt]->text, '\\');
        $class = ['name' => $name, 'file' => $file, 'start' => $open, 'end' => $close, 'parent' => $parent, 'namespace' => $namespace, 'uses' => $uses, 'constants' => [], 'table' => null, 'fields' => null, 'runtime' => []];
        for ($j = $open + 1; $j < $close; $j++) {
            $token = $tokens[$j];
            if (self::isChar($token, '{') && isset($match[$j])) {
                //Un cuerpo de método: solo interesa lo que cambia la tabla o los campos.
                $this->readRuntime($file, $j, $match[$j], $class['runtime']);
                $j = $match[$j];
                continue;
            }
            if ((self::isChar($token, '(') || $token->is(T_ATTRIBUTE)) && isset($match[$j])) {
                //Los parámetros de un método y los atributos: un `$table = …` ahí no es la propiedad.
                $j = $match[$j];
                continue;
            }
            if ($token->is(T_CONST)) {
                $end = $this->statementEnd($file, $j + 1);
                foreach ($this->split($file, $this->significant($file, $j + 1, $end), ',') as $part) {
                    $equals = array_search(ord('='), array_map(fn(int $p): int => $tokens[$p]->id, $part), true);
                    if (is_int($equals) && $equals > 0 && isset($part[$equals + 1])) {
                        $class['constants'][strtoupper($tokens[$part[$equals - 1]]->text)] = ['start' => $part[$equals + 1], 'end' => end($part) + 1];
                    }
                }
                $j = $end;
                continue;
            }
            if ($token->is(T_VARIABLE) && ($token->text === '$table' || $token->text === '$fields')) {
                $equals = TokenIndex::nextSignificant($tokens, $j);
                if ($equals !== null && self::isChar($tokens[$equals], '=')) {
                    $end = $this->statementEnd($file, $equals + 1);
                    $class[$token->text === '$table' ? 'table' : 'fields'] = ['start' => $equals + 1, 'end' => $end, 'line' => $token->line];
                    $j = $end;
                }
            }
        }
        $this->classes[strtolower($name)] = $class;
        return $close;
    }

    /**
     * `$this->table = …` y `$this->fields… = …` dentro de un método.
     *
     * @param string $file
     * @param int $open
     * @param int $close
     * @param string[] $notes
     */
    private function readRuntime(string $file, int $open, int $close, array &$notes): void
    {
        $tokens = $this->files[$file]['tokens'];
        for ($k = $open + 1; $k < $close; $k++) {
            if ($tokens[$k]->text !== '$this') {
                continue;
            }
            $arrow = TokenIndex::nextSignificant($tokens, $k);
            $member = $arrow !== null && $tokens[$arrow]->is(T_OBJECT_OPERATOR) ? TokenIndex::nextSignificant($tokens, $arrow) : null;
            if ($member === null || !in_array($tokens[$member]->text, ['table', 'fields'], true)) {
                continue;
            }
            $after = TokenIndex::nextSignificant($tokens, $member);
            $end = $this->statementEnd($file, $k);
            $positions = $this->significant($file, $k, $end);
            $assigns = in_array(ord('='), array_map(fn(int $p): int => $tokens[$p]->id, $positions), true);
            if ($after !== null && (self::isChar($tokens[$after], '=') || (self::isChar($tokens[$after], '[') && $assigns))) {
                $what = $tokens[$member]->text === 'table' ? 'la tabla se reasigna en ejecución' : '$fields cambia en ejecución';
                $notes[] = "{$what} en {$file}:{$tokens[$k]->line}: " . mb_substr($this->safe($file, $positions, $this->text($file, $positions)), 0, 120);
            }
        }
    }

    //──── Evaluación ───────────────────────────────────────────────────────────────────────────────

    /**
     * El valor del tramo [$start, $end) de un archivo, en el contexto de una clase.
     *
     * @param string $owner La clase (en minúsculas) en la que está escrito.
     * @param int $start
     * @param int $end
     * @param int $depth
     * @return array{resolved:bool,value:mixed,text:string,reason:string}
     */
    private function evaluate(string $owner, int $start, int $end, int $depth): array
    {
        $file = $this->classes[$owner]['file'];
        $tokens = $this->files[$file]['tokens'];
        $positions = $this->significant($file, $start, $end);
        $text = $this->text($file, $positions);
        if ($positions === []) {
            return self::fail($text, 'vacía');
        }
        if ($depth > self::MAX_DEPTH) {
            return self::fail($text, 'demasiadas indirecciones');
        }
        $parts = $this->split($file, $positions, '.');
        if (count($parts) > 1) {
            $value = '';
            foreach ($parts as $part) {
                $piece = $this->evaluate($owner, $part[0], end($part) + 1, $depth + 1);
                if (!$piece['resolved'] || !is_scalar($piece['value'])) {
                    return self::fail($text, 'un trozo de la concatenación no se resuelve: ' . $piece['text']);
                }
                $value .= (string) $piece['value'];
            }
            return self::ok($text, $value);
        }
        $first = $tokens[$positions[0]];
        $last = $tokens[end($positions)];
        $count = count($positions);
        $closes = $this->files[$file]['match'][$positions[0]] ?? null;
        if (self::isChar($first, '(') && $closes === end($positions)) {
            return $this->evaluate($owner, $positions[0] + 1, $closes, $depth + 1);
        }
        $elements = $this->arrayElements($file, $positions);
        if ($elements !== null) {
            $values = [];
            foreach ($elements as [$keyPositions, $valuePositions]) {
                $item = $valuePositions !== [] ? $this->evaluate($owner, $valuePositions[0], end($valuePositions) + 1, $depth + 1) : self::fail('', 'elemento vacío');
                if (!$item['resolved']) {
                    return self::fail($text, 'un elemento no se resuelve: ' . $item['text']);
                }
                if ($keyPositions === []) {
                    $values[] = $item['value'];
                    continue;
                }
                $itemKey = $this->evaluate($owner, $keyPositions[0], end($keyPositions) + 1, $depth + 1);
                if (!$itemKey['resolved'] || !(is_int($itemKey['value']) || is_string($itemKey['value']))) {
                    return self::fail($text, 'una clave no se resuelve: ' . $itemKey['text']);
                }
                $values[$itemKey['value']] = $item['value'];
            }
            return self::ok($text, $values);
        }
        if ($count === 2 && self::isChar($first, '-') && $last->is([T_LNUMBER, T_DNUMBER])) {
            return self::ok($text, $last->is(T_LNUMBER) ? -intval(str_replace('_', '', $last->text), 0) : -floatval(str_replace('_', '', $last->text)));
        }
        if ($count === 1) {
            if ($first->is(T_LNUMBER)) {
                return self::ok($text, intval(str_replace('_', '', $first->text), 0));
            }
            if ($first->is(T_DNUMBER)) {
                return self::ok($text, floatval(str_replace('_', '', $first->text)));
            }
            if ($first->is(T_CONSTANT_ENCAPSED_STRING)) {
                return self::ok($text, self::unquote($first->text));
            }
            if ($first->is(T_STRING) && in_array(strtolower($first->text), ['true', 'false', 'null'], true)) {
                return self::ok($text, ['true' => true, 'false' => false, 'null' => null][strtolower($first->text)]);
            }
        }
        if ($count === 3 && $tokens[$positions[1]]->is(T_DOUBLE_COLON)) {
            $class = $this->className($owner, $first->text);
            $member = $tokens[$positions[2]];
            if ($class === null) {
                return self::fail($text, "no se sabe de qué clase es «{$first->text}»");
            }
            if ($member->is(T_CLASS)) {
                return self::ok($text, $class);
            }
            if ($member->is(T_STRING)) {
                return $this->constant($class, $member->text, $text, $depth);
            }
        }
        if ($first->is(T_NEW)) {
            return self::fail($text, 'un objeto');
        }
        $open = null;
        foreach ($positions as $index => $position) {
            if (self::isChar($tokens[$position], '(')) {
                $open = $index;
                break;
            }
        }
        if ($open !== null && self::isChar($last, ')')) {
            return self::fail($text, 'una llamada, que no se ejecuta');
        }
        return self::fail($text, 'forma que no se evalúa');
    }

    /**
     * Una constante de una clase leída (o de sus padres leídos); nunca la de una clase que no se leyó.
     *
     * @param string $class
     * @param string $name
     * @param string $text
     * @param int $depth
     * @return array{resolved:bool,value:mixed,text:string,reason:string}
     */
    private function constant(string $class, string $name, string $text, int $depth): array
    {
        if (AtlasSecrets::constantName($name)) {
            return self::fail($text, 'el valor de una constante con nombre de secreto no se enseña');
        }
        $key = strtolower($class);
        foreach ($this->ancestry($key) as $owner) {
            $declared = $this->classes[$owner]['constants'][strtoupper($name)] ?? null;
            if ($declared === null) {
                continue;
            }
            $id = $owner . '::' . strtoupper($name);
            if (isset($this->constantCache[$id])) {
                /** @var array{resolved:bool,value:mixed,text:string,reason:string} $cached */
                $cached = $this->constantCache[$id];
                return ['text' => $text] + $cached;
            }
            if (isset($this->evaluating[$id])) {
                return self::fail($text, 'constante circular');
            }
            $this->evaluating[$id] = true;
            $value = $this->evaluate($owner, $declared['start'], $declared['end'], $depth + 1);
            unset($this->evaluating[$id]);
            $this->constantCache[$id] = $value;
            return ['text' => $text] + $value;
        }
        //Sin reflexión: dependería de lo ya cargado, y la clase puede no ser de la raíz.
        return self::fail($text, "la constante {$class}::{$name} no se lee (su clase no está en los archivos leídos)");
    }

    /**
     * El nombre completo que nombra $written en la clase $owner (self, static y parent incluidos).
     *
     * @param string $owner
     * @param string $written
     * @return string|null
     */
    private function className(string $owner, string $written): ?string
    {
        $class = $this->classes[$owner];
        $lower = strtolower($written);
        if ($lower === 'self' || $lower === 'static') {
            return $class['name'];
        }
        if ($lower === 'parent') {
            return $class['parent'];
        }
        return TokenIndex::resolveClass($written, $class['namespace'], $class['uses']);
    }

    /**
     * Los elementos de un array literal (`[…]` o `array(…)`) como [posiciones de la clave, posiciones del valor]; null si
     * el tramo no es un array literal.
     *
     * @param string $file
     * @param int[] $positions
     * @return array<int,array{0:int[],1:int[]}>|null
     */
    private function arrayElements(string $file, array $positions): ?array
    {
        $tokens = $this->files[$file]['tokens'];
        $match = $this->files[$file]['match'];
        if ($positions === []) {
            return null;
        }
        $first = $tokens[$positions[0]];
        $last = end($positions);
        if (self::isChar($first, '[') && ($match[$positions[0]] ?? null) === $last) {
            $inner = array_slice($positions, 1, -1);
        } elseif ($first->is(T_ARRAY) && isset($positions[1]) && self::isChar($tokens[$positions[1]], '(') && ($match[$positions[1]] ?? null) === $last) {
            $inner = array_slice($positions, 2, -1);
        } else {
            return null;
        }
        $elements = [];
        foreach ($this->split($file, $inner, ',') as $element) {
            $arrow = null;
            foreach ($this->topLevel($file, $element) as $index) {
                if ($tokens[$element[$index]]->is(T_DOUBLE_ARROW)) {
                    $arrow = $index;
                    break;
                }
            }
            $elements[] = $arrow === null ? [[], $element] : [array_slice($element, 0, $arrow), array_slice($element, $arrow + 1)];
        }
        return $elements;
    }

    /**
     * Las posiciones no ignorables de [$start, $end).
     *
     * @param string $file
     * @param int $start
     * @param int $end
     * @return list<int>
     */
    private function significant(string $file, int $start, int $end): array
    {
        $tokens = $this->files[$file]['tokens'];
        $positions = [];
        for ($i = $start; $i < $end && isset($tokens[$i]); $i++) {
            if (!$tokens[$i]->isIgnorable()) {
                $positions[] = $i;
            }
        }
        return $positions;
    }

    /**
     * Los índices (dentro de $positions) de primer nivel.
     *
     * @param string $file
     * @param int[] $positions
     * @return int[]
     */
    private function topLevel(string $file, array $positions): array
    {
        $match = $this->files[$file]['match'];
        $top = [];
        $count = count($positions);
        for ($index = 0; $index < $count; $index++) {
            $top[] = $index;
            $closes = $match[$positions[$index]] ?? null;
            if ($closes !== null && $closes > $positions[$index]) {
                while ($index + 1 < $count && $positions[$index + 1] <= $closes) {
                    $index++;
                }
            }
        }
        return $top;
    }

    /**
     * Parte $positions por un separador de primer nivel.
     *
     * @param string $file
     * @param int[] $positions
     * @param string $separator
     * @return array<int,non-empty-list<int>>
     */
    private function split(string $file, array $positions, string $separator): array
    {
        $tokens = $this->files[$file]['tokens'];
        $cuts = [];
        foreach ($this->topLevel($file, $positions) as $index) {
            if (self::isChar($tokens[$positions[$index]], $separator)) {
                $cuts[$index] = true;
            }
        }
        $parts = [];
        $current = [];
        foreach ($positions as $index => $position) {
            if (isset($cuts[$index])) {
                if ($current !== []) {
                    $parts[] = $current;
                }
                $current = [];
                continue;
            }
            $current[] = $position;
        }
        if ($current !== []) {
            $parts[] = $current;
        }
        return $parts;
    }

    /**
     * El índice del `;` de primer nivel desde $from (o el del cierre que lo envuelve).
     *
     * @param string $file
     * @param int $from
     * @return int
     */
    private function statementEnd(string $file, int $from): int
    {
        $tokens = $this->files[$file]['tokens'];
        $match = $this->files[$file]['match'];
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            $closes = $match[$i] ?? null;
            if ($closes !== null && $closes > $i) {
                $i = $closes;
                continue;
            }
            if (self::isChar($tokens[$i], ';') || ($closes !== null && $closes < $i)) {
                return $i;
            }
        }
        return $count;
    }

    /**
     * @param string $file
     * @param int[] $positions
     * @return string
     */
    private function text(string $file, array $positions): string
    {
        $tokens = $this->files[$file]['tokens'];
        return trim(preg_replace('/\s+/', ' ', implode(' ', array_map(fn(int $p): string => $tokens[$p]->text, $positions))) ?? '');
    }

    //──── El esquema ───────────────────────────────────────────────────────────────────────────────

    private function readSchema(): void
    {
        $sql = is_file($this->schemaFile) ? file_get_contents($this->schemaFile) : false;
        if ($sql === false) {
            $this->unresolved[] = ['mapper' => null, 'file' => $this->schemaFile, 'line' => 0, 'what' => 'esquema', 'reason' => 'el .sql no se puede leer'];
            return;
        }
        $found = preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([\w$]+)`?\s*\(/i', $sql, $matches, PREG_OFFSET_CAPTURE);
        if ($found === false) {
            $this->unresolved[] = ['mapper' => null, 'file' => $this->schemaFile, 'line' => 0, 'what' => 'esquema', 'reason' => 'la expresión de CREATE TABLE falló'];
            return;
        }
        foreach ($matches[0] as $index => [$whole, $offset]) {
            $table = $matches[1][$index][0];
            $line = substr_count(substr($sql, 0, $offset), "\n") + 1;
            $body = self::parenthesized($sql, $offset + strlen($whole) - 1);
            if ($body === null) {
                $this->unresolved[] = ['mapper' => null, 'file' => $this->schemaFile, 'line' => $line, 'what' => 'esquema', 'reason' => "CREATE TABLE `{$table}` sin cerrar"];
                continue;
            }
            $this->schema[$table] = self::readCreateBody($body) + ['file' => $this->schemaFile, 'line' => $line];
        }
    }

    /**
     * Lo de dentro del paréntesis que abre en $open, sin contar los de dentro de comillas; null si no cierra.
     *
     * @param string $sql
     * @param int $open
     * @return string|null
     */
    private static function parenthesized(string $sql, int $open): ?string
    {
        $depth = 0;
        $quote = null;
        $length = strlen($sql);
        for ($i = $open; $i < $length; $i++) {
            $char = $sql[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return substr($sql, $open + 1, $i - $open - 1);
                }
            }
        }
        return null;
    }

    /**
     * @param string $body
     * @return array{columns:array<string,array{type:string,base:string,null:bool,default:?string}>,primaryKey:string[],foreign:array<int,array{column:string,table:string,field:string}>}
     */
    private static function readCreateBody(string $body): array
    {
        $items = [];
        $depth = 0;
        $quote = null;
        $current = '';
        $length = strlen($body);
        for ($i = 0; $i < $length; $i++) {
            $char = $body[$i];
            $current .= $char;
            if ($quote !== null) {
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $body[++$i];
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $items[] = trim(substr($current, 0, -1));
                $current = '';
            }
        }
        $items[] = trim($current);
        $columns = [];
        $primary = [];
        $foreign = [];
        foreach ($items as $item) {
            if (preg_match('/^`([^`]+)`\s+([a-z]+)(\([^)]*\))?((?:\s+unsigned)?)/i', $item, $column) === 1) {
                $name = $column[1];
                $default = preg_match("/\\bDEFAULT\\s+('(?:[^'\\\\]|\\\\.|'')*'|\\S+)/i", $item, $value) === 1 ? $value[1] : null;
                if ($default !== null && self::isSecretName($name)) {
                    $default = '…';
                }
                $columns[$name] = ['type' => strtolower($column[2] . $column[3] . $column[4]), 'base' => strtolower($column[2]), 'null' => preg_match('/\bNOT\s+NULL\b/i', $item) !== 1, 'default' => $default];
            } elseif (preg_match('/^PRIMARY\s+KEY\s*\(([^)]*)\)/i', $item, $key) === 1) {
                $primary = self::names($key[1]);
            } elseif (preg_match('/FOREIGN\s+KEY\s*\(([^)]*)\)\s*REFERENCES\s*`?([\w$]+)`?\s*\(([^)]*)\)/i', $item, $key) === 1) {
                $from = self::names($key[1]);
                $to = self::names($key[3]);
                foreach ($from as $position => $name) {
                    $foreign[] = ['column' => $name, 'table' => $key[2], 'field' => $to[$position] ?? '?'];
                }
            }
        }
        return ['columns' => $columns, 'primaryKey' => $primary, 'foreign' => $foreign];
    }

    /**
     * @param string $list `a`, `b`
     * @return string[]
     */
    private static function names(string $list): array
    {
        return array_values(array_filter(array_map(fn(string $name): string => trim($name, " `\t\n\r"), explode(',', $list)), fn(string $name): bool => $name !== ''));
    }

    //──── Utilidades ───────────────────────────────────────────────────────────────────────────────

    /**
     * $text, o SECRET_TEXT si el tramo tiene una cadena con nombre de secreto que no sea una opción del ORM (`primary_key`
     * no lo es): la clave de una columna secreta deja ver su valor. Un nombre (de constante, de variable) no es un valor.
     *
     * @param string $file
     * @param int[] $positions
     * @param string $text
     * @return string
     */
    private function safe(string $file, array $positions, string $text): string
    {
        $tokens = $this->files[$file]['tokens'];
        foreach ($positions as $position) {
            $token = $tokens[$position];
            if (!$token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                continue;
            }
            $name = $token->is(T_CONSTANT_ENCAPSED_STRING) ? self::unquote($token->text) : $token->text;
            if (in_array($name, self::FIELD_OPTIONS, true)) {
                continue;
            }
            if (self::isSecretName($name)) {
                return self::SECRET_TEXT;
            }
        }
        return $text;
    }

    /**
     * Si el valor por defecto de una columna con ese nombre se esconde: el criterio de los parámetros del atlas.
     *
     * @param string $name
     * @return bool
     */
    private static function isSecretName(string $name): bool
    {
        return AtlasSecrets::parameterName($name, false);
    }

    /**
     * Si el token es ese carácter suelto (un `(` dentro de una cadena con variables es otro token con el mismo texto).
     *
     * @param \PhpToken $token
     * @param string $char
     * @return bool
     */
    private static function isChar(\PhpToken $token, string $char): bool
    {
        return $token->id === ord($char);
    }

    /**
     * @param string $literal Con sus comillas.
     * @return string
     */
    private static function unquote(string $literal): string
    {
        $inner = substr($literal, 1, -1);
        return $literal[0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $inner) : stripcslashes($inner);
    }

    /**
     * @param string $text
     * @param mixed $value
     * @return array{resolved:bool,value:mixed,text:string,reason:string}
     */
    private static function ok(string $text, mixed $value): array
    {
        return ['resolved' => true, 'value' => $value, 'text' => $text, 'reason' => ''];
    }

    /**
     * @param string $text
     * @param string $reason
     * @return array{resolved:bool,value:mixed,text:string,reason:string}
     */
    private static function fail(string $text, string $reason): array
    {
        return ['resolved' => false, 'value' => null, 'text' => $text, 'reason' => $reason];
    }
}
