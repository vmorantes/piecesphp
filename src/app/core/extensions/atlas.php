<?php

/**
 * @pcsphp-config framework
 * Qué conviene editar aquí: nada: es el índice del mapa del código (bin/cli atlas, ADR 0091); escribe en files/atlas/.
 */

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasMarkdown;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Terminal\CliActions;

CliActions::make('atlas', function ($args) {

    //`--entero` y `entero=yes` valen igual (y lo mismo `--check`).
    $flag = fn(string $name): bool => in_array($args[$name] ?? $args['--' . $name] ?? null, ['yes', true, '1', 'true', ''], true) || array_key_exists('--' . $name, (array) $args);
    $store = AtlasStore::app();

    if ($flag('help') || $flag('ayuda')) {
        echoTerminal('bin/cli atlas            pone al día files/atlas/ (solo lo que cambió de sha1) e imprime la cobertura');
        echoTerminal('bin/cli atlas --entero   lo mismo, desde cero');
        echoTerminal('bin/cli atlas --check    sin escribir: dice si files/atlas/ está al día; sale con 1 si no');
        echoTerminal('bin/cli atlas --md       además, el Markdown para personas en files/atlas/md/ (solo las páginas que cambian)');
        return ['success' => true, 'message' => ''];
    }

    if ($flag('check')) {
        $check = $store->check();
        $stale = count($check['changed']) + count($check['added']) + count($check['removed']);
        if ($check['upToDate']) {
            echoTerminal("atlas --check: al día · {$check['files']} archivo(s) · pasada {$check['time']} en {$check['commit']}");
            return ['success' => true, 'message' => 'al día'];
        }
        $reason = $check['commit'] === null && $check['time'] === null ? 'no hay índice guardado' : ($check['analyzerChanged'] ? 'el analizador cambió' : "{$stale} archivo(s) distintos");
        echoTerminal("atlas --check: RANCIO ({$reason}): " . count($check['changed']) . ' cambiado(s), ' . count($check['added']) . ' nuevo(s), ' . count($check['removed']) . ' borrado(s); corre bin/cli atlas');
        foreach (array_slice([...$check['changed'], ...$check['added'], ...$check['removed']], 0, 20) as $file) {
            echoTerminal("  {$file}");
        }
        exit(1);
    }

    $run = $store->refresh($flag('entero'));
    $graph = $store->graph();
    $coverage = $graph->coverage();
    echoTerminal('atlas: ' . ($run['full'] ? 'pasada entera' : 'pasada incremental') . " · {$run['files']} archivo(s) · {$run['reindexed']} releído(s) · {$run['removed']} retirado(s) · {$run['milliseconds']} ms" . ($run['written'] ? ' · guardado en files/atlas/' : ''));
    echoTerminal('símbolos: ' . implode(' · ', array_map(fn(string $kind, int $count): string => "{$kind} {$count}", array_keys($coverage['symbols']), $coverage['symbols'])));
    $calls = $coverage['calls'];
    echoTerminal("llamadas: {$calls['total']} · exactas {$calls['exacta']} · por nombre {$calls['por nombre']} · dinámicas {$calls['dinámica']} · nativas {$calls['nativa']} · externas {$calls['externa']} · exactas sobre las resolubles " . number_format(Atlas::exactPercent($calls), 2, ',', '') . ' %');
    $tables = Atlas::tableIndex();
    $resolvedTables = count(array_filter($tables->mappers(), fn(array $mapper): bool => $mapper['table'] !== null));
    $sinks = Atlas::writeSinks()->coverage();
    echoTerminal("tablas: {$resolvedTables} de " . count($tables->mappers()) . ' mappers con tabla · ' . count($tables->tables()) . ' tablas (mappers y esquema) · ' . count($tables->schemaDiff()) . ' con diferencias frente al .sql');
    echoTerminal("escrituras: {$sinks['total']} sumideros · " . implode(' · ', array_map(fn(int|string $precision, mixed $count): string => $precision . ' ' . (is_int($count) ? $count : 0), array_keys($sinks['byPrecision']), $sinks['byPrecision'])) . " · sin ver {$sinks['unseen']} · resueltos " . number_format(Atlas::sinksResolvedPercent($sinks), 2, ',', '') . ' %');
    $config = Atlas::configIndex();
    $configCounts = $config->counts();
    $declared = count(array_filter($config->options(), fn(array $option): bool => $option['declared'] !== null));
    echoTerminal('opciones: ' . count($config->options()) . " nombres · {$declared} declaradas por tokens · lecturas " . implode(' · ', array_map(fn(int|string $precision, mixed $count): string => $precision . ' ' . (is_int($count) ? $count : 0), array_keys($configCounts['get'] ?? []), $configCounts['get'] ?? [])) . ' · ' . count($config->fileOwners()) . ' archivos con @pcsphp-config · ' . count($config->unseen()) . ' sitios sin ver');
    $switches = Atlas::moduleSwitches();
    $siteCount = array_sum(array_map(fn(array $module): int => count((array) ($module['sites'] ?? [])), $switches->modules()));
    echoTerminal('módulos: ' . count($switches->modules()) . " interruptores · {$siteCount} sitios guardados · " . count($switches->subSwitches()) . ' subinterruptores · ' . $switches->unclassifiedCount() . ' lecturas sin clasificar');
    $unindexed = $graph->unindexed();
    echoTerminal('no indexado: ' . count($unindexed));
    foreach (array_slice($unindexed, 0, 20) as $item) {
        echoTerminal("  {$item['file']}:{$item['line']} — {$item['reason']}");
    }
    if ($flag('md')) {
        $started = hrtime(true);
        $markdown = AtlasMarkdown::app();
        $built = round((hrtime(true) - $started) / 1e6, 1);
        $md = $markdown->write(AtlasMarkdown::appDirectory(), dirname(AtlasMarkdown::appDirectory(), 3));
        echoTerminal("markdown: {$md['pages']} página(s) · {$md['written']} escrita(s) · {$md['unchanged']} sin cambios · {$md['removed']} retirada(s) · {$built} ms en reunir las rutas y {$md['milliseconds']} ms en generar y escribir · files/atlas/md/README.md");
    }
    return ['success' => true, 'message' => "{$run['files']} archivo(s)"];

})->setDescription('El índice de símbolos y el grafo de llamadas de src/app (ADR 0091): pone al día files/atlas/ por huella e imprime la cobertura; --entero desde cero; --check sin escribir; --md, además, el Markdown en files/atlas/md/.')->setEffects([CliActions::EFFECT_FILES])->register();
