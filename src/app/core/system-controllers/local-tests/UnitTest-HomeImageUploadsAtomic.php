<?php

//La imagen de la portada se guarda con su opción o no se guarda nada. Por HTTP con un servidor propio que sube a una carpeta
//zz-agente-hua-*. Escribe un usuario y la opción de la portada, y deja la opción como estaba.
//@areas src/app/classes/PiecesPHP/BuiltIn/Helpers/
//@requires-config constant:HOME_IMAGE_BANNER

use PiecesPHP\BuiltIn\Helpers\Controllers\GenericContentController;
use PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/home-image-uploads-atomic', function ($args) {

    echoTerminal("\e[33m[TEST:HomeImageUploadsAtomic] La imagen de la portada, con su opción o nada\e[39m");
    echoTerminal('');
    $bench = new UploadBench('zz-agente-hua-');
    $bench->publicServing = true;
    $bench->ownUploads = true;
    $option = GenericContentPseudoMapper::CONTENT_HOME_IMAGE;
    $name = GenericContentPseudoMapper::nameFor($option);
    $settings = (new SettingsModel())->getModel()->getTable();

    try {
        $bench->open();
        $bench->borrowSetting($name);
        $root = append_to_path_system((string) get_config('upload_dir'), $bench->prefix);
        $url = GenericContentController::routeName('actions-edit', [], true);
        $langs = array_values(array_unique(array_merge([Config::get_default_lang()], Config::get_allowed_langs())));
        $save = fn (array $files): array => $bench->request($url, ['configName' => $option] + $files);
        $photo = function () use ($bench, $root, $option): array {
            $route = (string) (new GenericContentPseudoMapper($option))->getLangData(Config::get_default_lang(), $option);
            return ['disco' => array_values($bench->onDisk($root)), 'ruta' => $route, 'servido' => $bench->served($route)];
        };
        $says = fn (array $photo): string => (string) json_encode($photo, \JSON_UNESCAPED_SLASHES);
        $original = $photo()['ruta'];
        $originalHash = $original !== '' && is_file(basepath($original)) ? md5_file(basepath($original)) : '';

        $r = $save(["{$option}[{$langs[0]}]" => $bench->file('uno', 'uno.jpg')]);
        $before = $photo();
        $bench->check($r['success'] === true && $before['disco'] === ['uno'] && $before['servido'] === 'uno', 'a1 CANARIO: la buena queda en disco, en la opción y se sirve', "HTTP {$r['status']} {$r['message']} {$says($before)}");
        $bench->check($originalHash === '' || (is_file(basepath($original)) && md5_file(basepath($original)) === $originalHash), 'a2 la imagen real de la instalación sigue en su sitio');
        $r = $save(["{$option}[{$langs[0]}]" => $bench->file('mala', 'dos.jpg')]);
        $after = $photo();
        echoTerminal("   [MEDIDA] {$says($after)}");
        $bench->check($r['success'] === false && $after === $before, 'b1 una mala se rechaza, y todo sigue igual', "HTTP {$r['status']} {$r['message']} {$says($after)}");
        //La prueba retiene la fila y corta la consulta que la espera: así falla la base a mitad del guardado.
        $killed = 0;
        [$waiting, $r] = $bench->requestWhile($url, ['configName' => $option, "{$option}[{$langs[0]}]" => $bench->file('dos', 'dos.jpg')], function () use ($bench, $settings, $name): void {
            //RETORNO-IGNORADO: lo que importa es el bloqueo.
            $bench->value("SELECT id FROM `{$settings}` WHERE name = " . $bench->database->quote($name) . ' FOR UPDATE');
        }, function () use ($bench, $settings, &$killed): void {
            $waits = $bench->database->query("SELECT ID FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND COMMAND <> 'Sleep' AND TIME >= 1 AND INFO LIKE '%{$settings}%'");
            foreach ($waits !== false ? $waits->fetchAll(\PDO::FETCH_COLUMN) : [] as $thread) {
                $bench->database->exec('KILL QUERY ' . (int) $thread);
                $killed++;
            }
            usleep(500000);
        });
        $after = $photo();
        echoTerminal("   [MEDIDA] {$says($after)}");
        $bench->check($waiting && $killed === 1, 'b2 CANARIO: el guardado esperaba a la fila y se le cortó la consulta', "cortadas {$killed}");
        $bench->check($r['success'] === false && $after === $before, 'b2 la base falla: la vigente sigue en su sitio y se sirve', "HTTP {$r['status']} {$r['message']} {$says($after)}");
        $r = $save(["{$option}[{$langs[0]}]" => $bench->file('tres', 'uno.jpg')]);
        $after = $photo();
        $bench->check($r['success'] === true && $after['disco'] === ['tres'] && $after['servido'] === 'tres', 'c1 al guardarse, queda solo la nueva', "HTTP {$r['status']} {$r['message']} {$says($after)}");
        if (count($langs) > 1) {
            $r = $save(["{$option}[{$langs[0]}]" => $bench->file('uno', 'uno.jpg'), "{$option}[{$langs[1]}]" => $bench->file('cuatro', 'dos.jpg')]);
            $after = $photo();
            $bench->check($r['success'] === true && $after['disco'] === ['cuatro'] && $after['servido'] === 'cuatro', 'c2 con dos a la vez y una sola portada para todos los idiomas, no queda ninguna sin dueño', "HTTP {$r['status']} {$r['message']} {$says($after)}");
        }
        echoTerminal('');
    } catch (\Throwable $e) {
        $bench->check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $bench->close();
    }

    return $bench->balance();

})->setDescription('La imagen de la portada se guarda con su opción o no se guarda nada: rechazo, fallo de la base, sustitución y dos idiomas a la vez con una sola portada.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES, CliActions::EFFECT_NETWORK])->register();
