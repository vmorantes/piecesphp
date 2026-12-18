<?php

//La política de respaldos: normalización, intervalo, conservación, ajenos, el fallo que NO rota y las columnas sustituidas.
//Corre sobre carpetas temporales propias; de `src/dumps/` solo borra el archivo que ella escribe.
//@areas nucleo

use PiecesPHP\Core\Backups\BackupPolicy;
use PiecesPHP\Core\Backups\BackupRotation;
use PiecesPHP\Core\BaseEventDispatcher;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Database\Export\Plugins\SqlFormat;
use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\DbBackupTask;

CliActions::make('unit-tests:core/backup-policy', function ($args) {

    echoTerminal("\e[33m[TEST:BackupPolicy] La política de respaldos: normalización, intervalo, conservación por niveles y el fallo que no rota\e[39m");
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
        echoTerminal(' ');
        echoTerminal($failed === 0
            ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
            : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
        return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];
    };

    //Una carpeta temporal propia por corrida: nunca `dumps/`.
    $temporaryRoot = rtrim(sys_get_temp_dir(), '/') . '/zz-backup-rotation-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $temporaryDirectories = [];
    $makeDirectory = function (string $suffix = '') use ($temporaryRoot, &$temporaryDirectories): string {
        $path = $temporaryRoot . ($suffix !== '' ? "-{$suffix}" : '');
        if (!is_dir($path)) {
            //RETORNO-IGNORADO: si la carpeta temporal no se crea, las comprobaciones que la usan fallan solas.
            mkdir($path, 0775, true);
        }
        $temporaryDirectories[$path] = true;
        return $path;
    };
    $touchAll = function (string $directory, array $names): void {
        foreach ($names as $name) {
            //RETORNO-IGNORADO: un archivo de prueba que no se escriba lo caza el conteo de la comprobación.
            file_put_contents("{$directory}/{$name}", '');
        }
    };

    //──── a) Normalización ──────────────────────────────────────────────────────────────────────
    echoTerminal("\e[36m a) La política se rechaza entera si cualquier campo no tiene su forma\e[39m");

    $defaults = BackupPolicy::defaults();
    $check(BackupPolicy::normalize($defaults) !== null, 'a1 los valores por omisión pasan la normalización');
    $check(BackupPolicy::normalize($defaults) == $defaults, 'a2 normalizar los valores por omisión los devuelve igual');
    $check(BackupPolicy::normalize(json_encode($defaults)) == $defaults, 'a3 la política también se lee desde su JSON');
    $check(BackupPolicy::normalize((object) $defaults) == $defaults, 'a4 y desde un objeto, como la lee la configuración');

    $outOfRange = [
        'interval_minutes' => [BackupPolicy::MIN_INTERVAL_MINUTES - 1, BackupPolicy::MAX_INTERVAL_MINUTES + 1],
        'keep_recent' => [BackupPolicy::MIN_KEEP_RECENT - 1, BackupPolicy::MAX_KEEP_RECENT + 1],
        'keep_daily' => [BackupPolicy::MIN_KEEP_PERIOD - 1, BackupPolicy::MAX_KEEP_PERIOD + 1],
        'keep_weekly' => [BackupPolicy::MIN_KEEP_PERIOD - 1, BackupPolicy::MAX_KEEP_PERIOD + 1],
        'keep_monthly' => [BackupPolicy::MIN_KEEP_PERIOD - 1, BackupPolicy::MAX_KEEP_PERIOD + 1],
    ];
    foreach ($outOfRange as $field => $values) {
        foreach ($values as $value) {
            $broken = $defaults;
            $broken[$field] = $value;
            $check(BackupPolicy::normalize($broken) === null, "a5 {$field} = {$value} queda fuera de su límite y se rechaza");
        }
    }

    $check(BackupPolicy::normalize(array_merge($defaults, ['keep_recent' => 0])) === null, 'a6 keep_recent = 0 se rechaza: la conservación no puede dejar cero respaldos');
    $check(BackupPolicy::normalize(array_merge($defaults, ['enabled' => 'yes'])) === null, 'a7 enabled con un texto en vez de un booleano se rechaza');
    $check(BackupPolicy::normalize(array_merge($defaults, ['rotate' => 1])) === null, 'a8 rotate con un entero se rechaza');
    $check(BackupPolicy::normalize(array_merge($defaults, ['keep_daily' => 7.5])) === null, 'a9 un decimal en keep_daily se rechaza');
    $check(BackupPolicy::normalize(array_merge($defaults, ['keep_daily' => true])) === null, 'a10 un booleano en keep_daily se rechaza');
    $check(BackupPolicy::normalize(array_merge($defaults, ['data_excluded_tables' => 'users'])) === null, 'a11 data_excluded_tables tiene que ser una lista');
    $check(BackupPolicy::normalize(array_merge($defaults, ['data_excluded_tables' => [123]])) === null, 'a12 una tabla que no es texto se rechaza');
    $check(BackupPolicy::normalize('{roto') === null, 'a13 un JSON roto se rechaza');
    $check(BackupPolicy::normalize(null) === null, 'a14 null se rechaza');
    unset($defaults['enabled']);
    $check(BackupPolicy::normalize($defaults) === null, 'a15 una política sin el campo enabled se rechaza');

    $defaults = BackupPolicy::defaults();
    $existing = ['pcsphp_users', 'pcsphp_jobs_queue'];
    $check(BackupPolicy::normalize(array_merge($defaults, ['data_excluded_tables' => ['pcsphp_users']]), $existing) !== null, 'a16 una tabla que existe se acepta');
    $check(BackupPolicy::normalize(array_merge($defaults, ['data_excluded_tables' => ['no_existe_esta_tabla']]), $existing) === null, 'a17 una tabla que no existe en la base se rechaza');
    $check(BackupPolicy::normalize(array_merge($defaults, ['data_excluded_tables' => ['no_existe_esta_tabla']])) !== null, 'a18 sin la lista de tablas no se comprueba la existencia: eso es del guardado');

    //──── a′) El nombre lleva un sufijo al azar y la fecha se sigue leyendo ───────────────────────
    echoTerminal('');
    echoTerminal("\e[36m a′) el nombre con sufijo aleatorio y el de antes, sin él\e[39m");
    $withSuffix = BackupRotation::dateFromName('17-12-2026_14-05-09-PM-0123456789abcdef.sql.gz');
    $check($withSuffix !== null && $withSuffix->format('Y-m-d H:i:s') === '2026-12-17 14:05:09', 'a19 con sufijo de 16 hexadecimales, la fecha se lee', $withSuffix?->format('c') ?? 'null');
    $check(BackupRotation::dateFromName('17-12-2026_14-05-09-PM.sql') !== null, 'a20 los de antes, sin sufijo, siguen contando');
    $check(BackupRotation::dateFromName('17-12-2026_14-05-09-PM-0123.sql.gz') === null && BackupRotation::dateFromName('17-12-2026_14-05-09-PM-0123456789ABCDEF.sql.gz') === null && BackupRotation::dateFromName('17-12-2026_14-05-09-PM-0123456789abcdefg.sql.gz') === null, 'a21 un sufijo de otra longitud o en mayúsculas no es nuestro');

    //──── b) La conservación sobre tres años de respaldos ───────────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m b) plan() sobre tres años de respaldos diarios, con el conjunto conservado calculado aparte\e[39m");

    $reference = new DateTimeImmutable('2026-06-15 03:00:00');
    $nameOf = static fn (DateTimeImmutable $date): string => $date->format('d-m-Y_H-i-s-A') . '.sql.gz';

    $synthetic = [];
    for ($day = 0; $day < 1095; $day++) {
        $synthetic[] = $nameOf($reference->modify("-{$day} days"));
    }
    //Tres más del último día, para que «los últimos 24» y «uno por día» no coincidan.
    foreach ([1, 2, 3] as $hours) {
        $synthetic[] = $nameOf($reference->modify("-{$hours} hours"));
    }
    $strangers = ['manual.sql', 'x.sql.gz.bak', '01-01-2020.sql'];
    $universe = array_merge($synthetic, $strangers);
    shuffle($universe);

    $policy = BackupPolicy::defaults();
    $plan = BackupRotation::plan($universe, $policy);

    //El conjunto esperado, por un camino distinto al de plan(): se ordena por la fecha del
    //nombre y se cuentan a mano los periodos distintos, sin reutilizar nada de BackupRotation.
    $byDate = [];
    foreach ($synthetic as $name) {
        $stamp = DateTimeImmutable::createFromFormat('!d-m-Y_H-i-s', substr($name, 0, 19));
        $byDate[$name] = $stamp->getTimestamp();
    }
    arsort($byDate);
    $ordered = array_keys($byDate);

    $expected = array_slice($ordered, 0, $policy['keep_recent']);
    foreach (['Y-m-d' => $policy['keep_daily'], 'o-W' => $policy['keep_weekly'], 'Y-m' => $policy['keep_monthly']] as $format => $limit) {
        $periods = [];
        foreach ($ordered as $name) {
            $key = date($format, $byDate[$name]);
            if (!isset($periods[$key])) {
                $periods[$key] = $name;
                if (count($periods) >= $limit) {
                    break;
                }
            }
        }
        $expected = array_merge($expected, array_values($periods));
    }
    $expected = array_values(array_unique($expected));
    sort($expected);

    $check($plan['keep'] === $expected, 'b1 el conjunto conservado es EXACTAMENTE el que sale del cálculo independiente', 'plan ' . count($plan['keep']) . ' vs esperado ' . count($expected) . '; sobran: ' . implode(',', array_slice(array_diff($plan['keep'], $expected), 0, 3)) . '; faltan: ' . implode(',', array_slice(array_diff($expected, $plan['keep']), 0, 3)));
    sort($strangers);
    $check($plan['ignored'] === $strangers, 'b2 los tres archivos ajenos van a ignored', implode(',', $plan['ignored']));
    $check(count(array_intersect($plan['delete'], $strangers)) === 0, 'b3 ningún archivo ajeno entra en delete');
    $check(count($plan['keep']) + count($plan['delete']) === count($synthetic), 'b4 conservados y borrados suman todos los respaldos del framework, sin solaparse');
    $check(in_array($ordered[0], $plan['keep'], true), 'b5 el más nuevo se conserva');
    $check(count($plan['keep']) < 100, 'b6 tres años de respaldos diarios caben en menos de cien archivos: ' . count($plan['keep']));

    //──── c) Periodos CON respaldo, no de calendario ────────────────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m c) Los periodos cuentan si tienen respaldo: un hueco no se come la historia\e[39m");

    $withGap = [];
    for ($day = 0; $day < 15; $day++) {
        $withGap[] = $nameOf($reference->modify("-{$day} days"));
    }
    //60 días sin respaldar, y antes otros 15 días seguidos.
    for ($day = 75; $day < 90; $day++) {
        $withGap[] = $nameOf($reference->modify("-{$day} days"));
    }
    $gapPolicy = array_merge(BackupPolicy::defaults(), ['keep_recent' => 1, 'keep_weekly' => 0, 'keep_monthly' => 0, 'keep_daily' => 30]);
    $gapPlan = BackupRotation::plan($withGap, $gapPolicy);
    $distinctDays = [];
    foreach ($gapPlan['keep'] as $name) {
        $distinctDays[substr($name, 0, 10)] = true;
    }
    $check(count($distinctDays) === 30, 'c1 con un hueco de 60 días se conservan los 30 días distintos que SÍ tienen respaldo: ' . count($distinctDays));
    $check(count($gapPlan['delete']) === 0, 'c2 y no se borra nada, porque los 30 días caben enteros');

    //──── d) rotate = false ─────────────────────────────────────────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m d) Con la conservación apagada no se borra nada\e[39m");

    $noRotatePlan = BackupRotation::plan($universe, array_merge(BackupPolicy::defaults(), ['rotate' => false]));
    $check($noRotatePlan['delete'] === [], 'd1 rotate = false deja delete vacío');
    $check(count($noRotatePlan['keep']) === count($synthetic), 'd2 y conserva los ' . count($synthetic) . ' respaldos');
    $check($noRotatePlan['ignored'] === $strangers, 'd3 los ajenos siguen siendo ajenos');

    //──── e) apply() sobre una carpeta temporal ─────────────────────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m e) apply() borra exactamente lo planeado, y nada más\e[39m");

    $applyDirectory = $makeDirectory('apply');
    $touchAll($applyDirectory, $universe);
    $nestedName = $nameOf($reference->modify('-800 days'));
    //RETORNO-IGNORADO: la subcarpeta y su archivo los comprueba e6, que falla si no están.
    mkdir("{$applyDirectory}/subcarpeta", 0775, true);
    file_put_contents("{$applyDirectory}/subcarpeta/{$nestedName}", '');

    $before = BackupRotation::namesIn($applyDirectory);
    $check(count($before) === count($universe), 'e1 namesIn solo mira la raíz: ' . count($before) . ' archivos, sin los de la subcarpeta');

    $applyPlan = BackupRotation::plan($before, $policy);
    $result = BackupRotation::apply($applyDirectory, $policy);
    $after = BackupRotation::namesIn($applyDirectory);

    sort($applyPlan['delete']);
    $deleted = $result['deleted'];
    sort($deleted);
    $check($deleted === $applyPlan['delete'], 'e2 se borró exactamente lo que el plan decía: ' . count($deleted));
    $check($result['failed'] === [], 'e3 ningún borrado falló');
    $check(count($after) === count($universe) - count($deleted), 'e4 quedan los demás: ' . count($after));
    foreach ($strangers as $stranger) {
        $check(is_file("{$applyDirectory}/{$stranger}"), "e5 el archivo ajeno {$stranger} sigue ahí");
    }
    $check(is_file("{$applyDirectory}/subcarpeta/{$nestedName}"), 'e6 el respaldo de la subcarpeta no se toca');
    $check($result['kept'] === count($applyPlan['keep']), 'e7 kept dice cuántos se conservan');

    //El recién escrito nunca se borra, aunque la política lo dejara fuera.
    $justWrittenDirectory = $makeDirectory('just-written');
    $oldest = $nameOf($reference->modify('-1000 days'));
    $touchAll($justWrittenDirectory, [$oldest, $nameOf($reference)]);
    $forgetful = array_merge(BackupPolicy::defaults(), ['keep_recent' => 1, 'keep_daily' => 0, 'keep_weekly' => 0, 'keep_monthly' => 0]);
    $planWithoutIt = BackupRotation::plan(BackupRotation::namesIn($justWrittenDirectory), $forgetful);
    $check(in_array($oldest, $planWithoutIt['delete'], true), 'e8 con una política mínima el más viejo entraría en delete');
    $resultProtecting = BackupRotation::apply($justWrittenDirectory, $forgetful, "/cualquier/ruta/{$oldest}");
    $check(is_file("{$justWrittenDirectory}/{$oldest}"), 'e9 pero pasado como recién escrito, NO se borra');
    $check($resultProtecting['deleted'] === [], 'e10 y no se borra nada más en su lugar');

    //──── e′) apply() pone el sufijo aleatorio a los de antes ─────────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m e′) apply() renombra los de antes con el sufijo, sin cambiar qué se conserva\e[39m");

    $renameDirectory = $makeDirectory('rename');
    $legacyNames = array_merge(array_slice($synthetic, 0, 60), ['14-06-2026_02-00-00-AM.sql']);
    $suffixed = array_map(static fn (DateTimeImmutable $date): string => $date->format('d-m-Y_H-i-s-A') . '-' . bin2hex(random_bytes(8)) . '.sql.gz', [$reference->modify('-400 days'), $reference->modify('-30 minutes')]);
    $touchAll($renameDirectory, array_merge($legacyNames, $suffixed, $strangers));
    $datesOf = static function (array $names): array {
        $dates = array_map(static fn (string $name): string => (string) BackupRotation::dateFromName($name)?->format('c'), $names);
        sort($dates);
        return $dates;
    };
    $renamePlanBefore = BackupRotation::plan(BackupRotation::namesIn($renameDirectory), $policy);
    $renameResult = BackupRotation::apply($renameDirectory, $policy);
    $renameAfter = BackupRotation::namesIn($renameDirectory);
    $renamePlanAfter = BackupRotation::plan($renameAfter, $policy);

    $check(BackupRotation::legacyNamesIn($renameDirectory) === [] && count($renameResult['renamed']) > 0 && $renameResult['renameFailed'] === [], 'e11 tras apply() ningún respaldo queda con el nombre de antes: ' . count($renameResult['renamed']) . ' renombrados', implode(', ', BackupRotation::legacyNamesIn($renameDirectory)));
    $legacyKept = array_values(array_filter($renamePlanBefore['keep'], [BackupRotation::class, 'isLegacyName']));
    $check(count($renameResult['renamed']) === count($legacyKept) && count(array_filter($renameAfter, static fn (string $name): bool => preg_match('/-(?:AM|PM)-[0-9a-f]{16}\.sql(?:\.gz)?$/', $name) === 1)) === count($renamePlanBefore['keep']), 'e12 cada conservado lleva 16 hexadecimales, con su extensión', implode(', ', array_slice($renameAfter, 0, 3)));
    $check($datesOf($renamePlanAfter['keep']) === $datesOf($renamePlanBefore['keep']) && $renamePlanAfter['delete'] === [], 'e13 la fecha se lee igual y el plan conserva los mismos respaldos que antes de renombrar');
    $check(in_array('14-06-2026_02-00-00-AM.sql', $renamePlanBefore['keep'], true) && count(array_filter($renameAfter, static fn (string $name): bool => str_starts_with($name, '14-06-2026_02-00-00-AM-') && str_ends_with($name, '.sql') && !str_ends_with($name, '.gz'))) === 1, 'e14 un .sql sigue siendo .sql');
    foreach ($strangers as $stranger) {
        $check(is_file("{$renameDirectory}/{$stranger}"), "e15 el archivo ajeno {$stranger} no se renombra");
    }
    foreach ($suffixed as $already) {
        $check(!in_array($already, $renamePlanBefore['keep'], true) || is_file("{$renameDirectory}/{$already}"), "e16 el que ya llevaba sufijo conserva su nombre: {$already}");
    }
    $check(BackupRotation::withRandomSuffix($suffixed[1]) === $suffixed[1] && BackupRotation::withRandomSuffix('manual.sql') === 'manual.sql', 'e17 withRandomSuffix() no toca un nombre con sufijo ni uno ajeno');

    //Una carpeta sin escritura: el renombrado falla, se cuenta y no corta nada. Root escribe igual, así que no se mide.
    $lockedDirectory = $makeDirectory('locked');
    $lockedNames = [$nameOf($reference), $nameOf($reference->modify('-1 days'))];
    $touchAll($lockedDirectory, $lockedNames);
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        echoTerminal('   (como root no se puede quitar la escritura: e18 no se mide)');
    } else {
        //RETORNO-IGNORADO: si chmod no quita la escritura, e18 falla, que es lo que debe pasar.
        chmod($lockedDirectory, 0555);
        clearstatcache();
        try {
            $lockedResult = BackupRotation::afterBackup(true, null, $lockedDirectory, array_merge($policy, ['rotate' => false]));
        } finally {
            //RETORNO-IGNORADO: la limpieza final (z3) comprueba que la carpeta se pudo borrar.
            chmod($lockedDirectory, 0775);
        }
        $lockedAfter = BackupRotation::namesIn($lockedDirectory);
        sort($lockedAfter);
        $lockedSorted = $lockedNames;
        sort($lockedSorted);
        $check(count($lockedResult['renameFailed']) === 2 && $lockedResult['renamed'] === [] && $lockedAfter === $lockedSorted && str_contains($lockedResult['message'], 'No se pudieron renombrar 2.'), 'e18 sin escritura en la carpeta, los dos que no se pudieron renombrar se cuentan y quedan como estaban', $lockedResult['message']);
    }

    //──── f) El respaldo que falla no rota ──────────────────────────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m f) Un respaldo FALLIDO no borra ningún respaldo\e[39m");

    $failureDirectory = $makeDirectory('failure');
    $touchAll($failureDirectory, $universe);
    $beforeFailure = BackupRotation::namesIn($failureDirectory);
    sort($beforeFailure);

    $failureResult = BackupRotation::afterBackup(false, null, $failureDirectory, $policy);
    $afterFailure = BackupRotation::namesIn($failureDirectory);
    sort($afterFailure);

    $check($failureResult['rotated'] === false, 'f1 afterBackup declara que no rotó');
    $check($failureResult['deleted'] === [], 'f2 no dice haber borrado nada');
    $check($afterFailure === $beforeFailure, 'f3 la carpeta queda IGUAL que antes: ' . count($afterFailure) . ' archivos', count($beforeFailure) . ' antes');

    //Y con éxito sí rota, para que f3 signifique algo.
    $successResult = BackupRotation::afterBackup(true, "{$failureDirectory}/" . $nameOf($reference), $failureDirectory, $policy);
    $check($successResult['rotated'] === true && count($successResult['deleted']) > 0, 'f4 con un respaldo correcto SÍ rota: ' . count($successResult['deleted']) . ' borrados');

    //──── g) isDue() ────────────────────────────────────────────────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m g) Toca respaldar cuando el más reciente es más viejo que el intervalo\e[39m");

    $previousPolicy = get_config(BackupPolicy::CONFIG_NAME);
    $emptyDirectory = $makeDirectory('empty');
    $now = new DateTimeImmutable('2026-06-15 12:00:00');
    $interval = BackupPolicy::defaults()['interval_minutes'];

    set_config(BackupPolicy::CONFIG_NAME, json_encode(BackupPolicy::defaults()));
    $check(BackupPolicy::isDue($now, $emptyDirectory) === true, 'g1 sin ningún respaldo, toca');

    $freshDirectory = $makeDirectory('fresh');
    $touchAll($freshDirectory, [$nameOf($now->modify('-' . ($interval - 1) . ' minutes'))]);
    $check(BackupPolicy::isDue($now, $freshDirectory) === false, 'g2 con el más reciente de hace intervalo menos un minuto, no toca');

    $staleDirectory = $makeDirectory('stale');
    $touchAll($staleDirectory, [$nameOf($now->modify('-' . ($interval + 1) . ' minutes'))]);
    $check(BackupPolicy::isDue($now, $staleDirectory) === true, 'g3 con el más reciente de hace intervalo más un minuto, toca');

    //Un archivo ajeno no cuenta como respaldo.
    $strangerOnly = $makeDirectory('stranger-only');
    $touchAll($strangerOnly, ['manual.sql']);
    $check(BackupPolicy::isDue($now, $strangerOnly) === true, 'g4 un volcado ajeno no cuenta: sigue tocando');

    set_config(BackupPolicy::CONFIG_NAME, json_encode(array_merge(BackupPolicy::defaults(), ['enabled' => false])));
    $check(BackupPolicy::isDue($now, $staleDirectory) === false, 'g5 con la política apagada no toca nunca');

    //Una política inválida guardada no revienta: rigen los valores por omisión.
    set_config(BackupPolicy::CONFIG_NAME, '{esto no es json');
    $check(BackupPolicy::current() == BackupPolicy::defaults(), 'g6 una política inválida en la configuración cae a los valores por omisión');

    set_config(BackupPolicy::CONFIG_NAME, $previousPolicy);

    //──── h) Una tabla sin filas sale con su estructura ─────────────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m h) Una tabla excluida sale con su CREATE TABLE y sin un solo INSERT\e[39m");

    $testTable = 'zz_pcs_backup_policy_rows';
    $writtenDump = null;
    $database = (new BaseModel())->getDatabase();
    if ($database === null) {
        $check(false, 'h0 hay conexión a la base de datos');
    } else {
        try {
            //RETORNO-IGNORADO: la conexión va en ERRMODE_EXCEPTION, así que un DDL que falla LANZA, y h1 cuenta las filas.
            $database->exec("DROP TABLE IF EXISTS `{$testTable}`");
            $database->exec("CREATE TABLE `{$testTable}` (`id` INT NOT NULL AUTO_INCREMENT, `nota` VARCHAR(50) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            //RETORNO-IGNORADO: lo mismo; h1 cuenta las filas que este INSERT deja.
            $database->exec("INSERT INTO `{$testTable}` (`nota`) VALUES ('zz-fila-de-prueba-1'), ('zz-fila-de-prueba-2')");
            $rows = (int) $database->query("SELECT COUNT(*) FROM `{$testTable}`")->fetchColumn();
            $check($rows === 2, 'h1 la tabla de prueba tiene sus 2 filas antes de respaldar');

            BackupPolicy::excludeDataOf($testTable, 'Tabla de la suite UnitTest-BackupPolicy.');
            $check(in_array($testTable, BackupPolicy::dataExcludedTables(), true), 'h2 excludeDataOf la añade a las tablas sin filas');
            $check(array_key_exists($testTable, BackupPolicy::codeExcludedDataTables()), 'h3 y queda con su motivo, para que la pantalla lo enseñe');

            $backupDone = DbBackupTask::main(null, null, [], true);
            $writtenDump = DbBackupTask::lastWrittenFile();
            $check($backupDone === true && $writtenDump !== null, 'h4 el respaldo real termina bien y dice qué archivo escribió');

            if ($writtenDump !== null && is_file($writtenDump)) {
                $content = '';
                if (substr($writtenDump, -3) === '.gz') {
                    $handle = gzopen($writtenDump, 'rb');
                    while ($handle !== false && !gzeof($handle)) {
                        $chunk = gzread($handle, 262144);
                        if ($chunk === false) {
                            break;
                        }
                        $content .= $chunk;
                    }
                    if ($handle !== false) {
                        //RETORNO-IGNORADO: el archivo ya está leído; lo que importe se comprueba sobre el contenido.
                        gzclose($handle);
                    }
                } else {
                    $content = (string) file_get_contents($writtenDump);
                }

                $check(str_contains($content, "CREATE TABLE IF NOT EXISTS `{$testTable}`") || str_contains($content, "CREATE TABLE `{$testTable}`"), 'h5 el volcado trae el CREATE TABLE de la tabla excluida');
                $check(!str_contains($content, "INSERT INTO `{$testTable}`"), 'h6 y NINGÚN INSERT de esa tabla');
                $check(!str_contains($content, 'zz-fila-de-prueba-1'), 'h7 sus filas no están en el archivo');
                $check(preg_match_all('/^INSERT INTO /m', $content) > 0, 'h8 las demás tablas SÍ traen sus filas: el volcado no salió vacío');
            }
        } catch (\Throwable $e) {
            $check(false, 'h9 el apartado h corre entero', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
    }

    //──── i) Columnas sustituidas: el registro y el envoltorio ──────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m i) transformColumn registra, sustituye y envuelve cada función\e[39m");

    //El registro es estático: se guarda el de antes y se devuelve en la limpieza, para que una
    //función de prueba que lanza no rompa los respaldos de lo que corra después en el proceso.
    $transformsProperty = new \ReflectionProperty(BackupPolicy::class, 'codeColumnTransforms');
    $originalTransforms = $transformsProperty->getValue();
    $transformsProperty->setValue(null, []);

    BackupPolicy::transformColumn('zz_t1_tabla', 'col', fn(mixed $value): string => 'A', 'motivo uno');
    $check(BackupPolicy::codeColumnTransforms() === ['zz_t1_tabla' => ['col' => 'motivo uno']], 'i1 transformColumn registra tabla, columna y motivo');
    BackupPolicy::transformColumn('zz_t1_tabla', 'col', fn(mixed $value): string => 'B', 'motivo dos');
    $transformations = BackupPolicy::transformations();
    $check(BackupPolicy::codeColumnTransforms() === ['zz_t1_tabla' => ['col' => 'motivo dos']], 'i2 una segunda llamada para la misma tabla y columna sustituye a la primera');
    $check(array_keys($transformations) === ['zz_t1_tabla'] && array_keys($transformations['zz_t1_tabla']) === ['col'] && is_callable($transformations['zz_t1_tabla']['col']), 'i3 transformations() tiene la forma del exportador: tabla => columna => función');
    $check($transformations['zz_t1_tabla']['col']('x', 'col') === 'B', 'i4 y la función que queda es la de la segunda llamada');
    BackupPolicy::transformColumn(' zz_t1_tabla ', ' otra ', fn(mixed $value, mixed $column): mixed => $column, 'motivo tres');
    $check((BackupPolicy::transformations()['zz_t1_tabla']['otra'] ?? null) !== null && BackupPolicy::transformations()['zz_t1_tabla']['otra']('x', 'otra') === 'otra', 'i5 tabla y columna se recortan, y la función recibe ($value, $column)');
    $before = BackupPolicy::codeColumnTransforms();
    BackupPolicy::transformColumn('', 'col', fn(mixed $value): mixed => $value, 'vacía');
    BackupPolicy::transformColumn('   ', 'col', fn(mixed $value): mixed => $value, 'vacía');
    BackupPolicy::transformColumn('zz_t1_tabla_vacia', '  ', fn(mixed $value): mixed => $value, 'vacía');
    $check(BackupPolicy::codeColumnTransforms() === $before, 'i6 con tabla o columna vacías no se registra nada');

    $secretT2 = 'zz-valor-secreto-t2';
    BackupPolicy::transformColumn('zz_t2_tabla', 'zz_t2_columna', function (mixed $value) use ($secretT2): mixed {
        throw new \TypeError("tipo inesperado para {$secretT2}");
    }, 'lanza');
    $wrappedError = null;
    try {
        BackupPolicy::transformations()['zz_t2_tabla']['zz_t2_columna']($secretT2, 'zz_t2_columna');
    } catch (\Throwable $e) {
        $wrappedError = $e;
    }
    $check($wrappedError !== null && get_class($wrappedError) === \Exception::class, 'i7 una función que lanza un TypeError sale como Exception, que el exportador sí captura', $wrappedError === null ? 'no lanzó' : get_class($wrappedError));
    $wrappedMessage = $wrappedError !== null ? $wrappedError->getMessage() : '';
    $check(str_contains($wrappedMessage, 'zz_t2_tabla.zz_t2_columna'), 'i8 el mensaje nombra la tabla y la columna', $wrappedMessage);
    $check(!str_contains($wrappedMessage, $secretT2) && ($wrappedError === null || $wrappedError->getPrevious() === null), 'i9 y no lleva el valor, ni en el mensaje ni en una excepción encadenada');
    $transformsProperty->setValue(null, []);

    //Lee un volcado, comprimido o no.
    $readDump = function (string $file): string {
        if (substr($file, -3) !== '.gz') {
            return (string) file_get_contents($file);
        }
        $content = '';
        $handle = gzopen($file, 'rb');
        while ($handle !== false && !gzeof($handle)) {
            $chunk = gzread($handle, 262144);
            if ($chunk === false) {
                break;
            }
            $content .= $chunk;
        }
        if ($handle !== false) {
            //RETORNO-IGNORADO: el archivo ya está leído; lo que importe se comprueba sobre el contenido.
            gzclose($handle);
        }
        return $content;
    };

    $probeTable = 'zz_backup_transform_probe';
    $probeSecret = 'zz-secreto-sintetico-jlo';
    $marker = '[RETIRADO DEL RESPALDO]';
    $probeDumps = [];
    $dumpsDirectory = BackupPolicy::dumpsDirectory();
    $dumpNames = fn(): array => is_dir($dumpsDirectory) ? array_values(array_diff(scandir($dumpsDirectory) ?: [], ['.', '..'])) : [];
    $failedReasons = [];
    //El escuchador no se puede quitar: solo apunta mientras la suite lo enciende.
    $listener = new \stdClass();
    $listener->on = false;
    BaseEventDispatcher::listen('BackupFailed', function (mixed $payload) use (&$failedReasons, $listener): void {
        if ($listener->on === true) {
            $failedReasons[] = is_array($payload) ? (string) ($payload['reason'] ?? '') : '';
        }
    }, 'Backups');
    $createdPayloads = [];
    BaseEventDispatcher::listen('BackupCreated', function (mixed $payload) use (&$createdPayloads, $listener): void {
        if ($listener->on === true) {
            $createdPayloads[] = $payload;
        }
    }, 'Backups');

    if ($database !== null) {
        try {
            //RETORNO-IGNORADO: la conexión va en ERRMODE_EXCEPTION, así que un DDL que falla LANZA, y j1 cuenta las filas.
            $database->exec("DROP TABLE IF EXISTS `{$probeTable}`");
            $database->exec("CREATE TABLE `{$probeTable}` (`id` INT NOT NULL AUTO_INCREMENT, `secret` VARCHAR(100) NULL, `nota` VARCHAR(50) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            //RETORNO-IGNORADO: lo mismo; j1 cuenta las filas que este INSERT deja.
            $database->exec("INSERT INTO `{$probeTable}` (`id`, `secret`, `nota`) VALUES (1, " . $database->quote($probeSecret) . ", 'fila-1'), (2, NULL, 'fila-2'), (3, '', 'fila-3')");
            $rows = (int) $database->query("SELECT COUNT(*) FROM `{$probeTable}`")->fetchColumn();
            $check($rows === 3, 'j1 la tabla de prueba tiene sus 3 filas: el secreto sintético, NULL y vacío');

            //──── j) Sin sustituciones, el volcado de la tabla es el de siempre ─────────────────
            echoTerminal('');
            echoTerminal("\e[36m j) Sin sustituciones registradas, la tabla sale byte a byte como antes del cambio\e[39m");

            //DbBackupTask pasaba `'transformations' => []` y ahora transformations(): con el registro vacío,
            //o con sustituciones de OTRA tabla, la salida de esta tiene que ser la misma.
            $format = new SqlFormat();
            $asBefore = $format->getTableData($database, $probeTable, ['transformations' => []]);
            $asNowEmpty = $format->getTableData($database, $probeTable, ['transformations' => BackupPolicy::transformations()]);
            $check(BackupPolicy::transformations() === [] && $asNowEmpty === $asBefore, 'j2 con el registro vacío, la salida es idéntica a la de transformations => []');
            BackupPolicy::transformColumn('zz_otra_tabla', 'secret', fn(mixed $value): string => $marker, 'otra tabla');
            $asNowOther = $format->getTableData($database, $probeTable, ['transformations' => BackupPolicy::transformations()]);
            $check($asNowOther === $asBefore, 'j3 una sustitución de otra tabla no toca esta');
            $check(is_string($asBefore) && str_contains($asBefore, $probeSecret), 'j4 y en esa salida el valor está tal cual: la comparación mira datos reales');
            $transformsProperty->setValue(null, []);

            //──── k) El respaldo real ───────────────────────────────────────────────────────────
            echoTerminal('');
            echoTerminal("\e[36m k) En un respaldo real, la columna sale sustituida; y si la función falla, falla el respaldo\e[39m");

            //Como el ejemplo de backups.md.
            BackupPolicy::transformColumn(
                $probeTable,
                'secret',
                fn(mixed $value): mixed => ($value === null || trim((string) $value) === '') ? $value : $marker,
                'Tabla de la suite UnitTest-BackupPolicy.'
            );
            $listener->on = true;
            $backupDone = DbBackupTask::main(null, null, [], true);
            $listener->on = false;
            $transformedDump = DbBackupTask::lastWrittenFile();
            if ($transformedDump !== null) {
                $probeDumps[] = $transformedDump;
            }
            $check($backupDone === true && $transformedDump !== null && is_file($transformedDump), 'k1 el respaldo real con la sustitución termina bien');
            $createdPayload = $createdPayloads[0] ?? null;
            $check(count($createdPayloads) === 1 && is_array($createdPayload) && ($createdPayload['skipped_views'] ?? null) === DbBackupTask::lastSkippedViews(), 'k16 BackupCreated lleva skipped_views, las mismas vistas omitidas que lastSkippedViews()', json_encode($createdPayload) ?: '');
            $content = $transformedDump !== null && is_file($transformedDump) ? $readDump($transformedDump) : '';
            $check(str_contains($content, "INSERT INTO `{$probeTable}`"), 'k2 la tabla sale con sus filas');
            $check(str_contains($content, "(1, '{$marker}', 'fila-1')"), 'k3 la fila con el secreto sale con el marcador');
            $check(!str_contains($content, $probeSecret), 'k4 y el valor NO está en el volcado');
            $check(str_contains($content, "(2, NULL, 'fila-2')") && str_contains($content, "(3, '', 'fila-3')"), 'k5 NULL y el vacío quedan intactos');
            //Fuera antes del fallo: los nombres van por segundos, y si el fallo cae en el mismo segundo pisaría este
            //archivo y no aparecería como nuevo en dumps/.
            if ($transformedDump !== null && is_file($transformedDump)) {
                //RETORNO-IGNORADO: z2 comprueba que no quede ninguno de los respaldos de la suite.
                unlink($transformedDump);
            }

            $secretK = 'zz-valor-secreto-k';
            BackupPolicy::transformColumn($probeTable, 'secret', function (mixed $value) use ($secretK): mixed {
                throw new \TypeError("tipo inesperado para {$secretK}");
            }, 'Lanza: suite UnitTest-BackupPolicy.');
            $namesBefore = $dumpNames();
            $listener->on = true;
            $failedDone = null;
            $failure = null;
            try {
                $failedDone = DbBackupTask::main(null, null, [], true);
            } catch (\Throwable $e) {
                $failure = $e;
            }
            $listener->on = false;
            $leftOver = array_values(array_diff($dumpNames(), $namesBefore));
            foreach ($leftOver as $name) {
                $probeDumps[] = "{$dumpsDirectory}/{$name}";
            }
            $failureMessage = $failure !== null ? $failure->getMessage() : '';
            $check($failure instanceof \Exception && $failedDone === null, 'k6 si la función lanza un TypeError, el respaldo falla con una Exception, no con un fatal', $failure === null ? 'no lanzó' : get_class($failure));
            $check(str_contains($failureMessage, 'El respaldo FALLÓ') && str_contains($failureMessage, "{$probeTable}.secret"), 'k7 el aviso dice que falló y nombra la tabla y la columna', mb_substr($failureMessage, 0, 300));
            $check(count($failedReasons) === 1 && str_contains($failedReasons[0], "{$probeTable}.secret"), 'k8 se emite BackupFailed, una vez, con la tabla y la columna', (string) count($failedReasons));
            $check(!str_contains($failureMessage, $secretK) && !str_contains(implode("\n", $failedReasons), $secretK), 'k9 ni el aviso ni el evento llevan el valor');
            echoTerminal('      lo que dejó en dumps/ el respaldo fallido: ' . ($leftOver === [] ? 'nada' : implode(', ', $leftOver)));
            $check(count($leftOver) === 1 && str_ends_with($leftOver[0], '.fallido') && !file_exists($dumpsDirectory . '/' . substr($leftOver[0], 0, -strlen('.fallido'))), 'k11 el archivo del respaldo fallido queda como <nombre>.fallido, y <nombre> ya no está', implode(', ', $leftOver));
            $check($leftOver !== [] && str_contains($failureMessage, $leftOver[0]), 'k12 el aviso del fallo nombra el archivo apartado');

            //Lo que deja el fallo, junto a un respaldo bueno de hace dos días: el siguiente intento no tiene que esperar.
            $policyBefore = get_config(BackupPolicy::CONFIG_NAME);
            set_config(BackupPolicy::CONFIG_NAME, json_encode(BackupPolicy::defaults()));
            $nowK = new \DateTimeImmutable();
            $oldGood = $nowK->modify('-2 days')->format('d-m-Y_H-i-s-A') . '.sql.gz';
            $afterFailure = $makeDirectory('tras-fallo');
            $touchAll($afterFailure, array_merge([$oldGood], $leftOver));
            $latestAfterFailure = BackupRotation::latestDate($afterFailure);
            $check($latestAfterFailure !== null && $latestAfterFailure->format('d-m-Y_H-i-s-A') . '.sql.gz' === $oldGood, 'k13 latestDate() no cuenta el archivo del fallo: el último sigue siendo el bueno de hace dos días', $latestAfterFailure === null ? 'null' : $latestAfterFailure->format('c'));
            $check(BackupPolicy::isDue($nowK, $afterFailure) === true, 'k14 justo después del fallo, isDue() da true: el siguiente intento no espera un intervalo entero');
            //El control: con su nombre de respaldo, el archivo del fallo sí contaría y el intento esperaría.
            $asBackup = $makeDirectory('fallo-con-nombre');
            $touchAll($asBackup, array_merge([$oldGood], array_map(fn(string $name): string => preg_replace('/\.fallido$/', '', $name) ?? $name, $leftOver)));
            $check(BackupPolicy::isDue($nowK, $asBackup) === false, 'k15 control: con su nombre de respaldo, isDue() daría false');
            set_config(BackupPolicy::CONFIG_NAME, $policyBefore);
        } catch (\Throwable $e) {
            $check(false, 'k10 los apartados j y k corren enteros', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
    }
    $transformsProperty->setValue(null, $originalTransforms);

    //──── l) Vista rota: solo el 1356 se omite ──────────────────────────────────────────────────
    //Pura: la vista rota real necesita DDL, y en MariaDB la DDL confirma sola (sin ROLLBACK posible).
    echoTerminal('');
    echoTerminal("\e[36m l) Una vista sin sus tablas (1356) se omite; cualquier otro error de la base no\e[39m");

    $pdoError = static function (string $sqlState, int $driverCode): \PDOException {
        $error = new \PDOException("SQLSTATE[{$sqlState}]: {$driverCode}");
        $error->errorInfo = [$sqlState, $driverCode, 'zz'];
        return $error;
    };
    $check(DbBackupTask::isBrokenViewError($pdoError('HY000', 1356)), 'l1 HY000/1356 es una vista rota');
    $check(!DbBackupTask::isBrokenViewError($pdoError('42000', 1142)), 'l2 un permiso que falta (1142) NO es una vista rota');
    $check(!DbBackupTask::isBrokenViewError($pdoError('42S02', 1146)), 'l3 una tabla inexistente (1146) NO es una vista rota');
    $check(!DbBackupTask::isBrokenViewError($pdoError('HY000', 2006)), 'l4 la base caída (2006) NO es una vista rota');
    $check(!DbBackupTask::isBrokenViewError(new \PDOException('1356')), 'l5 un PDOException sin errorInfo NO es una vista rota');
    $check(!DbBackupTask::isBrokenViewError(new \RuntimeException('1356', 1356)), 'l6 otra excepción con código 1356 NO es una vista rota');

    //El 1356 también sale por permisos: la vista solo se omite si falta una tabla de su definición.
    //Definiciones con la forma que guarda MariaDB en information_schema.VIEWS.
    $viewDefinition = 'select `zz_base`.`zz_t1`.`id` AS `id`,`t2`.`nota` AS `nota` from (`zz_base`.`zz_t1` join `zz_base`.`zz_t2` `t2` on(`t2`.`id` = `zz_base`.`zz_t1`.`id`))';
    $missingAllThere = DbBackupTask::missingViewTables($viewDefinition, 'zz_base', ['zz_t1', 'zz_t2', 'otra']);
    $check($missingAllThere === [], 'l7 con todas sus tablas, no falta ninguna: el 1356 es de permisos y el respaldo cae', implode(', ', $missingAllThere));
    $missingOne = DbBackupTask::missingViewTables($viewDefinition, 'zz_base', ['zz_t1']);
    $check($missingOne === ['zz_t2'], 'l8 sin una de sus tablas, devuelve esa y solo esa, una vez', implode(', ', $missingOne));
    $missingBoth = DbBackupTask::missingViewTables($viewDefinition, 'zz_base', []);
    $check($missingBoth === ['zz_t1', 'zz_t2'], 'l9 sin ninguna, las dos, sin repetir y en su orden', implode(', ', $missingBoth));
    $check(DbBackupTask::missingViewTables('select `t2`.`nota` AS `nota` from `otra_base`.`zz_t9` `t2`', 'zz_base', []) === [], 'l10 un alias y una base ajena no prueban que falte nada');
    $check(DbBackupTask::missingViewTables('', 'zz_base', []) === [], 'l11 una definición vacía (sin SHOW VIEW) no prueba nada: el respaldo cae');
    $check(DbBackupTask::missingViewTables('select 1 AS `x` from `ZZ_Base`.`ZZ_T1`', 'zz_base', ['zz_t1']) === [], 'l12 las mayúsculas no distinguen: ante la duda, existe');
    $check(DbBackupTask::missingViewTables('select 1 AS `x` from `zz_base`.`zz``raro`', 'zz_base', ['zz`raro']) === [] && DbBackupTask::missingViewTables('select 1 AS `x` from `zz_base`.`zz``raro`', 'zz_base', []) === ['zz`raro'], 'l13 una comilla invertida doblada en el nombre se lee como una');

    //exclude_tables y lo esperado salen de la misma función: una vista rota fuera de una y dentro de la otra rompe el respaldo.
    $composition = DbBackupTask::backupComposition(['zz_a', 'zz_excluida', 'zz_vista_rota', 'zz_vista_sana'], ['zz_excluida'], ['zz_vista_rota']);
    $check(in_array('zz_excluida', $composition['exclude_tables'], true) && in_array('zz_vista_rota', $composition['exclude_tables'], true), 'l14 se excluyen del volcado las excluidas y las vistas rotas', implode(', ', $composition['exclude_tables']));
    $check($composition['expected'] === ['zz_a', 'zz_vista_sana'], 'l15 y no se esperan en él: se espera todo lo demás, y solo eso', implode(', ', $composition['expected']));

    //Una llamada a función no es una tabla, guarde MariaDB la base delante o no.
    $check(DbBackupTask::missingViewTables('select `zz_base`.`zz_fn`(`zz_base`.`zz_t1`.`id`) AS `x` from `zz_base`.`zz_t1`', 'zz_base', ['zz_t1']) === [], 'l16 `base`.`funcion`( no cuenta como tabla que falta');
    $check(DbBackupTask::missingViewTables('select `zz_base`.`zz_fn` (1) AS `x` from `zz_base`.`zz_t1`', 'zz_base', []) === ['zz_t1'], 'l17 tampoco con espacios antes de «(»; la tabla que falta sí sale');

    //──── m) Vistas rotas reales: en cadena, y una sana con función ─────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m m) Una vista sobre otra rota también se omite; una sana con función, no\e[39m");

    //Los nombres ordenan la de fuera antes que la de dentro: con una sola vuelta, la de fuera relanzaría.
    $chainTable = 'zz_bkv_base';
    $innerView = 'zz_bkv_b_inner';
    $outerView = 'zz_bkv_a_outer';
    $functionTable = 'zz_bkv_fn_base';
    $functionView = 'zz_bkv_c_fn';
    $chainDump = null;
    if ($database !== null) {
        try {
            //RETORNO-IGNORADO: la conexión va en ERRMODE_EXCEPTION, así que un DDL que falla LANZA, y m1 lo comprueba.
            $database->exec("DROP VIEW IF EXISTS `{$outerView}`, `{$innerView}`, `{$functionView}`");
            //RETORNO-IGNORADO: lo mismo.
            $database->exec("DROP TABLE IF EXISTS `{$chainTable}`, `{$functionTable}`");
            $database->exec("CREATE TABLE `{$chainTable}` (`id` INT NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $database->exec("CREATE TABLE `{$functionTable}` (`id` INT NOT NULL, `nota` VARCHAR(20) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $database->exec("CREATE VIEW `{$innerView}` AS SELECT `id` FROM `{$chainTable}`");
            $database->exec("CREATE VIEW `{$outerView}` AS SELECT `id` FROM `{$innerView}`");
            $database->exec("CREATE VIEW `{$functionView}` AS SELECT `id`, UPPER(CONCAT(`nota`, '-zz')) AS `nota` FROM `{$functionTable}`");
            //RETORNO-IGNORADO: m1 comprueba en information_schema que ya no está.
            $database->exec("DROP TABLE `{$chainTable}`");
            $definitionQuery = $database->prepare('SELECT VIEW_DEFINITION FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $definitionQuery->execute([$functionView]);
            echoTerminal('      VIEW_DEFINITION de la vista con función: ' . (string) $definitionQuery->fetchColumn());
            $chainLeft = (int) $database->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $database->quote($chainTable))->fetchColumn();
            $check($chainLeft === 0, 'm1 la tabla de la cadena ya no está: las dos vistas quedan rotas');

            $chainDone = DbBackupTask::main(null, null, [], true);
            $chainDump = DbBackupTask::lastWrittenFile();
            $skipped = DbBackupTask::lastSkippedViews();
            sort($skipped);
            $check($chainDone === true && $chainDump !== null && is_file($chainDump), 'm2 el respaldo termina bien con una vista sobre otra rota');
            $check(array_values(array_intersect($skipped, [$outerView, $innerView, $functionView])) === [$outerView, $innerView], 'm3 se omiten las dos vistas rotas, también la de fuera, y la de la función no', implode(', ', $skipped));
            $chainContent = $chainDump !== null && is_file($chainDump) ? $readDump($chainDump) : '';
            $check(str_contains($chainContent, $functionView) && !str_contains($chainContent, $innerView) && !str_contains($chainContent, $outerView), 'm4 el volcado trae la vista con función y ninguna de las rotas');
        } catch (\Throwable $e) {
            $check(false, 'm5 el apartado m corre entero', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        } finally {
            try {
                //RETORNO-IGNORADO: m6 comprueba en information_schema que no queda nada.
                $database->exec("DROP VIEW IF EXISTS `{$outerView}`, `{$innerView}`, `{$functionView}`");
                //RETORNO-IGNORADO: lo mismo.
                $database->exec("DROP TABLE IF EXISTS `{$chainTable}`, `{$functionTable}`");
                $names = implode(', ', array_map(fn(string $name): string => $database->quote($name), [$chainTable, $functionTable, $innerView, $outerView, $functionView]));
                $objectsLeft = (int) $database->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$names})")->fetchColumn();
                $check($objectsLeft === 0, 'm6 las tablas y vistas del apartado se retiraron de la base');
            } catch (\Throwable $e) {
                $check(false, 'm6 las tablas y vistas del apartado se retiraron de la base', $e->getMessage());
            }
            if ($chainDump !== null) {
                $probeDumps[] = $chainDump;
            }
        }
    }

    //──── z) Limpieza ───────────────────────────────────────────────────────────────────────────
    echoTerminal('');
    echoTerminal("\e[36m z) Limpieza: la base y las carpetas quedan como estaban\e[39m");

    $cleaned = [];
    if ($database !== null) {
        try {
            //RETORNO-IGNORADO: z1 comprueba en information_schema que la tabla ya no está.
            $database->exec("DROP TABLE IF EXISTS `{$probeTable}`");
            //RETORNO-IGNORADO: z1 comprueba en information_schema que la tabla ya no está.
            $database->exec("DROP TABLE IF EXISTS `{$testTable}`");
            $stillThere = (int) $database->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (" . $database->quote($testTable) . ', ' . $database->quote($probeTable) . ')')->fetchColumn();
            $check($stillThere === 0, 'z1 las tablas de prueba se retiraron de la base');
        } catch (\Throwable $e) {
            $check(false, 'z1 la tabla de prueba se retiró de la base', $e->getMessage());
        }
    }

    if ($writtenDump !== null && is_file($writtenDump)) {
        $cleaned[] = basename($writtenDump);
        //RETORNO-IGNORADO: z2 comprueba que el archivo ya no está, que es lo que importa.
        unlink($writtenDump);
    }
    foreach ($probeDumps as $probeDump) {
        if (is_file($probeDump)) {
            $cleaned[] = basename($probeDump);
            //RETORNO-IGNORADO: z2 comprueba que el archivo ya no está, que es lo que importa.
            unlink($probeDump);
        }
    }
    $remainingDumps = array_filter(array_merge([$writtenDump], $probeDumps), fn(?string $file): bool => $file !== null && is_file($file));
    $check($remainingDumps === [], 'z2 los respaldos que escribió esta suite se borraron: ' . ($cleaned === [] ? 'ninguno' : implode(', ', $cleaned)));

    //RETORNO-IGNORADO: z3 comprueba que no quede ninguna carpeta de la prueba, que es la medida que vale.
    foreach (array_keys($temporaryDirectories) as $directory) {
        foreach (glob("{$directory}/subcarpeta/*") ?: [] as $file) {
            //RETORNO-IGNORADO: lo mismo; la comprobación z3 es la que manda.
            unlink($file);
        }
        if (is_dir("{$directory}/subcarpeta")) {
            //RETORNO-IGNORADO: lo mismo; la comprobación z3 es la que manda.
            rmdir("{$directory}/subcarpeta");
        }
        foreach (glob("{$directory}/*") ?: [] as $file) {
            if (is_file($file)) {
                //RETORNO-IGNORADO: lo mismo; la comprobación z3 es la que manda.
                unlink($file);
            }
        }
        //RETORNO-IGNORADO: lo mismo; la comprobación z3 es la que manda.
        rmdir($directory);
    }
    $remaining = array_filter(array_keys($temporaryDirectories), 'is_dir');
    $check($remaining === [], 'z3 las carpetas temporales de la prueba se borraron', implode(', ', $remaining));

    return $balance();

})->setDescription('La política de respaldos: normalización por campo, isDue por intervalo, la conservación por niveles sobre tres años, los ajenos intactos, el recién escrito que no se borra, el fallo que no rota, una tabla sin filas y una columna sustituida en el volcado.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
