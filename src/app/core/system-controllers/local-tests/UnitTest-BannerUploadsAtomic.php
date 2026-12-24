<?php

//Las imágenes de un banner se guardan con su fila o no se guarda nada, y lo apartado mientras se guarda no se puede pedir.
//Por HTTP con un servidor propio. Escribe un usuario y banners zz-agente-bua-*, y los retira.
//@areas src/app/classes/PiecesPHP/BuiltIn/Banner/
//@requires-module PiecesPHP\BuiltIn\Banner\BuiltInBannerRoutes

use PiecesPHP\BuiltIn\Banner\Controllers\BuiltInBannerController;
use PiecesPHP\BuiltIn\Banner\Mappers\BuiltInBannerMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/banner-uploads-atomic', function ($args) {

    echoTerminal("\e[33m[TEST:BannerUploadsAtomic] Las imágenes de un banner, con su fila o nada\e[39m");
    echoTerminal('');
    $bench = new UploadBench('zz-agente-bua-');
    $bench->publicServing = true;
    $lang = Config::get_default_lang();
    $table = BuiltInBannerMapper::TABLE;
    $root = append_to_path_system((string) get_config('upload_dir'), BuiltInBannerController::UPLOAD_DIR);

    try {
        $bench->open();
        $add = BuiltInBannerController::routeName('actions-add', [], true);
        $edit = BuiltInBannerController::routeName('actions-edit', [], true);
        $fields = fn (string $name, array $extra = []): array => $extra + ['lang' => $lang, 'title' => "{$bench->prefix}-{$name}", 'orderPosition' => 9999];
        $bench->twoFieldCases([
            'table' => $table, 'nameColumn' => 'title', 'root' => $root,
            'first' => 'desktopImage', 'second' => 'mobileImage',
            'add' => $add, 'edit' => $edit, 'fields' => $fields,
            'tooLong' => 'content', 'required' => false, 'requiredExtra' => [],
            'inactive' => BuiltInBannerMapper::INACTIVE, 'notFound' => 404,
        ]);
        $idOf = fn (string $name): int => (int) $bench->value("SELECT id FROM `{$table}` WHERE title = " . $bench->database->quote("{$bench->prefix}-{$name}"));

        echoTerminal('[d] Cada idioma, su imagen');
        $others = array_values(array_diff(Config::get_allowed_langs(), [$lang]));
        if ($others !== []) {
            $r = $bench->request($add, $fields('idioma', ['desktopImage' => $bench->file('uno', 'uno.jpg')]));
            $id = $idOf('idioma');
            $r = $bench->request($edit, $fields('idioma', ['id' => $id, 'lang' => $others[0], 'desktopImage' => $bench->file('dos', 'uno.jpg')]));
            $row = $bench->row($table, $id);
            $folder = "{$root}/{$row['folder']}";
            $meta = json_decode((string) $row['meta'], true);
            $translated = is_array($meta) ? (string) ($meta['langData'][$others[0]]['desktopImage'] ?? '') : '';
            $bench->check($r['success'] === true && $bench->onDisk($folder) === ['uno.jpg' => 'uno', 'uno_2.jpg' => 'dos'], "d1 la de {$others[0]} con el nombre de la del idioma por omisión no la pisa", (string) json_encode($bench->onDisk($folder)));
            $bench->check($bench->served((string) $row['desktopImage']) === 'uno' && $bench->served($translated) === 'dos', 'd2 y cada una se sirve en su idioma', $bench->served((string) $row['desktopImage']) . " · {$translated}");
            $r = $bench->request($edit, $fields('idioma', ['id' => $id, 'lang' => $others[0], 'desktopImage' => $bench->file('tres', 'tercera.jpg')]));
            $bench->check($r['success'] === true && $bench->onDisk($folder) === ['tercera.jpg' => 'tres', 'uno.jpg' => 'uno'], 'd3 cambiar la de un idioma retira la suya y deja la del otro', (string) json_encode($bench->onDisk($folder)));
        }
        echoTerminal('');

        echoTerminal('[f] Entre mover y confirmar, lo que se puede pedir');
        $r = $bench->request($add, $fields('ventana', ['desktopImage' => $bench->file('uno', 'uno.jpg'), 'mobileImage' => $bench->file('dos', 'dos.jpg')]));
        $id = $idOf('ventana');
        $row = $bench->row($table, $id);
        $folder = "{$root}/{$row['folder']}";
        $base = UploadBench::servedBase();
        $bench->check($base !== '', 'f0 CANARIO: hay una instalación servida por el servidor web', $base);
        $ask = function (string $route) use ($bench, $base): string {
            $r = $bench->request('/' . ltrim($route, '/'), null, $base, false);
            return $r['status'] === 200 ? $bench->which(md5($r['body'])) : "HTTP {$r['status']}";
        };
        $seen = [];
        [$waiting, $r] = $bench->requestBeforeCommit($edit, $fields('ventana', ['id' => $id, 'desktopImage' => $bench->file('tres', 'uno.jpg'), 'mobileImage' => $bench->file('cuatro', 'nueva.jpg')]), function () use (&$seen, $bench, $folder, $row, $ask): void {
            $dir = dirname((string) $row['desktopImage']);
            $asides = array_values(array_filter(scandir($folder) ?: [], fn (string $name): bool => str_starts_with($name, '.') && $name !== '.' && $name !== '..'));
            $seen = ['disco' => $bench->onDisk($folder), 'escritorio' => $ask((string) $row['desktopImage']), 'movil' => $ask((string) $row['mobileImage']), 'nueva' => $ask("{$dir}/nueva.jpg"), 'apartados' => count($asides), 'por su nombre de disco' => array_map(fn (string $name): string => $ask("{$dir}/{$name}"), $asides), 'sin el sufijo' => array_map(fn (string $name): string => $ask("{$dir}/" . basename($name, ProtectedUploads::suffix())), $asides)];
        });
        echoTerminal('   [MEDIDA] ' . json_encode($seen, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        $bench->check($waiting && ($seen['apartados'] ?? 0) === 1 && str_contains((string) json_encode($seen['disco'] ?? []), '"tres"'), 'f1 CANARIO: la edición estaba detenida con los archivos movidos y uno apartado');
        $bench->check(($seen['por su nombre de disco'] ?? null) === ['HTTP 403'] && ($seen['sin el sufijo'] ?? null) === ['HTTP 404'], 'f2 lo apartado no se sirve ni por su nombre de disco ni sin el sufijo');
        $bench->check(($seen['movil'] ?? '') === 'dos', 'f3 la imagen que cambia de nombre sigue sirviéndose en su dirección hasta confirmar');
        $bench->check($r['success'] === true && $bench->onDisk($folder) === ['nueva.jpg' => 'cuatro', 'uno.jpg' => 'tres'] && $ask((string) $row['desktopImage']) === 'tres' && $ask((string) $row['mobileImage']) === 'HTTP 404', 'f4 confirmada, queda solo lo nuevo', (string) json_encode($bench->onDisk($folder)));
        echoTerminal('');
    } catch (\Throwable $e) {
        $bench->check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $bench->close();
    }

    return $bench->balance();

})->setDescription('Las dos imágenes de un banner se guardan con su fila o no se guarda nada: rechazo de una, fallo de la base o del segundo movimiento, mismo nombre, cada idioma la suya y la fila cambiada entretanto; y mientras se guarda, lo apartado no se puede pedir por ninguna dirección.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES, CliActions::EFFECT_NETWORK])->register();
