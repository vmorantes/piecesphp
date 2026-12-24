<?php

//Las imágenes y los anexos de una publicación se guardan con sus filas o no se guarda nada, y una publicación a la vista sigue
//sirviendo sus archivos. Por HTTP con un servidor propio. Escribe un usuario, una categoría y publicaciones zz-agente-pua-*, y los retira.
//@areas src/app/classes/Publications/
//@requires-module Publications\PublicationsRoutes

use PiecesPHP\Core\Config;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Terminal\CliActions;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\AttachmentPublicationMapper;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;

CliActions::make('unit-tests:core/publication-uploads-atomic', function ($args) {

    echoTerminal("\e[33m[TEST:PublicationUploadsAtomic] Las imágenes y los anexos de una publicación, con sus filas o nada\e[39m");
    echoTerminal('');
    $bench = new UploadBench('zz-agente-pua-');
    $lang = Config::get_default_lang();
    $table = PublicationMapper::TABLE;
    $attachments = AttachmentPublicationMapper::TABLE;
    $root = append_to_path_system((string) get_config('upload_dir'), PublicationsController::UPLOAD_DIR);

    try {
        //Quien guarda es también el autor, y no todo tipo puede serlo.
        $bench->open(PublicationsController::authorTypes()[0]);
        $bench->owns(PublicationCategoryMapper::TABLE, 'name');
        $bench->database->prepare('INSERT INTO `' . PublicationCategoryMapper::TABLE . '` (name, meta) VALUES (?, ?)')->execute(["{$bench->prefix}-categoria", json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $category = (int) $bench->database->lastInsertId();
        $add = PublicationsController::routeName('actions-add', [], true);
        $edit = PublicationsController::routeName('actions-edit', [], true);
        $fields = fn (string $name, array $extra = []): array => $extra + ['lang' => $lang, 'baseLang' => $lang, 'author' => $bench->userID, 'title' => "{$bench->prefix}-{$name}", 'content' => 'zz', 'seoDescription' => 'zz', 'category' => $category, 'publicDate' => date('d-m-Y'), 'draft' => 'yes'];
        $both = fn (string $a, string $aName, string $b, string $bName): array => ['mainImage' => $bench->file($a, $aName), 'thumbImage' => $bench->file($b, $bName)];
        $tooLong = ['content' => str_repeat('z', UploadBench::TOO_LONG)];
        $idOf = fn (string $name): int => (int) $bench->value("SELECT id FROM `{$table}` WHERE title = " . $bench->database->quote("{$bench->prefix}-{$name}"));
        $bench->twoFieldCases([
            'table' => $table, 'nameColumn' => 'title', 'root' => $root,
            'first' => 'mainImage', 'second' => 'thumbImage',
            'add' => $add, 'edit' => $edit, 'fields' => $fields,
            'tooLong' => 'content', 'required' => true, 'requiredExtra' => [],
            'inactive' => PublicationMapper::INACTIVE, 'notFound' => 404,
        ]);
        //Después de las publicaciones: se retiran antes que ellas.
        $bench->owns($attachments, 'attachmentName');

        echoTerminal('[g] Los anexos, con su propia fila');
        $rows = function (int $id) use ($bench, $attachments): array {
            $statement = $bench->database->query("SELECT id, attachmentName, fileLocation FROM `{$attachments}` WHERE publication = {$id} ORDER BY id");
            return $statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];
        };
        $attach = fn (string $sample, string $name, ?int $id = null, int $index = 0): array => ["attachmentsName_{$index}" => "{$bench->prefix}-{$name}", "attachmentsFile_{$index}" => $bench->file($sample, "{$name}.jpg")] + ($id !== null ? ["attachmentsID_{$index}" => (string) $id] : []);
        $folders = glob("{$root}/*", \GLOB_ONLYDIR) ?: [];
        $total = (int) $bench->value("SELECT COUNT(*) FROM `{$attachments}`");
        $r = $bench->request($add, $fields('anexo-malo', $tooLong + $both('uno', 'uno.jpg', 'dos', 'dos.jpg') + $attach('tres', 'anexo')));
        $bench->check($r['success'] === false && $idOf('anexo-malo') === 0 && (glob("{$root}/*", \GLOB_ONLYDIR) ?: []) === $folders && (int) $bench->value("SELECT COUNT(*) FROM `{$attachments}`") === $total, 'g1 un alta que falla no deja publicación, ni anexo, ni archivos', "HTTP {$r['status']} {$r['message']}");
        $r = $bench->request($add, $fields('anexo', $both('uno', 'uno.jpg', 'dos', 'dos.jpg') + $attach('tres', 'anexo')));
        $id = $idOf('anexo');
        $folder = "{$root}/" . ($bench->row($table, $id)['folder'] ?? '');
        $before = ['filas' => $rows($id), 'disco' => $bench->onDisk($folder)];
        $bench->check($r['success'] === true && count($before['filas']) === 1 && $bench->served((string) $before['filas'][0]['fileLocation']) === 'tres' && count($before['disco']) === 3, 'g2 CANARIO: el alta con un anexo lo guarda y se sirve', "HTTP {$r['status']} {$r['message']} " . json_encode($before));
        $attachmentID = (int) ($before['filas'][0]['id'] ?? 0);
        $same = function (string $case, array $r) use ($bench, $rows, $id, $folder, $before): void {
            $after = ['filas' => $rows($id), 'disco' => $bench->onDisk($folder)];
            $bench->check($r['success'] === false && $after === $before && $bench->served((string) ($before['filas'][0]['fileLocation'] ?? '')) === 'tres', "{$case}: las filas y el disco, como estaban, y se sirve", "HTTP {$r['status']} {$r['message']} " . json_encode($after));
        };
        $same('g3 sustituir el anexo y añadir otro, y la base falla', $bench->request($edit, $fields('anexo', $tooLong + ['id' => $id] + $attach('cuatro', 'anexo', $attachmentID) + $attach('uno', 'otro', null, 1))));
        $same('g4 quitar el anexo, y la base falla', $bench->request($edit, $fields('anexo', $tooLong + ['id' => $id, 'attachmentsDelete_0' => (string) $attachmentID])));
        $same('g5 sustituir el anexo con la imagen mala', $bench->request($edit, $fields('anexo', ['id' => $id, 'mainImage' => $bench->file('mala', 'uno.jpg')] + $attach('cuatro', 'anexo', $attachmentID))));
        $r = $bench->request($edit, $fields('anexo', ['id' => $id] + $attach('cuatro', 'anexo', $attachmentID)));
        $after = $rows($id);
        $bench->check($r['success'] === true && count($after) === 1 && (int) $after[0]['id'] === $attachmentID && $bench->served((string) $after[0]['fileLocation']) === 'cuatro' && count($bench->onDisk($folder)) === 3, 'g6 sustituirlo deja solo el nuevo', "HTTP {$r['status']} {$r['message']} " . json_encode($bench->onDisk($folder)));
        $r = $bench->request($edit, $fields('anexo', ['id' => $id, 'attachmentsDelete_0' => (string) $attachmentID]));
        $bench->check($r['success'] === true && $rows($id) === [] && $bench->onDisk($folder) === ['dos.jpg' => 'dos', 'uno.jpg' => 'uno'], 'g7 y quitarlo retira su fila y su archivo', "HTTP {$r['status']} {$r['message']} " . json_encode($bench->onDisk($folder)));
        echoTerminal('');

        echoTerminal('[d] Cada idioma, su imagen');
        $others = array_values(array_diff(Config::get_allowed_langs(), [$lang]));
        if ($others !== []) {
            $r = $bench->request($edit, $fields('anexo', ['id' => $id, 'lang' => $others[0]] + $both('tres', 'uno.jpg', 'cuatro', 'dos.jpg')));
            $disk = $bench->onDisk($folder);
            $bench->check($r['success'] === true && $disk === ['dos.jpg' => 'dos', "dos_{$others[0]}.jpg" => 'cuatro', 'uno.jpg' => 'uno', "uno_{$others[0]}.jpg" => 'tres'], 'd1 la de otro idioma lleva su sufijo y no toca la del idioma base', "HTTP {$r['status']} {$r['message']} " . json_encode($disk));
        }
        echoTerminal('');

        echoTerminal('[f] Una publicación a la vista');
        $visible = array_diff_key($fields('visible'), ['draft' => 1]);
        $r = $bench->request($add, $both('uno', 'uno.jpg', 'dos', 'dos.jpg') + $visible);
        $id = $idOf('visible');
        $row = $bench->row($table, $id);
        $folder = "{$root}/" . ($row['folder'] ?? '');
        $bench->database->prepare('UPDATE `' . \SystemApprovals\Mappers\SystemApprovalsMapper::TABLE . '` SET status = ? WHERE referenceTable = ? AND referenceValue = ?')->execute([\SystemApprovals\Mappers\SystemApprovalsMapper::STATUS_APPROVED, $table, (string) $id]);
        $r = $bench->request($edit, ['id' => $id] + $visible);
        $bench->check($r['success'] === true && is_file("{$folder}/uno.jpg") && is_file("{$folder}/dos.jpg"), 'f1 CANARIO: a la vista, sus imágenes están en disco sin el sufijo de lo privado', "HTTP {$r['status']} {$r['message']} " . json_encode(scandir($folder)));
        $files = scandir($folder);
        $r = $bench->request($edit, $tooLong + ['id' => $id] + $both('tres', 'uno.jpg', 'cuatro', 'nueva.jpg') + $visible);
        $bench->check($r['success'] === false && scandir($folder) === $files && $bench->onDisk($folder) === ['dos.jpg' => 'dos', 'uno.jpg' => 'uno'], 'f2 si la base falla, vuelven con su nombre público', "HTTP {$r['status']} {$r['message']} " . json_encode(scandir($folder)));
        $r = $bench->request($edit, ['id' => $id] + $both('tres', 'uno.jpg', 'cuatro', 'nueva.jpg') + $visible);
        $bench->check($r['success'] === true && is_file("{$folder}/uno.jpg") && is_file("{$folder}/nueva.jpg") && $bench->onDisk($folder) === ['nueva.jpg' => 'cuatro', 'uno.jpg' => 'tres'] && !is_file("{$folder}/uno.jpg" . ProtectedUploads::suffix()), 'f3 y al guardarse, las nuevas quedan a la vista', "HTTP {$r['status']} {$r['message']} " . json_encode(scandir($folder)));
        echoTerminal('');
    } catch (\Throwable $e) {
        $bench->check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $bench->close();
    }

    return $bench->balance();

})->setDescription('Las imágenes y los anexos de una publicación se guardan con sus filas o no se guarda nada: rechazo de uno, fallo de la base o del segundo movimiento, mismo nombre, cada idioma la suya, la fila cambiada entretanto y una publicación a la vista.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES, CliActions::EFFECT_NETWORK])->register();
