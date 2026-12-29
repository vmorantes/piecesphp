<?php

//La búsqueda por título de las publicaciones no distingue tildes ni mayúsculas, en el idioma base y en una traducción, y
//lee %, _ y | como texto. Siembra publicaciones zz- dentro de una transacción que se deshace.
//@areas src/app/classes/Publications/
//@areas src/app/classes/SystemApprovals/
//@requires-module Publications\PublicationsRoutes

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\ResourceRegistry;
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
    $langSaved = Config::get_lang();
    $database = (new BaseModel())->getDatabase();
    $left = fn (): int => $database === null ? -1 : (int) $database->query("SELECT (SELECT COUNT(*) FROM `{$table}` WHERE folder LIKE '{$prefix}%') + (SELECT COUNT(*) FROM `{$approvals}` WHERE referenceAlias = '{$prefix}')")->fetchColumn();
    try {
        if ($database === null) {
            throw new \RuntimeException('No hay conexión a la base.');
        }
        $userID = (int) $database->query('SELECT MIN(id) FROM `' . \PiecesPHP\UserSystem\ORM\UsersModel::TABLE . '`')->fetchColumn();
        $now = date('Y-m-d H:i:s');
        $check($database->beginTransaction(), 'c1 la siembra va en una transacción');
        $seed = function (string $name, string $title, string $meta) use ($database, $prefix, $table, $approvals, $userID, $now): void {
            $rows = [
                $table => ['title' => $title, 'content' => 'zz', 'seoDescription' => 'zz', 'author' => $userID, 'category' => PublicationCategoryMapper::UNCATEGORIZED_ID, 'mainImage' => '', 'thumbImage' => '', 'ogImage' => '', 'folder' => "{$prefix}-{$name}", 'visits' => 0, 'publicDate' => $now, 'createdAt' => $now, 'createdBy' => $userID, 'status' => PublicationMapper::ACTIVE, 'featured' => 0, 'meta' => $meta],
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

        echoTerminal('[1/4] En el idioma base');
        Config::set_lang('es');
        $check(count($find('')) === 13, 'a0 CANARIO: sin más texto que el prefijo salen las trece sembradas', (string) count($find('')));
        $expect('a1 igual', [['Inscripción', ['Inscripción']], ['Matricula', ['Matricula']]]);
        $expect('a2 el título con tilde, buscado sin ella', [['inscripcion', ['Inscripción']], ['programacion', ['PROGRAMACIÓN']]]);
        $expect('a3 el título sin tilde, buscado con ella', [['matrícula', ['Matricula']]]);
        $expect('a4 mayúsculas en los dos sentidos', [['INSCRIPCIÓN', ['Inscripción']], ['INSCRIPCION', ['Inscripción']], ['programación', ['PROGRAMACIÓN']]]);
        $expect('a5 la «ñ» casa con la «n»', [['año', ['Año']], ['AÑO', ['Año']], ['ano', ['Año']], ['piaño', ['Piano']]]);
        $expect('a6 lo que no está', [['inscripcian', []]]);

        echoTerminal('[2/4] %, _ y | son texto');
        $expect('b1', [['100%', ['100% real']], ['a_b', ['a_b']], ['A_B', ['a_b']], ['c|d', ['c|d']], ['%real', []], ["'", []]]);

        echoTerminal('[3/4] En una traducción, que sale del JSON');
        Config::set_lang('en');
        $expect('c2', [['senal cafe', ['Señal Café json', 'Señal Café json-u']], ['SEÑAL CAFÉ', ['Señal Café json', 'Señal Café json-u']], ['sénal', ['Señal Café json', 'Señal Café json-u']], ['base', []]]);
        Config::set_lang('es');

        echoTerminal('[4/4] La búsqueda de las listas del sitio');
        $rows = ResourceRegistry::get('publications')?->page(0, 5, "{$prefix} inscripcion", new MarkContext('zz', 'zz'))['rows'] ?? [];
        $check(array_column($rows, 'title') === ["{$prefix} Inscripción"], 'd1 el recurso publications encuentra «Inscripción» con «inscripcion»', (string) json_encode($rows, JSON_UNESCAPED_UNICODE));
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        Config::set_lang($langSaved);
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

})->setDescription('La búsqueda por título de las publicaciones no distingue tildes ni mayúsculas, tampoco en una traducción, y lee %, _ y | como texto.')->setEffects([CliActions::EFFECT_DATABASE])->register();
