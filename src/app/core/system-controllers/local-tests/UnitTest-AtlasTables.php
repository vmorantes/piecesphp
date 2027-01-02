<?php

//El mapa del código, R3 (ADR 0091): las tablas de los mappers, sus columnas y claves foráneas, y el cotejo con el .sql,
//sobre un corpus propio y sobre src/app. Escribe solo en su temporal, que borra; AtlasStore::app() pone al día files/atlas/.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\TableIndex;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-tables', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasTables] Las tablas del mapa del código: mappers, columnas, claves foráneas y el cotejo con el .sql\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
    };
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 900);

    $corpus = <<<'CORPUS'
<?php
namespace Zz\Orm;

use PiecesPHP\Core\Database\EntityMapper;

class OwnerMapper extends EntityMapper
{
    const PREFIX_TABLE = 'zz_';
    const TABLE = 'owners';
    protected $fields = [
        'id' => ['type' => 'int', 'primary_key' => true],
        'name' => ['type' => 'varchar', 'null' => true],
        'apiKey' => ['type' => 'varchar', 'default' => 'valor-que-no-sale'],
        'level' => ['type' => 'int', 'default' => self::API_KEY],
        'origin' => ['type' => 'int', 'default' => \PiecesPHP\Core\Atlas\TableIndex::MAX_DEPTH],
        'secretCode' => ['type' => 'varchar', 'default' => make_it('crudo-que-no-sale')],
    ];
    const API_KEY = 'clave-que-no-sale';
    protected $table = self::PREFIX_TABLE . self::TABLE;
}

class PetMapper extends EntityMapper
{
    const TABLE = 'zz_pets';
    protected $table = self::TABLE;
    protected $fields = [
        'id' => ['type' => 'bigint', 'primary_key' => true],
        'owner' => ['type' => 'int', 'reference_table' => OwnerMapper::PREFIX_TABLE . OwnerMapper::TABLE, 'reference_field' => 'id', 'mapper' => OwnerMapper::class], //L-OWNER
        'status' => ['type' => 'int', 'default' => self::ACTIVE],
        'createdAt' => ['type' => 'datetime'],
        'notes' => ['type' => 'text', 'meta' => true],
        'weird' => ['type' => Elsewhere::TYPE, Elsewhere::OPTION => 1],
    ];
    const ACTIVE = 1;

    public function __construct($table = 'zz_trampa')
    {
        $this->fields['apiKey2'] = ['type' => 'json', 'default' => 'runtime-que-no-sale'];
    }
}

class OpaqueMapper extends PetMapper
{
    protected $table = 'zz_opaque';
    protected $fields = Elsewhere::FIELDS; //L-OPAQUE
}

class NoTableMapper extends EntityMapper
{
}

class PetChildMapper extends PetMapper
{
    protected $fields = [
        'id' => ['type' => 'bigint', 'primary_key' => true],
        'nick' => ['type' => 'varchar'],
    ];
}

class TokenRecord extends \PiecesPHP\Core\BaseModel
{
    protected $table = 'zz_tokens';
}
CORPUS;
    $schemaWith = <<<'SQL'
-- Corpus de la suite
CREATE TABLE `zz_owners` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) DEFAULT NULL,
  `apiKey` varchar(64) NOT NULL DEFAULT 'otro-valor-que-no-sale',
  `level` int(11) DEFAULT NULL,
  `origin` int(11) DEFAULT NULL,
  `secretCode` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB;
CREATE TABLE `zz_pets` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `owner` int(11) NOT NULL,
  `status` int(11) NOT NULL DEFAULT 1,
  `createdAt` datetime NOT NULL,
  `extraCol` decimal(10,2) DEFAULT NULL COMMENT 'una, con comas',
  `weird` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `owner` (`owner`),
  CONSTRAINT `zz_pets_ibfk_1` FOREIGN KEY (`owner`) REFERENCES `zz_owners` (`id`)
) ENGINE=InnoDB;
CREATE TABLE `zz_opaque` (`id` int(11) NOT NULL, PRIMARY KEY (`id`));
CREATE TABLE `zz_tokens` (`id` int(11) NOT NULL, `token` varchar(64) NOT NULL DEFAULT 'tok-que-no-sale', PRIMARY KEY (`id`));
CREATE TABLE `zz_only_sql` (`id` int(11) NOT NULL, `code` char(3) NOT NULL, PRIMARY KEY (`id`));
SQL;
    $schemaWithout = str_replace("  `extraCol` decimal(10,2) DEFAULT NULL COMMENT 'una, con comas',\n", '', $schemaWith);
    $lineOf = function (string $needle) use ($corpus): int {
        foreach (explode("\n", $corpus) as $number => $text) {
            if (str_contains($text, $needle)) {
                return $number + 1;
            }
        }
        return 0;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-tables-' . bin2hex(random_bytes(4));
    $remove = function (string $path) use (&$remove): void {
        if (is_link($path)) {
            //RETORNO-IGNORADO: la limpieza; un enlace se quita sin seguirlo, y el último check comprueba el temporal.
            @unlink($path);
        } elseif (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path . '/' . $entry);
                }
            }
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @rmdir($path);
        } elseif (is_file($path)) {
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @unlink($path);
        }
    };

    try {
        if (!mkdir($root . '/app', 0777, true) || file_put_contents($root . '/app/m.php', $corpus) === false
            || file_put_contents($root . '/with.sql', $schemaWith) === false || file_put_contents($root . '/without.sql', $schemaWithout) === false) {
            throw new \RuntimeException("no se pudo escribir el corpus en {$root}");
        }

        //─── a · Los mappers y sus tablas ───────────────────────────────────────────────────────────────
        echoTerminal('[a] Los mappers del índice y sus tablas');
        $graph = (new AtlasStore($root . '/app', $root))->graph();
        $mappers = TableIndex::mappersOf($graph);
        $records = TableIndex::recordsOf($graph);
        $ids = array_column($mappers, 'id');
        sort($ids);
        $check($ids === ['Zz\\Orm\\NoTableMapper', 'Zz\\Orm\\OpaqueMapper', 'Zz\\Orm\\OwnerMapper', 'Zz\\Orm\\PetChildMapper', 'Zz\\Orm\\PetMapper'] && array_column($records, 'id') === ['Zz\\Orm\\TokenRecord'], 'a1 los cinco mappers (también los que heredan de otro mapper) y el ActiveRecord', $show([$ids, $records]));
        $index = new TableIndex($mappers, $root, $root . '/with.sql', $records);
        $check($index->tableOfMapper('Zz\\Orm\\OwnerMapper') === 'zz_owners' && $index->tableOfMapper('\\Zz\\Orm\\OpaqueMapper') === 'zz_opaque', 'a2 la tabla por concatenación de dos constantes y la literal', $show($index->mappers()));
        $check($index->tableOfMapper('Zz\\Orm\\PetMapper') === 'zz_pets', 'a3 DISCRIMINANTE: la tabla por constante; el parámetro `$table = \'zz_trampa\'` del constructor no es la propiedad', $show($index->mappers()['Zz\\Orm\\PetMapper'] ?? null));
        $check($index->tableOfMapper('Zz\\Orm\\NoTableMapper') === null && str_contains((string) ($index->mappers()['Zz\\Orm\\NoTableMapper']['reason'] ?? ''), 'no declara $table'), 'a4 sin $table: null, con su motivo', $show($index->mappers()['Zz\\Orm\\NoTableMapper'] ?? null));
        $check(array_keys($index->tables()) === ['zz_only_sql', 'zz_opaque', 'zz_owners', 'zz_pets', 'zz_tokens'] && ($index->tables()['zz_only_sql']['mappers'] ?? null) === [] && ($index->tables()['zz_only_sql']['records'] ?? null) === [] && ($index->tables()['zz_owners']['inSchema'] ?? null) === true, 'a5 las tablas: las de los mappers, la del ActiveRecord y la que solo está en el .sql', $show(array_keys($index->tables())));
        $tokens = $index->tables()['zz_tokens'] ?? [];
        $tokenColumns = $index->columnsOfMapper('Zz\\Orm\\TokenRecord');
        $check($index->tableOfMapper('Zz\\Orm\\TokenRecord') === 'zz_tokens' && ($tokens['records'] ?? null) === ['Zz\\Orm\\TokenRecord'] && ($tokens['mappers'] ?? null) === [] && ($tokens['columnsFrom'] ?? null) === 'schema'
            && array_keys($tokenColumns ?? []) === ['id', 'token'] && ($tokenColumns['id']['primary_key'] ?? null) === true && ($tokenColumns['token']['default'] ?? null) === '…', 'a6 DISCRIMINANTE: el ActiveRecord tiene tabla (bajo `records`) y sus columnas son las del .sql', $show([$tokens['records'] ?? null, $tokenColumns]));
        $check($index->tableOfMapper('Zz\\Orm\\PetChildMapper') === 'zz_pets' && ($index->tables()['zz_pets']['mappers'] ?? null) === ['Zz\\Orm\\PetMapper', 'Zz\\Orm\\PetChildMapper'], 'a7 DISCRIMINANTE: una hija sin $table propio hereda la de su padre', $show($index->mappers()['Zz\\Orm\\PetChildMapper'] ?? null));
        echoTerminal(' ');

        //─── b · Las columnas ───────────────────────────────────────────────────────────────────────────
        echoTerminal('[b] Las columnas de $fields');
        $pets = $index->tables()['zz_pets'] ?? [];
        $expectedOwner = ['type' => 'int', 'null' => false, 'default' => null, 'primary_key' => false, 'reference_table' => 'zz_owners', 'reference_field' => 'id', 'mapper' => 'Zz\\Orm\\OwnerMapper', 'meta' => false, 'line' => $lineOf('//L-OWNER'), 'notSeen' => []];
        $check(($pets['columns']['owner'] ?? null) === $expectedOwner, 'b1 la columna con clave foránea: tipo, referencia por constantes de otra clase y el mapper por ::class', $show($pets['columns']['owner'] ?? null));
        $check(array_keys($pets['columns'] ?? []) === ['id', 'owner', 'status', 'createdAt', 'notes', 'weird'] && ($pets['columns']['status']['default'] ?? null) === 1 && ($pets['columns']['id']['primary_key'] ?? null) === true && ($pets['columns']['notes']['meta'] ?? null) === true, 'b2 las seis columnas, el default por constante, la clave primaria y la meta', $show($pets['columns'] ?? null));
        $owners = $index->tables()['zz_owners'] ?? [];
        $everything = (string) json_encode([$index->tables(), $index->unresolved(), $index->columnsOfMapper('Zz\\Orm\\PetChildMapper')], \JSON_UNESCAPED_UNICODE);
        $check(($owners['columns']['apiKey']['default'] ?? null) === '…' && ($owners['schema']['columns']['apiKey']['default'] ?? null) === '…' && !str_contains($everything, 'que-no-sale'), 'b3 el default de una columna con nombre de secreto sale «…», en el mapper y en el .sql; ningún valor secreto del corpus sale en nada', $show($owners['columns']['apiKey'] ?? null));
        $runtime = array_values(array_filter($pets['notSeen'] ?? [], fn(string $note): bool => str_contains($note, '$fields cambia en ejecución')));
        $check(count($runtime) === 1 && str_contains($runtime[0], TableIndex::SECRET_TEXT), 'b4 DISCRIMINANTE: el `$this->fields[...] =` del constructor queda dicho, sin el texto de un valor que nombra un secreto', $show($runtime));
        $opaque = array_values(array_filter($index->unresolved(), fn(array $item): bool => $item['mapper'] === 'Zz\\Orm\\OpaqueMapper'));
        $check(count($opaque) === 1 && $opaque[0]['what'] === 'campos' && $opaque[0]['line'] === $lineOf('//L-OPAQUE') && str_contains($opaque[0]['reason'], 'no es un array literal') && ($index->tables()['zz_opaque']['columns'] ?? null) === [], 'b5 un $fields que no es un array literal: no visto, con su motivo y su línea', $show($opaque));
        $level = $owners['columns']['level'] ?? [];
        $check(array_key_exists('default', $level) && $level['default'] === null && str_contains($show($level['notSeen'] ?? []), 'constante con nombre de secreto no se enseña'), 'b6 DISCRIMINANTE: el valor de una constante con nombre de secreto no se enseña (default null, con su nota)', $show($level));
        $origin = $owners['columns']['origin'] ?? [];
        $check(array_key_exists('default', $origin) && $origin['default'] === null && str_contains($show($origin['notSeen'] ?? []), 'no está en los archivos leídos'), 'b7 DISCRIMINANTE: la constante de una clase cargada pero no leída no se resuelve por reflexión', $show($origin));
        $secretCode = $owners['columns']['secretCode'] ?? [];
        $check(($secretCode['notSeen'] ?? null) === ['default: no se resuelve: ' . TableIndex::SECRET_TEXT], 'b8 DISCRIMINANTE: el default sin resolver de una columna con nombre de secreto no deja su texto crudo en notSeen', $show($secretCode));
        $weird = $pets['columns']['weird'] ?? [];
        $check(array_key_exists('type', $weird) && $weird['type'] === null && count(array_filter($weird['notSeen'] ?? [], fn(string $note): bool => str_contains($note, 'una opción con clave sin resolver'))) === 1, 'b9 DISCRIMINANTE: el tipo sin resolver queda null y la opción con clave sin resolver queda anotada', $show($weird));
        $check(array_keys($index->columnsOfMapper('Zz\\Orm\\PetChildMapper') ?? []) === ['id', 'nick'] && array_keys($index->columnsOfMapper('\\Zz\\Orm\\PetMapper') ?? []) === ['id', 'owner', 'status', 'createdAt', 'notes', 'weird'] && $index->columnsOfMapper('Zz\\Orm\\OpaqueMapper') === null, 'b10 DISCRIMINANTE: dos mappers con la misma tabla, cada uno con sus columnas; sin $fields leído, null', $show($index->columnsOfMapper('Zz\\Orm\\PetChildMapper')));
        echoTerminal(' ');

        //─── c · Las claves foráneas y el esquema ───────────────────────────────────────────────────────
        echoTerminal('[c] Las claves foráneas y el esquema');
        $check(($pets['foreign'] ?? null) === [['column' => 'owner', 'table' => 'zz_owners', 'field' => 'id', 'sources' => ['mapper', 'sql']]], 'c1 la clave foránea, vista por el mapper y por el .sql', $show($pets['foreign'] ?? null));
        $schema = $pets['schema'] ?? [];
        $check(($schema['primaryKey'] ?? null) === ['id'] && ($schema['columns']['extraCol'] ?? null) === ['type' => 'decimal(10,2)', 'base' => 'decimal', 'null' => true, 'default' => 'NULL'] && count($schema['columns'] ?? []) === 6, 'c2 el .sql: columnas con su tipo (una coma dentro del tipo y del comentario no parte), nulo y clave primaria', $show($schema));
        echoTerminal(' ');

        //─── d · El cotejo ──────────────────────────────────────────────────────────────────────────────
        echoTerminal('[d] El cotejo con el .sql');
        $expectedDiff = ['zz_pets' => ['inSchema' => true, 'onlyMapper' => [], 'onlySchema' => ['extraCol'], 'types' => [], 'foreign' => []]];
        $check($index->schemaDiff() === $expectedDiff, 'd1 DISCRIMINANTE: la columna de más en el .sql (la meta no cuenta; un tipo sin resolver no da «familia»; sin $fields leído o en un ActiveRecord no se compara)', $show($index->schemaDiff()));
        $clean = new TableIndex($mappers, $root, $root . '/without.sql', $records);
        $check($clean->schemaDiff() === [], 'd2 DISCRIMINANTE: sin esa columna, el cotejo queda vacío', $show($clean->schemaDiff()));
        $check(TableIndex::typeMismatch('int', 'bigint') === 'ancho' && TableIndex::typeMismatch('datetime', 'int') === 'familia' && TableIndex::typeMismatch('json', 'longtext') === null && TableIndex::typeMismatch('varchar', 'char') === null, 'd3 las equivalencias de tipos: casa, ancho y familia');
        $check(TableIndex::typeMismatch('float', 'double') === null, 'd3b DISCRIMINANTE: un float del mapper casa con el double que escribe SchemeCreator');
        $missing = new TableIndex($mappers, $root, $root . '/no-existe.sql', $records);
        $check(($missing->schemaDiff()['zz_pets']['inSchema'] ?? null) === false && ($missing->schemaDiff()['zz_tokens']['inSchema'] ?? null) === false && $missing->columnsOfMapper('Zz\\Orm\\TokenRecord') === null && count(array_filter($missing->unresolved(), fn(array $item): bool => $item['what'] === 'esquema')) === 1, 'd4 sin .sql: cada tabla falta en el esquema, y lo dice', $show($missing->unresolved()));
        echoTerminal(' ');

        //─── e · src/app ────────────────────────────────────────────────────────────────────────────────
        echoTerminal('[e] Las tablas de src/app contra databases/piecesphp_structure.sql');
        $store = AtlasStore::app();
        $src = rtrim($store->absolute(''), '/');
        $appMappers = TableIndex::mappersOf($store->graph());
        $appRecords = TableIndex::recordsOf($store->graph());
        $app = new TableIndex($appMappers, $src, dirname($src) . '/databases/piecesphp_structure.sql', $appRecords);
        $resolved = array_filter($app->mappers(), fn(array $mapper): bool => $mapper['kind'] === 'mapper' && $mapper['table'] !== null);
        $resolvedRecords = array_filter($app->mappers(), fn(array $mapper): bool => $mapper['kind'] === 'record' && $mapper['table'] !== null);
        $missingTable = array_filter($app->mappers(), fn(array $mapper): bool => $mapper['table'] === null);
        echoTerminal('   mappers: ' . count($appMappers) . ' (con tabla ' . count($resolved) . '); ActiveRecord: ' . count($appRecords) . ' (con tabla ' . count($resolvedRecords) . '); sin tabla: ' . $show(array_map(fn(array $m): ?string => $m['reason'], $missingTable)));
        $check(count($resolved) >= 33, 'e1 las 33 tablas de los mappers concretos se resuelven', count($resolved) . ' de ' . count($appMappers));
        $check($app->tableOfMapper('PiecesPHP\\UserSystem\\ORM\\UsersModel') === 'pcsphp_users' && $app->tableOfMapper('PiecesPHP\\Tokens\\ORM\\TokenModel') === 'pcsphp_tokens', 'e2 la tabla de UsersModel es pcsphp_users y la del ActiveRecord TokenModel, pcsphp_tokens');
        $cities = $app->tables()['locations_cities']['columns']['state'] ?? [];
        $check(($cities['reference_table'] ?? null) === 'locations_states' && ($cities['mapper'] ?? null) === 'PiecesPHP\\App\\Locations\\Mappers\\StateMapper', 'e3 la clave foránea de CityMapper por constantes de otra clase', $show($cities));
        echoTerminal('   solo en el .sql: ' . $show(array_keys(array_filter($app->tables(), fn(array $table): bool => $table['mappers'] === [] && $table['records'] === []))));
        foreach ($app->unresolved() as $item) {
            echoTerminal('   no visto: ' . $show($item));
        }
        foreach ($app->schemaDiff() as $table => $diff) {
            echoTerminal("   cotejo {$table}: " . $show($diff));
        }
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $remove($root);
    }
    $check(!file_exists($root), 'el temporal de la suite queda borrado', $root);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R3 (ADR 0091): las tablas de los mappers, sus columnas y claves foráneas leídas por tokens, el esquema del .sql y su cotejo, sobre un corpus propio y sobre src/app.')->setEffects([CliActions::EFFECT_FILES])->register();
