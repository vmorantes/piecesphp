<?php

//Ida y vuelta de la siembra contra la base LOCAL y su disco: escribe TODOS los sembradores, comprueba y deshace. Si algo
//queda, el bloque [z] lo limpia y lo dice; y si al empezar ya había algo sembrado, no hay veredicto.

//La sesión del usuario principal la fija la suite y la restaura al final: varios mappers la exigen al guardar, y una
//suite no pasa por el inicio de sesión forzado de la terminal.
//@requires-module EventsLog\LogsRoutes
//@requires-module Organizations\OrganizationsRoutes
//@requires-module PiecesPHP\BuiltIn\Banner\BuiltInBannerRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes
//@lane alone aprobaciones pendientes en el arranque

use EventsLog\Mappers\LogsMapper;
use News\Mappers\NewsCategoryMapper;
use News\Seeds\NewsCategoriesSeeder;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\BuiltIn\Banner\Mappers\BuiltInBannerMapper;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\TimeOnPlatformModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\Util\SystemApprovalManager;
use Terminal\Seeding\ModuleSeeder;
use Terminal\Seeding\SeedContext;
use Terminal\Seeding\SeedPlanner;

CliActions::make('unit-tests:core/seed-round-trip', function ($args) {

    echoTerminal("\e[33m[TEST:SeedRoundTrip] Lo sembrado sube las cuentas, lleva el prefijo, sus archivos y sus aprobaciones, y el limpiado lo devuelve todo\e[39m");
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
    $balance = function () use (&$passed, &$failed): array {
        $total = $passed + $failed;
        echoTerminal($failed === 0
            ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
            : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
        return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];
    };

    $database = (new \PiecesPHP\Core\BaseModel())->getDatabase();
    $ordered = SeedPlanner::order(SeedPlanner::discover('all'));
    //Las tablas que se miran salen de los sembradores descubiertos: las suyas y las de sus filas propias.
    $tables = [];
    $bases = [];
    foreach ($ordered as $seeder) {
        $tables[] = SeedPlanner::tableOf($seeder->mapper());
        $tables = array_merge($tables, array_keys($seeder->ownedRows()));
        $owned = $seeder->ownedFolder();
        if ($owned !== null) {
            $bases[] = $owned['base'];
        }
    }
    $tables = array_values(array_unique($tables));
    sort($tables);
    $bases = array_values(array_unique($bases));
    $counts = function () use ($tables): array {
        $result = [];
        foreach ($tables as $table) {
            $result[$table] = SeedPlanner::countRows($table);
        }
        return $result;
    };
    $seededTotal = fn (): int => array_sum(array_map('count', SeedPlanner::seededIds($ordered)));
    $seededFolders = function () use ($bases): array {
        $found = [];
        foreach ($bases as $base) {
            $found = array_merge($found, glob(basepath($base) . '/' . ModuleSeeder::PREFIX . '*') ?: []);
        }
        return $found;
    };

    echoTerminal('[canario] El punto de partida se puede leer y es limpio');
    $start = $counts();
    $check(SeedPlanner::isLocalInstallation(), 'c1 es la instalación local', 'is_local() y environment.php');
    $check(count($ordered) > 2 && $start[UsersModel::TABLE] > 0 && $start[OrganizationMapper::TABLE] > 0, 'c2 hay sembradores y las cuentas de partida se leen', count($ordered) . ' sembradores · ' . (json_encode($start) ?: ''));
    if (!$check($seededTotal() === 0 && count($seededFolders()) === 0, 'c3 no hay nada sembrado antes de empezar, ni filas ni carpetas', "{$seededTotal()} fila(s) y " . count($seededFolders()) . ' carpeta(s) con el prefijo')) {
        echoTerminal("\e[31m Ya había algo sembrado: las cuentas de partida no serían las de verdad. Límpialo con bin/cli seed module=all limpiar=yes. \e[39m");
        return $balance();
    }
    echoTerminal(' ');

    $previousUser = get_config('current_user');
    $previousStored = get_config('pcsphp_current_user_stored');
    $rootId = (new SeedContext())->existingUserId(UsersModel::TYPE_USER_ROOT) ?? 0;
    set_config('current_user', (object) ['id' => $rootId]);
    set_config('pcsphp_current_user_stored', null);
    $decoyId = null;
    $logIds = ['sembrado' => null, 'ajeno' => null];
    $timeIds = ['sembrado' => null, 'ajeno' => null];
    //time_on_platform no tiene columna de texto: sus filas de prueba se reconocen por id, usuario y estos minutos.
    $timeMarker = 0.0417;
    $count = 2;
    //El meta de las organizaciones que NO son de la siembra: afterAll() no puede tocarlo.
    $foreignMeta = function () use ($database): string {
        if ($database === null) {
            return '';
        }
        $statement = $database->prepare('SELECT id, meta FROM `' . OrganizationMapper::TABLE . '` WHERE name NOT LIKE ? ORDER BY id');
        $statement->execute([ModuleSeeder::PREFIX . '%']);
        return sha1((string) json_encode($statement->fetchAll(\PDO::FETCH_ASSOC)));
    };
    $foreignBefore = $foreignMeta();
    //Los dos sembradores del bloque [4]: el [z] los limpia si el bloque se corta a medias.
    $pair = [];
    try {
        echoTerminal('[1] La siembra, de todos los sembradores');
        $written = SeedPlanner::write($ordered, $count, new SeedContext([], true));
        $afterWrite = $counts();
        $short = array_filter($ordered, static fn (ModuleSeeder $s): bool => count($written[$s->mapper()] ?? []) !== $count);
        $check(count($short) === 0, "1a cada uno de los " . count($ordered) . " sembradores escribe {$count} filas", implode(', ', array_map(static fn (ModuleSeeder $s): string => get_class($s), $short)));
        $rise = [];
        foreach ($ordered as $seeder) {
            $table = SeedPlanner::tableOf($seeder->mapper());
            $rise[$table] = ($rise[$table] ?? 0) + $count;
        }
        $wrong = array_filter(array_keys($rise), static fn (string $table): bool => $afterWrite[$table] !== $start[$table] + $rise[$table]);
        $check(count($wrong) === 0, '1b las cuentas de las tablas sembradas suben exactamente en lo sembrado', implode(', ', array_map(static fn (string $t): string => "{$t} {$start[$t]} -> {$afterWrite[$t]}", $wrong)));

        $markers = [];
        $folders = [];
        foreach ($ordered as $seeder) {
            $ids = $written[$seeder->mapper()] ?? [];
            if (count($ids) === 0 || $database === null) {
                continue;
            }
            $statement = $database->prepare('SELECT `' . $seeder->markerColumn() . '` FROM `' . SeedPlanner::tableOf($seeder->mapper()) . '` WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
            $statement->execute($ids);
            $markers = array_merge($markers, $statement->fetchAll(\PDO::FETCH_COLUMN));
            $owned = $seeder->ownedFolder();
            if ($owned !== null) {
                $statement = $database->prepare('SELECT `' . $owned['column'] . '` FROM `' . SeedPlanner::tableOf($seeder->mapper()) . '` WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
                $statement->execute($ids);
                foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $folder) {
                    $folders[] = basepath($owned['base'] . '/' . $folder);
                }
            }
        }
        $unprefixed = array_filter($markers, static fn ($value): bool => !str_starts_with((string) $value, ModuleSeeder::PREFIX));
        $check(count($markers) === $count * count($ordered) && count($unprefixed) === 0, '1c todas las filas sembradas llevan el prefijo ' . ModuleSeeder::PREFIX, count($markers) . ' leídas, ' . count($unprefixed) . ' sin prefijo');
        $empty = array_filter($folders, static fn (string $folder): bool => count(\PiecesPHP\Core\Statics\ProtectedUploads::listFiles($folder)) === 0);
        $check(count($folders) === $count * count($bases) && count($empty) === 0, '1d cada fila con carpeta propia la tiene en disco, con sus archivos', count($folders) . ' carpeta(s), ' . count($empty) . ' vacía(s) o ausente(s)');
        $notWritable = [];
        foreach ($folders as $folder) {
            $paths = is_dir($folder) ? [$folder] : [];
            foreach (is_dir($folder) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) : [] as $item) {
                $paths[] = $item->getPathname();
            }
            foreach ($paths as $path) {
                $needed = is_dir($path) ? 0007 : 0006;
                if ((fileperms($path) & $needed) !== $needed) {
                    $notWritable[] = str_replace(basepath(), '', $path) . ' ' . decoct(fileperms($path) & 0777);
                }
            }
        }
        $check(count($folders) > 0 && count($notWritable) === 0, '1g lo sembrado en disco lo puede escribir el servidor web (otro usuario): carpetas o+rwx, archivos o+rw', implode(', ', array_slice($notWritable, 0, 5)) . (count($notWritable) > 5 ? ' …' : ''));

        $orgIds = $written[OrganizationMapper::class] ?? [];
        $userIds = $written[UsersModel::class] ?? [];
        $references = [];
        if ($database !== null && count($userIds) > 0) {
            $statement = $database->prepare('SELECT u.organization, (SELECT COUNT(*) FROM `' . OrganizationMapper::TABLE . '` o WHERE o.id = u.organization) AS found FROM `' . UsersModel::TABLE . '` u WHERE u.id IN (' . implode(', ', array_fill(0, count($userIds), '?')) . ')');
            $statement->execute($userIds);
            $references = $statement->fetchAll(\PDO::FETCH_ASSOC);
        }
        $broken = array_filter($references, static fn (array $row): bool => (int) $row['found'] !== 1 || !in_array((int) $row['organization'], $orgIds, true));
        $check(count($references) === $count && count($broken) === 0, '1e cada usuario sembrado apunta a una organización sembrada que existe', json_encode($references) ?: '');

        $withEditor = 0;
        $wrongAdmin = [];
        foreach ($orgIds as $orgId) {
            if ($database === null || count($userIds) === 0) {
                break;
            }
            $statement = $database->prepare('SELECT id FROM `' . UsersModel::TABLE . '` WHERE organization = ? AND type IN (' . implode(', ', OrganizationMapper::PROFILE_EDITOR) . ') AND id IN (' . implode(', ', array_fill(0, count($userIds), '?')) . ')');
            $statement->execute(array_merge([$orgId], $userIds));
            $editors = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
            if (count($editors) === 0) {
                continue;
            }
            $withEditor++;
            $statement = $database->prepare('SELECT meta FROM `' . OrganizationMapper::TABLE . '` WHERE id = ?');
            $statement->execute([$orgId]);
            $meta = json_decode((string) $statement->fetchColumn(), true);
            $admin = is_array($meta) && is_numeric($meta['administrator'] ?? null) ? (int) $meta['administrator'] : null;
            if (!in_array($admin, $editors, true)) {
                $wrongAdmin[] = "{$orgId} → " . var_export($admin, true) . ' (candidatos ' . implode(', ', $editors) . ')';
            }
        }
        $check($withEditor >= 1 && count($wrongAdmin) === 0, '1h cada organización sembrada con un usuario sembrado que puede ser encargado lo tiene de encargado, y es de ella', "{$withEditor} con candidato; " . implode('; ', $wrongAdmin));
        $check($foreignMeta() === $foreignBefore, '1i el meta de las organizaciones no sembradas no cambia al sembrar');

        //Lo que hace cualquier arranque de la aplicación: crear las aprobaciones de lo nuevo.
        SystemApprovalManager::init();
        //Las que se esperan, de los sembradores que declaran sus aprobaciones como filas propias.
        $approvals = 0;
        $expectedApprovals = 0;
        foreach ($ordered as $seeder) {
            $owned = $seeder->ownedRows()[SystemApprovalsMapper::TABLE] ?? null;
            $ids = $written[$seeder->mapper()] ?? [];
            if (!is_array($owned) || $database === null || count($ids) === 0) {
                continue;
            }
            $expectedApprovals += count($ids);
            $statement = $database->prepare('SELECT COUNT(*) FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
            $statement->execute(array_merge([(string) ($owned['where']['referenceTable'] ?? '')], $ids));
            $approvals += (int) $statement->fetchColumn();
        }
        $check($expectedApprovals >= 2 * $count && $approvals === $expectedApprovals, '1f el arranque crea una aprobación por cada fila sembrada que la tiene', "{$approvals} de {$expectedApprovals}");

        //El señuelo: otra tabla, el MISMO número que una organización sembrada. El limpiado no lo puede tocar.
        if ($database !== null && count($orgIds) > 0) {
            $statement = $database->prepare('INSERT INTO `' . SystemApprovalsMapper::TABLE . '` (referenceAlias, referenceValue, referenceTable, referenceDate, createdBy, createdAt, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $statement->execute([ModuleSeeder::PREFIX . 'senuelo', (string) $orgIds[0], 'zz_siembra_senuelo', date('Y-m-d H:i:s'), $rootId, date('Y-m-d H:i:s'), SystemApprovalsMapper::STATUS_PENDING]);
            $decoyId = (int) $database->lastInsertId();
        }
        //La actividad de un usuario sembrado (la deja quien lo suplanta) y la de otro usuario, en el registro de acciones
        //y en el tiempo en la plataforma: el limpiado borra la primera antes que al usuario, y nunca la segunda.
        $seededUserIds = SeedPlanner::seededIds($ordered)[UsersModel::TABLE] ?? [];
        if ($database !== null && count($seededUserIds) > 0) {
            $statement = $database->prepare('INSERT INTO `' . LogsMapper::TABLE . '` (textMessage, textMessageVariables, createdBy, createdAt) VALUES (?, ?, ?, ?)');
            $timeStatement = $database->prepare('INSERT INTO `' . TimeOnPlatformModel::TABLE . '` (userID, minutes) VALUES (?, ?)');
            foreach (['sembrado' => (int) $seededUserIds[0], 'ajeno' => $rootId] as $key => $userId) {
                $statement->execute([ModuleSeeder::PREFIX . 'registro-' . $key, '[]', $userId, date('Y-m-d H:i:s')]);
                $logIds[$key] = (int) $database->lastInsertId();
                $timeStatement->execute([$userId, $timeMarker]);
                $timeIds[$key] = (int) $database->lastInsertId();
            }
        }
        echoTerminal(' ');

        echoTerminal('[2] El limpiado, de la base y del disco');
        $report = SeedPlanner::clean($ordered, $cleanedFolders);
        $afterClean = $counts();
        $expected = $start;
        $expected[SystemApprovalsMapper::TABLE] += 1;
        $expected[LogsMapper::TABLE] += 1;
        $expected[TimeOnPlatformModel::TABLE] += 1;
        $differ = array_filter(array_keys($start), static fn (string $t): bool => $afterClean[$t] !== $expected[$t]);
        $check(count($differ) === 0, '2a todas las tablas vuelven a las de partida, aprobaciones incluidas (más los señuelos)', implode(', ', array_map(static fn (string $t): string => "{$t} {$expected[$t]} -> {$afterClean[$t]}", $differ)));
        $survives = false;
        if ($database !== null && $decoyId !== null) {
            $statement = $database->prepare('SELECT COUNT(*) FROM `' . SystemApprovalsMapper::TABLE . '` WHERE id = ?');
            $statement->execute([$decoyId]);
            $survives = (int) $statement->fetchColumn() === 1;
        }
        $check($survives, '2b la aprobación señuelo, de otra tabla con el mismo número, sobrevive al limpiado', "id {$decoyId}");
        $exists = function (string $table, ?int $id) use ($database): bool {
            if ($database === null || $id === null) {
                return false;
            }
            $statement = $database->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE id = ?');
            $statement->execute([$id]);
            return (int) $statement->fetchColumn() === 1;
        };
        $check($logIds['sembrado'] !== null && !$exists(LogsMapper::TABLE, $logIds['sembrado']) && $exists(LogsMapper::TABLE, $logIds['ajeno']), '2h el limpiado borra el registro de acciones de un usuario sembrado y deja el de otro usuario', (string) json_encode($logIds));
        $check($timeIds['sembrado'] !== null && !$exists(TimeOnPlatformModel::TABLE, $timeIds['sembrado']) && $exists(TimeOnPlatformModel::TABLE, $timeIds['ajeno']), '2i y lo mismo con el tiempo en la plataforma', (string) json_encode($timeIds));
        $check($seededTotal() === 0, '2c no queda ninguna fila con el prefijo en las tablas sembradas');
        $left = $seededFolders();
        $removed = array_filter($cleanedFolders ?? [], static fn (array $f): bool => $f['status'] === SeedPlanner::FOLDER_REMOVED);
        $check(count($left) === 0 && count($removed) === count($folders), '2d no queda ninguna carpeta zz-siembra-* en las ' . count($bases) . ' bases, y el limpiado dice cada una', count($left) . ' quedan; ' . count($removed) . ' borradas de ' . count($folders));
        $removedRows = array_sum(array_map(static fn (array $table): int => count($table['ids']), $report));
        $check($removedRows >= $count * count($ordered) + $expectedApprovals, '2e el limpiado enumera lo que borró, aprobaciones incluidas', "{$removedRows} fila(s)");
        $again = SeedPlanner::clean($ordered);
        $check(array_sum(array_map(static fn (array $t): int => count($t['ids']), $again)) === 0, '2f limpiar sin nada sembrado no borra nada y no falla');
        $check($foreignMeta() === $foreignBefore, '2g el meta de las organizaciones no sembradas sigue igual tras limpiar');
        echoTerminal(' ');

        echoTerminal('[3] Un sembrador que falla a mitad no deja ni filas ni archivos');
        $failing = new class extends ModuleSeeder {
            public function mapper(): string
            {
                return BuiltInBannerMapper::class;
            }
            public function markerColumn(): string
            {
                return 'title';
            }
            public function ownedFolder(): ?array
            {
                return ['base' => 'statics/uploads/built-in-banner', 'column' => 'folder'];
            }
            public function row(int $index, SeedContext $context): array
            {
                $folder = $this->text('banner-que-falla', $index);
                $image = $context->copyToUploads('statics/images/generic-image-placeholder.png', 'statics/uploads/built-in-banner', $folder, 'imagen.png', false);
                if ($index > 0) {
                    throw new \RuntimeException('fallo provocado tras copiar');
                }
                return ['title' => $folder, 'desktopImage' => $image, 'folder' => $folder, 'createdBy' => $context->existingUserId(UsersModel::TYPE_USER_ROOT)];
            }
        };
        $message = '';
        try {
            SeedPlanner::write([$failing], 2, new SeedContext([], true));
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        $check(str_contains($message, 'se deshizo entera') && str_contains($message, 'fallo provocado'), '3a la escritura falla y se deshace', $message ?: 'no falló');
        $check(count(SeedPlanner::seededIds([$failing])[BuiltInBannerMapper::TABLE] ?? []) === 0, '3b no queda la fila que sí se había guardado');
        $check(count(glob(basepath('statics/uploads/built-in-banner') . '/' . ModuleSeeder::PREFIX . '*') ?: []) === 0, '3c no queda ninguno de los archivos que se copiaron');
        echoTerminal(' ');

        echoTerminal('[4] Dos sembradores del mismo mapper: escriben los dos, se ven los dos y el limpiado los quita a los dos');
        //Categorías de noticias: sin dependencias, sin carpetas y sin filas propias. El de prueba marca por `color`, no
        //por `name`, para que la unión de seededIds() se vea: cada uno solo reconoce sus filas.
        $factorySeeder = array_values(array_filter($ordered, static fn (ModuleSeeder $s): bool => $s instanceof NewsCategoriesSeeder))[0] ?? null;
        $extraSeeder = new class extends ModuleSeeder {
            public function mapper(): string
            {
                return NewsCategoryMapper::class;
            }
            public function markerColumn(): string
            {
                return 'color';
            }
            public function row(int $index, SeedContext $context): array
            {
                return ['name' => 'zz-suite-categoria-doble-' . ($index + 1), 'iconImage' => NewsCategoryMapper::DEFAULT_ICON, 'color' => $this->text('color-doble', $index)];
            }
        };
        if ($check($factorySeeder !== null, '4a el sembrador de fábrica de categorías de noticias está entre los descubiertos') && $factorySeeder !== null) {
            $pair = SeedPlanner::order([$factorySeeder, $extraSeeder]);
            $newsTable = SeedPlanner::tableOf(NewsCategoryMapper::class);
            $before = SeedPlanner::countRows($newsTable);
            $pairWritten = SeedPlanner::write($pair, $count, new SeedContext([], true))[NewsCategoryMapper::class] ?? [];
            $check(count($pair) === 2 && count(array_unique($pairWritten)) === 2 * $count, '4b write() devuelve los ids de los dos sembradores, no solo los del último', count($pairWritten) . ' id(s): ' . implode(', ', $pairWritten));
            $check(SeedPlanner::countRows($newsTable) === $before + 2 * $count, '4c la tabla sube en lo de los dos', "{$before} -> " . SeedPlanner::countRows($newsTable));
            $ownFactory = SeedPlanner::seededIds([$factorySeeder])[$newsTable] ?? [];
            $ownExtra = SeedPlanner::seededIds([$extraSeeder])[$newsTable] ?? [];
            $union = SeedPlanner::seededIds($pair)[$newsTable] ?? [];
            $sortedWritten = $pairWritten;
            sort($sortedWritten);
            $check(count($ownFactory) === $count && count($ownExtra) === $count && count(array_intersect($ownFactory, $ownExtra)) === 0 && $union === $sortedWritten, '4d seededIds() de los dos une los de cada uno, que no se pisan', 'fábrica ' . implode(', ', $ownFactory) . ' · prueba ' . implode(', ', $ownExtra) . ' · unión ' . implode(', ', $union));
            //RETORNO-IGNORADO: lo que cuenta es la tabla después, que se mide aquí abajo.
            SeedPlanner::clean($pair);
            $check(SeedPlanner::countRows($newsTable) === $before && count(SeedPlanner::seededIds($pair)[$newsTable] ?? []) === 0, '4e el limpiado deja la tabla como estaba y sin filas de ninguno de los dos', "{$before} -> " . SeedPlanner::countRows($newsTable));
        }
    } catch (\RuntimeException $e) {
        $check(false, 'la ida y vuelta no termina', $e->getMessage());
    } finally {
        set_config('current_user', $previousUser);
        set_config('pcsphp_current_user_stored', $previousStored);
    }
    echoTerminal(' ');

    echoTerminal('[z] Limpieza');
    //Las filas de actividad de la suite, antes de limpiar: si el limpiado no supiera borrar las del sembrado, pararía
    //aquí también.
    if ($database !== null) {
        $deleteLog = $database->prepare('DELETE FROM `' . LogsMapper::TABLE . '` WHERE id = ? AND textMessage = ?');
        $deleteTime = $database->prepare('DELETE FROM `' . TimeOnPlatformModel::TABLE . '` WHERE id = ? AND minutes = ?');
        foreach ($logIds as $key => $id) {
            if ($id !== null) {
                $deleteLog->execute([$id, ModuleSeeder::PREFIX . 'registro-' . $key]);
            }
        }
        foreach ($timeIds as $id) {
            if ($id !== null) {
                $deleteTime->execute([$id, $timeMarker]);
            }
        }
    }
    //Las del sembrador de prueba del bloque [4] no las ve $seededTotal(): marcan por otra columna.
    if (count($pair) > 0 && count(SeedPlanner::seededIds($pair)[SeedPlanner::tableOf(NewsCategoryMapper::class)] ?? []) > 0) {
        try {
            //RETORNO-IGNORADO: el z2 de abajo dice si la tabla volvió a la de partida.
            SeedPlanner::clean($pair);
        } catch (\RuntimeException $e) {
            echoTerminal("   \e[31m{$e->getMessage()}\e[39m");
        }
    }
    $leftRows = $seededTotal();
    if ($leftRows > 0) {
        try {
            SeedPlanner::clean($ordered);
        } catch (\RuntimeException $e) {
            echoTerminal("   \e[31m{$e->getMessage()}\e[39m");
        }
    }
    if ($database !== null && $decoyId !== null) {
        $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE id = ? AND referenceTable = ?')->execute([$decoyId, 'zz_siembra_senuelo']);
    }
    $check($seededTotal() === 0 && count($seededFolders()) === 0, 'z1 no queda nada sembrado al terminar, ni filas ni carpetas', $leftRows > 0 ? "quedaban {$leftRows} fila(s) y se intentaron limpiar" : '');
    $check($counts() === $start, 'z2 todas las tablas, aprobaciones incluidas, quedan como al empezar');

    return $balance();

})->setDescription('La siembra de todos los sembradores contra la base local y su disco: sube las cuentas, crea sus archivos y sus aprobaciones, y el limpiado lo devuelve todo a la de partida sin tocar lo ajeno.')->setEffects([CliActions::EFFECT_DATABASE])->register();
