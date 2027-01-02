<?php

//«Archivos privados desde la web»: el JavaScript corre con node contra un servidor de juguete en 127.0.0.1. Por HTTP, dos
//usuarios zz-agente-salud-* y la opción private_files_probe, que se repone en el finally: db-backup antes.
//@areas src/app/classes/PiecesPHP/SystemStatus/
//@requires-module Organizations\OrganizationsRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes

use EventsLog\LogsRoutes;
use EventsLog\Mappers\LogsMapper;
use PiecesPHP\Core\Backups\BackupRotation;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\SystemStatus\Controllers\SystemStatusController;
use PiecesPHP\SystemStatus\PrivateFilesProbe;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\SystemStatus\SystemHealth;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use Terminal\Tasks\RepairEscapedTextTask;
use Terminal\TestRun;

CliActions::make('unit-tests:core/server-exposure', function ($args) {

    echoTerminal("\e[33m[TEST:ServerExposure] La Salud comprueba si el servidor web entrega lo privado\e[39m");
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
    $encode = fn (mixed $value): string => (string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    $sandbox = sys_get_temp_dir() . '/zz-server-exposure-' . bin2hex(random_bytes(4));
    $created = [];
    $hadResult = SettingsModel::optionExists(PrivateFilesProbe::RESULT_CONFIG);
    $previousResult = SettingsModel::readFromDatabase(PrivateFilesProbe::RESULT_CONFIG);
    $isResultTouched = false;

    //Un usuario de la prueba y lo que cuelga de él: su perfil, su aprobación y sus líneas del registro de acciones.
    $removeUser = function (int $id) use ($check): void {
        $profiles = UserProfileMapper::model();
        $profiles->resetAll();
        //RETORNO-IGNORADO: lo comprueba z3 contando los usuarios que quedan.
        $profiles->delete(['belongsTo' => $id])->execute();
        //SystemApprovalManager::init() anota cada usuario nuevo al servir: esa fila no cae con él.
        $approvals = SystemApprovalsMapper::model();
        $approvals->resetAll();
        //RETORNO-IGNORADO: lo comprueba z3 contando los usuarios que quedan.
        $approvals->delete(new WhereSegment([
            new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, UsersModel::TABLE),
            new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
        ]))->execute();
        //Exportar el informe deja una línea suya (el mapper no borra a propósito, como en UnitTest-SystemHealth).
        LogsMapper::model()->getDatabase()?->prepare('DELETE FROM `' . LogsMapper::TABLE . '` WHERE `createdBy` = ?')->execute([$id]);
        $users = UsersModel::model();
        $users->resetAll();
        //RETORNO-IGNORADO: lo comprueba z3 contando los usuarios que quedan.
        $users->delete(new WhereSegment([WhereItem::isEqual('id', $id)]))->execute();
        $users = UsersModel::model();
        $users->resetAll();
        $users->select(['id'])->where(new WhereSegment([WhereItem::isEqual('id', $id)]))->execute();
        $check((array) $users->result() === [], "z3 el usuario {$id} de la prueba, borrado");
    };
    //Los de una corrida que se cortó.
    $stale = UsersModel::model()->getDatabase()?->query("SELECT `id` FROM `" . UsersModel::TABLE . "` WHERE `username` LIKE 'zz-agente-salud-%'")->fetchAll(\PDO::FETCH_COLUMN) ?: [];
    foreach ($stale as $id) {
        $removeUser((int) $id);
    }

    try {
        echoTerminal('[a] Lo que crea y lo que borra');
        $check(mkdir("{$sandbox}/app/cache", 0770, true) && mkdir("{$sandbox}/dumps", 0770) && mkdir("{$sandbox}/tmp", 0770), 'a0 PRE: una instalación de juguete');
        $files = new PrivateFilesProbe($sandbox);
        $at = fn (string $folder, string $id = ''): string => "{$sandbox}/" . PrivateFilesProbe::FOLDERS[$folder]['parent'] . '/' . PrivateFilesProbe::DIRECTORY_NAME . ($id !== '' ? "/{$id}" : '');
        $listing = fn (string $directory): array => array_values(array_diff(is_dir($directory) ? (scandir($directory) ?: []) : [], ['.', '..']));
        $first = $files->open();
        $firstID = $first['id'] ?? '';
        $found = [];
        $contents = [];
        foreach (PrivateFilesProbe::FOLDERS as $folder => $definition) {
            foreach ($listing($at($folder, $firstID)) as $name) {
                $found[$folder][] = substr($name, 6);
                $contents["{$folder}/{$name}"] = (string) file_get_contents($at($folder, $firstID) . "/{$name}");
            }
        }
        $layout = array_map(fn (array $definition): array => $definition['extensions'], PrivateFilesProbe::FOLDERS);
        $sorted = function (array $byFolder): array {
            return array_map(function (array $list): array {
                sort($list);
                return $list;
            }, $byFolder);
        };
        $check($first !== null && $sorted($found) === $sorted($layout) && array_diff(['sql', 'gz'], $layout['dumps']) === [], 'a1 en cada carpeta, sus extensiones y nada más', $encode($found));
        $check(array_filter(array_keys($contents), fn (string $name): bool => preg_match('/php|phtml|phar|htaccess|cgi|shtml/i', $name) === 1) === [], 'a2 ninguno que el servidor pueda ejecutar, ni un .htaccess');
        $text = $first['text'] ?? 'zz';
        $check(array_filter($contents, fn (string $content): bool => !str_contains($content, $text)) === [] && ($contents['app/probe.json'] ?? '') === $text, 'a3 cada uno trae el texto al azar, y solo eso');
        $check(gzdecode($contents['dumps/probe.gz'] ?? '') === $text && !str_contains($encode($first['files'] ?? []), $text), 'a4 el .gz se abre y también lo trae sin abrir; el texto no va en la dirección');
        $check($files->isOpen($firstID), 'a5 CANARIO: la recién abierta está abierta');
        $bad = [null, '', [], "../{$firstID}", "{$firstID}/", "{$firstID}\n", strtoupper($firstID) . 'Z', '7' . str_repeat('0', 31), '..', '3' . substr($firstID, 1)];
        $check(array_filter($bad, fn (mixed $id): bool => $files->isOpen($id)) === [], 'a6 ni otra, ni una ruta con ../, ni algo que no es texto, ni la misma diciendo que abrió menos carpetas');

        //Se cerró la pestaña: la siguiente limpia lo que quedó, y solo lo suyo.
        $foreign = $at('app') . '/ajena';
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        mkdir($foreign);
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        file_put_contents("{$foreign}/probe.txt", 'zz');
        $second = $files->open();
        $secondID = $second['id'] ?? '';
        clearstatcache();
        $check($second !== null && $secondID !== $firstID && array_filter(array_keys($layout), fn (string $folder): bool => file_exists($at($folder, $firstID))) === [] && !$files->isOpen($firstID), 'a7 abrir otra borra la abandonada de las tres carpetas');
        $check(is_file("{$foreign}/probe.txt"), 'a8 lo que no se reconoce por su nombre no se toca');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        touch($at('tmp', $secondID), time() - PrivateFilesProbe::LIFETIME - 5);
        $check(!$files->isOpen($secondID), 'a9 una caducada no se puede cerrar con un resultado');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        touch($at('tmp', $secondID));
        $check($files->isOpen($secondID), 'a9b CANARIO: con su fecha, sí');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        unlink($at('dumps', $secondID) . '/probe.gz');
        $check(!$files->isOpen($secondID), 'a9c DISCRIMINANTE: si falta uno de sus archivos, tampoco: daría un «protegido» falso');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        file_put_contents($at('app', $secondID) . '/ajeno.dat', 'zz');
        $check(!$files->close($secondID) && is_file($at('app', $secondID) . '/ajeno.dat') && !is_file($at('app', $secondID) . '/probe.json') && !file_exists($at('dumps')), 'a10 con un archivo ajeno dentro, borra los suyos, deja el otro y lo dice');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        unlink($at('app', $secondID) . '/ajeno.dat');
        $check($files->close($secondID), 'a11 sin él, la carpeta desaparece');
        $check(!$files->close('../server-probe/ajena') && is_file("{$foreign}/probe.txt"), 'a12 cerrar con ../ no borra nada');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        mkdir("{$sandbox}/fuera");
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        file_put_contents("{$sandbox}/fuera/probe.json", 'zz');
        $linkID = '1' . str_repeat('a', 31);
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        symlink("{$sandbox}/fuera", $at('app') . "/{$linkID}");
        $files->clean();
        $check(is_link($at('app') . "/{$linkID}") && is_file("{$sandbox}/fuera/probe.json") && !$files->isOpen($linkID), 'a13 un enlace con nombre de comprobación no se sigue');
        shell_exec('rm -rf -- ' . escapeshellarg($at('app')));

        //El enlace, en la instalación de verdad: basepath() los resuelve, y mirando su resultado nunca se vería.
        $real = basepath(PrivateFilesProbe::FOLDERS['app']['parent']) . '/' . PrivateFilesProbe::DIRECTORY_NAME;
        if (file_exists($real) || is_link($real)) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m a14: hay una comprobación abierta en esta instalación.");
        } else {
            $linked = symlink("{$sandbox}/fuera", $real);
            try {
                $opened = (new PrivateFilesProbe())->open();
                $check($linked && ($opened === null || !isset($opened['files']['app'])) && $listing("{$sandbox}/fuera") === ['probe.json'] && ($opened === null || (new PrivateFilesProbe())->skipped($opened['id'])['app'] === PrivateFilesProbe::SKIPPED_UNWRITABLE), 'a14 DISCRIMINANTE: si la carpeta de prueba de la instalación es un enlace, no se escribe al otro lado', $encode($opened));
                if ($opened !== null) {
                    $check((new PrivateFilesProbe())->close($opened['id']), 'a14b y lo que abrió en las demás se borra');
                }
            } finally {
                if ($linked) {
                    //RETORNO-IGNORADO: lo comprueba a14c.
                    unlink($real);
                }
            }
            clearstatcache();
            $check(@readlink($real) === false, 'a14c el enlace de la prueba, quitado');
        }

        //Una carpeta que no existe o en la que no se puede escribir.
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        rmdir("{$sandbox}/dumps");
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        chmod("{$sandbox}/tmp", 0550);
        $some = $files->open();
        $check($some !== null && array_keys($some['files']) === ['app'] && $files->skipped($some['id']) === ['dumps' => PrivateFilesProbe::SKIPPED_MISSING, 'tmp' => PrivateFilesProbe::SKIPPED_UNWRITABLE] && !file_exists("{$sandbox}/dumps"), 'a15 la que falta y la que no deja escribir se saltan, cada una con su motivo, y ninguna se crea', $encode($some['files'] ?? null));
        $check($some !== null && $files->isOpen($some['id']) && $files->close($some['id']) && !file_exists($at('app')), 'a16 y con lo que abrió se puede terminar; sin nada más, tampoco queda la carpeta común');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        chmod("{$sandbox}/app/cache", 0550);
        $check($files->open() === null, 'a17 si en ninguna se puede, null');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        chmod("{$sandbox}/app/cache", 0770);
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        chmod("{$sandbox}/tmp", 0770);
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        mkdir("{$sandbox}/dumps", 0770);

        echoTerminal(' ');
        echoTerminal('[a bis] Nunca cuenta como respaldo');
        $dumps = "{$sandbox}/dumps";
        $backup = '01-02-2026_03-04-05-AM-' . str_repeat('a', 16) . '.sql.gz';
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        file_put_contents("{$dumps}/{$backup}", 'zz');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        touch("{$dumps}/{$backup}", time() - 86400);
        $whileOpen = $files->open();
        $openID = $whileOpen['id'] ?? '';
        $check(is_file($at('dumps', $openID) . '/probe.sql') && is_file($at('dumps', $openID) . '/probe.gz'), 'r0 PRE: los de prueba están en dumps/');
        $check(!RepairEscapedTextTask::hasRecentDump($dumps, time()), 'r1 DISCRIMINANTE: las órdenes que exigen una copia reciente no la dan por hecha');
        //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
        file_put_contents("{$dumps}/manual.sql", 'zz');
        $check(RepairEscapedTextTask::hasRecentDump($dumps, time()), 'r1b CANARIO: con una copia de verdad, sí');
        $check(BackupRotation::namesIn($dumps) === [$backup, 'manual.sql'] && BackupRotation::latestDate($dumps)?->format('d-m-Y') === '01-02-2026' && BackupRotation::legacyNamesIn($dumps) === [], 'r2 ni en la lista, ni en «Último respaldo», ni entre los de nombre antiguo', $encode(BackupRotation::namesIn($dumps)));
        $policy = ['rotate' => true, 'keep_recent' => 1, 'keep_daily' => 0, 'keep_weekly' => 0, 'keep_monthly' => 0];
        $rotation = BackupRotation::apply($dumps, $policy);
        $check($rotation['kept'] === 1 && $rotation['deleted'] === [] && $rotation['failed'] === [] && $files->isOpen($openID), 'r3 la rotación ni los cuenta ni los borra', $encode($rotation));
        $check($files->close($openID) && is_file("{$dumps}/{$backup}") && is_file("{$dumps}/manual.sql"), 'r4 y terminar la comprobación no toca ningún respaldo');

        echoTerminal(' ');
        echoTerminal('[b] Lo que se cree del navegador');
        $folders = array_keys($layout);
        $good = array_map(fn (array $extensions): array => array_fill_keys($extensions, PrivateFilesProbe::PROTECTED), $layout);
        $with = fn (string $folder, string $extension, string $verdict): array => array_replace_recursive($good, [$folder => [$extension => $verdict]]);
        $check(PrivateFilesProbe::parseVerdicts($encode($good), $folders) === $good, 'b1 CANARIO: el reparto entero con valores conocidos vale');
        $missing = $good;
        unset($missing['dumps']['gz']);
        $withoutFolder = $good;
        unset($withoutFolder['dumps']);
        $moved = $missing;
        $moved['tmp']['gz'] = PrivateFilesProbe::PROTECTED;
        $invalid = [
            'sin una extensión' => $missing,
            'sin una carpeta' => $withoutFolder,
            'con una extensión en otra carpeta' => $moved,
            'con una de más' => array_replace_recursive($good, ['dumps' => ['php' => 'served']]),
            'con una carpeta de más' => $good + ['statics' => ['zip' => 'served']],
            'con otra carpeta en su lugar' => $withoutFolder + ['../dumps' => $good['dumps']],
            'con otro valor' => $with('app', 'zip', 'ok'),
            'con el que pone el servidor' => $with('app', 'zip', PrivateFilesProbe::PENDING),
            'con un booleano' => ['app' => ['zip' => true] + $good['app']] + $good,
            'con texto por carpeta' => ['app' => 'protected'] + $good,
            'vacía' => [],
        ];
        foreach ($invalid as $name => $value) {
            $check(PrivateFilesProbe::parseVerdicts($encode($value), $folders) === null, "b2 {$name}, no");
        }
        $check(PrivateFilesProbe::parseVerdicts(null, $folders) === null && PrivateFilesProbe::parseVerdicts($good, $folders) === null && PrivateFilesProbe::parseVerdicts('{', $folders) === null && PrivateFilesProbe::parseVerdicts(str_repeat(' ', 3000) . $encode($good), $folders) === null, 'b3 ni ausente, ni una lista del formulario, ni un JSON roto o enorme');
        $check(PrivateFilesProbe::parseVerdicts($encode(['app' => $good['app']]), ['app']) !== null && PrivateFilesProbe::parseVerdicts($encode($good), ['app']) === null, 'b4 y si solo se abrió una carpeta, solo esa');

        echoTerminal(' ');
        echoTerminal('[c] Lo que se guarda y la fila');
        $day = '2026-12-31 10:00:00';
        $later = '2027-01-02 11:30:00';
        $record = fn (array $verdicts, bool $canary = true, ?array $previous = null, string $when = '2026-12-31 10:00:00', array $skipped = []): array => PrivateFilesProbe::record($verdicts, $skipped, $canary, $previous, $when, 'zz');
        $row = fn (mixed $stored, string $installation = 'zz'): array => SystemHealth::privateFilesProbeRow(PrivateFilesProbe::validRecord($stored, $installation));
        $isRow = fn (array $r, string $state, string $starts, string ...$contains): bool => $r['state'] === $state && str_starts_with($r['value'], $starts) && array_filter($contains, fn (string $part): bool => !str_contains($r['value'], $part)) === [];
        $never = $row(null);
        $check($never['state'] === SystemHealth::STATE_INFO && $never['value'] === 'Sin comprobar' && $never['group'] === SystemHealth::GROUP_SECURITY, 'c1 sin resultado: «Sin comprobar», informativa', $encode($never));
        $protected = $record($good);
        $check($row($protected)['state'] === SystemHealth::STATE_OK && $row($protected)['value'] === 'Protegido (comprobado el 31-12-2026 10:00)', 'c2 todo protegido: bien, con la fecha', $encode($row($protected)));
        $red = $record(array_replace_recursive($good, ['app' => ['json' => 'served', 'zip' => 'served'], 'dumps' => ['gz' => 'served']]), true, $protected);
        $check($isRow($row($red), SystemHealth::STATE_MISSING, 'Se descargan: .json, .zip en app/; .gz en dumps/ (comprobado el 31-12-2026 10:00).', '.htaccess', 'proxy'), 'c3 si algo se descarga: en rojo, cuáles, dónde y cómo se arregla', $encode($row($red)));
        $check(!str_contains($row($red)['value'], 'no terminó') && !str_contains($row($red)['value'], 'Sin respuesta'), 'c3b y sin hablar de lo que sí respondió');
        $noCanary = $record($good, false);
        $check($isRow($row($noCanary), SystemHealth::STATE_WARNING, 'No se pudo comprobar (') && !str_contains($row($noCanary)['value'], 'rotegid'), 'c4 DISCRIMINANTE: sin el estático de control, aunque el navegador diga «protegido», «No se pudo comprobar»', $encode($row($noCanary)));
        $lateServed = $record($with('dumps', 'sql', 'served'), false);
        $check($lateServed['exposed'] === ['dumps' => ['sql']] && $lateServed['verdicts']['app']['json'] === PrivateFilesProbe::UNCHECKED, 'c4b lo que se descargó, se descargó, aunque el control fallara después');
        $stillRed = $record($good, false, $red, $later);
        $check($stillRed['exposed'] === $red['exposed'] && $stillRed['exposedAt'] === $day && $isRow($row($stillRed), SystemHealth::STATE_MISSING, 'Se descargan: ', 'comprobado el 31-12-2026 10:00', 'La última comprobación (02-01-2027 11:30) no terminó.'), 'c5 DISCRIMINANTE: una que no se pudo hacer no apaga el rojo', $encode($row($stillRed)));
        $check($record($good, true, $stillRed, $later)['exposed'] === [], 'c6 una con todo protegido, sí');
        $half = $record($with('tmp', 'zip', 'unchecked'), true, $red, $later);
        $check($half['exposed'] === $red['exposed'] && $half['exposedAt'] === $day && $isRow($row($half), SystemHealth::STATE_MISSING, 'Se descargan: ', 'no terminó', 'Sin respuesta clara de: .zip en tmp/.'), 'c7 DISCRIMINANTE: con una sola sin comprobar, el rojo entero se queda, con su fecha, y se dice cuál falta', $encode($row($half)));
        $unwritable = $record(['app' => $good['app']], true, $red, $later, ['dumps' => 'unwritable', 'tmp' => 'missing']);
        $check($unwritable['exposed'] === $red['exposed'] && str_contains($row($unwritable)['value'], 'No se pudo probar en dumps/'), 'c7b lo mismo si en una carpeta no se pudo escribir', $encode($row($unwritable)));
        $check($record(['app' => $good['app']], true, $red, $later, ['dumps' => 'missing', 'tmp' => 'missing'])['exposed'] === [], 'c7c una carpeta que ya no existe no entrega nada: no lo mantiene');
        $less = $record($with('tmp', 'zip', 'served'), true, $red, $later);
        $check($less['exposed'] === ['tmp' => ['zip']] && $less['exposedAt'] === $later, 'c7d si respondieron todas, el rojo dice lo que se descarga ahora', $encode($less));
        $more = $record(array_replace_recursive($good, ['tmp' => ['zip' => 'served', 'json' => 'unchecked']]), true, $red, $later);
        $check($more['exposed'] === $red['exposed'] + ['tmp' => ['zip']] && $isRow($row($more), SystemHealth::STATE_MISSING, 'Se descargan: ', 'Sin respuesta clara de: .json en tmp/.'), 'c7e y si alguna no respondió, se suma a lo que había, diciendo cuál falta', $encode($row($more)));
        $partial = $row($record($with('dumps', 'gz', 'unchecked')));
        $check($partial['value'] === 'No se pudo comprobar del todo (31-12-2026 10:00). Sin respuesta clara de: .gz en dumps/.' && $partial['state'] === SystemHealth::STATE_WARNING, 'c8 sin nada descargado y una sin comprobar: «No se pudo comprobar del todo», y cuál', $encode($partial));
        $absent = $row($record(['app' => $good['app'], 'tmp' => $good['tmp']], true, null, $day, ['dumps' => 'missing']));
        $check($absent['state'] === SystemHealth::STATE_OK && $absent['value'] === 'Protegido (comprobado el 31-12-2026 10:00) · No existe: dumps/', 'c9 una carpeta que no existe se dice', $encode($absent));
        $older = $protected;
        unset($older['verdicts']['app']['eml'], $older['verdicts']['tmp']);
        $check($isRow($row($older), SystemHealth::STATE_WARNING, 'No se pudo comprobar del todo', 'Falta comprobar .eml en app/; .json, .zip en tmp/') && !str_contains($row($older)['value'], 'Sin respuesta'), 'c9b DISCRIMINANTE: lo que añadió otra versión falta comprobarlo; no es que no respondiera', $encode($row($older)));
        $check(PrivateFilesProbe::validRecord(json_decode($encode($red)), 'zz') === PrivateFilesProbe::validRecord($red, 'zz') && PrivateFilesProbe::validRecord($red, 'zz') !== null, 'c10 CANARIO: lo guardado se lee igual, también como objeto');
        $broken = [null, '', 'zz', [], ['at' => 'ayer'] + $red, ['canary' => 'yes'] + $red, ['verdicts' => 'zz'] + $red, ['exposed' => null] + $red, ['skipped' => 1] + $red, ['installation' => 1] + $red];
        $check(array_filter($broken, fn (mixed $stored): bool => PrivateFilesProbe::validRecord($stored, 'zz') !== null) === [], 'c11 borrado o roto, es como no haber comprobado');
        $check(PrivateFilesProbe::validRecord($protected, 'otra') === null, 'c12 el «Protegido» de otra instalación no vale');
        $check($isRow($row($red, 'otra'), SystemHealth::STATE_WARNING, 'El 31-12-2026 10:00 se descargaban: .json, .zip en app/; .gz en dumps/.', 'vuelve a comprobar'), 'c12b DISCRIMINANTE: su rojo sí avisa: hay que volver a comprobar', $encode($row($red, 'otra')));
        $check($record($good, false, PrivateFilesProbe::validRecord($red, 'otra'), $later)['exposed'] === $red['exposed'], 'c12c y una comprobación que no terminó tampoco lo quita');
        $tampered = PrivateFilesProbe::validRecord(['verdicts' => ['app' => ['json' => 'zz'] + $good['app'], 'statics' => ['zip' => 'served']] + $good, 'exposed' => ['app' => ['<b>', 'php'], '<i>' => ['zip']]] + $red, 'zz');
        $check($tampered !== null && $tampered['verdicts']['app']['json'] === PrivateFilesProbe::UNCHECKED && $tampered['exposed'] === [], 'c13 un valor, una extensión o una carpeta que no se conocen no pasan a la pantalla', $encode($tampered));
        $markdown = SystemHealth::markdown([$row($red)], SystemHealth::groupTitles());
        $check(substr_count($markdown, 'Se descargan: .json, .zip en app/') === 2 && str_contains($markdown, SystemHealth::explanations()[SystemHealth::PRIVATE_FILES_PROBE]['measures']), 'c14 en el informe: en «Lo que pide atención», en su grupo y con su explicación');
        $check(substr_count($markdown, '| Expuestos |') === 2 && !str_contains($markdown, '| Falta |') && SystemHealth::stateText(['state' => SystemHealth::STATE_MISSING, 'key' => 'zz']) === 'Falta', 'c14b el rojo dice «Expuestos», no «Falta»; en las demás filas, «Falta»');
        $check(array_filter(SystemHealth::rows(), fn (array $r): bool => $r['key'] === SystemHealth::PRIVATE_FILES_PROBE) !== [], 'c15 la fila está en la Salud de verdad');
        $texts = fn (): array => array_merge(
            array_column(array_map($row, [null, $protected, $red, $noCanary, $stillRed, $half, $unwritable, $partial === [] ? null : $record($with('dumps', 'gz', 'unchecked')), $older, $record(['app' => $good['app']], true, null, $day, ['dumps' => 'missing', 'tmp' => 'missing'])]), 'value'),
            [$row($red, 'otra')['value'], $row(null)['label']],
            array_values(SystemHealth::explanations()[SystemHealth::PRIVATE_FILES_PROBE])
        );
        $spanish = $texts();
        $language = get_config('app_lang');
        set_config('app_lang', 'en');
        try {
            $english = $texts();
        } finally {
            set_config('app_lang', $language);
        }
        $untranslated = array_filter($english, fn (string $line): bool => in_array($line, $spanish, true) || preg_match('/[áéíóúñ«»]| (en|de|el|se|la) /u', $line) === 1);
        $check($untranslated === [] && $english[0] === 'Not checked' && $texts() === $spanish, 'c16 en inglés, la fila y su explicación sin nada en español', $encode(array_values($untranslated)));

        //La huella, con las funciones que dan el nombre del equipo desactivadas, como en algunos alojamientos.
        $probeClass = basepath('app/classes/PiecesPHP/SystemStatus/PrivateFilesProbe.php');
        $fingerprint = fn (string $disabled): string => trim((string) shell_exec('timeout 20 ' . escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M -d disable_functions=' . escapeshellarg($disabled) . ' -r ' . escapeshellarg('require $argv[1]; echo \PiecesPHP\SystemStatus\PrivateFilesProbe::fingerprint($argv[2]);') . ' ' . escapeshellarg($probeClass) . ' ' . escapeshellarg($sandbox) . ' 2>&1'));
        $prints = [$fingerprint(''), $fingerprint('php_uname'), $fingerprint('php_uname,gethostname')];
        $check($prints[0] === PrivateFilesProbe::fingerprint($sandbox) && $prints[1] === $prints[0] && preg_match('/^[0-9a-f]{16}$/D', $prints[2]) === 1 && $prints[2] !== $prints[0], 'c17 DISCRIMINANTE: sin php_uname() vale gethostname(), y sin ninguna, la ruta: nunca cae', $encode($prints));

        echoTerminal(' ');
        echoTerminal('[d] El navegador, contra un servidor que sirve por extensión');
        $canary = PrivateFilesProbe::canaryText();
        $check($canary !== '' && str_contains((string) file_get_contents(basepath(PrivateFilesProbe::CANARY)), $canary), 'd0 PRE: el estático de control existe y da su texto', $canary);
        if (trim((string) shell_exec('command -v node 2>/dev/null')) === '') {
            echoTerminal("   \e[33m[OMITIDA]\e[39m d1 a d12: esta máquina no tiene node.");
        } else {
            $probe = $files->open();
            $check($probe !== null && mkdir("{$sandbox}/" . dirname(PrivateFilesProbe::CANARY), 0770, true) && copy(basepath(PrivateFilesProbe::CANARY), "{$sandbox}/" . PrivateFilesProbe::CANARY), 'd0b PRE: la instalación de juguete, con su estático');
            $script = <<<'JS'
                const fs = require('fs'), http = require('http'), path = require('path'), vm = require('vm')
                const input = JSON.parse(fs.readFileSync(0, 'utf8'))
                let options = []
                const spied = (url, given) => { options.push([given.credentials, given.cache]); return fetch(url, given) }
                const Probe = vm.runInNewContext(input.script + ';PrivateFilesProbe', { fetch: spied, AbortSignal, Object, Promise })
                const main = async () => {
                    const out = {}
                    for (const [name, mode] of Object.entries(input.cases)) {
                        const seen = []
                        let open = 0, most = 0, canaries = 0
                        options = []
                        const server = http.createServer((req, res) => {
                            const file = decodeURIComponent(req.url.slice(1))
                            if (file === 'login') return res.end('<h1>Login</h1>')
                            const extension = path.extname(file).slice(1)
                            most = Math.max(most, ++open)
                            res.on('close', () => open--)
                            seen.push(file)
                            const isCanary = file === input.canary
                            const arrives = isCanary && !mode.noCanary && (!mode.canaryOnce || canaries++ === 0)
                            const how = (mode.answers || {})[extension]
                            if (!isCanary && how === 'hang') return req.socket.destroy()
                            if (!isCanary && how === 'redirect') { res.statusCode = 302; res.setHeader('Location', '/login'); return res.end() }
                            if (!isCanary && how === 'cut') { res.statusCode = 503; res.setHeader('Content-Length', '500'); res.write('cut'); return setTimeout(() => res.destroy(), 20) }
                            if (!isCanary && how === 'page') return res.end('<h1>Login</h1>')
                            if (!isCanary && typeof how === 'number') { res.statusCode = how; return res.end('No: ' + req.url) }
                            const isServed = (mode.serves || []).some((s) => s === extension || file.startsWith(s + '/'))
                            if (!arrives && !isServed) { res.statusCode = isCanary ? (mode.canaryStatus || 404) : 403; return res.end(mode.canaryStatus && isCanary ? fs.readFileSync(path.join(input.root, file)) : 'No: ' + req.url) }
                            if (mode.servedStatus && !isCanary) res.statusCode = mode.servedStatus
                            if (extension === 'gz' && mode.encoding) res.setHeader('Content-Encoding', 'gzip')
                            res.end(fs.readFileSync(path.join(input.root, file)))
                        })
                        await new Promise((ready) => server.listen(0, '127.0.0.1', ready))
                        const base = 'http://127.0.0.1:' + server.address().port + '/'
                        const files = {}
                        for (const [folder, paths] of Object.entries(input.files)) files[folder] = Object.fromEntries(Object.entries(paths).map(([k, v]) => [k, base + v]))
                        out[name] = await Probe.run({ text: input.text, files, canary: { url: base + input.canary, text: mode.canaryText ?? input.canaryText } })
                        Object.assign(out[name], { seen, most, options })
                        server.closeAllConnections()
                        await new Promise((done) => server.close(done))
                    }
                    process.stdout.write(JSON.stringify(out))
                }
                main()
                JS;
            $answers = ['429' => 429, '502' => 502, 'cut' => 'cut', 'redirect' => 'redirect', 'page' => 'page', 'hang' => 'hang'];
            $input = "{$sandbox}/entrada.json";
            $cases = [
                'closed' => ['serves' => []],
                'refusals' => ['answers' => ['json' => 401, 'zip' => 404, 'txt' => 410]],
                'proxy' => ['serves' => ['zip', 'json', 'gz']],
                'dumps' => ['serves' => ['dumps']],
                'encoded' => ['serves' => ['gz'], 'encoding' => true],
                'odd' => ['serves' => ['gz'], 'servedStatus' => 403],
                'noCanary' => ['serves' => ['zip'], 'noCanary' => true],
                'badCanary' => ['noCanary' => true, 'canaryStatus' => 500],
                'noText' => ['serves' => ['zip'], 'canaryText' => ''],
                'lostCanary' => ['serves' => ['gz'], 'canaryOnce' => true],
            ];
            foreach ($answers as $name => $answer) {
                $cases["gz-{$name}"] = ['answers' => ['gz' => $answer]];
            }
            //RETORNO-IGNORADO: si falla, cae la comprobación de debajo, que mira el disco.
            file_put_contents($input, $encode([
                'script' => file_get_contents(basepath('app/classes/PiecesPHP/SystemStatus/Statics/js/private-files-probe.js')),
                'root' => $sandbox,
                'text' => $probe['text'] ?? '',
                'files' => $probe['files'] ?? [],
                'canary' => PrivateFilesProbe::CANARY,
                'canaryText' => $canary,
                'cases' => $cases,
            ]));
            $output = (string) shell_exec('timeout 90 node -e ' . escapeshellarg($script) . ' < ' . escapeshellarg($input) . ' 2>&1');
            $results = json_decode($output, true);
            $check(is_array($results) && count($results) === count($cases), 'd1 CANARIO: node corre private-files-probe.js contra el servidor de juguete', mb_substr($output, 0, 400));
            $results = is_array($results) ? $results : [];
            $verdictsOf = fn (string $case): array => is_array($results[$case]['verdicts'] ?? null) ? $results[$case]['verdicts'] : ['zz' => ['zz' => 'served']];
            $served = fn (string $case): array => PrivateFilesProbe::withVerdict($verdictsOf($case), PrivateFilesProbe::SERVED);
            $parsed = PrivateFilesProbe::parseVerdicts($encode($verdictsOf('closed')), $folders);
            $check($parsed === $good && ($results['closed']['canary'] ?? null) === true, 'd2 si las niega todas, protegidas, y el servidor acepta ese resultado', $encode($verdictsOf('closed')));
            $check($verdictsOf('refusals') === $good, 'd2b y un 401, un 404 o un 410 también lo son', $encode($verdictsOf('refusals')));
            $check($served('proxy') === ['app' => ['json', 'zip'], 'dumps' => ['gz'], 'tmp' => ['json', 'zip']], 'd3 DISCRIMINANTE: si sirve tres por su extensión, se descargan esas y solo esas', $encode($verdictsOf('proxy')));
            $check($served('dumps') === ['dumps' => ['sql', 'gz']], 'd3b si solo dumps/ está abierta, solo las suyas', $encode($served('dumps')));
            $check($served('encoded') === ['dumps' => ['gz']], 'd4 un .gz servido con Content-Encoding también cuenta', $encode($verdictsOf('encoded')));
            $check($served('odd') === ['dumps' => ['gz']], 'd5 si trae el texto, se descarga, sea cual sea su código', $encode($verdictsOf('odd')));
            foreach (['noCanary' => 'si no llega', 'badCanary' => 'si llega con un 500', 'noText' => 'sin su texto'] as $case => $why) {
                $check(($results[$case]['canary'] ?? null) === false && PrivateFilesProbe::withVerdict($verdictsOf($case), PrivateFilesProbe::PROTECTED) === [] && count($results[$case]['seen'] ?? []) === 1, "d6 DISCRIMINANTE: {$why}, el control no vale, no se pide nada más y ninguna figura protegida", $encode($results[$case] ?? null));
            }
            $lost = $results['lostCanary'] ?? [];
            $lostRecord = $record(PrivateFilesProbe::parseVerdicts($encode($verdictsOf('lostCanary')), $folders) ?? $good, ($lost['canary'] ?? null) === true);
            $check(($lost['canary'] ?? null) === false && end($lost['seen']) === PrivateFilesProbe::CANARY && PrivateFilesProbe::withVerdict($lostRecord['verdicts'], PrivateFilesProbe::PROTECTED) === [] && $lostRecord['exposed'] === ['dumps' => ['gz']], 'd7 DISCRIMINANTE: el control se pide otra vez al final; si ya no llega, nada queda protegido', $encode($lostRecord));
            $previousRed = $record($with('app', 'json', 'served'));
            foreach (array_keys($answers) as $name) {
                $verdicts = PrivateFilesProbe::parseVerdicts($encode($verdictsOf("gz-{$name}")), $folders);
                $after = $verdicts !== null ? $record($verdicts, ($results["gz-{$name}"]['canary'] ?? null) === true, $previousRed, $later) : [];
                $check($verdicts === $with('dumps', 'gz', 'unchecked') && ($after['exposed'] ?? null) === ['app' => ['json']] && ($after['exposedAt'] ?? null) === $day, "d8 DISCRIMINANTE: con «{$name}», sin comprobar, y el rojo que había sigue", $encode([$verdictsOf("gz-{$name}"), $after['exposed'] ?? null]));
            }
            $check(array_filter($results, fn (array $r): bool => ($r['most'] ?? 9) !== 1) === [], 'd9 DISCRIMINANTE: de una en una', $encode(array_column($results, 'most')));
            $asked = array_merge(...array_values(array_column($results, 'options')));
            $check(count($asked) > 50 && array_filter($asked, fn (array $o): bool => $o !== ['omit', 'no-store']) === [], 'd10 DISCRIMINANTE: todas, sin credenciales y sin caché', $encode(array_unique($asked, \SORT_REGULAR)));
            //RETORNO-IGNORADO: lo que quede se borra con el temporal de la prueba.
            $files->close($probe['id'] ?? '');
        }
        $panelScript = (string) file_get_contents(basepath('app/classes/PiecesPHP/SystemStatus/Statics/js/system-health.js'));
        $check(preg_match('/catch \(error\) \{\s*throw new Error\(_i18n\(/', $panelScript) === 1 && substr_count($panelScript, '.json()') === 1, 'd11 una respuesta que no es JSON enseña un mensaje propio, traducido');

        echoTerminal(' ');
        echoTerminal('[e] Quién puede');
        foreach (['health-probe-start', 'health-probe-finish'] as $suffix) {
            $name = "system-status-{$suffix}";
            $info = get_route_info($name);
            $allowed = array_values(array_filter(array_keys(UserTypes::labels()), fn (int $type): bool => Roles::hasPermissions($name, $type)));
            $check(is_array($info) && ($info['require_login'] ?? null) === true && $allowed === [UsersModel::TYPE_USER_ROOT] && (array) ($info['method'] ?? []) === ['POST'], "e1 {$name}: por POST, con sesión y solo root", $encode([$allowed, $info['method'] ?? null]));
        }
        $check(SystemStatusController::probeToken() === '' && !SystemStatusController::isProbeToken('') && !SystemStatusController::isProbeToken(null), 'e2 sin usuario no hay testigo, y uno vacío no vale');

        $webBase = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
        $matrixFile = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/files/dev/permissions-matrix.json';
        if ($webBase === '' && is_file($matrixFile)) {
            $matrix = json_decode((string) file_get_contents($matrixFile), true);
            $webBase = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
        }
        $webBase = rtrim($webBase, '/');
        echoTerminal(' ');
        echoTerminal('[f] Por HTTP');
        if ($webBase === '') {
            echoTerminal("   \e[33m[OMITIDA]\e[39m sin base HTTP (PCSPHP_WALK_BASE).");
        } else {
            $ask = function (string $url, string $method = 'GET', ?string $jwt = null, array $body = []): array {
                $headers = ['X-Requested-With: XMLHttpRequest'];
                if ($jwt !== null) {
                    $headers[] = SessionToken::headerName() . ": {$jwt}";
                }
                $handle = TestRun::curlInit();
                TestRun::curlSetoptArray($handle, [
                    CURLOPT_URL => $url,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_TIMEOUT => 30,
                    CURLOPT_HTTPHEADER => $headers,
                ] + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($body)] : []));
                $text = curl_exec($handle);
                $text = is_string($text) ? $text : '';
                $json = json_decode($text, true);
                return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $text, 'json' => is_array($json) ? $json : []];
            };
            $prefix = 'zz-agente-salud-' . bin2hex(random_bytes(3));
            $createUser = function (string $suffix, int $type) use ($prefix, &$created): string {
                $user = new UsersModel();
                $user->username = "{$prefix}-{$suffix}";
                $user->email = "{$prefix}-{$suffix}@example.com";
                $user->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
                $user->firstname = 'Zz';
                $user->secondname = '';
                $user->firstLastname = 'Agente';
                $user->secondLastname = '';
                $user->type = $type;
                $user->status = UsersModel::STATUS_USER_ACTIVE;
                $user->failedAttempts = 0;
                $user->organization = \Organizations\Mappers\OrganizationMapper::INITIAL_ID_GLOBAL;
                $user->createdAt = new \DateTime();
                $user->modifiedAt = $user->createdAt;
                $user->save();
                $created[] = (int) $user->id;
                return UserSessions::issueToken((int) $user->id);
            };
            $panel = "{$webBase}/" . \PiecesPHP\Core\ProjectStart::adminPath() . '/system-status/health';
            //Lo que hay de prueba en las tres carpetas de la instalación, sin repetir.
            $left = function (): array {
                clearstatcache();
                $names = [];
                foreach (PrivateFilesProbe::FOLDERS as $definition) {
                    $directory = basepath($definition['parent']) . '/' . PrivateFilesProbe::DIRECTORY_NAME;
                    $names = array_merge($names, is_dir($directory) ? array_diff(scandir($directory) ?: [], ['.', '..']) : []);
                }
                return array_values(array_unique($names));
            };
            $root = $createUser('root', UsersModel::TYPE_USER_ROOT);
            $admin = $createUser('admin', UsersModel::TYPE_USER_ADMIN_GRAL);
            $isResultTouched = true;
            $screen = $ask($panel, 'GET', $root);
            $token = preg_match('/data-token="([0-9a-f]{64})"/', $screen['body'], $match) === 1 ? $match[1] : '';
            $check($screen['status'] === 200 && $token !== '' && substr_count($screen['body'], 'data-private-files-probe-run') === 1 && preg_match('/data-private-files-probe-run>.*?<\/td>\s*<td data-label="[^"]+">(.*?)<\/td>\s*<td data-label="[^"]+">(.*?)<\/td>/s', $screen['body'], $shown) === 1 && trim(strip_tags($shown[1])) !== '' && trim(strip_tags($shown[2])) !== '', 'f1 CANARIO: root ve la fila con su botón y, debajo en un móvil, su estado y su valor', "HTTP {$screen['status']}");
            $before = $left();
            foreach (['start', 'finish'] as $step) {
                $statuses = [
                    $ask("{$panel}/probe/{$step}", 'POST', $admin, ['formToken' => $token])['status'],
                    $ask("{$panel}/probe/{$step}", 'POST', null, ['formToken' => $token])['status'],
                    $ask("{$panel}/probe/{$step}", 'POST', $root)['status'],
                    $ask("{$panel}/probe/{$step}", 'POST', $root, ['formToken' => str_repeat('a', 64)])['status'],
                ];
                $check($statuses === [403, 401, 403, 403], "f2 {$step}: un administrador, 403; sin sesión, 401; root sin el testigo o con uno inventado, 403", $encode($statuses));
            }
            $check($left() === $before, 'f3 y nada de eso creó archivos', $encode($left()));

            $backupsBefore = SettingsController::backupStatus();
            $abandoned = $ask("{$panel}/probe/start", 'POST', $root, ['formToken' => $token])['json'];
            $opened = $ask("{$panel}/probe/start", 'POST', $root, ['formToken' => $token])['json'];
            $id = (string) ($opened['probe'] ?? '');
            $check($id !== '' && $left() === [$id] && ($abandoned['probe'] ?? $id) !== $id, 'f4 abrir dos veces deja solo la última', $encode($left()));
            $urls = array_map(fn (mixed $ofFolder): array => (array) $ofFolder, (array) ($opened['files'] ?? []));
            $check(array_map('array_keys', $urls) === $layout && str_contains($ask((string) ($opened['canary']['url'] ?? ''))['body'], (string) ($opened['canary']['text'] ?? 'zz')), 'f5 dice qué pedir en cada carpeta, y el estático de control llega con su texto', $encode(array_map('array_keys', $urls)));
            $here = array_filter(array_map(fn (array $ofFolder): array => array_keys(array_filter($ofFolder, fn (string $url): bool => str_contains($ask($url)['body'], (string) ($opened['text'] ?? '')))), $urls));
            echoTerminal('      · en esta instalación se descargan: ' . ($here === [] ? 'ninguna' : PrivateFilesProbe::listText($here)));
            $check($backupsBefore == SettingsController::backupStatus(), 'f5b con la comprobación abierta, la pantalla de respaldos y «Último respaldo» dicen lo mismo');

            $save = fn (string $probe, mixed $verdicts, string $canary = 'yes'): array => $ask("{$panel}/probe/finish", 'POST', $root, ['formToken' => $token, 'probe' => $probe, 'canary' => $canary, 'verdicts' => is_string($verdicts) ? $verdicts : $encode($verdicts)]);
            $stored = fn (): mixed => json_decode($encode(SettingsModel::readFromDatabase(PrivateFilesProbe::RESULT_CONFIG)), true);
            $untouched = $stored();
            $statuses = [$save('../' . $id, $good)['status'], $save('7' . str_repeat('0', 31), $good)['status'], $save((string) ($abandoned['probe'] ?? ''), $good)['status']];
            $check($statuses === [409, 409, 409] && $stored() === $untouched && $left() === [$id], 'f6 con otra comprobación, con ../ o con la abandonada: 409, sin guardar ni borrar', $encode($statuses));
            $status = $save($id, ['statics' => $good['dumps']] + $withoutFolder)['status'];
            $check($status === 400 && $stored() === $untouched && $left() === [], 'f7 un resultado inventado: 400, sin guardar, y la carpeta borrada', "HTTP {$status} " . $encode($left()));
            $open = fn (): string => (string) ($ask("{$panel}/probe/start", 'POST', $root, ['formToken' => $token])['json']['probe'] ?? '');
            $status = $save($open(), $good, 'zz')['status'];
            $check($status === 400 && $stored() === $untouched, 'f8 el control, solo sí o no', "HTTP {$status}");

            $short = $open();
            //Lo creó el servidor web con su grupo: la terminal, si es de él, también lo puede quitar.
            $isShort = @unlink(basepath('dumps') . '/' . PrivateFilesProbe::DIRECTORY_NAME . "/{$short}/probe.gz");
            $status = $save($short, $good)['status'];
            if ($isShort) {
                $check($status === 409 && $stored() === $untouched, 'f8b DISCRIMINANTE: si falta uno de los archivos, 409 y sin guardar', "HTTP {$status}");
            } else {
                echoTerminal("   \e[33m[OMITIDA]\e[39m f8b: esta cuenta no puede borrar lo que crea el servidor web.");
            }

            SettingsModel::deleteConfigValue(PrivateFilesProbe::RESULT_CONFIG);
            $status = $save($open(), array_replace_recursive($good, ['app' => ['json' => 'served'], 'dumps' => ['gz' => 'served']]))['status'];
            $kept = $stored();
            $check($status === 200 && is_array($kept) && $kept['exposed'] === ['app' => ['json'], 'dumps' => ['gz']] && $kept['installation'] === PrivateFilesProbe::installation() && $left() === [], 'f9 un resultado que vale se guarda, y no queda la carpeta', $encode($kept));
            echoTerminal('      · guardado: ' . $encode($kept));
            $alert = SystemAlertRegistry::get(SystemHealth::PRIVATE_FILES_PROBE);
            $isOn = fn (): bool => str_contains($ask("{$webBase}/" . \PiecesPHP\Core\ProjectStart::adminPath() . '/system-status/alerts', 'GET', $root)['body'], 'se descargan .json en app/; .gz en dumps/.');
            $check($alert !== null && $alert->audience() === [UsersModel::TYPE_USER_ROOT] && !$alert->isDismissible() && $isOn(), 'f10 en rojo, el aviso de root está encendido y no se puede ocultar');
            $page = $ask($panel, 'GET', $root)['body'];
            $check(str_contains($page, 'Se descargan: .json en app/; .gz en dumps/') && str_contains($ask("{$panel}/export?group=security", 'GET', $root)['body'], 'Se descargan: .json en app/; .gz en dumps/'), 'f11 y lo dicen la pantalla y el informe');
            $status = $save($open(), $good, 'no')['status'];
            $check($status === 200 && $isOn(), 'f12 DISCRIMINANTE: una que no se pudo hacer no lo apaga', "HTTP {$status}");
            $status = $save($open(), $with('tmp', 'zip', 'unchecked'))['status'];
            $check($status === 200 && $isOn(), 'f12b DISCRIMINANTE: ni una con algo sin respuesta', "HTTP {$status}");
            SettingsModel::setConfigValue(PrivateFilesProbe::RESULT_CONFIG, ['installation' => 'zz'] + (array) $stored());
            $movedAlerts = $ask("{$webBase}/" . \PiecesPHP\Core\ProjectStart::adminPath() . '/system-status/alerts', 'GET', $root)['body'];
            $check(str_contains($movedAlerts, 'la instalación cambió de servidor o de carpeta: vuelve a comprobar.'), 'f12c DISCRIMINANTE: si la instalación se mudó, el aviso sigue y pide volver a comprobar');
            $status = $save($open(), $good)['status'];
            $check($status === 200 && !$isOn() && str_contains($ask($panel, 'GET', $root)['body'], 'Protegido (comprobado el '), 'f13 una buena, sí', "HTTP {$status}");
            $check($left() === [], 'f14 no queda nada en ninguna de las tres carpetas', $encode($left()));
            if (LogsRoutes::enabled()) {
                $count = LogsMapper::model()->getDatabase()?->prepare('SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE `createdBy` = ? AND `textMessage` = ? AND `textMessageVariables` LIKE ?');
                $count?->execute([$created[0] ?? 0, LogsMapper::MESSAGES[LogsMapper::MSG_SYSTEM_ALERT_TOGGLED], '%' . SystemHealth::PRIVATE_FILES_PROBE . '%']);
                $check((int) $count?->fetchColumn() === 1, 'f15 quitar el rojo, y solo eso, queda en el registro de acciones con su autor');
            }
        }
    } catch (\Throwable $e) {
        $check(false, 'z0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        if ($isResultTouched) {
            if ($hadResult) {
                SettingsModel::setConfigValue(PrivateFilesProbe::RESULT_CONFIG, $previousResult);
            } else {
                SettingsModel::deleteConfigValue(PrivateFilesProbe::RESULT_CONFIG);
            }
        }
        $check(SettingsModel::optionExists(PrivateFilesProbe::RESULT_CONFIG) === $hadResult && json_encode(SettingsModel::readFromDatabase(PrivateFilesProbe::RESULT_CONFIG)) === json_encode($previousResult), 'z1 el resultado de esta instalación, como estaba');
        if (str_starts_with($sandbox, sys_get_temp_dir() . '/zz-server-exposure-')) {
            shell_exec('chmod -R u+rwX -- ' . escapeshellarg($sandbox) . '; rm -rf -- ' . escapeshellarg($sandbox));
        }
        $check(!file_exists($sandbox), 'z2 el temporal de la prueba, borrado', $sandbox);
        foreach ($created as $id) {
            $removeUser($id);
        }
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La Salud comprueba si el servidor web entrega lo privado: los archivos de prueba, el veredicto del navegador contra un servidor que sirve por extensión, solo root y con testigo.')->setEffects([CliActions::EFFECT_DATABASE])->register();
