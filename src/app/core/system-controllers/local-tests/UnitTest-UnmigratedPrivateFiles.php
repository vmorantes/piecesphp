<?php

//La Salud y su aviso cuentan los archivos privados sin migrar, y lo que no se pudo revisar no es «Ninguno». Carpetas
//temporales propias; las publicaciones, en una transacción que se deshace.
//@areas src/app/classes/PiecesPHP/SystemStatus/
//@areas src/app/classes/Publications/

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Core\Statics\ProtectedUploadsMigration;
use PiecesPHP\Core\Statics\ProtectFileMiddleware;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\SystemStatus\SystemHealth;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsRoutes;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\SystemApprovalsRoutes;
use Terminal\Tasks\StaticsProtectMigrateTask;

CliActions::make('unit-tests:core/unmigrated-private-files', function ($args) {

    echoTerminal("\e[33m[TEST:UnmigratedPrivateFiles] La Salud cuenta los archivos privados sin migrar\e[39m");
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
    $must = function (bool $done, string $what): void {
        if (!$done) {
            throw new \RuntimeException("no se pudo {$what}");
        }
    };

    //El fallo que se provoca lleva la marca de esta corrida: sola, la suite abre la suya y la poda al terminar.
    $testRun = GenericHandler::startTestRun();
    $id = 'zz-sin-migrar-' . bin2hex(random_bytes(5));
    $bench = realpath(sys_get_temp_dir()) . "/{$id}";
    $uploads = "{$bench}/subidas";
    $documents = "{$uploads}/documentos";
    $suffix = ProtectedUploads::suffix();
    $uploadDir = get_config('upload_dir');
    $superuser = function_exists('posix_geteuid') && posix_geteuid() === 0;
    $properties = ['protectedDirectories', 'policies'];
    $state = [];
    foreach ($properties as $property) {
        $state[$property] = (new \ReflectionProperty(ProtectFileMiddleware::class, $property))->getValue();
    }
    $setProtection = function (array $values): void {
        foreach ($values as $property => $value) {
            (new \ReflectionProperty(ProtectFileMiddleware::class, $property))->setValue(null, $value);
        }
    };
    $write = function (string $path, string $content = 'zz') use ($must): void {
        $must((is_dir(dirname($path)) || mkdir(dirname($path), 0775, true)) && file_put_contents($path, $content) !== false, 'escribir un archivo de prueba');
    };
    $alert = SystemAlertRegistry::get('security-unmigrated-private-files');
    //Lo que enseñan la fila y el aviso, y si alguno nombra algo del banco.
    $seen = function (?callable $inventory = null, ?bool $publicationsEnabled = null) use ($alert): array {
        clearstatcache();
        $row = SystemHealth::unmigratedPrivateFilesRow($inventory, $publicationsEnabled);
        $message = $inventory === null && $alert !== null && $alert->evaluateActive() ? $alert->message() : '';
        return ['state' => $row['state'], 'value' => $row['value'], 'message' => $message, 'names' => str_contains((string) json_encode([$row, $message]), 'zz-')];
    };
    $json = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $exposedText = fn (int $count): string => "Ya se entregan sin sesión: {$count}";
    $legacyText = fn (int $count): string => "Dependen de la protección antigua (.htaccess), que nginx no lee: {$count}";
    $clean = ['state' => SystemHealth::STATE_OK, 'value' => 'Ninguno', 'message' => '', 'names' => false];
    $folder = fn (string $directory, bool $public = false): array => ['module' => 'zz', 'directory' => $directory, 'public' => $public];
    //Las entradas del registro de errores que dejó esta corrida con ese texto, y cuántas veces suman.
    $logged = function (string $text): array {
        $run = GenericHandler::testRun();
        $logs = rtrim((string) constant('LOG_ERRORS_PATH'), '/');
        $file = $logs . '/' . GenericHandler::FILE_ENTRIES;
        $total = ['entries' => 0, 'times' => 0];
        foreach (is_file($file) ? (file($file) ?: []) : [] as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry) && $run !== null && ($entry['context']['test'] ?? null) === $run && str_contains((string) ($entry['message'] ?? ''), $text)) {
                $total['entries']++;
                $total['times'] += GenericHandler::softCounter($logs, (string) ($entry['softKey'] ?? ''))['count'] ?? 1;
            }
        }
        return $total;
    };
    //Lo que un método lee de $this, siguiendo los métodos que llama; «?…», una forma de leer que no se sabe seguir.
    $reads = function (string $class, string $method, array &$visited = []) use (&$reads): array {
        if (isset($visited[$method])) {
            return [];
        }
        $visited[$method] = true;
        $reflection = new \ReflectionMethod($class, $method);
        $source = array_slice(file((string) $reflection->getFileName()) ?: [], $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1);
        $tokens = array_values(array_filter(\PhpToken::tokenize('<?php class Zz { ' . implode('', $source) . ' }'), fn (\PhpToken $token): bool => !$token->isIgnorable()));
        $found = [];
        foreach ($tokens as $i => $token) {
            $next = $tokens[$i + 1] ?? null;
            $name = $tokens[$i + 2] ?? null;
            $isCall = ($tokens[$i + 3] ?? null)?->text === '(';
            if ($token->is(T_VARIABLE) && $token->text === '$this') {
                if ($next === null || $name === null || !$next->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) || !$name->is(T_STRING)) {
                    $found[] = "?{$method}";
                } elseif (!$isCall) {
                    $found[] = $name->text;
                } else {
                    $found = array_merge($found, method_exists($class, $name->text) ? $reads($class, $name->text, $visited) : ["?{$name->text}"]);
                }
            } elseif (in_array(strtolower($token->text), ['self', 'static', 'parent'], true) && $next?->is(T_DOUBLE_COLON) && $name?->is(T_STRING) && $isCall) {
                $isStatic = method_exists($class, $name->text) && (new \ReflectionMethod($class, $name->text))->isStatic();
                $found = array_merge($found, $isStatic ? [] : (strtolower($token->text) === 'parent' || !method_exists($class, $name->text) ? ["?{$name->text}"] : $reads($class, $name->text, $visited)));
            }
        }
        $found = array_values(array_unique($found));
        sort($found);
        return $found;
    };
    $database = null;
    $transaction = false;

    try {
        foreach (['zz-uno.pdf', 'zz-dentro/zz-dos.pdf', "zz-dentro/zz-tres.pdf{$suffix}", '.zz-oculto'] as $file) {
            $write("{$documents}/{$file}");
        }
        $write("{$uploads}/libre/zz-cuatro.pdf");
        set_config('upload_dir', $uploads);
        $setProtection(array_fill_keys($properties, []));

        echoTerminal('[1/4] Una carpeta que ya tenía archivos');
        $shown = $seen();
        $check($shown === $clean, 'a1 sin carpetas protegidas, Bien y sin aviso', $json($shown));
        ProtectFileMiddleware::protectWithSession($documents);
        $shown = $seen();
        $check($shown['state'] === SystemHealth::STATE_WARNING && $shown['value'] === $exposedText(2), 'a2 DISCRIMINANTE: al protegerla, Atención, con los dos que ya tenía; ni el protegido, ni el oculto, ni el de la carpeta libre', $json($shown));
        $check(str_contains($shown['message'], $exposedText(2)) && str_contains($shown['message'], 'statics-protect-migrate --run') && !str_contains($shown['message'], 'No se pudo'), 'a3 el aviso dice cuántos y con qué orden', $shown['message']);
        $check(!$shown['names'], 'a4 ni la fila ni el aviso nombran un archivo o una carpeta', $json($shown));
        $rows = array_values(array_filter(SystemHealth::rows(), fn (array $row): bool => $row['key'] === 'security-unmigrated-private-files'));
        $explanation = SystemHealth::explanations()['security-unmigrated-private-files'] ?? null;
        $check(count($rows) === 1 && $rows[0]['group'] === SystemHealth::GROUP_SECURITY && $rows[0]['value'] === $exposedText(2) && $explanation !== null && str_contains($explanation['ifWrong'], 'statics-protect-migrate --run'), 'a5 la fila está en Seguridad, una vez y con su explicación', $json($rows));
        $check($alert !== null && $alert->audience() === [UsersModel::TYPE_USER_ROOT] && !$alert->showAsNag() && $alert->fixRoute() === 'system-status-health', 'a6 el aviso es solo de root, no va flotante y lleva a la Salud');
        $write("{$documents}/.htaccess", ProtectFileMiddleware::rewriteHtaccessContent($documents));
        $shown = $seen();
        $check($shown['state'] === SystemHealth::STATE_WARNING && $shown['value'] === $legacyText(2) && str_contains($shown['message'], $legacyText(2)), 'a7 DISCRIMINANTE: con el .htaccess antiguo, Atención igual, y dice de qué dependen', $json($shown));
        $write("{$uploads}/otra/zz-cinco.pdf");
        ProtectFileMiddleware::protectWithSession("{$uploads}/otra");
        $shown = $seen();
        $check($shown['value'] === $exposedText(1) . ' · ' . $legacyText(2) && str_contains($shown['message'], $shown['value']), 'a8 los dos grupos, por separado, en la fila y en el aviso', $json($shown));
        foreach (['uno ajeno' => "Options -Indexes\n", 'el antiguo con algo más' => ProtectFileMiddleware::rewriteHtaccessContent($documents) . "Options -Indexes\n"] as $name => $content) {
            $write("{$documents}/.htaccess", $content);
            $shown = $seen();
            $check($shown['value'] === $exposedText(3), "a9 DISCRIMINANTE: otro .htaccess no protege: {$name}", $json($shown));
        }
        $must(unlink("{$documents}/.htaccess"), 'quitar el .htaccess');
        ProtectFileMiddleware::protectWithSession("{$documents}/zz-dentro");
        $shown = $seen();
        $check($shown['value'] === $exposedText(3), 'a10 DISCRIMINANTE: con una carpeta protegida dentro de otra, cada archivo cuenta una vez', $json($shown));
        [$folders, $roots] = StaticsProtectMigrateTask::inventory();
        $report = ProtectedUploadsMigration::execute(ProtectedUploadsMigration::plan($folders, $roots, false), false);
        $shown = $seen();
        $check(array_sum(array_column($report, 'toPrivate')) === 3 && $shown === $clean, 'a11 tras migrar, Bien y sin aviso', $json([$report, $shown]));
        echoTerminal(' ');

        echoTerminal('[2/4] Lo que no se pudo revisar no es «Ninguno»');
        $before = $logged('zz-sin-migrar-secreto');
        $fails = function (): array {
            throw new \RuntimeException('zz-sin-migrar-secreto en /zz/ruta');
        };
        $shown = $seen($fails);
        $check($shown['state'] === SystemHealth::STATE_WARNING && $shown['value'] === 'No se pudo revisar' && !$shown['names'], 'b1 DISCRIMINANTE: si la base falla, Atención, sin lanzar y sin repetir el mensaje del fallo', $json($shown));
        $seen($fails);
        $after = $logged('zz-sin-migrar-secreto');
        $check($after === ['entries' => 1, 'times' => $before['times'] + 2], 'b2 DISCRIMINANTE: el motivo queda en el registro de errores, en una sola entrada aunque se repita', $json([$before, $after]));
        $shown = $seen(fn (): array => [[], [], [], ['/zz-ruta/publications']]);
        $check($shown['state'] === SystemHealth::STATE_INFO && str_contains($shown['value'], 'Sin revisar la carpeta de Publicaciones') && !$shown['names'], 'b3 con Publicaciones apagado y nada más, Información, y dice qué no se revisó', $json($shown));
        $publicationsDirectory = "{$uploads}/" . PublicationsController::UPLOAD_DIR;
        $missing = $seen(null, false);
        $must(mkdir($publicationsDirectory, 0775), 'crear la carpeta de publicaciones');
        $empty = $seen(null, false);
        $write("{$publicationsDirectory}/zz-vieja/zz.jpg{$suffix}");
        $migrated = $seen(null, false);
        $write("{$publicationsDirectory}/zz-vieja/zz.jpg");
        $shown = $seen(null, false);
        $check([$missing['state'], $empty['state'], $migrated['state']] === array_fill(0, 3, SystemHealth::STATE_OK) && $shown['state'] === SystemHealth::STATE_INFO && str_contains($shown['value'], 'Sin revisar la carpeta de Publicaciones') && !$shown['names'], 'b3b DISCRIMINANTE: apagado y sin proteger, Información si su carpeta guarda alguno; Bien si no existe, está vacía o ya está migrada', $json([$missing, $empty, $migrated, $shown]));
        ProtectFileMiddleware::protect($publicationsDirectory);
        $shown = $seen(null, false);
        $check($shown['state'] === SystemHealth::STATE_INFO && substr_count($shown['value'], 'Sin revisar') === 1, 'b3c y si la protege el proyecto, también', $json($shown));
        foreach ($properties as $property) {
            $reflection = new \ReflectionProperty(ProtectFileMiddleware::class, $property);
            $reflection->setValue(null, array_diff_key($reflection->getValue(), [$publicationsDirectory => true]));
        }
        $must(unlink("{$publicationsDirectory}/zz-vieja/zz.jpg") && unlink("{$publicationsDirectory}/zz-vieja/zz.jpg{$suffix}") && rmdir("{$publicationsDirectory}/zz-vieja") && rmdir($publicationsDirectory), 'quitar la carpeta de publicaciones');
        $write("{$bench}/suelta/zz-seis.pdf");
        $write("{$bench}/suelta/zz-sub/zz-siete.pdf");
        $loose = "{$bench}/suelta";
        $shown = $seen(fn (): array => [[$folder($loose)], [], [], ['/zz-ruta/publications']]);
        $check($shown['state'] === SystemHealth::STATE_WARNING && str_starts_with($shown['value'], $exposedText(2) . ' · Sin revisar'), 'b4 y si lo demás tiene alguno, manda Atención', $json($shown));
        $shown = $seen(fn (): array => [[$folder($loose) + ['recursive' => false]], [], [], []]);
        $check($shown['value'] === $exposedText(1), 'b5 DISCRIMINANTE: de una carpeta sin sus subcarpetas, solo lo suyo', $json($shown));
        $must(symlink("{$bench}/suelta", "{$documents}/zz-enlace"), 'enlazar una carpeta');
        $shown = $seen();
        $check($shown['state'] === SystemHealth::STATE_WARNING && $shown['value'] === 'No se pudo revisar todo' && str_contains($shown['message'], 'enlace simbólico') && !$shown['names'], 'b6 DISCRIMINANTE: un enlace a otra carpeta dentro de una protegida, Atención', $json($shown));
        $must(unlink("{$documents}/zz-enlace"), 'quitar el enlace');
        if ($superuser) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m b7 a b10: con el superusuario no hay carpeta sin permiso.");
        } else {
            $write("{$uploads}/otra/zz-ocho.pdf");
            foreach (['b7 DISCRIMINANTE: una subcarpeta que no se lista' => 0311, 'b8 DISCRIMINANTE: una que se lista y no se atraviesa, que daría cero sin fallar' => 0644] as $name => $mode) {
                $must(chmod("{$documents}/zz-dentro", $mode), 'cerrar una subcarpeta');
                $shown = $seen();
                $check($shown['state'] === SystemHealth::STATE_WARNING && $shown['value'] === $exposedText(1) . ' · No se pudo revisar todo' && str_contains($shown['message'], $exposedText(1)) && str_contains($shown['message'], 'No se pudo revisar') && !$shown['names'], "{$name}: se dice, y se cuentan los demás", $json($shown));
            }
            $must(rename("{$uploads}/otra/zz-ocho.pdf", "{$uploads}/otra/zz-ocho.pdf{$suffix}"), 'proteger el de la otra carpeta');
            $shown = $seen();
            $check($shown['state'] === SystemHealth::STATE_WARNING && $shown['value'] === 'No se pudo revisar todo' && $shown['message'] !== '' && !str_contains($shown['message'], 'entregan sin sesión:'), 'b9 DISCRIMINANTE: sin ninguno a la vista, sigue en Atención y con aviso', $json($shown));
            $must(chmod("{$documents}/zz-dentro", 0775) && chmod("{$loose}/zz-sub", 0311), 'cerrar una subcarpeta de lo que no se cuenta');
            $shown = [$seen(), $seen(fn (): array => [[$folder($loose, true)], [], [], []]), $seen(fn (): array => [[$folder($loose) + ['recursive' => false]], [], [], []])];
            $check($shown[0] === $clean && $shown[1]['state'] === SystemHealth::STATE_OK && $shown[2]['value'] === $exposedText(1), 'b10 DISCRIMINANTE: una cerrada donde no se cuenta, en una carpeta pública o por debajo de una sin subcarpetas, no avisa', $json($shown));
            $must(chmod("{$loose}/zz-sub", 0775), 'abrir la subcarpeta');
        }
        echoTerminal(' ');

        echoTerminal('[3/4] Publicaciones: qué debe ser privado');
        $fields = PublicationMapper::PUBLIC_VISIBILITY_FIELDS;
        sort($fields);
        $found = $reads(PublicationMapper::class, 'isVisibleToPublic');
        $check($found === $fields, 'c1 DISCRIMINANTE: PUBLIC_VISIBILITY_FIELDS son los campos que lee isVisibleToPublic(), con los métodos que llama', $json(['lee' => $found, 'constante' => $fields]));
        $check((new \ReflectionParameter([StaticsProtectMigrateTask::class, 'inventory'], 'light'))->getDefaultValue() === false, 'c2 sin pedirlo, el inventario carga cada publicación entera');
        $database = PublicationsRoutes::ENABLE ? (new BaseModel())->getDatabase() : null;
        $author = $database !== null ? $database->query('SELECT MIN(id) FROM ' . UsersModel::TABLE)->fetchColumn() : null;
        $category = $database !== null ? $database->query('SELECT MIN(id) FROM ' . PublicationCategoryMapper::TABLE)->fetchColumn() : null;
        if ($database === null || !is_numeric($author) || !is_numeric($category)) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m c3 a c6: sin el módulo de Publicaciones, o sin un usuario y una categoría.");
        } else {
            $publications = "{$uploads}/" . PublicationsController::UPLOAD_DIR;
            $must($database->beginTransaction(), 'abrir la transacción');
            $transaction = true;
            $insert = $database->prepare('INSERT INTO ' . PublicationMapper::TABLE . ' (title, content, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, startDate, endDate, createdAt, createdBy, status, featured)'
                . " VALUES ('zz-sin-migrar', '', ?, ?, '', '', '', ?, 0, NOW(), ?, ?, NOW(), ?, ?, 0)");
            $approve = SystemApprovalsRoutes::enabled()
                ? $database->prepare('INSERT INTO ' . SystemApprovalsMapper::TABLE . " (referenceAlias, referenceValue, referenceTable, referenceDate, createdAt, createdBy, status) VALUES (?, ?, ?, '', NOW(), ?, ?)")
                : null;
            $past = date('Y-m-d H:i:s', time() - 7200);
            $future = date('Y-m-d H:i:s', time() + 7200);
            $ids = [];
            //Una visible justo detrás de la caducada, por orden de nombre: la cuenta ligera usa un solo mapper y nada puede quedarse.
            foreach ([
                'visible' => [PublicationMapper::ACTIVE, $past, $future, SystemApprovalsMapper::STATUS_APPROVED],
                'borrador' => [PublicationMapper::DRAFT, null, null, SystemApprovalsMapper::STATUS_APPROVED],
                'eliminada' => [PublicationMapper::INACTIVE, null, null, SystemApprovalsMapper::STATUS_APPROVED],
                'programada' => [PublicationMapper::ACTIVE, $future, null, SystemApprovalsMapper::STATUS_APPROVED],
                'caducada' => [PublicationMapper::ACTIVE, null, $past, SystemApprovalsMapper::STATUS_APPROVED],
                'pendiente' => [PublicationMapper::ACTIVE, null, null, SystemApprovalsMapper::STATUS_PENDING],
                'caducada-visible' => [PublicationMapper::ACTIVE, null, null, SystemApprovalsMapper::STATUS_APPROVED],
            ] as $name => [$status, $start, $end, $approval]) {
                $insert->execute([$author, $category, "{$id}-{$name}", $start, $end, $author, $status]);
                $ids[$name] = (int) $database->lastInsertId();
                $approve?->execute([$id, (string) $ids[$name], PublicationMapper::TABLE, $author, $approval]);
                $write("{$publications}/{$id}-{$name}/zz.jpg");
            }
            $write("{$publications}/zz-de-ninguna/zz.jpg");
            ProtectFileMiddleware::protect($publications);
            $expected = ['zz-de-ninguna' => false];
            foreach ($ids as $name => $publicationID) {
                $expected["{$id}-{$name}"] = (new PublicationMapper($publicationID))->isVisibleToPublic();
            }
            ksort($expected);
            $classified = [];
            foreach ([false, true] as $light) {
                $classified[(int) $light] = [];
                foreach (StaticsProtectMigrateTask::inventory(null, $light)[0] as $entry) {
                    if (dirname($entry['directory']) === $publications) {
                        $classified[(int) $light][basename($entry['directory'])] = $entry['public'];
                    }
                }
                ksort($classified[(int) $light]);
            }
            $check($classified === [$expected, $expected] && $expected["{$id}-visible"] && $expected["{$id}-caducada-visible"] && !$expected["{$id}-borrador"] && !$expected["{$id}-programada"] && !$expected["{$id}-caducada"], 'c3 DISCRIMINANTE: cada carpeta, con la visibilidad de su publicación, en la forma entera y en la ligera', $json([$classified, $expected]));
            $private = count(array_filter($expected, fn (bool $visible): bool => !$visible));
            $shown = $seen();
            $check($shown['state'] === SystemHealth::STATE_WARNING && $shown['value'] === $exposedText($private) && !$shown['names'], 'c4 cuentan los de las que no se ven y los de ninguna; los de las visibles, no', "{$private} " . $json($shown));
            if ($superuser) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m c5 y c6: con el superusuario no hay carpeta sin permiso.");
            } else {
                foreach (['c5 DISCRIMINANTE: la carpeta de publicaciones no se puede listar' => 0311, 'c6 DISCRIMINANTE: o se lista y no se atraviesa' => 0644] as $name => $mode) {
                    $must(chmod($publications, $mode), 'cerrar la carpeta de publicaciones');
                    $shown = $seen();
                    $check($shown['state'] === SystemHealth::STATE_WARNING && str_starts_with($shown['value'], 'No se pudo revisar') && str_contains($shown['message'], 'No se pudo revisar'), "{$name}: Atención y aviso", $json($shown));
                }
                $must(chmod($publications, 0775), 'abrir la carpeta de publicaciones');
            }
        }
        echoTerminal(' ');

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getLine());
    } finally {
        if ($transaction && $database !== null && $database->inTransaction()) {
            $database->rollBack();
        }
        set_config('upload_dir', $uploadDir);
        $setProtection($state);
        //RETORNO-IGNORADO: lo comprueba z1.
        shell_exec('chmod -R u+rwX ' . escapeshellarg($bench) . ' 2>/dev/null; rm -rf -- ' . escapeshellarg($bench));
        if ($testRun['created']) {
            $pruned = GenericHandler::pruneTestRun($testRun['run']);
            echoTerminal('      - errores de prueba podados de la corrida propia: ' . $pruned['entries'] . ($pruned['error'] !== null ? " — {$pruned['error']}" : ''));
        }
    }

    echoTerminal('[4/4] No queda nada');
    clearstatcache();
    $left = [];
    if ($database !== null) {
        foreach ([PublicationMapper::TABLE => 'folder'] + (SystemApprovalsRoutes::enabled() ? [SystemApprovalsMapper::TABLE => 'referenceAlias'] : []) as $table => $column) {
            $count = $database->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} LIKE ?");
            $count->execute(["{$id}%"]);
            $left[$table] = (int) $count->fetchColumn();
        }
    }
    $check(!file_exists($bench) && array_sum($left) === 0 && get_config('upload_dir') === $uploadDir && ProtectFileMiddleware::getPolicies() === $state['policies'], 'z1 ni carpetas, ni publicaciones, ni aprobaciones, ni la configuración de la prueba', $json($left));

    echoTerminal(' ');
    echoTerminal(str_repeat('=', 80));
    echoTerminal(" BALANCE FINAL: {$passed}/" . ($passed + $failed) . " PASADAS ");
    echoTerminal(str_repeat('=', 80));

    return [
        'success' => $failed === 0,
        'message' => $failed === 0 ? "La Salud cuenta los archivos privados sin migrar ({$passed} comprobaciones)." : "{$failed} comprobaciones fallaron.",
    ];

})->setDescription('La Salud cuenta los archivos privados de carpetas protegidas que faltan por migrar, y dice cuando no los pudo revisar')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
