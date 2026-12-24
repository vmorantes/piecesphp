<?php

//El RUT y el logo de una organización se guardan con su fila o no se guarda nada, también desde «Mi organización».
//Por HTTP con un servidor propio. Escribe un usuario y organizaciones zz-agente-oua-*, y los retira.
//@areas src/app/classes/Organizations/
//@requires-module Organizations\OrganizationsRoutes

use Organizations\Controllers\MyOrganizationProfileController;
use Organizations\Controllers\OrganizationsController;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/organization-uploads-atomic', function ($args) {

    echoTerminal("\e[33m[TEST:OrganizationUploadsAtomic] El RUT y el logo de una organización, con su fila o nada\e[39m");
    echoTerminal('');
    $bench = new UploadBench('zz-agente-oua-');
    $lang = Config::get_default_lang();
    $table = OrganizationMapper::TABLE;
    $root = append_to_path_system((string) get_config('upload_dir'), OrganizationsController::UPLOAD_DIR);

    try {
        $bench->open();
        $add = OrganizationsController::routeName('actions-add', [], true);
        $edit = OrganizationsController::routeName('actions-edit', [], true);
        $fields = fn (string $name, array $extra = []): array => $extra + ['lang' => $lang, 'name' => "{$bench->prefix}-{$name}", 'nit' => "{$bench->prefix}-{$name}-nit", 'status' => OrganizationMapper::ACTIVE];
        $bench->twoFieldCases([
            'table' => $table, 'nameColumn' => 'name', 'root' => $root,
            'first' => 'rut', 'second' => 'logo',
            'add' => $add, 'edit' => $edit, 'fields' => $fields,
            'tooLong' => 'address', 'required' => true, 'requiredExtra' => [],
            'inactive' => OrganizationMapper::DELETED, 'notFound' => 404,
        ]);

        echoTerminal('[f] «Mi organización» guarda por el mismo camino');
        $r = $bench->request($add, $fields('propia', ['rut' => $bench->file('uno', 'uno.jpg'), 'logo' => $bench->file('dos', 'dos.jpg')]));
        $id = (int) $bench->value("SELECT id FROM `{$table}` WHERE name = " . $bench->database->quote("{$bench->prefix}-propia"));
        $before = $bench->row($table, $id);
        $folder = "{$root}/" . ($before['folder'] ?? '');
        $save = MyOrganizationProfileController::routeName('actions-save-profile', ['organizationID' => $id], true);
        $own = fn (array $extra): array => $bench->request($save, $extra + ['name' => "{$bench->prefix}-propia"]);
        $r = $own(['rut' => $bench->file('tres', 'uno.jpg'), 'logo' => $bench->file('mala', 'dos.jpg')]);
        $bench->check($id > 0 && $r['success'] === false && $bench->row($table, $id) === $before && $bench->onDisk($folder) === ['dos.jpg' => 'dos', 'uno.jpg' => 'uno'] && $bench->served((string) $before['rut']) === 'uno', 'f1 con el logo malo se rechaza, y el RUT vigente sigue en su sitio y se sirve', "HTTP {$r['status']} {$r['message']} " . json_encode($bench->onDisk($folder)));
        $r = $own(['rut' => $bench->file('tres', 'uno.jpg'), 'logo' => $bench->file('cuatro', 'otro.jpg')]);
        $after = $bench->row($table, $id);
        $bench->check($r['success'] === true && $bench->onDisk($folder) === ['otro.jpg' => 'cuatro', 'uno.jpg' => 'tres'] && $bench->served((string) $after['rut']) === 'tres' && $bench->served((string) $after['logo']) === 'cuatro', 'f2 CANARIO: con las dos buenas se guardan y quedan solo ellas', "HTTP {$r['status']} {$r['message']} " . json_encode($bench->onDisk($folder)));
        echoTerminal('');
    } catch (\Throwable $e) {
        $bench->check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $bench->close();
    }

    return $bench->balance();

})->setDescription('El RUT y el logo de una organización se guardan con su fila o no se guarda nada: rechazo de uno, fallo de la base o del segundo movimiento, mismo nombre y la fila cambiada entretanto; por su formulario y por «Mi organización».')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES, CliActions::EFFECT_NETWORK])->register();
