<?php

//Solo cuenta visita lo que ve el público (sin base: los mappers son anónimos y la aprobación la fija la prueba), y varias a
//la vez cuentan todas. Escribe una publicación zz-prueba-visitas-* y la retira.
//@areas src/app/classes/Publications/
//@requires-module Publications\PublicationsRoutes

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Publications\Controllers\PublicationsPublicController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/publications-visits', function ($args) {

    //El obrero de [3/3]: espera a la hora acordada y visita, siempre con el mismo objeto, como una petición larga.
    if (($args['papel'] ?? '') === 'visitante') {
        $publication = new PublicationMapper((int) ($args['id'] ?? 0));
        while (microtime(true) < (float) ($args['desde'] ?? 0)) {
            usleep(1000);
        }
        for ($i = 0; $i < (int) ($args['veces'] ?? 0); $i++) {
            //RETORNO-IGNORADO: lo que cuenta es lo que queda en la base.
            $publication->addVisit();
        }
        return ['success' => $publication->id !== null, 'message' => ''];
    }

    echoTerminal("\e[33m[TEST:PublicationsVisits] La vista previa de una publicación no suma visitas\e[39m");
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

    $publicacion = function (int $status, ?\DateTime $inicio = null, ?\DateTime $fin = null, bool $aprobada = true): PublicationMapper {
        //SIN BASE: sin valor de comparación, el constructor no consulta; la aprobación la pone la prueba, no la tabla.
        $mapper = new class extends PublicationMapper {
            public bool $aprobadaEnPrueba = true;

            public function isApprovedForPublic(): bool
            {
                return $this->aprobadaEnPrueba;
            }
        };
        $mapper->aprobadaEnPrueba = $aprobada;
        $mapper->id = 1;
        $mapper->status = $status;
        $mapper->startDate = $inicio;
        $mapper->endDate = $fin;
        return $mapper;
    };

    //─── 1/3 · countsVisits() ─────────────────────────────────────────────────────────────
    echoTerminal('[1/3] countsVisits() solo es true para lo que ve el público');
    $casos = [
        'borrador' => [$publicacion(PublicationMapper::DRAFT), false],
        'activa, en fechas y aprobada' => [$publicacion(PublicationMapper::ACTIVE), true],
        'activa, en fechas y pendiente de aprobación' => [$publicacion(PublicationMapper::ACTIVE, null, null, false), false],
        'programada (fechas futuras)' => [$publicacion(PublicationMapper::ACTIVE, new \DateTime('+1 day'), new \DateTime('+2 day')), false],
    ];
    foreach ($casos as $nombre => [$mapper, $esperado]) {
        $obtenido = $mapper->countsVisits();
        $check($obtenido === $esperado, "{$nombre}: countsVisits() → " . var_export($esperado, true), 'obtenido ' . var_export($obtenido, true));
    }
    echoTerminal(' ');

    //─── 2/3 · singleView() ───────────────────────────────────────────────────────────────
    echoTerminal('[2/3] singleView() decide la visita con countsVisits(), no con isDraft()');
    $metodo = new \ReflectionMethod(PublicationsPublicController::class, 'singleView');
    $lineas = file((string) $metodo->getFileName());
    $cuerpo = implode('', array_slice(is_array($lineas) ? $lineas : [], $metodo->getStartLine() - 1, $metodo->getEndLine() - $metodo->getStartLine() + 1));
    //POR TOKENS, sin comentarios ni espacios: un comentario que nombre countsVisits() no cuenta.
    $tokens = array_values(array_filter(token_get_all('<?php ' . $cuerpo), fn($t) => !is_array($t) || !in_array($t[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT, \T_OPEN_TAG], true)));
    $texto = fn($t) => is_array($t) ? $t[1] : $t;
    $visita = null;
    foreach ($tokens as $i => $t) {
        if ($texto($t) === 'addVisit' && $i > 0 && $texto($tokens[$i - 1]) === '->') {
            $visita = $i;
            break;
        }
    }
    //La condición del if que envuelve addVisit(): desde el último `if (` anterior hasta su `)` de cierre.
    $condicion = [];
    if ($visita !== null) {
        for ($j = $visita; $j >= 0; $j--) {
            if (is_array($tokens[$j]) && $tokens[$j][0] === \T_IF) {
                $nivel = 0;
                for ($k = $j + 1; $k < $visita; $k++) {
                    $s = $texto($tokens[$k]);
                    $nivel += ($s === '(') - ($s === ')');
                    $condicion[] = $s;
                    if ($nivel === 0) {
                        break;
                    }
                }
                break;
            }
        }
    }
    $condicionTexto = implode('', $condicion);
    $check($visita !== null, 'singleView() llama a addVisit()');
    $check(str_contains($condicionTexto, '->countsVisits()'), 'la condición de addVisit() usa countsVisits()', $condicionTexto);
    $check(!str_contains($condicionTexto, 'isDraft'), 'la condición de addVisit() no usa isDraft()', $condicionTexto);

    echoTerminal(' ');

    //─── 3/3 · addVisit() ─────────────────────────────────────────────────────────────────
    echoTerminal('[3/3] Varias visitas a la vez cuentan todas, y no son una edición');
    $database = (new BaseModel())->getDatabase();
    $table = PublicationMapper::TABLE;
    //Por nombre: también lo que dejara una corrida cortada.
    $clean = function () use ($database, $table): void {
        $statement = $database?->query("SELECT id FROM `{$table}` WHERE title LIKE 'zz-prueba-visitas-%'");
        foreach ($statement instanceof \PDOStatement ? $statement->fetchAll(\PDO::FETCH_COLUMN) : [] as $id) {
            $database?->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([$table, (string) $id]);
            $database?->prepare("DELETE FROM `{$table}` WHERE id = ?")->execute([$id]);
        }
    };
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([\SIGTERM, \SIGINT, \SIGHUP] as $signal) {
            pcntl_signal($signal, fn () => throw new \RuntimeException('La corrida se cortó.'));
        }
    }
    try {
        $clean();
        $category = $database?->query('SELECT id FROM `' . PublicationCategoryMapper::TABLE . '` ORDER BY id LIMIT 1')->fetchColumn();
        if ($database === null || $category === false) {
            $check(false, 'hay base y una categoría de publicaciones en la que sembrar');
        } else {
            $system = UsersModel::SYSTEM_USER_ID;
            $lang = Config::get_default_lang();
            $database->prepare("INSERT INTO `{$table}` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, createdAt, updatedAt, createdBy, status, featured, meta)"
                . " VALUES (?, 'zz', 'zz', ?, ?, '', '', '', 'zz', 5, ?, ?, '2020-01-02 03:04:05', ?, ?, 0, ?)")
                ->execute(['zz-prueba-visitas-' . bin2hex(random_bytes(3)), $system, (int) $category, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $system, PublicationMapper::DRAFT, json_encode(['baseLang' => $lang, 'langData' => new \stdClass()])]);
            $id = (int) $database->lastInsertId();
            //Con su dirección puesta: si faltara, cualquier listado se la pondría a mitad de la prueba.
            $database->prepare("UPDATE `{$table}` SET preferSlug = ? WHERE id = ?")->execute([PublicationMapper::getEncryptIDForSlug($id), $id]);
            $row = function () use ($database, $table, $id): array {
                $statement = $database->query("SELECT * FROM `{$table}` WHERE id = {$id}");
                $found = $statement !== false ? $statement->fetch(\PDO::FETCH_ASSOC) : false;
                return is_array($found) ? $found : [];
            };
            $before = $row();
            $visited = new PublicationMapper($id);
            $check($visited->addVisit() === $visited && $visited->visits === 6 && (int) $row()['visits'] === 6, 'una visita suma una, y el objeto tiene el valor nuevo', "{$visited->visits} / {$row()['visits']}");
            $workers = 4;
            $times = 50;
            $since = microtime(true) + 2;
            $running = [];
            for ($i = 0; $i < $workers; $i++) {
                $process = proc_open([\PHP_BINARY, 'index.php', 'cli', '--local', 'unit-tests:core/publications-visits', 'papel=visitante', "id={$id}", "veces={$times}", "desde={$since}"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, basepath(''));
                if ($process !== false) {
                    $running[] = $process;
                }
            }
            foreach ($running as $process) {
                //RETORNO-IGNORADO: si un obrero murió, faltan sus visitas y la comprobación de abajo cae.
                proc_close($process);
            }
            $after = $row();
            $expected = 6 + $workers * $times;
            $check((int) $after['visits'] === $expected, "{$workers} procesos a la vez, {$times} visitas cada uno: están todas", "{$after['visits']} de {$expected}");
            //El objeto se quedó en 6: guardarlo con otro cambio no puede volver a escribir su cuenta.
            $visited->content = 'zz después';
            $saved = $visited->update(true);
            $check($saved === true && (int) $row()['visits'] === $expected && $row()['content'] === 'zz después', 'guardar un objeto que ya se visitó conserva las visitas de los demás', "{$row()['visits']} de {$expected}");
            unset($before['visits'], $after['visits']);
            $check($after === $before, 'y nada más de la fila cambia: ni la fecha de modificación ni quién la modificó', (string) json_encode(array_diff_assoc(array_map('strval', $after), array_map('strval', $before))));
        }
    } catch (\Throwable $e) {
        $check(false, 'las visitas corren enteras', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        $clean();
    }
    $left = $database?->query("SELECT COUNT(*) FROM `{$table}` WHERE title LIKE 'zz-prueba-visitas-%'")->fetchColumn();
    $check((int) $left === 0, 'no queda ninguna publicación de la prueba', (string) $left);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La vista previa de una publicación no suma visitas: solo cuenta lo que ve el público; y varias a la vez cuentan todas sin tocar nada más.')->setEffects([CliActions::EFFECT_DATABASE])->register();
