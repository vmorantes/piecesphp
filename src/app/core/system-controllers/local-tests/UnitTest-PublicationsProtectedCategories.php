<?php

//H793: las categorías de publicaciones de $config['publications_protected_categories'] no se borran ni por la ruta ni
//por la acción, y el listado no ofrece «Eliminar» en ellas. ESCRIBE: crea dos categorías zz y borra las que queden.
//@areas src/app/classes/Publications/
//@requires-module Publications\PublicationsRoutes

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use Publications\Controllers\PublicationsCategoryController;
use Publications\Mappers\PublicationCategoryMapper;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:core/publications-protected-categories', function ($args) {

    echoTerminal("\e[33m[TEST:publications-protected-categories] Las categorías protegidas por el proyecto no se borran\e[39m");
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

    $option = PublicationsCategoryController::PROTECTED_CATEGORIES_CONFIG;
    $table = PublicationCategoryMapper::TABLE;
    $database = (new BaseModel())->getDatabase();
    $uncategorized = PublicationCategoryMapper::UNCATEGORIZED_ID;
    $rootID = 1;

    $exists = function (int $id) use ($database, $table): bool {
        $query = $database->prepare("SELECT COUNT(*) FROM `{$table}` WHERE id = ?");
        $query->execute([$id]);
        return (int) $query->fetchColumn() > 0;
    };
    $delete = function (int $id): array {
        $request = new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/delete'), new Headers(['X-Requested-With' => 'XMLHttpRequest']), [], [], (new StreamFactory())->createStream(''));
        $response = (new PublicationsCategoryController())->toDelete($request, new ResponseRoute(), ['id' => (string) $id]);
        $values = json_decode((string) $response->getBody(), true);
        return is_array($values) ? $values : [];
    };
    /** Las celdas de acciones del listado, por nombre de la categoría, buscando ese nombre. */
    $rowActions = function (string $name): ?string {
        $request = new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/datatables'), new Headers(['X-Requested-With' => 'XMLHttpRequest']), [], [], (new StreamFactory())->createStream(''));
        $withQuery = $request->withQueryParams([
            'draw' => 1,
            'start' => 0,
            'length' => 50,
            'columns' => array_fill(0, 2, ['searchable' => 'true']),
            'search' => ['value' => $name, 'regex' => 'false'],
        ]);
        $request = $withQuery instanceof RequestRoute ? $withQuery : $request;
        $response = (new PublicationsCategoryController())->dataTables($request, new ResponseRoute());
        $values = json_decode((string) $response->getBody(), true);
        foreach ((array) ($values['data'] ?? []) as $row) {
            if (is_array($row) && ($row[0] ?? null) === escape_html($name)) {
                return (string) ($row[1] ?? '');
            }
        }
        return null;
    };
    $deleteMarker = 'delete-publication-category-button';

    $previousOption = get_config($option);
    $previousUser = get_config('current_user');
    $previousStored = get_config('pcsphp_current_user_stored');
    $created = [];

    try {
        set_config('current_user', (object) ['id' => $rootID]);
        getLoggedFrameworkUser(true);

        $suffix = bin2hex(random_bytes(4));
        $names = ['protected' => "zz-agente-protegida-{$suffix}", 'free' => "zz-agente-libre-{$suffix}"];
        $ids = [];
        foreach ($names as $key => $name) {
            $meta = (string) json_encode(['baseLang' => Config::get_default_lang(), 'langData' => new \stdClass]);
            $database->prepare("INSERT INTO `{$table}` (name, meta) VALUES (?, ?)")->execute([$name, $meta]);
            $ids[$key] = (int) $database->lastInsertId();
            $created[] = $ids[$key];
        }
        $protected = $ids['protected'];
        $free = $ids['free'];

        //─── a · Sin declarar la opción nada cambia ──────────────────────────────────────────────────────
        echoTerminal('[a] Sin la opción, solo «Sin categoría» está protegida');
        set_config($option, []);
        $check(PublicationsCategoryController::allowedRoute('actions-delete', ['id' => $protected]), 'a1 vacía: la ruta de borrar se concede a una categoría cualquiera');
        $check(!PublicationsCategoryController::allowedRoute('actions-delete', ['id' => $uncategorized]) && !PublicationsCategoryController::allowedRoute('actions-delete', ['id' => (string) $uncategorized]), 'a2 «Sin categoría» sigue protegida (entero y cadena)');
        set_config($option, null);
        $check(PublicationsCategoryController::allowedRoute('actions-delete', ['id' => $protected]) && !PublicationsCategoryController::allowedRoute('actions-delete', ['id' => $uncategorized]), 'a3 ausente: igual que vacía');

        //─── b · Declarada: la ruta ──────────────────────────────────────────────────────────────────────
        echoTerminal('[b] Con la opción, la ruta de borrar se deniega a la protegida');
        set_config($option, [$protected]);
        $check(!PublicationsCategoryController::allowedRoute('actions-delete', ['id' => $protected]), 'b1 la protegida: sin ruta de borrar (entero)');
        $check(!PublicationsCategoryController::allowedRoute('actions-delete', ['id' => (string) $protected]), 'b2 la protegida: sin ruta de borrar (cadena, como llega de la URL)');
        $check(PublicationsCategoryController::allowedRoute('actions-delete', ['id' => $free]), 'b3 CANARIO: la no protegida conserva la ruta de borrar');
        $check(!PublicationsCategoryController::allowedRoute('actions-delete', ['id' => $uncategorized]), 'b4 «Sin categoría» sigue protegida con la opción declarada');
        $check(PublicationsCategoryController::allowedRoute('forms-edit', ['id' => $protected]), 'b5 la protección solo quita el borrado: editar se concede');
        set_config($option, [(string) $protected, 'no-es-un-id']);
        $check(!PublicationsCategoryController::allowedRoute('actions-delete', ['id' => $protected]), 'b6 un id en cadena protege, y una entrada inválida no anula las válidas');
        set_config($option, [$protected]);

        //─── c · El listado ──────────────────────────────────────────────────────────────────────────────
        echoTerminal('[c] El listado no ofrece «Eliminar» en la protegida');
        $protectedCell = $rowActions($names['protected']);
        $freeCell = $rowActions($names['free']);
        $check($protectedCell !== null && $freeCell !== null, 'c1 CANARIO: las dos categorías salen en el listado', 'protegida: ' . var_export($protectedCell !== null, true) . ', libre: ' . var_export($freeCell !== null, true));
        $check($protectedCell !== null && !str_contains($protectedCell, $deleteMarker), 'c2 la protegida: sin «Eliminar» en su fila', mb_substr((string) $protectedCell, 0, 200));
        $check($freeCell !== null && str_contains($freeCell, $deleteMarker), 'c3 CANARIO: la no protegida sí ofrece «Eliminar»', mb_substr((string) $freeCell, 0, 200));

        //─── d · La acción ───────────────────────────────────────────────────────────────────────────────
        echoTerminal('[d] La acción de borrar respeta la protección aunque se pida sin el botón');
        $result = $delete($protected);
        $check(($result['success'] ?? null) === false && $exists($protected), 'd1 la protegida: la acción la rechaza y sigue en la base', (string) json_encode($result['message'] ?? null, \JSON_UNESCAPED_UNICODE));
        $check(($result['message'] ?? null) === __(PublicationsCategoryController::LANG_GROUP, 'No está permitido eliminar esta categoría.'), 'd2 y el motivo llega a quien la pidió', (string) json_encode($result['message'] ?? null, \JSON_UNESCAPED_UNICODE));
        $result = $delete($free);
        $check(($result['success'] ?? null) === true && !$exists($free), 'd3 CANARIO: la no protegida se borra', (string) json_encode($result['message'] ?? null, \JSON_UNESCAPED_UNICODE));

        //─── e · Quitarla de la opción la libera ─────────────────────────────────────────────────────────
        echoTerminal('[e] Fuera de la opción, la misma categoría se borra');
        set_config($option, []);
        $result = $delete($protected);
        $check(($result['success'] ?? null) === true && !$exists($protected), 'e1 la protección sale de la opción, no de la categoría', (string) json_encode($result['message'] ?? null, \JSON_UNESCAPED_UNICODE));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        set_config($option, $previousOption);
        set_config('current_user', $previousUser);
        set_config('pcsphp_current_user_stored', $previousStored);
        foreach ($created as $id) {
            $database->prepare("DELETE FROM `{$table}` WHERE id = ?")->execute([$id]);
        }
        $left = 0;
        foreach ($created as $id) {
            $left += $exists($id) ? 1 : 0;
        }
        $check($left === 0, 'z1 no queda ninguna categoría de la suite', "quedan {$left}");
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('H793: las categorías de publicaciones protegidas por la configuración del proyecto no se borran ni se ofrece borrarlas.')->setEffects([CliActions::EFFECT_DATABASE])->register();
