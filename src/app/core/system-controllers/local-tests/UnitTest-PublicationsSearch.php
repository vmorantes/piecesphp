<?php

//La búsqueda por título de las publicaciones no distingue tildes ni mayúsculas, en el idioma base y en una traducción, y
//lee %, _ y | como texto; y el filtro por categoría y las fechas del recurso publications. Siembra en una transacción que se deshace.
//@areas nucleo
//@areas src/app/classes/Publications/
//@areas src/app/classes/SystemApprovals/
//@requires-module Publications\PublicationsRoutes

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteLists;
use PiecesPHP\Terminal\CliActions;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/publications-search', function ($args) {

    echoTerminal("\e[33m[TEST:PublicationsSearch] La búsqueda por título no distingue tildes ni mayúsculas\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
        return $condition;
    };

    $prefix = 'zz-busca-' . bin2hex(random_bytes(3));
    $table = PublicationMapper::TABLE;
    $approvals = SystemApprovalsMapper::TABLE;
    $categories = PublicationCategoryMapper::TABLE;
    $langSaved = Config::get_lang();
    $zoneSaved = date_default_timezone_get();
    $database = (new BaseModel())->getDatabase();
    $left = fn (): int => $database === null ? -1 : (int) $database->query("SELECT (SELECT COUNT(*) FROM `{$table}` WHERE folder LIKE '{$prefix}%') + (SELECT COUNT(*) FROM `{$approvals}` WHERE referenceAlias = '{$prefix}') + (SELECT COUNT(*) FROM `{$categories}` WHERE preferSlug LIKE '{$prefix}%')")->fetchColumn();
    try {
        if ($database === null) {
            throw new \RuntimeException('No hay conexión a la base.');
        }
        $userID = (int) $database->query('SELECT MIN(id) FROM `' . \PiecesPHP\UserSystem\ORM\UsersModel::TABLE . '`')->fetchColumn();
        $now = date('Y-m-d H:i:s');
        $check($database->beginTransaction(), 'c1 la siembra va en una transacción');
        $seed = function (string $name, string $title, string $meta, int $category = PublicationCategoryMapper::UNCATEGORIZED_ID, ?string $publicDate = null) use ($database, $prefix, $table, $approvals, $userID, $now): void {
            $rows = [
                $table => ['title' => $title, 'content' => 'zz', 'seoDescription' => 'zz', 'author' => $userID, 'category' => $category, 'mainImage' => '', 'thumbImage' => '', 'ogImage' => '', 'folder' => "{$prefix}-{$name}", 'visits' => 0, 'publicDate' => $publicDate ?? $now, 'createdAt' => $now, 'createdBy' => $userID, 'status' => PublicationMapper::ACTIVE, 'featured' => 0, 'meta' => $meta],
                //Aprobada: sin su fila de aprobación el listado no la da.
                $approvals => ['referenceAlias' => $prefix, 'referenceValue' => '', 'referenceTable' => $table, 'referenceDate' => $now, 'createdAt' => $now, 'createdBy' => $userID, 'status' => SystemApprovalsMapper::STATUS_APPROVED],
            ];
            foreach ($rows as $target => $row) {
                if ($target === $approvals) {
                    $row['referenceValue'] = (string) $database->lastInsertId();
                }
                $database->prepare("INSERT INTO `{$target}` (`" . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
            }
        };
        $titles = ['tilde' => 'Inscripción', 'llana' => 'Matricula', 'alta' => 'PROGRAMACIÓN', 'enye' => 'Año', 'ano' => 'Piano', 'porcentaje' => '100% real', 'cien' => '100 real', 'guion' => 'a_b', 'letra' => 'axb', 'barra' => 'c|d', 'otra' => 'cxd'];
        foreach ($titles as $name => $title) {
            $seed($name, "{$prefix} {$title}", (string) json_encode(['baseLang' => 'es', 'langData' => new \stdClass()]));
        }
        //La traducción sale del JSON de meta, con las tildes escritas tal cual o como \uXXXX.
        foreach (['json' => JSON_UNESCAPED_UNICODE, 'json-u' => 0] as $name => $flags) {
            $seed($name, "{$prefix} base {$name}", (string) json_encode(['baseLang' => 'es', 'langData' => ['en' => ['title' => "{$prefix} Señal Café {$name}"]]], $flags));
        }

        //Los títulos encontrados, sin el prefijo y ordenados.
        $find = function (string $text) use ($prefix): array {
            $found = [];
            foreach (PublicationsController::_all(1, 50, null, null, null, "{$prefix} {$text}")->elements() as $element) {
                $found[] = (string) ($element->title ?? '');
            }
            sort($found);
            return array_map(fn (string $title): string => mb_substr($title, mb_strlen($prefix) + 1), $found);
        };
        $expect = function (string $name, array $cases) use ($check, $find): void {
            foreach ($cases as [$text, $expected]) {
                $found = $find($text);
                $check($found === $expected, "{$name}: «{$text}» encuentra " . ($expected === [] ? 'nada' : '«' . implode('», «', $expected) . '»'), (string) json_encode($found, JSON_UNESCAPED_UNICODE));
            }
        };

        echoTerminal('[1/7] En el idioma base');
        Config::set_lang('es');
        $check(count($find('')) === 13, 'a0 CANARIO: sin más texto que el prefijo salen las trece sembradas', (string) count($find('')));
        $expect('a1 igual', [['Inscripción', ['Inscripción']], ['Matricula', ['Matricula']]]);
        $expect('a2 el título con tilde, buscado sin ella', [['inscripcion', ['Inscripción']], ['programacion', ['PROGRAMACIÓN']]]);
        $expect('a3 el título sin tilde, buscado con ella', [['matrícula', ['Matricula']]]);
        $expect('a4 mayúsculas en los dos sentidos', [['INSCRIPCIÓN', ['Inscripción']], ['INSCRIPCION', ['Inscripción']], ['programación', ['PROGRAMACIÓN']]]);
        $expect('a5 la «ñ» casa con la «n»', [['año', ['Año']], ['AÑO', ['Año']], ['ano', ['Año']], ['piaño', ['Piano']]]);
        $expect('a6 lo que no está', [['inscripcian', []]]);

        echoTerminal('[2/7] %, _ y | son texto');
        $expect('b1', [['100%', ['100% real']], ['a_b', ['a_b']], ['A_B', ['a_b']], ['c|d', ['c|d']], ['%real', []], ["'", []]]);

        echoTerminal('[3/7] En una traducción, que sale del JSON');
        Config::set_lang('en');
        $expect('c2', [['senal cafe', ['Señal Café json', 'Señal Café json-u']], ['SEÑAL CAFÉ', ['Señal Café json', 'Señal Café json-u']], ['sénal', ['Señal Café json', 'Señal Café json-u']], ['base', []]]);
        Config::set_lang('es');

        echoTerminal('[4/7] La búsqueda de las listas del sitio');
        $rows = ResourceRegistry::get('publications')?->page(0, 5, "{$prefix} inscripcion", new MarkContext('zz', 'zz'))['rows'] ?? [];
        $check(array_column($rows, 'title') === ["{$prefix} Inscripción"], 'd1 el recurso publications encuentra «Inscripción» con «inscripcion»', (string) json_encode($rows, JSON_UNESCAPED_UNICODE));

        echoTerminal('[5/7] El filtro por categoría de las listas del sitio');
        $resource = ResourceRegistry::get('publications') ?? throw new \RuntimeException('El recurso publications no está registrado.');
        $context = new MarkContext('zz', 'zz');
        //En inglés el orden cambia: con el nombre base en los dos idiomas, e8 no pasaría.
        $seedNamed = function (string $key, string $name, string $english) use ($database, $prefix, $categories): int {
            $database->prepare("INSERT INTO `{$categories}` (preferSlug, name, meta) VALUES (?, ?, ?)")->execute(["{$prefix}-{$key}", $name, (string) json_encode(['baseLang' => 'es', 'langData' => ['en' => ['name' => $english]]])]);
            return (int) $database->lastInsertId();
        };
        $seedCategory = fn (string $key, string $name, string $english): int => $seedNamed($key, "{$prefix} {$name}", "{$prefix} {$english}");
        $areas = $seedCategory('b', 'Barrios', 'Areas');
        $trees = $seedCategory('a', 'Árboles', 'Trees');
        $houses = $seedCategory('c', 'casas', 'Houses');
        $both = (string) json_encode(['baseLang' => 'es', 'langData' => ['en' => ['title' => 'zz']]]);
        $other = strrev($prefix);
        $seed('cat-1', "{$other} uno", $both, $trees, '2025-12-17 00:00:00');
        $seed('cat-2', "{$other} dos", $both, $trees, '2025-12-02 23:59:59');
        $seed('cat-3', "{$other} tres", $both, $areas, '2025-11-05 12:00:00');
        //Nombres que rompen un filtro: con símbolos, largo, con un espacio al final, un número, repetido al traducir y vacío.
        $symbols = "{$prefix} Años & «ferias» \"B\" d'or + 50%";
        $long = "{$prefix} " . str_repeat('ñ', 120);
        $seed('cat-4', "{$other} cuatro", $both, $seedNamed('d', $symbols, 'zz'), '2025-10-05 12:00:00');
        $seed('cat-5', "{$other} cinco", $both, $seedNamed('e', "{$long} ", 'zz'), '2025-10-04 12:00:00');
        $seed('cat-6', "{$other} seis", $both, $seedNamed('f', (string) $areas, 'zz'), '2025-10-03 12:00:00');
        $twinA = $seedNamed('g', "{$prefix} Danza", "{$prefix} Twin");
        $twinB = $seedNamed('h', "{$prefix} Teatro", "{$prefix} Twin");
        $seed('cat-7', "{$other} siete", $both, $twinA, '2025-10-02 12:00:00');
        $seed('cat-8', "{$other} ocho", $both, $twinB, '2025-10-01 12:00:00');
        $blank = $seedNamed('i', '', 'zz');
        $seed('cat-9', "{$other} nueve", $both, $blank, '2025-09-30 12:00:00');
        $seed('cat-10', "{$other} diez", $both, PublicationCategoryMapper::UNCATEGORIZED_ID, '2025-09-29 12:00:00');
        $hard = "\u{A0}{$prefix} Huerta\u{A0}";
        $seed('cat-11', "{$other} once", $both, $seedNamed('j', $hard, 'zz'), '2025-09-28 12:00:00');
        $hardBlank = $seedNamed('k', "\u{A0}", 'zz');
        //Más largos que el tope: uno empieza por un espacio duro y otro tiene uno justo donde se corta.
        $longHard = "\u{A0}{$prefix} " . str_repeat('x', 120);
        $longCut = str_pad("{$prefix} ", SiteLists::MAX_QUERY_LENGTH - 1, 'y') . "\u{A0}yy";
        $seed('cat-12', "{$other} doce", $both, $seedNamed('l', $longHard, 'zz'), '2025-09-27 12:00:00');
        $seed('cat-13', "{$other} trece", $both, $seedNamed('m', $longCut, 'zz'), '2025-09-26 12:00:00');
        $all = ['uno', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve', 'diez', 'once', 'doce', 'trece'];
        //Lo leído antes de sembrar no vale.
        $forget = function (): void {
            ResourceRegistry::swapForTesting(ResourceRegistry::all());
        };
        $forget();
        $titlesOf = fn (array $page): array => array_map(fn (string $title): string => str_replace("{$other} ", '', $title), array_column($page['rows'], 'title'));
        $byCategory = fn (string $value, string $query = '', int $offset = 0, int $limit = 20): array => $resource->page($offset, $limit, $query, $context, ['category' => $value]);
        $found = [$titlesOf($byCategory("{$prefix} Árboles")), $titlesOf($byCategory((string) $trees))];
        $check($found === [['uno', 'dos'], ['uno', 'dos']], 'e1 una categoría, por su nombre o por su id: solo sus publicaciones, en el orden de siempre', (string) json_encode($found, JSON_UNESCAPED_UNICODE));
        $found = [$titlesOf($byCategory("{$prefix} Árboles", "{$other} DOS")), $titlesOf($byCategory("{$prefix} Barrios", "{$other} dos")), $titlesOf($byCategory("{$prefix} casas"))];
        $check($found === [['dos'], [], []], 'e2 la categoría y el texto valen a la vez, y una categoría sin publicaciones no da ninguna', (string) json_encode($found, JSON_UNESCAPED_UNICODE));
        $pages = [$byCategory("{$prefix} Árboles", '', 0, 1), $byCategory("{$prefix} Árboles", '', 1, 1)];
        $check(array_map($titlesOf, $pages) === [['uno'], ['dos']] && array_column($pages, 'isFinal') === [false, true], 'e3 «Cargar más» sigue dentro de la categoría y sabe cuál es la última', (string) json_encode($pages, JSON_UNESCAPED_UNICODE));
        $found = $titlesOf($byCategory('', $other));
        $check($found === $all, 'e4 vacío es sin filtro', (string) json_encode($found, JSON_UNESCAPED_UNICODE));

        //Questions es de la sesión: el listado va por esta misma conexión.
        $questions = fn (): int => (int) $database->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1];
        $measure = function (string $value) use ($questions, $byCategory): array {
            $before = $questions();
            $rows = $byCategory($value)['rows'];
            return [count($rows), $questions() - $before - 1];
        };
        $forget();
        [$first, $canary] = [$measure("{$prefix} Árboles"), $measure("{$prefix} Árboles")];
        $check($canary[0] === 2 && $canary[1] > 0, 'e5 CANARIO: con una categoría que se ofrece sí hay filas y consultas', (string) json_encode($canary));
        $before = $questions();
        $resource->filterOptions('category', $context);
        $reads = [$first[1] - $canary[1], $questions() - $before - 1];
        $check($reads === [1, 0], 'e5b las categorías se leen una vez por petición: la primera lista hace una consulta más, y las opciones y las demás listas, ninguna', (string) json_encode([$first, $canary, $reads]));
        $internal = (string) PublicationCategoryMapper::UNCATEGORIZED_ID;
        PublicationCategoryMapper::uncategorizedCategory();
        $internalName = (string) (PublicationCategoryMapper::getBy(PublicationCategoryMapper::UNCATEGORIZED_ID, 'id', true)?->currentLangData('name') ?? '');
        $check($internalName !== '', 'e6 CANARIO: la categoría interna existe y tiene nombre');
        foreach (["{$trees}x", "{$trees} ", "{$trees}\n", "0{$trees}", "+{$trees}", "{$trees}.0", "{$trees} OR 1=1", 'abc', '-', '99999999999999999999', "{$prefix} árboles", "{$prefix} Trees", $internal, $internalName, (string) $blank, "\u{A0}", (string) $hardBlank] as $value) {
            $measured = $measure($value);
            $check($measured === [0, 0], 'e6 ' . json_encode($value, JSON_UNESCAPED_UNICODE) . ' no es de las que se ofrecen: ninguna fila y ninguna consulta', (string) json_encode($measured));
        }

        //Por donde entra un visitante: SiteLists limpia y corta el valor. Si su regla y la del nombre se separan, cae aquí.
        $served = fn (string $value): array => $titlesOf(['rows' => SiteLists::data('publications', ['category' => $value], $context)['body']['items']]);
        $found = [$served($symbols), $served("  {$prefix}\tÁrboles\n"), $served("{$long} "), $served(mb_substr($long, 0, SiteLists::MAX_QUERY_LENGTH))];
        $check($found === [['cuatro'], [], ['cinco'], ['cinco']] && $served(" {$prefix} \tÁrboles\n") === ['uno', 'dos'], 'e6b un nombre con símbolos, uno con blancos y uno más largo de lo que se acepta', (string) json_encode($found, JSON_UNESCAPED_UNICODE));
        $found = [$served("{$prefix} Huerta"), $served($hard), $served("\u{A0}{$prefix} Árboles"), $served(mb_trim($longHard)), $served($longCut)];
        $check($found === [['once'], ['once'], ['uno', 'dos'], ['doce'], ['trece']], 'e6d un espacio duro al borde del nombre o del valor no cuenta: el JavaScript de la lista lo recorta', (string) json_encode($found, JSON_UNESCAPED_UNICODE));
        $check($titlesOf($byCategory((string) $areas)) === ['seis'] && $titlesOf($byCategory("{$prefix} Barrios")) === ['tres'], 'e6c una categoría que se llama como el id de otra gana por su nombre');

        $mine = fn (): array => array_filter($resource->filterOptions('category', $context), fn (string $label): bool => str_starts_with($label, $prefix));
        $same = fn (array $names): array => array_combine($names, $names);
        $expected = $same([$symbols, "{$prefix} Árboles", "{$prefix} Barrios", "{$prefix} casas", "{$prefix} Danza", "{$long} ", "{$prefix} Teatro", $longCut]);
        $check($mine() === $expected, 'e7 las opciones, nombre => nombre y por nombre, sin que la tilde ni la mayúscula las descoloque', (string) json_encode($mine(), JSON_UNESCAPED_UNICODE));
        Config::set_lang('en');
        $expected = $same(["{$prefix} Areas", "{$prefix} Houses", "{$prefix} Trees", "{$prefix} Twin"]);
        $check($mine() === $expected, 'e8 en otro idioma, sus nombres y su orden, y dos categorías con el mismo nombre son una opción', (string) json_encode($mine(), JSON_UNESCAPED_UNICODE));
        //Las publicaciones de prueba se titulan «zz» en inglés: se reconocen por su fecha.
        $days = array_map(fn (string $value): array => array_column($byCategory($value)['rows'], 'dateISO'), ["{$prefix} Trees", "{$prefix} Árboles", "{$prefix} Twin", (string) $twinB]);
        $check($days === [['2025-12-17', '2025-12-02'], [], ['2025-10-02'], ['2025-10-01']], 'e8b en otro idioma, el nombre de ese idioma; y el repetido da las de la más antigua, con la otra por su id', (string) json_encode($days));
        Config::set_lang('es');
        $options = $resource->filterOptions('category', $context);
        $check(!array_key_exists($internalName, $options) && !array_key_exists('', $options) && !array_key_exists("\u{A0}", $options) && in_array($symbols, $options, true), 'e9 la categoría interna de las huérfanas no se ofrece, ni una sin nombre: su valor sería «todas»', (string) json_encode($options, JSON_UNESCAPED_UNICODE));

        $script = json_decode((string) preg_replace('/^.*?\\] = |;\\s*$/s', '', $resource->exampleScript()), true);
        $filter = $script['filters']['category'] ?? [];
        $values = array_column($filter['options'] ?? [], 'value');
        $shown = array_values(array_unique(array_column($script['items'] ?? [], (string) ($filter['field'] ?? ''))));
        $check($values !== [] && $values === $shown && ($filter['match'] ?? '') === 'equals', 'e10 en la vista previa cada opción casa con alguna fila de ejemplo, y ninguna fila se queda sin opción', (string) json_encode([$filter, $shown], JSON_UNESCAPED_UNICODE));

        echoTerminal('[6/7] La fecha larga y la ISO');
        $dates = fn (array $rows): array => array_map(fn (array $row): array => [$row['dateLong'], $row['dateISO']], $rows);
        $listed = [];
        foreach (['UTC', 'America/Bogota', 'Pacific/Auckland'] as $zone) {
            date_default_timezone_set($zone);
            $listed[$zone] = $dates($byCategory((string) $trees)['rows']);
        }
        date_default_timezone_set($zoneSaved);
        $expected = [['17 de diciembre de 2025', '2025-12-17'], ['2 de diciembre de 2025', '2025-12-02']];
        $check($listed === array_fill_keys(array_keys($listed), $expected), 'f1 en la lista, el día de la base a las 00:00:00 y a las 23:59:59, en tres zonas horarias', (string) json_encode($listed, JSON_UNESCAPED_UNICODE));
        Config::set_lang('en');
        $found = $dates($byCategory((string) $trees)['rows']);
        Config::set_lang('es');
        $check($found === [['December 17, 2025', '2025-12-17'], ['December 2, 2025', '2025-12-02']], 'f2 en inglés, la larga cambia y la ISO no', (string) json_encode($found));
        $item = fn (mixed $date): \stdClass => (object) ['publicDate' => $date, 'publicDateFormat' => '17/12/2026'];
        $pick = fn (array $row): array => [$row['dateLong'], $row['dateISO']];
        $auckland = $pick(ResourceRegistry::publicationRow($item(new \DateTime('2026-12-17 00:30:00', new \DateTimeZone('Pacific/Auckland')))));
        $check($auckland === ['17 de diciembre de 2026', '2026-12-17'], 'f3 la fecha de la ficha, que llega como DateTime, sale en su propia zona', (string) json_encode($auckland));
        foreach ([null, '', '0000-00-00 00:00:00', '2026-02-30 10:00:00', 'ayer', '-', new \DateTime('0000-00-00 00:00:00')] as $invalid) {
            $found = $pick(ResourceRegistry::publicationRow($item($invalid)));
            $check($found === ['', ''], 'f4 sin fecha válida (' . json_encode($invalid instanceof \DateTime ? 'DateTime de 0000-00-00' : $invalid) . '), las dos vacías', (string) json_encode($found));
        }
        $silent = new class ('es', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE) extends \IntlDateFormatter {
            public function format($datetime): string|false
            {
                return false;
            }
        };
        $thrower = new class ('es', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE) extends \IntlDateFormatter {
            public function format($datetime): string|false
            {
                throw new \RuntimeException('zz');
            }
        };
        foreach (['no existe' => 'ZzNoIntlDateFormatter', 'devuelve false' => $silent::class, 'lanza' => $thrower::class] as $case => $class) {
            $found = $pick(ResourceRegistry::publicationRow($item('2026-12-17 10:00:00'), $class));
            $check($found === ['17/12/2026', '2026-12-17'], "f5 si IntlDateFormatter {$case}, la larga es el valor de date", (string) json_encode($found));
        }
        $wrong = [];
        $samples = [...$resource->examples, array_map(fn (array $field): mixed => $field['example'], $resource->fields)];
        foreach ($samples as $sample) {
            $day = \DateTimeImmutable::createFromFormat('!d/m/Y', (string) $sample['date']);
            $expected = $day === false ? null : $pick(ResourceRegistry::publicationRow($item($day)));
            if ($expected === null || $pick($sample) !== $expected) {
                $wrong[] = [$sample['date'], ...$pick($sample)];
            }
        }
        $check(count($samples) === 9 && $wrong === [], 'f6 los ocho ejemplos y el de los campos dicen el mismo día en las tres fechas', (string) json_encode($wrong, JSON_UNESCAPED_UNICODE));

        echoTerminal('[7/7] El listado sin la vista de cada publicación');
        $listing = function (bool $withItemHTML) use ($prefix): array {
            $result = PublicationsController::_all(2, 5, null, null, null, $prefix, withItemHTML: $withItemHTML);
            return [(string) json_encode($result->elements()), $result->parsedElements(), $result->totalElements(), $result->totalPages()];
        };
        $summary = fn (array $listing): string => (string) json_encode([$listing[1], $listing[2], $listing[3]]);
        foreach (['sin destacadas' => '', 'con destacadas' => "UPDATE `{$table}` SET featured = 1 WHERE folder IN ('{$prefix}-enye', '{$prefix}-cien', '{$prefix}-letra')"] as $case => $sql) {
            if ($sql !== '') {
                $database->query($sql);
            }
            $with = $listing(true);
            $without = $listing(false);
            $check($with[0] === $without[0] && $with[2] === $without[2] && $with[3] === $without[3] && $with[3] > 2, "g1 {$case}: las mismas filas, en el mismo orden, con el mismo total y las mismas páginas", $summary($without));
            $check(count($with[1]) === 5 && !in_array('', array_map(trim(...), $with[1]), true) && str_contains(implode('', $with[1]), $prefix), "g2 CANARIO {$case}: con la vista, el HTML de cada una", $summary($with));
            $check($without[1] === array_fill(0, 5, ''), "g3 DISCRIMINANTE {$case}: sin ella no se pinta", $summary($without));
        }
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        ResourceRegistry::swapForTesting(ResourceRegistry::all());
        Config::set_lang($langSaved);
        date_default_timezone_set($zoneSaved);
        $undone = $database !== null && $database->inTransaction() && $database->rollBack();
        $remaining = $left();
        $check($undone && $remaining === 0, 'z1 la transacción se deshizo y no queda ninguna fila de la prueba', (string) $remaining);
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La búsqueda por título de las publicaciones no distingue tildes ni mayúsculas, tampoco en una traducción, y lee %, _ y | como texto; y el recurso publications del sitio se filtra por categoría y da la fecha larga y la ISO.')->setEffects([CliActions::EFFECT_DATABASE])->register();
