<?php

//El icono de una categoría de noticias se guarda con su fila o no se guarda nada. Por HTTP con un servidor propio.
//Escribe un usuario y categorías zz-agente-nua-*, y los retira.
//@areas src/app/classes/News/
//@requires-module News\NewsRoutes

use News\Controllers\NewsCategoryController;
use News\Mappers\NewsCategoryMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/news-category-uploads-atomic', function ($args) {

    echoTerminal("\e[33m[TEST:NewsCategoryUploadsAtomic] El icono de una categoría, con su fila o nada\e[39m");
    echoTerminal('');
    $bench = new UploadBench('zz-agente-nua-');
    $lang = Config::get_default_lang();
    $table = NewsCategoryMapper::TABLE;
    $root = append_to_path_system((string) get_config('upload_dir'), NewsCategoryController::UPLOAD_DIR);

    try {
        $bench->open();
        $bench->owns($table, 'name', $root);
        $add = NewsCategoryController::routeName('actions-add', [], true);
        $edit = NewsCategoryController::routeName('actions-edit', [], true);
        $fields = fn (string $name, array $extra = []): array => $extra + ['lang' => $lang, 'baseLang' => $lang, 'name' => "{$bench->prefix}-{$name}", 'color' => '#ff0000'];
        $icon = fn (string $sample): array => ['iconImage' => $bench->file($sample, 'icono.jpg')];
        $tooLong = fn (string $name): array => ['name' => "{$bench->prefix}-{$name}" . str_repeat('z', UploadBench::TOO_LONG)];
        $idOf = fn (string $name): int => (int) $bench->value("SELECT id FROM `{$table}` WHERE name = " . $bench->database->quote("{$bench->prefix}-{$name}"));
        $folders = fn (): array => glob("{$root}/*", \GLOB_ONLYDIR) ?: [];
        $start = $folders();
        //Qué muestras hay en las carpetas nacidas en la prueba, y la fila.
        $photo = function (int $id) use ($bench, $folders, $start, $table): array {
            $samples = [];
            foreach (array_diff($folders(), $start) as $folder) {
                $bench->track($folder);
                $samples = array_merge($samples, array_values($bench->onDisk($folder)), $bench->onDisk($folder) === [] ? ['(carpeta vacía)'] : []);
            }
            sort($samples);
            $row = $bench->row($table, $id);
            return ['disco' => $samples, 'fila' => $row, 'servido' => $bench->served((string) ($row['iconImage'] ?? ''))];
        };
        $says = fn (array $photo): string => (string) json_encode(['disco' => $photo['disco'], 'servido' => $photo['servido']], \JSON_UNESCAPED_UNICODE);

        echoTerminal('[a] El alta');
        foreach (['a1 icono malo' => $icon('mala'), 'a2 la base falla al guardar' => $tooLong('mala') + $icon('uno')] as $case => $extra) {
            $r = $bench->request($add, $fields('mala', $extra));
            $after = $photo(0);
            echoTerminal("   [MEDIDA] {$says($after)}");
            $bench->check($r['success'] === false && (int) $bench->value("SELECT COUNT(*) FROM `{$table}` WHERE name LIKE " . $bench->database->quote("{$bench->prefix}%")) === 0 && $after['disco'] === [], "{$case}: ni fila, ni archivo, ni carpeta", "HTTP {$r['status']} {$r['message']} {$says($after)}");
        }
        $r = $bench->request($add, $fields('una', $icon('uno')));
        $id = $idOf('una');
        $before = $photo($id);
        $bench->check($r['success'] === true && $before['disco'] === ['uno'] && $before['servido'] === 'uno', 'a3 CANARIO: el bueno queda en disco, en la fila y se sirve', "HTTP {$r['status']} {$r['message']} {$says($before)}");
        echoTerminal('');

        echoTerminal('[b] La edición que no se guarda deja todo como estaba');
        foreach (['b1 icono malo' => $icon('mala'), 'b2 la base falla al guardar' => $tooLong('una') + $icon('dos')] as $case => $extra) {
            $r = $bench->request($edit, $fields('una', $extra + ['id' => $id]));
            $after = $photo($id);
            echoTerminal("   [MEDIDA] {$says($after)}");
            $bench->check($r['success'] === false && $after === $before, "{$case}: se rechaza, y la fila y el disco siguen igual", "HTTP {$r['status']} {$r['message']} {$says($after)}");
        }
        [$waiting, $r] = $bench->requestWhile($edit, $fields('una', $icon('dos') + ['id' => $id]), function () use ($bench, $table, $id): void {
            $bench->database->exec("UPDATE `{$table}` SET color = '#00ff00' WHERE id = {$id}");
        });
        $after = $photo($id);
        $bench->check($waiting && $r['success'] === true && $after['disco'] === ['dos'] && $after['servido'] === 'dos', 'b3 si otra persona la cambia entretanto, la edición espera y queda solo el icono nuevo', "HTTP {$r['status']} {$r['message']} {$says($after)}");
        echoTerminal('');

        echoTerminal('[c] La edición que se guarda');
        $r = $bench->request($edit, $fields('una', ['id' => $id]));
        $bench->check($r['success'] === true && $photo($id)['disco'] === ['dos'], 'c1 sin icono conserva el que hay', $says($photo($id)));
        $bench->database->prepare("INSERT INTO `{$table}` (name, iconImage, color, meta) VALUES (?, ?, ?, ?)")->execute(["{$bench->prefix}-otra", $bench->row($table, $id)['iconImage'], '#000000', '{}']);
        $r = $bench->request($edit, $fields('una', $icon('tres') + ['id' => $id]));
        $after = $photo($id);
        $bench->check($r['success'] === true && $after['disco'] === ['dos', 'tres'] && $photo($idOf('otra'))['servido'] === 'dos', 'c2 el icono que usa otra categoría no se retira', $says($after));
        $r = $bench->request($edit, $fields('una', $icon('cuatro') + ['id' => $id]));
        $after = $photo($id);
        $bench->check($r['success'] === true && $after['disco'] === ['cuatro', 'dos'] && $after['servido'] === 'cuatro', 'c3 el que solo usaba ella, sí, con su carpeta', $says($after));
        echoTerminal('');

        echoTerminal('[e] Borrada entretanto');
        $gone = $idOf('otra');
        [$waiting, $r] = $bench->requestWhile($edit, $fields('otra', $icon('uno') + ['id' => $gone]), function () use ($bench, $table, $gone): void {
            $bench->database->exec("DELETE FROM `{$table}` WHERE id = {$gone}");
        });
        $bench->check($waiting && $r['status'] === 404 && $bench->row($table, $gone) === [] && $photo($id)['disco'] === ['cuatro', 'dos'], 'e1 responde 404 y no deja archivos', "HTTP {$r['status']} {$r['message']} {$says($photo($id))}");
        echoTerminal('');
    } catch (\Throwable $e) {
        $bench->check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $bench->close();
    }

    return $bench->balance();

})->setDescription('El icono de una categoría de noticias se guarda con su fila o no se guarda nada: icono rechazado, fallo de la base, la fila cambiada o borrada entretanto y un icono que comparte otra categoría.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES, CliActions::EFFECT_NETWORK])->register();
