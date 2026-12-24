<?php

//El volcado lo produce db-backup: NO lo fabrique esta prueba. Ver T96 y T46 caso 4.
//@areas nucleo

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\DbBackupTask;
use Terminal\Tasks\DbRestoreTask;

CliActions::make('unit-tests:core/db-restore', function ($args) {

    echoTerminal("\e[33m[TEST:db-restore] El viaje de ida y vuelta, con volcado de verdad\e[39m");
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

    $db = (new BaseModel())->getDatabase();
    if ($db === null) {
        echoTerminal("   \e[31mSin conexión: la suite no puede correr.\e[39m");
        return ['success' => false, 'message' => 'sin conexión'];
    }

    //─── Dónde busca el volcado: por reflexión, sin restaurar nada ────────────────────────
    $resolver = new \ReflectionMethod(DbRestoreTask::class, 'resolveDumpPath');
    $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $atRoot = $resolver->invoke(null, 'databases/piecesphp_structure.sql');
    $check($atRoot === $root . '/databases/piecesphp_structure.sql', 'una ruta pensada desde la raíz se encuentra en la raíz', var_export($atRoot, true));
    $relative = $resolver->invoke(null, '../databases/piecesphp_structure.sql');
    $check(is_string($relative) && is_file($relative), 'una ruta relativa a src/ se encuentra', var_export($relative, true));
    $check($resolver->invoke(null, 'zz-no-existe.sql') === null, 'una que no está en ninguna da null');

    $tmpDatabase = 'pcs_zz_restore_trip';
    $original = (string) $db->getDatabaseName();
    $trace = basepath('../' . DbRestoreTask::TRACE_RELATIVE_PATH);
    $traceBefore = is_file($trace) ? (string) file_get_contents($trace) : null;
    $cli = escapeshellcmd(basepath('../bin/cli'));
    $dump = null;
    $gz = null;
    $ownGz = false;

    try {

        //─── IDA: el volcado lo produce db-backup, NO esta prueba ────────────────────────
        $dumpsBefore = glob(basepath('dumps/*.sql.gz')) ?: [];
        exec("{$cli} db-backup 2>&1", $backupOutput, $backupCode);
        $check($backupCode === 0, 'db-backup produce un volcado', implode(' | ', array_slice($backupOutput, -1)));

        //El volcado es el que db-backup dice haber generado y el único nuevo en dumps/: el más reciente por fecha podría
        //ser un respaldo ajeno terminado a la vez (tarea programada, panel), y al final se borra (H805).
        $generatedName = preg_match('/Archivo generado:\s*(\S+\.sql\.gz)/u', implode("\n", $backupOutput), $generated) === 1 ? $generated[1] : '';
        $newDumps = array_values(array_diff(glob(basepath('dumps/*.sql.gz')) ?: [], $dumpsBefore));
        $ownGz = count($newDumps) === 1 && basename($newDumps[0]) === $generatedName;
        $check($ownGz, 'db-backup deja exactamente un volcado nuevo, el que dice haber generado',
            'nuevos=' . implode(', ', array_map('basename', $newDumps)) . ' generado=' . $generatedName);
        $gz = $ownGz ? $newDumps[0] : null;
        $check(is_string($gz) && is_file($gz), 'y queda en disco donde se espera', (string) $gz);
        $dumpName = is_string($gz) ? basename($gz) : '';
        $check(preg_match('/-[0-9a-f]{16}\.sql\.gz$/', $dumpName) === 1 && \PiecesPHP\Core\Backups\BackupRotation::dateFromName($dumpName) !== null, 'su nombre lleva el sufijo al azar y la rotación lee su fecha', $dumpName);

        if (!is_string($gz)) {
            throw new \RuntimeException('sin volcado con el que seguir');
        }

        $dump = mb_substr($gz, 0, -3);
        $content = (string) file_get_contents('compress.zlib://' . $gz);
        if ($content === '') {
            $rawHandle = gzopen($gz, 'rb');
            $content = '';
            while ($rawHandle !== false && !gzeof($rawHandle)) { $content .= (string) gzread($rawHandle, 262144); }
            if ($rawHandle !== false) { gzclose($rawHandle); }
        }
        file_put_contents($dump, $content);

        //Si el volcado no trae rutinas, esta suite no mide el caso de T94: falla en vez de pasar.
        $hasDelimiter = mb_strpos($content, 'DELIMITER') !== false;
        $check($hasDelimiter, 'el volcado trae un bloque DELIMITER: hay algo dificil que restaurar',
            $hasDelimiter ? '' : 'sin rutinas en la base, esta suite NO estaria midiendo el caso de T94');

        $expectedRoutines = preg_match_all('/CREATE\s+(?:AGGREGATE\s+)?FUNCTION/i', $content);
        $tablesInDump = preg_match_all('/CREATE TABLE/i', $content);
        $check($tablesInDump > 0, 'y trae tablas', "tablas={$tablesInDump} rutinas={$expectedRoutines}");

        //La lista de «qué soporta el partidor» de T96 sale de AQUÍ: no la dupliques en prosa.
        $split = function (string $sql): int {
            //Nada de setAccessible(): no hace nada desde 8.1 y en 8.5 esta deprecado.
            $method = new \ReflectionMethod(DbRestoreTask::class, 'statementsOf');
            return count((array) $method->invoke(null, $sql));
        };
        $cases = [
            ['dos sentencias corrientes', "SELECT 1;\nSELECT 2;\n", 2],
            ['`;` dentro de una cadena', "INSERT INTO `t` VALUES ('uno; dos');\n", 1],
            ['`;` en una cadena de varias líneas', "INSERT INTO `t` VALUES ('uno; dos;\ntres');\n", 1],
            ['`;` dentro de un identificador', "SELECT `a;b` FROM `t`;\n", 1],
            ['comilla escapada con barra', "INSERT INTO `t` VALUES ('a\\';b');\n", 1],
            ['comentario `--` con `;` dentro', "-- ojo; aqui\nSELECT 1;\n", 1],
            ['comentario `#` con `;` dentro', "# ojo; aqui\nSELECT 1;\n", 1],
            ['comentario de bloque', "/* uno;\ndos */\nSELECT 1;\n", 1],
            ['comentario ejecutable `/*!…*/`', "/*!40101 SET NAMES utf8mb4 */;\n", 1],
            ['DELIMITER con cuerpo de rutina', "DELIMITER ;;\nCREATE FUNCTION f() RETURNS int\nBEGIN\n DECLARE x int;\n SET x = 1;\n RETURN x;\nEND;;\nDELIMITER ;\n", 1],
            ['última sentencia sin `;` final', "SELECT 1;\nSELECT 2", 2],
            ['LOCK/UNLOCK de mysqldump', "LOCK TABLES `t` WRITE;\nUNLOCK TABLES;\n", 2],
        ];
        $wrongSplits = [];
        foreach ($cases as [$dumpName, $sql, $expectedTables]) {
            $obtained = $split($sql);
            if ($obtained !== $expectedTables) {
                $wrongSplits[] = "{$dumpName}: {$obtained} en vez de {$expectedTables}";
            }
        }
        $check($wrongSplits === [], 'el partidor entiende las ' . count($cases) . ' construcciones declaradas',
            implode(' | ', $wrongSplits));

        //─── Y lo que se decide NO aplicar, que tampoco puede callarse ──────────────────
        $whyIgnored = function (string $sql): ?string {
            $method = new \ReflectionMethod(DbRestoreTask::class, 'whyIgnored');
            $value = $method->invoke(null, $sql);
            return is_string($value) ? $value : null;
        };
        $ignorable = [
            'USE `otra`;'              => true,
            'CREATE DATABASE `otra`;'  => true,
            'DROP DATABASE `otra`;'    => true,
            'SELECT 1;'                => false,
            "INSERT INTO `use_log` VALUES (1);" => false,
        ];
        $wrongIgnored = [];
        foreach ($ignorable as $sql => $shouldIgnore) {
            $reason = $whyIgnored($sql);
            if (($reason !== null) !== $shouldIgnore) {
                $wrongIgnored[] = $sql . ' -> ' . var_export($reason, true);
            }
        }
        $check($wrongIgnored === [], 'las que cambian de base se ignoran, y solo esas',
            implode(' | ', $wrongIgnored));

        //─── VUELTA: se restaura ese volcado en una base de usar y tirar ─────────────────
        $db->exec("DROP DATABASE IF EXISTS `{$tmpDatabase}`");
        $db->exec("CREATE DATABASE `{$tmpDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");

        //─── SIN confirmación NO hace nada ──────────────────────────────────────────────
        exec("{$cli} db-restore file=" . escapeshellarg($dump) . " database={$tmpDatabase} 2>&1", $outputWithout, $codeWithout);
        $tablesWithout = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $db->quote($tmpDatabase))->fetchColumn();
        $described = 'archivo: ' . realpath($dump) . ' · ' . number_format((int) filesize($dump), 0, ',', '.') . ' bytes · ' . date('Y-m-d H:i:s', (int) filemtime($dump));
        $check(str_contains(implode("\n", $outputWithout), $described), 'y antes dice qué archivo restauraría: su ruta real, su tamaño y su fecha', implode(' | ', $outputWithout));
        $check($codeWithout !== 0 && $tablesWithout === 0, 'SIN confirm=yes no toca nada y sale con error',
            'código=' . $codeWithout . ' tablas=' . $tablesWithout);

        exec("{$cli} db-restore file=" . escapeshellarg($dump) . " database={$tmpDatabase} confirm=yes 2>&1", $output, $code);
        $check($code === 0, 'la restauración del volcado REAL termina sin una sola sentencia fallida',
            implode(' | ', array_slice($output, -3)));

        //─── Y llegó TODO, no solo las tablas. Esta es la que habría cazado T94 ──────────
        $routines = (int) $db->query("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = " . $db->quote($tmpDatabase))->fetchColumn();
        $check($routines === $expectedRoutines, 'las rutinas almacenadas llegaron',
            "en la base={$routines}, en el volcado={$expectedRoutines}");

        $tables = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $db->quote($tmpDatabase) . " AND TABLE_TYPE = 'BASE TABLE'")->fetchColumn();
        $views = (int) $db->query("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = " . $db->quote($tmpDatabase))->fetchColumn();
        //El origen menos lo que db-backup declara excluir. La lista se LEE de la tarea, no se copia.
        $excluded = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $db->quote($original)
            . " AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME IN (" . implode(',', array_map([$db, 'quote'], DbBackupTask::EXCLUDED_TABLES)) . ")")->fetchColumn();
        $sourceTables = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $db->quote($original) . " AND TABLE_TYPE = 'BASE TABLE'")->fetchColumn();
        $sourceViews = (int) $db->query("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = " . $db->quote($original))->fetchColumn();
        $expectedTables = $sourceTables - (int) $excluded;
        $check($tables === $expectedTables && $views === $sourceViews, 'tablas y vistas coinciden con el origen menos lo excluido',
            "copia={$tables}t/{$views}v origen={$sourceTables}t/{$sourceViews}v excluidas={$excluded}");

        //─── El viaje con un valor: pisar y comprobar que vuelve ────────────────────────
        $db->exec("DROP TABLE IF EXISTS `{$tmpDatabase}`.`zz_marca`");
        $db->exec("CREATE TABLE `{$tmpDatabase}`.`zz_marca` (`id` int NOT NULL, `v` varchar(40) NOT NULL) ENGINE=InnoDB");
        $db->exec("INSERT INTO `{$tmpDatabase}`.`zz_marca` (`id`, `v`) VALUES (1, 'PISADO')");
        exec("{$cli} db-restore file=" . escapeshellarg($dump) . " database={$tmpDatabase} confirm=yes 2>&1", $output2, $code2);
        $survives = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $db->quote($tmpDatabase) . " AND TABLE_NAME = 'zz_marca'")->fetchColumn();
        $check($code2 === 0 && $survives === 1,
            'restaurar dos veces seguidas no falla, y lo ajeno al volcado sigue ahí',
            "código={$code2} zz_marca={$survives}");

        //─── EL RASTRO, que es lo que la LEY 12 necesita ────────────────────────────────
        $check(is_file($trace), 'deja rastro de la restauración');
        $traceData = is_file($trace) ? json_decode((string) file_get_contents($trace), true) : null;
        $check(is_array($traceData) && ($traceData['file'] ?? '') === $dump && ($traceData['database'] ?? '') === $tmpDatabase,
            'y el rastro dice QUÉ archivo y QUÉ base', (string) json_encode($traceData));
        $check(is_array($traceData) && (int) ($traceData['timestamp'] ?? 0) > time() - 600, 'con una marca de tiempo reciente');
        $check(is_array($traceData) && (int) ($traceData['statementsFailed'] ?? -1) === 0,
            'y el rastro dice que no falló ninguna sentencia',
            'fallidas=' . (is_array($traceData) ? var_export($traceData['statementsFailed'] ?? null, true) : 'sin rastro'));

        //─── El .sql.gz tal cual lo deja db-backup, sin descomprimir a mano (H801) ──────
        $db->exec("DROP DATABASE IF EXISTS `{$tmpDatabase}`");
        $db->exec("CREATE DATABASE `{$tmpDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
        //RETORNO-IGNORADO: la salida llega por $gzOutput y el código por $gzCode.
        exec("{$cli} db-restore file=" . escapeshellarg($gz) . " database={$tmpDatabase} confirm=yes 2>&1", $gzOutput, $gzCode);
        $gzTables = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $db->quote($tmpDatabase) . " AND TABLE_TYPE = 'BASE TABLE'")->fetchColumn();
        $gzRoutines = (int) $db->query("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = " . $db->quote($tmpDatabase))->fetchColumn();
        $gzViews = (int) $db->query("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = " . $db->quote($tmpDatabase))->fetchColumn();
        $check($gzCode === 0 && $gzTables === $expectedTables && $gzRoutines === $expectedRoutines && $gzViews === $sourceViews,
            'el .sql.gz de db-backup se restaura sin descomprimirlo antes, y llega todo',
            "código={$gzCode} tablas={$gzTables}/{$expectedTables} rutinas={$gzRoutines}/{$expectedRoutines} vistas={$gzViews}/{$sourceViews} | " . implode(' | ', array_slice($gzOutput, -2)));

        //─── Lo que no es SQL no puede acabar en un resumen mudo de fallos ───────────────
        $notSql = tempnam(sys_get_temp_dir(), 'zz-restore-');
        $brokenGz = tempnam(sys_get_temp_dir(), 'zz-restore-');
        $truncatedGz = tempnam(sys_get_temp_dir(), 'zz-restore-');
        $unreadable = tempnam(sys_get_temp_dir(), 'zz-restore-');
        try {
            //RETORNO-IGNORADO: si no se escribe, la restauración no da el aviso y el caso cae.
            file_put_contents($notSql, "zz esto no es sql;\nzz tampoco esto;\n");
            //RETORNO-IGNORADO: la salida llega por $notSqlOutput y el código por $notSqlCode.
            exec("{$cli} db-restore file=" . escapeshellarg($notSql) . " database={$tmpDatabase} confirm=yes 2>&1", $notSqlOutput, $notSqlCode);
            $warns = mb_strpos(implode("\n", $notSqlOutput), 'no parece SQL válido') !== false;
            $check($notSqlCode !== 0 && $warns, 'con cero aplicadas y todas fallidas, un ERROR dice que el volcado no parece SQL',
                "código={$notSqlCode} | " . implode(' | ', array_slice($notSqlOutput, -3)));

            //Cabecera gzip y basura detrás: sale antes de aplicar nada, y por eso el rastro no se reescribe.
            //RETORNO-IGNORADO: si no se escribe, la restauración no da el ERROR y el caso cae.
            file_put_contents($brokenGz, "\x1f\x8bzz basura sin comprimir");
            $traceHashBefore = is_file($trace) ? sha1_file($trace) : null;
            //RETORNO-IGNORADO: la salida llega por $brokenOutput y el código por $brokenCode.
            exec("{$cli} db-restore file=" . escapeshellarg($brokenGz) . " database={$tmpDatabase} confirm=yes 2>&1", $brokenOutput, $brokenCode);
            $traceHashAfter = is_file($trace) ? sha1_file($trace) : null;
            $saysBroken = mb_strpos(implode("\n", $brokenOutput), 'no se pudo descomprimir') !== false;
            $check($brokenCode === 1 && $saysBroken && $traceHashBefore === $traceHashAfter, 'un gzip que no se descomprime sale con ERROR sin aplicar nada (el rastro no cambia)',
                "código={$brokenCode} rastro " . ($traceHashBefore === $traceHashAfter ? 'intacto' : 'reescrito') . ' | ' . implode(' | ', array_slice($brokenOutput, -2)));

            //El volcado real cortado a la mitad: gzread() no falla, así que sin mirar su cola se aplicaría lo anterior al corte.
            $gzBytes = (string) file_get_contents($gz);
            //RETORNO-IGNORADO: si no se escribe, la restauración no da el ERROR y el caso cae.
            file_put_contents($truncatedGz, substr($gzBytes, 0, intdiv(strlen($gzBytes), 2)));
            $traceHashBefore = is_file($trace) ? sha1_file($trace) : null;
            //RETORNO-IGNORADO: la salida llega por $truncatedOutput y el código por $truncatedCode.
            exec("{$cli} db-restore file=" . escapeshellarg($truncatedGz) . " database={$tmpDatabase} confirm=yes 2>&1", $truncatedOutput, $truncatedCode);
            $traceHashAfter = is_file($trace) ? sha1_file($trace) : null;
            $truncatedSays = mb_strpos(implode("\n", $truncatedOutput), 'TRUNCADO') !== false;
            $check($truncatedCode === 1 && $truncatedSays && $traceHashBefore === $traceHashAfter, 'un .sql.gz truncado no aplica NADA: lo detecta antes de la primera sentencia',
                "código={$truncatedCode} rastro " . ($traceHashBefore === $traceHashAfter ? 'intacto' : 'reescrito') . ' | ' . implode(' | ', array_slice($truncatedOutput, -2)));

            //Un archivo que existe y no se puede leer no es «un archivo sin sentencias».
            //RETORNO-IGNORADO: si no se escribe o no cambia de permisos, el caso cae por el texto.
            file_put_contents($unreadable, "SELECT 1;\n");
            //RETORNO-IGNORADO: si el permiso no cambia, el archivo se lee y el caso cae por el texto.
            chmod($unreadable, 0000);
            clearstatcache();
            if (is_readable($unreadable)) {
                //Como root (o en un sistema de archivos que ignora los permisos) 0000 no impide leer: no hay caso que medir.
                echoTerminal("   \e[33m[OMITIDO]\e[39m un archivo que no se puede leer: con permisos 0000 este proceso aún lo lee (¿root?)");
            } else {
                //RETORNO-IGNORADO: la salida llega por $unreadableOutput y el código por $unreadableCode.
                exec("{$cli} db-restore file=" . escapeshellarg($unreadable) . " database={$tmpDatabase} confirm=yes 2>&1", $unreadableOutput, $unreadableCode);
                $unreadableSays = mb_strpos(implode("\n", $unreadableOutput), 'no se puede leer') !== false;
                $check($unreadableCode === 1 && $unreadableSays, 'un archivo que no se puede leer lo dice así, no «sin sentencias»',
                    "código={$unreadableCode} | " . implode(' | ', array_slice($unreadableOutput, -2)));
            }
        } finally {
            //RETORNO-IGNORADO: un temporal del sistema que no se borre no altera ningún caso.
            if (is_string($truncatedGz)) { @unlink($truncatedGz); }
            //RETORNO-IGNORADO: un temporal del sistema que no se borre no altera ningún caso; antes se le devuelve el permiso.
            if (is_string($unreadable)) { @chmod($unreadable, 0600); @unlink($unreadable); }
            //RETORNO-IGNORADO: un temporal del sistema que no se borre no altera ningún caso.
            if (is_string($notSql)) { @unlink($notSql); }
            //RETORNO-IGNORADO: un temporal del sistema que no se borre no altera ningún caso.
            if (is_string($brokenGz)) { @unlink($brokenGz); }
        }

    } catch (\Throwable $exception) {
        $check(false, 'la suite corre sin excepciones', $exception->getMessage());
    } finally {
        try { $db->exec("DROP DATABASE IF EXISTS `{$tmpDatabase}`"); $db->exec("USE `{$original}`"); } catch (\Throwable $e) { }
        if (is_string($dump)) { @unlink($dump); }
        //El .gz se borra solo si lo creó esta corrida: si no, cada corrida deja un respaldo en dumps/ (H805).
        //RETORNO-IGNORADO: si no se borra, queda un respaldo de más; no altera ningún caso.
        if ($ownGz && is_string($gz)) { @unlink($gz); }
        //El rastro se deja como estaba: esta suite no debe hacer creer al recorredor que la base es nueva.
        if ($traceBefore !== null) { file_put_contents($trace, $traceBefore); } else { @unlink($trace); }
    }

    $total = $passed + $failed;
    echoTerminal('');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('db-restore: respaldar con db-backup, restaurar ESE volcado y comprobar que llegó todo.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
