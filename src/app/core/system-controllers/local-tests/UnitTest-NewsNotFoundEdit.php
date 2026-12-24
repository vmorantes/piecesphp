<?php

//Editar por la acción un id entero que no está vivo da 404 sin escribir, en noticias, sus categorías y el boletín (H809).
//Por HTTP. Siembra un root, noticias, categorías y suscriptores, todos zz-, y los retira.
//@areas nucleo
//@areas src/app/classes/News/
//@areas src/app/classes/Newsletter/
//@areas src/app/classes/Organizations/
//@areas src/app/classes/SystemApprovals/
//@requires-module News\NewsRoutes
//@requires-module Newsletter\NewsletterRoutes
//@requires-module Organizations\OrganizationsRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes

use Newsletter\Controllers\NewsletterController;
use Newsletter\Mappers\NewsletterSuscriberMapper;
use News\Controllers\NewsCategoryController;
use News\Controllers\NewsController;
use News\Mappers\NewsCategoryMapper;
use News\Mappers\NewsMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/news-not-found-edit', function ($args) {

    echoTerminal("\e[33m[TEST:NewsNotFoundEdit] Editar o borrar lo que no está vivo da 404 en noticias, categorías y boletín\e[39m");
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

    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que la pantalla de respaldos.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $projectDir = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$projectDir}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$projectDir}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    $database = (new BaseModel())->getDatabase();
    if (!$check($base !== '' && $database !== null, 'p1 hay una base HTTP para pedir y conexión a la base', $base)) {
        return $balance();
    }

    $basePrefix = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $tokenHeader = SessionToken::headerName();
    $path = function (string $controller, string $suffix, array $params = []) use ($basePrefix): string {
        $url = $controller::routeName($suffix, $params, true);
        $urlPath = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        return $basePrefix !== '' && str_starts_with($urlPath, $basePrefix) ? substr($urlPath, strlen($basePrefix)) : $urlPath;
    };
    $request = function (string $urlPath, string $jwt, ?array $fields = null) use ($base, $tokenHeader): array {
        $handle = \Terminal\TestRun::curlInit();
        $options = [
            CURLOPT_URL => $base . '/' . ltrim($urlPath, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ["{$tokenHeader}: {$jwt}", 'X-Requested-With: XMLHttpRequest'],
        ];
        if ($fields !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $fields;
        }
        \Terminal\TestRun::curlSetoptArray($handle, $options);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };
    $message = fn (array $r): string => (string) (json_decode($r['body'], true)['message'] ?? '');
    $success = fn (array $r): bool => $r['status'] === 200 && (json_decode($r['body'], true)['success'] ?? null) === true;
    $describe = fn (array $r): string => "HTTP {$r['status']} «" . mb_substr($message($r) !== '' ? $message($r) : trim(strip_tags($r['body'])), 0, 120) . '»';
    $notFound = fn (array $r): bool => $r['status'] === 404 && !$success($r) && $message($r) !== '';

    $prefix = 'zz-prueba-no-vivo-404-' . bin2hex(random_bytes(3));
    $lang = Config::get_default_lang();
    $newsTable = NewsMapper::TABLE;
    $categoriesTable = NewsCategoryMapper::TABLE;
    $subscribersTable = NewsletterSuscriberMapper::TABLE;
    $userID = 0;
    $newsIDs = [];
    $categoryIDs = [];
    $subscriberIDs = [];

    try {
        $user = new UsersModel();
        $user->username = "{$prefix}-root";
        $user->email = "{$prefix}-root@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $user->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $user->firstname = 'Zz';
        $user->secondname = '';
        $user->firstLastname = 'No vivo';
        $user->secondLastname = '';
        $user->type = UsersModel::TYPE_USER_ROOT;
        $user->status = UsersModel::STATUS_USER_ACTIVE;
        $user->failedAttempts = 0;
        $user->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $user->createdAt = new \DateTime();
        $user->modifiedAt = $user->createdAt;
        $user->save();
        $userID = (int) $user->id;
        $root = UserSessions::issueToken($userID);

        $row = function (string $table, string $column, int $id) use ($database): ?array {
            $statement = $database->query("SELECT `{$column}` AS value" . ($table === NewsMapper::TABLE ? ', status' : '') . " FROM `{$table}` WHERE id = {$id}");
            $data = $statement !== false ? $statement->fetch(\PDO::FETCH_ASSOC) : false;
            return is_array($data) ? $data : null;
        };
        $nextMissing = fn (string $table): int => (int) $database->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM `{$table}`")->fetchColumn();

        foreach (['viva', 'borrada'] as $suffix) {
            $database->prepare("INSERT INTO `{$categoriesTable}` (name, iconImage, color, meta) VALUES (?, ?, ?, ?)")
                ->execute(["{$prefix}-cat-{$suffix}", '', '#000000', json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
            $categoryIDs[$suffix] = (int) $database->lastInsertId();
        }
        $now = date('Y-m-d H:i:s');
        foreach (['viva' => NewsMapper::ACTIVE, 'eliminada' => NewsMapper::INACTIVE] as $suffix => $status) {
            $database->prepare("INSERT INTO `{$newsTable}` (newsTitle, profilesTarget, content, category, folder, createdAt, createdBy, status, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute(["{$prefix}-noticia-{$suffix}", '[]', 'zz-', $categoryIDs['viva'], "{$prefix}-{$suffix}", $now, $userID, $status, json_encode(['baseLang' => $lang, 'draft' => 0, 'langData' => new \stdClass])]);
            $newsIDs[$suffix] = (int) $database->lastInsertId();
        }
        foreach (['viva', 'borrada'] as $suffix) {
            $subscriber = new NewsletterSuscriberMapper();
            $subscriber->name = "{$prefix}-sus-{$suffix}";
            $subscriber->email = "{$prefix}-sus-{$suffix}@example.com";
            $subscriber->acceptUpdates = NewsletterSuscriberMapper::ACCEPT_UPDATES_NO;
            $subscriber->save();
            $subscriberIDs[$suffix] = (int) $subscriber->getInsertIDOnSave();
        }
        $check(count(array_filter($categoryIDs)) === 2 && count(array_filter($newsIDs)) === 2 && count(array_filter($subscriberIDs)) === 2, 'p2 se sembraron dos categorías, dos noticias y dos suscriptores', (string) json_encode([$categoryIDs, $newsIDs, $subscriberIDs]));

        //──── Noticias ──────────────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[a] Noticias: la eliminada (INACTIVE) y un id inexistente');
        $newsFields = fn (int $id, string $title): array => [
            'id' => (string) $id,
            'lang' => $lang,
            'profilesTarget[0]' => (string) UsersModel::TYPE_USER_ADMIN_GRAL,
            'category' => (string) $categoryIDs['viva'],
            "newsTitle[{$lang}]" => $title,
            "content[{$lang}]" => 'zz-contenido',
        ];
        $newsMissing = $nextMissing($newsTable);
        $editLiveNews = $request($path(NewsController::class, 'actions-edit'), $root, $newsFields($newsIDs['viva'], "{$prefix}-noticia-viva-guardada"));
        $check($success($editLiveNews) && ($row($newsTable, 'newsTitle', $newsIDs['viva'])['value'] ?? '') === "{$prefix}-noticia-viva-guardada", 'a1 CONTROL: la noticia viva se sigue editando', $describe($editLiveNews));
        $editMissingNews = $request($path(NewsController::class, 'actions-edit'), $root, $newsFields($newsMissing, "{$prefix}-fantasma"));
        $check($notFound($editMissingNews) && $row($newsTable, 'newsTitle', $newsMissing) === null, 'a2 DISCRIMINANTE: editar un id inexistente da 404 y no crea fila', $describe($editMissingNews));
        $editDeletedNews = $request($path(NewsController::class, 'actions-edit'), $root, $newsFields($newsIDs['eliminada'], "{$prefix}-resucitada"));
        $deletedNewsRow = $row($newsTable, 'newsTitle', $newsIDs['eliminada']);
        $check($notFound($editDeletedNews) && $message($editDeletedNews) === $message($editMissingNews), 'a3 DISCRIMINANTE: editar la eliminada da 404 con el mensaje del inexistente', $describe($editDeletedNews) . ' / inexistente ' . $describe($editMissingNews));
        $check(($deletedNewsRow['value'] ?? '') === "{$prefix}-noticia-eliminada" && (int) ($deletedNewsRow['status'] ?? -1) === NewsMapper::INACTIVE, 'a4 y la eliminada sigue INACTIVE y sin el título enviado', (string) json_encode($deletedNewsRow));
        $deleteMissingNews = $request($path(NewsController::class, 'actions-delete', ['id' => $newsMissing]), $root, ['id' => (string) $newsMissing]);
        $check($notFound($deleteMissingNews), 'a5 borrar una noticia inexistente da 404 (ya lo hacía, H489)', $describe($deleteMissingNews));
        $editWithoutID = $request($path(NewsController::class, 'actions-edit'), $root, array_diff_key($newsFields(0, "{$prefix}-sin-id"), ['id' => true]));
        $check($editWithoutID['status'] === 400, 'a6 CONTROL: editar sin id sigue dando 400 (rejectOperationMismatch)', $describe($editWithoutID));

        //──── Categorías de noticias ────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[b] Categorías: la borrada (borrado físico) y un id inexistente');
        $categoryFields = fn (int $id, string $name): array => ['id' => (string) $id, 'lang' => $lang, 'name' => $name, 'color' => '#111111'];
        $categoryMissing = $nextMissing($categoriesTable);
        $editLiveCategory = $request($path(NewsCategoryController::class, 'actions-edit'), $root, $categoryFields($categoryIDs['viva'], "{$prefix}-cat-viva-guardada"));
        $check($success($editLiveCategory) && ($row($categoriesTable, 'name', $categoryIDs['viva'])['value'] ?? '') === "{$prefix}-cat-viva-guardada", 'b1 CONTROL: la categoría viva se sigue editando', $describe($editLiveCategory));
        $deleteCategory = $request($path(NewsCategoryController::class, 'actions-delete', ['id' => $categoryIDs['borrada']]), $root, ['id' => (string) $categoryIDs['borrada']]);
        $check($success($deleteCategory) && $row($categoriesTable, 'name', $categoryIDs['borrada']) === null, 'b2 CONTROL: borrar la categoría viva se sigue haciendo', $describe($deleteCategory));
        $editMissingCategory = $request($path(NewsCategoryController::class, 'actions-edit'), $root, $categoryFields($categoryMissing, "{$prefix}-cat-fantasma"));
        $check($notFound($editMissingCategory) && $row($categoriesTable, 'name', $categoryMissing) === null, 'b3 DISCRIMINANTE: editar un id inexistente da 404 y no crea fila', $describe($editMissingCategory));
        $editDeletedCategory = $request($path(NewsCategoryController::class, 'actions-edit'), $root, $categoryFields($categoryIDs['borrada'], "{$prefix}-cat-resucitada"));
        $check($notFound($editDeletedCategory) && $row($categoriesTable, 'name', $categoryIDs['borrada']) === null, 'b4 DISCRIMINANTE: editar la borrada da 404 y no la recrea', $describe($editDeletedCategory));
        $deleteMissingCategory = $request($path(NewsCategoryController::class, 'actions-delete', ['id' => $categoryMissing]), $root, ['id' => (string) $categoryMissing]);
        $deleteAgainCategory = $request($path(NewsCategoryController::class, 'actions-delete', ['id' => $categoryIDs['borrada']]), $root, ['id' => (string) $categoryIDs['borrada']]);
        $check($notFound($deleteMissingCategory) && $notFound($deleteAgainCategory), 'b5 DISCRIMINANTE: borrar un id inexistente o la ya borrada da 404, no 200', $describe($deleteMissingCategory) . ' / otra vez ' . $describe($deleteAgainCategory));
        $editCategoryWithoutID = $request($path(NewsCategoryController::class, 'actions-edit'), $root, array_diff_key($categoryFields(0, "{$prefix}-cat-sin-id"), ['id' => true]));
        $check($editCategoryWithoutID['status'] === 400, 'b6 CONTROL: editar sin id sigue dando 400', $describe($editCategoryWithoutID));

        //──── Boletín ───────────────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[c] Boletín: el suscriptor borrado (borrado físico) y un id inexistente');
        $subscriberFields = fn (int $id, string $name): array => ['id' => (string) $id, 'name' => $name, 'email' => "{$name}@example.com", 'acceptUpdates' => (string) NewsletterSuscriberMapper::ACCEPT_UPDATES_NO];
        $subscriberMissing = $nextMissing($subscribersTable);
        $editLiveSubscriber = $request($path(NewsletterController::class, 'actions-edit'), $root, $subscriberFields($subscriberIDs['viva'], "{$prefix}-sus-viva-guardada"));
        $check($success($editLiveSubscriber) && ($row($subscribersTable, 'name', $subscriberIDs['viva'])['value'] ?? '') === "{$prefix}-sus-viva-guardada", 'c1 CONTROL: el suscriptor vivo se sigue editando', $describe($editLiveSubscriber));
        $deleteSubscriber = $request($path(NewsletterController::class, 'actions-delete', ['id' => $subscriberIDs['borrada']]), $root, ['id' => (string) $subscriberIDs['borrada']]);
        $check($success($deleteSubscriber) && $row($subscribersTable, 'name', $subscriberIDs['borrada']) === null, 'c2 CONTROL: borrar el suscriptor vivo se sigue haciendo', $describe($deleteSubscriber));
        $editMissingSubscriber = $request($path(NewsletterController::class, 'actions-edit'), $root, $subscriberFields($subscriberMissing, "{$prefix}-sus-fantasma"));
        $check($notFound($editMissingSubscriber) && $row($subscribersTable, 'name', $subscriberMissing) === null, 'c3 DISCRIMINANTE: editar un id inexistente da 404 y no crea fila', $describe($editMissingSubscriber));
        $editDeletedSubscriber = $request($path(NewsletterController::class, 'actions-edit'), $root, $subscriberFields($subscriberIDs['borrada'], "{$prefix}-sus-resucitado"));
        $check($notFound($editDeletedSubscriber) && $row($subscribersTable, 'name', $subscriberIDs['borrada']) === null, 'c4 DISCRIMINANTE: editar el borrado da 404 y no lo recrea', $describe($editDeletedSubscriber));
        $deleteMissingSubscriber = $request($path(NewsletterController::class, 'actions-delete', ['id' => $subscriberMissing]), $root, ['id' => (string) $subscriberMissing]);
        $deleteAgainSubscriber = $request($path(NewsletterController::class, 'actions-delete', ['id' => $subscriberIDs['borrada']]), $root, ['id' => (string) $subscriberIDs['borrada']]);
        $check($notFound($deleteMissingSubscriber) && $notFound($deleteAgainSubscriber), 'c5 DISCRIMINANTE: borrar un id inexistente o el ya borrado da 404, no 200', $describe($deleteMissingSubscriber) . ' / otra vez ' . $describe($deleteAgainSubscriber));
        $editSubscriberWithoutID = $request($path(NewsletterController::class, 'actions-edit'), $root, array_diff_key($subscriberFields(0, "{$prefix}-sus-sin-id"), ['id' => true]));
        $check($editSubscriberWithoutID['status'] === 400, 'c6 CONTROL: editar sin id sigue dando 400', $describe($editSubscriberWithoutID));
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            $database->exec("DELETE FROM `{$newsTable}` WHERE newsTitle LIKE " . $database->quote("{$prefix}%") . ' OR folder LIKE ' . $database->quote("{$prefix}%"));
            $database->exec("DELETE FROM `{$categoriesTable}` WHERE name LIKE " . $database->quote("{$prefix}%"));
            $database->exec("DELETE FROM `{$subscribersTable}` WHERE name LIKE " . $database->quote("{$prefix}%") . ' OR email LIKE ' . $database->quote("{$prefix}%"));
            if ($userID > 0) {
                $approvals = SystemApprovalsMapper::model();
                $approvals->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $approvals->delete(new WhereSegment([
                    new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, UsersModel::TABLE),
                    new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $userID, WhereItem::AND_OPERATOR),
                ]))->execute();
                $profiles = UserProfileMapper::model();
                $profiles->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $profiles->delete(['belongsTo' => $userID])->execute();
            }
            $users = UsersModel::model();
            $users->resetAll();
            //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
            $users->delete(new WhereSegment([WhereItem::like('username', "{$prefix}%")]))->execute();
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $leftNews = (int) $database->query("SELECT COUNT(*) FROM `{$newsTable}` WHERE newsTitle LIKE " . $database->quote("{$prefix}%"))->fetchColumn();
        $leftCategories = (int) $database->query("SELECT COUNT(*) FROM `{$categoriesTable}` WHERE name LIKE " . $database->quote("{$prefix}%"))->fetchColumn();
        $leftSubscribers = (int) $database->query("SELECT COUNT(*) FROM `{$subscribersTable}` WHERE name LIKE " . $database->quote("{$prefix}%") . ' OR email LIKE ' . $database->quote("{$prefix}%"))->fetchColumn();
        $leftUsers = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefix}%"))->fetchColumn();
        $check($leftNews + $leftCategories + $leftSubscribers + $leftUsers === 0, 'z1 no queda ninguna noticia, categoría, suscriptor ni usuario de la prueba', "noticias {$leftNews}, categorías {$leftCategories}, suscriptores {$leftSubscribers}, usuarios {$leftUsers}");
    }

    return $balance();

})->setDescription('Editar por la acción un id entero que no está vivo (inexistente, noticia INACTIVE, categoría o suscriptor borrados) da 404 sin escribir, y borrar lo inexistente da 404, en News, NewsCategory y Newsletter (H809); lo vivo se sigue editando y borrando, y sin id sigue el 400. Por HTTP.')->setEffects([CliActions::EFFECT_DATABASE])->register();
