<?php

//El campo de anexos: su protocolo (AttachmentsPayload), su pieza y, por HTTP en Publications, alta, renombrado, baja con su
//archivo y el rechazo de una baja ajena (IDOR). Crea publicaciones, anexos y un usuario, zz-, y los retira.
//@areas src/app/classes/Publications/
//@requires-module Publications\PublicationsRoutes

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Forms\Attachments\AttachmentsPayload;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\AttachmentPublicationMapper;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;

CliActions::make('unit-tests:core/attachments-field', function ($args) {

    echoTerminal("\e[33m[TEST:AttachmentsField] El campo de anexos: protocolo, pieza y Publications por HTTP\e[39m");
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

    //──── e · AttachmentsPayload, sin HTTP ────────────────────────────────────────────────────
    echoTerminal('[e] AttachmentsPayload como unidad');
    //El cálculo que tenía PublicationsController antes de la pieza, copiado tal cual: la referencia de lo que se guarda.
    $parserViejo = function (array $post, array $files): array {
        $baseAttachmentIDKey = 'attachmentsID_';
        $baseAttachmentNameKey = 'attachmentsName_';
        $baseAttachmentFileKey = 'attachmentsFile_';
        $attachmentIDKeys = array_filter(array_keys($post), fn ($e) => str_starts_with((string) $e, $baseAttachmentIDKey));
        $attachmentNamesKeys = array_filter(array_keys($post), fn ($e) => str_starts_with((string) $e, $baseAttachmentNameKey));
        $attachmentFilesKeys = array_filter(array_keys($files), fn ($e) => str_starts_with((string) $e, $baseAttachmentFileKey));
        $attachmentExistsByIndex = function ($index) use ($baseAttachmentNameKey, $baseAttachmentFileKey, $baseAttachmentIDKey, $attachmentNamesKeys, $attachmentFilesKeys, $attachmentIDKeys) {
            $nameIndex = "{$baseAttachmentNameKey}{$index}";
            $fileIndex = "{$baseAttachmentFileKey}{$index}";
            $idIndex = "{$baseAttachmentIDKey}{$index}";
            $pairFileName = in_array($nameIndex, $attachmentNamesKeys) && in_array($fileIndex, $attachmentFilesKeys);
            $pairIDName = in_array($nameIndex, $attachmentNamesKeys) && in_array($idIndex, $attachmentIDKeys);
            return $pairFileName || $pairIDName;
        };
        $attachmentIndexes = array_map(fn ($e) => explode('_', (string) $e)[1], $attachmentNamesKeys);
        $attachmentsUploaded = array_map(fn ($e) => ($attachmentExistsByIndex)($e) ? [
            'id' => $post["{$baseAttachmentIDKey}{$e}"] ?? null,
            'nameOnFiles' => array_key_exists("{$baseAttachmentFileKey}{$e}", $files) ? "{$baseAttachmentFileKey}{$e}" : null,
            'name' => $post["{$baseAttachmentNameKey}{$e}"],
            'file' => $files["{$baseAttachmentFileKey}{$e}"] ?? null,
        ] : null, $attachmentIndexes);
        return array_filter($attachmentsUploaded, fn ($e) => $e !== null);
    };
    $archivoFalso = fn (string $nombre): array => ['name' => $nombre, 'type' => 'image/jpeg', 'tmp_name' => "/tmp/{$nombre}", 'error' => 0, 'size' => 1];
    $entradas = [
        'mezcla' => [
            [
                'title' => 'zz', 'attachmentsName_1' => 'Uno', 'attachmentsName_2' => 'Dos', 'attachmentsID_2' => '42',
                'attachmentsName_3' => 'Solo nombre', 'attachmentsID_5' => '7', 'attachmentsName_6' => 'Seis', 'attachmentsID_6' => '9',
                'otroName_8' => 'Otro campo', 'attachmentsName_7_x' => 'Con sufijo', 'attachmentsID_9' => 'abc', 'attachmentsName_9' => 'Id raro',
            ],
            ['attachmentsFile_1' => $archivoFalso('a.jpg'), 'attachmentsFile_4' => $archivoFalso('b.jpg'), 'attachmentsFile_6' => $archivoFalso('c.jpg'), 'attachmentsFile_7' => $archivoFalso('d.jpg')],
        ],
        'vacío' => [[], []],
        'solo sueltos' => [['attachmentsName_1' => 'Sin par', 'attachmentsID_2' => '3'], ['attachmentsFile_3' => $archivoFalso('e.jpg')]],
    ];
    foreach ($entradas as $nombre => [$post, $files]) {
        $nuevo = (new AttachmentsPayload('attachments', $post, $files))->items();
        $viejo = $parserViejo($post, $files);
        $check($nuevo === $viejo, "e1 {$nombre}: items() da lo mismo que el parser viejo, claves incluidas", json_encode(['nuevo' => $nuevo, 'viejo' => $viejo]) ?: '');
    }
    $mezcla = (new AttachmentsPayload('attachments', $entradas['mezcla'][0], $entradas['mezcla'][1]))->items();
    $nombres = array_values(array_map(fn (array $e) => $e['name'], $mezcla));
    $check($nombres === ['Uno', 'Dos', 'Seis', 'Id raro'], 'e2 cuentan los pares nombre+archivo y nombre+id; sueltos, o un nombre con sufijo (Name_7_x), se ignoran', json_encode($nombres) ?: '');
    $otro = (new AttachmentsPayload('docs', ['docsName_1' => 'D', 'docsID_1' => '4', 'attachmentsName_2' => 'A', 'attachmentsID_2' => '5'], []))->items();
    $check(count($otro) === 1 && (array_values($otro)[0]['id'] ?? null) === '4', 'e3 con otro prefijo solo lee el suyo', json_encode($otro) ?: '');
    $bajas = new AttachmentsPayload('attachments', [
        'attachmentsDelete_1' => '5', 'attachmentsDelete_2' => 'abc', 'attachmentsDelete_3' => '5', 'attachmentsDelete_4' => '7',
        'attachmentsDelete_5' => '1.5', 'attachmentsDelete_6' => ['8'], 'attachmentsDelete_7' => 9, 'attachmentsDelete_8' => '', 'otroDelete_1' => '11',
    ], []);
    $check($bajas->deletedIds() === [5, 7, 9], 'e4 DISCRIMINANTE: deletedIds() solo da enteros, sin repetir y en orden; lo demás se descarta', json_encode($bajas->deletedIds()) ?: '');
    $check((new AttachmentsPayload('attachments', [], []))->deletedIds() === [], 'e5 sin bajas, ninguna');
    $postAntes = $_POST;
    $_POST = ['attachmentsID_1' => '5', 'attachmentsName_1' => 'Zz', 'attachmentsDelete_1' => '7'];
    $encendidos = PublicationsController::attachmentsPayload(true);
    $apagados = PublicationsController::attachmentsPayload(false);
    $check(count($encendidos->items()) === 1 && $encendidos->deletedIds() === [7] && $apagados->items() === [] && $apagados->deletedIds() === [], 'e6 DISCRIMINANTE: con los anexos de Publicaciones apagados, lo que llega por POST no cuenta: ni altas ni bajas');
    $_POST = $postAntes;
    echoTerminal('');

    //──── f · La pieza pintada ────────────────────────────────────────────────────────────────
    echoTerminal('[f] La pieza panel/built-in/content/attachments-field');
    $pintar = fn (array $datos): string => (string) (new BaseController())->render('panel/built-in/content/attachments-field', $datos, false);
    //Con un analizador y nunca por texto: render() reformatea el HTML que devuelve.
    $leer = function (string $html): \DOMXPath {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        return new \DOMXPath($dom);
    };
    $sucio = '"><script>zzMarca(1)</script><b>zz';
    $items = [
        ['id' => 11, 'name' => "Imagen {$sucio}", 'url' => "statics/zz-imagen.jpg?{$sucio}", 'isImage' => true],
        ['id' => 12, 'name' => 'Documento', 'url' => 'statics/zz-documento.pdf', 'isImage' => false],
        ['name' => 'Hueco obligatorio', 'required' => true],
    ];
    $html = $pintar(['field' => 'attachments', 'items' => $items]);
    $x = $leer($html);
    $tarjeta = fn (\DOMXPath $x, string $condicion): string => "//div[@data-dynamic-attachment and not(ancestor::template) and {$condicion}]";
    $imagen = $x->query($tarjeta($x, '@data-attachment-id="11"') . '//div[contains(concat(" ", @class, " "), " image ")]')?->item(0);
    $check($imagen instanceof \DOMElement && $imagen->getAttribute('data-image') === $items[0]['url'] && !$imagen->hasAttribute('data-file'), 'f1 una imagen existente: su url en data-image de .image, entera', $imagen instanceof \DOMElement ? $imagen->getAttribute('data-image') : mb_substr($html, 0, 300));
    $documento = $x->query($tarjeta($x, '@data-attachment-id="12"') . '//div[contains(concat(" ", @class, " "), " image ")]')?->item(0);
    $check($documento instanceof \DOMElement && $documento->getAttribute('data-file') === $items[1]['url'] && !$documento->hasAttribute('data-image'), 'f2 un archivo existente: su url en data-file de .image');
    $titulo = $x->query($tarjeta($x, '@data-attachment-id="11"') . '//div[@class="title"]')?->item(0);
    $nombreInput = $x->query($tarjeta($x, '@data-attachment-id="11"') . '//input[@attachment-name]')?->item(0);
    $check($x->query('//script')?->length === 0 && $x->query('//div[@class="title"]//b')?->length === 0, 'f3 DISCRIMINANTE: ni el nombre ni la url crean etiquetas');
    $check($titulo instanceof \DOMElement && $titulo->textContent === $items[0]['name'] && $nombreInput instanceof \DOMElement && $nombreInput->getAttribute('value') === $items[0]['name'], 'f4 el nombre, como texto en el título y entero en el valor del campo de nombre');
    $botones = fn (\DOMXPath $x): int => (int) $x->query($tarjeta($x, 'true()') . '//button[@data-attachment-remove]')?->length;
    $check($botones($x) === 3 && $x->query('//template//button[@data-attachment-remove]')?->length === 1, 'f5 con removable (por omisión), un [data-attachment-remove] en cada anexo y en la plantilla', "en anexos {$botones($x)}");
    $sinQuitar = $leer($pintar(['field' => 'attachments', 'items' => $items, 'removable' => false]));
    $check($sinQuitar->query('//button[@data-attachment-remove]')?->length === 0 && $sinQuitar->query($tarjeta($sinQuitar, 'true()'))?->length === 3, 'f6 DISCRIMINANTE: con removable false, ningún botón de quitar (ni en la plantilla), y los tres anexos siguen');
    $hueco = $x->query($tarjeta($x, 'not(@data-attachment-id)') . '//input[@type="file"]')?->item(0);
    $existente = $x->query($tarjeta($x, '@data-attachment-id="12"') . '//input[@type="file"]')?->item(0);
    $check($hueco instanceof \DOMElement && $hueco->hasAttribute('required') && $existente instanceof \DOMElement && !$existente->hasAttribute('required'), 'f7 el hueco obligatorio sin url pide archivo; uno existente, no');
    $contenedor = $x->query('//div[@data-attachments-field]')?->item(0);
    $check($contenedor instanceof \DOMElement && $contenedor->getAttribute('data-attachments-field') === 'attachments', 'f8 el contenedor lleva el prefijo del protocolo en data-attachments-field');
    echoTerminal('');

    //──── Publications por HTTP ───────────────────────────────────────────────────────────────
    if ((new \ReflectionClassConstant(PublicationMapper::class, 'WITH_ATTACHMENTS'))->getValue() !== true) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m a-d, z: esta instalación tiene los anexos de Publicaciones apagados (PublicationMapper::WITH_ATTACHMENTS).");
        return $balance();
    }
    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que la suite de subidas.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    $database = (new BaseModel())->getDatabase();
    if (!$check($base !== '' && $database !== null, 'h0 hay una base HTTP para pedir y conexión a la base', $base)) {
        return $balance();
    }
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $rutaEdicion = PublicationsController::routeName('actions-edit', [], true);
    $rutaEdicion = '/' . ltrim(str_contains($rutaEdicion, '://') ? (string) parse_url($rutaEdicion, \PHP_URL_PATH) : $rutaEdicion, '/');
    $rutaEdicion = $prefijoBase !== '' && str_starts_with($rutaEdicion, $prefijoBase) ? substr($rutaEdicion, strlen($prefijoBase)) : $rutaEdicion;
    $cabeceraToken = SessionToken::headerName();

    $prefijo = 'zz-prueba-anexos-' . bin2hex(random_bytes(3));
    $lang = Config::get_default_lang();
    $tablaPublicaciones = PublicationMapper::TABLE;
    $tablaAdjuntos = AttachmentPublicationMapper::TABLE;
    $raizPublicaciones = append_to_path_system((string) get_config('upload_dir'), PublicationsController::UPLOAD_DIR);
    $sufijoPrivado = ProtectedUploads::suffix();
    $temporal = sys_get_temp_dir() . "/{$prefijo}";
    $usuarios = [];
    $publicaciones = [];
    $carpetas = [];

    try {
        //RETORNO-IGNORADO: lo comprueba h1.
        mkdir($temporal, 0700, true);
        $f = [];
        foreach (['a', 'b', 'c'] as $orden => $letra) {
            $f[$letra] = "{$temporal}/zz-anexo-{$letra}.jpg";
            //Un tamaño distinto por letra: tres archivos distintos, que el disco pueda distinguir.
            $lienzo = imagecreatetruecolor(8 + $orden, 8);
            if ($lienzo !== false) {
                //RETORNO-IGNORADO: lo comprueba h1.
                imagejpeg($lienzo, $f[$letra]);
            }
        }
        $f['pdf'] = "{$temporal}/zz-anexo.pdf";
        $listo = file_put_contents($f['pdf'], "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n") !== false;
        $sha = array_map(fn (string $ruta): string => is_file($ruta) ? (string) sha1_file($ruta) : '', $f);
        $check($listo && count(array_filter($sha)) === 4 && count(array_unique($sha)) === 4, 'h1 banco: tres .jpg distintos y un .pdf');
        $subir = fn (string $clave): \CURLFile => new \CURLFile($f[$clave], $clave === 'pdf' ? 'application/pdf' : 'image/jpeg', basename($f[$clave]));

        $u = new UsersModel();
        $u->username = "{$prefijo}-root";
        $u->email = "{$prefijo}-root@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Anexos';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_ROOT;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $root = (int) $u->id;
        $usuarios[] = $root;
        $jwt = UserSessions::issueToken($root);
        $categoria = (int) (PublicationCategoryMapper::uncategorizedCategory()->id ?? 0);

        //Sembrada en la base con una carpeta del terminal: la del alta sería de Apache y su attachments/ no se podría retirar.
        $sembrar = function (string $sufijo) use ($database, $tablaPublicaciones, $prefijo, $lang, $root, $categoria, $raizPublicaciones, &$publicaciones, &$carpetas): int {
            $carpeta = "{$prefijo}-{$sufijo}";
            $disco = append_to_path_system($raizPublicaciones, $carpeta);
            //RETORNO-IGNORADO: lo comprueba h2.
            mkdir("{$disco}/attachments", 0777, true);
            //RETORNO-IGNORADO: lo comprueba h2.
            chmod($disco, 0777);
            //RETORNO-IGNORADO: lo comprueba h2.
            chmod("{$disco}/attachments", 0777);
            $carpetas[] = $disco;
            $ahora = date('Y-m-d H:i:s');
            $database->prepare("INSERT INTO `{$tablaPublicaciones}` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, createdAt, createdBy, status, featured, meta)"
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?)')
                ->execute(["{$prefijo}-{$sufijo}", 'zz-contenido', 'zz-', $root, $categoria, '', '', '', $carpeta, $ahora, $ahora, $root, PublicationMapper::DRAFT, json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
            $id = (int) $database->lastInsertId();
            $publicaciones[$sufijo] = $id;
            return $id;
        };
        $editar = function (int $id, array $extra) use ($base, $rutaEdicion, $cabeceraToken, $jwt, $lang, $root, $categoria, $database, $tablaPublicaciones): array {
            $titulo = (string) $database->query("SELECT title FROM `{$tablaPublicaciones}` WHERE id = {$id}")->fetchColumn();
            $campos = array_merge(['id' => $id, 'lang' => $lang, 'baseLang' => $lang, 'author' => $root, 'title' => $titulo, 'content' => 'zz-contenido', 'category' => $categoria, 'publicDate' => date('d-m-Y'), 'draft' => 'yes'], $extra);
            $handle = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($handle, [
                CURLOPT_URL => $base . $rutaEdicion,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $campos,
                CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwt}"],
            ]);
            $body = curl_exec($handle);
            $datos = is_string($body) ? json_decode($body, true) : null;
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'success' => is_array($datos) ? ($datos['success'] ?? null) : null, 'message' => is_array($datos) ? (string) ($datos['message'] ?? '') : '', 'body' => is_string($body) ? $body : ''];
        };
        $resumen = fn (array $r): string => "HTTP {$r['status']} · " . var_export($r['success'], true) . ' · ' . mb_substr($r['message'] !== '' ? $r['message'] : $r['body'], 0, 200);
        $adjuntos = function (int $publicacion) use ($database, $tablaAdjuntos): array {
            $filas = $database->query("SELECT id, attachmentName, fileLocation, lang FROM `{$tablaAdjuntos}` WHERE publication = {$publicacion} ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            $porId = [];
            foreach ($filas as $fila) {
                $porId[(int) $fila['id']] = $fila;
            }
            return $porId;
        };
        //El archivo de una fila en disco, con o sin el sufijo de lo privado; null si no está.
        $archivo = function (int $publicacion, string $fileLocation) use ($database, $tablaPublicaciones, $raizPublicaciones, $sufijoPrivado): ?string {
            $carpeta = (string) $database->query("SELECT folder FROM `{$tablaPublicaciones}` WHERE id = {$publicacion}")->fetchColumn();
            $ruta = append_to_path_system($raizPublicaciones, "{$carpeta}/attachments/" . basename($fileLocation));
            clearstatcache();
            return is_file($ruta) ? $ruta : (is_file($ruta . $sufijoPrivado) ? $ruta . $sufijoPrivado : null);
        };
        //Lo que la publicación tiene: título, filas de anexos y los archivos de su carpeta con su huella.
        $estado = function (int $publicacion) use ($database, $tablaPublicaciones, $raizPublicaciones, $adjuntos): array {
            $carpeta = (string) $database->query("SELECT folder FROM `{$tablaPublicaciones}` WHERE id = {$publicacion}")->fetchColumn();
            $disco = [];
            clearstatcache();
            foreach (glob(append_to_path_system($raizPublicaciones, "{$carpeta}/attachments") . '/*') ?: [] as $ruta) {
                $disco[basename($ruta)] = (string) sha1_file($ruta);
            }
            ksort($disco);
            return ['titulo' => (string) $database->query("SELECT title FROM `{$tablaPublicaciones}` WHERE id = {$publicacion}")->fetchColumn(), 'adjuntos' => $adjuntos($publicacion), 'disco' => $disco];
        };

        $p1 = $sembrar('p1');
        $p2 = $sembrar('p2');
        $check($p1 > 0 && $p2 > 0 && count(array_filter($carpetas, fn (string $c): bool => is_writable("{$c}/attachments"))) === 2, 'h2 CANARIO: dos publicaciones zz- sembradas, con su carpeta del terminal');

        //──── a · Dos anexos nuevos ───────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[a] Una publicación recibe DOS anexos (attachmentsFile_N + attachmentsName_N)');
        $r = $editar($p1, [
            'attachmentsName_1' => "{$prefijo}-uno",
            'attachmentsFile_1' => $subir('a'),
            'attachmentsName_2' => "{$prefijo}-dos",
            'attachmentsFile_2' => $subir('pdf'),
        ]);
        $filas = $adjuntos($p1);
        $porNombre = [];
        foreach ($filas as $id => $fila) {
            $porNombre[(string) $fila['attachmentName']] = $id;
        }
        $uno = $porNombre["{$prefijo}-uno"] ?? 0;
        $dos = $porNombre["{$prefijo}-dos"] ?? 0;
        $check($r['success'] === true, 'a1 la edición con dos anexos responde success', $resumen($r));
        $check(count($filas) === 2 && $uno > 0 && $dos > 0 && ($filas[$uno]['lang'] ?? '') === $lang && ($filas[$dos]['lang'] ?? '') === $lang, 'a2 hay dos filas, con sus nombres y el idioma editado', json_encode($filas) ?: '');
        $archivoUno = $uno > 0 ? $archivo($p1, (string) $filas[$uno]['fileLocation']) : null;
        $archivoDos = $dos > 0 ? $archivo($p1, (string) $filas[$dos]['fileLocation']) : null;
        $check($archivoUno !== null && $archivoDos !== null && sha1_file($archivoUno) === $sha['a'] && sha1_file($archivoDos) === $sha['pdf'], 'a3 y dos archivos en disco, cada uno el suyo', json_encode($estado($p1)['disco']) ?: '');

        //──── b · Renombrar uno y quitar el otro ──────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[b] Renombrar uno (attachmentsID_N + Name_N, sin archivo) y quitar el otro (attachmentsDelete_M)');
        $ubicacionUno = (string) ($filas[$uno]['fileLocation'] ?? '');
        $r = $editar($p1, [
            'attachmentsID_1' => (string) $uno,
            'attachmentsName_1' => "{$prefijo}-uno-renombrado",
            'attachmentsDelete_1' => (string) $dos,
        ]);
        $filas = $adjuntos($p1);
        $check($r['success'] === true, 'b1 la edición responde success', $resumen($r));
        $check(($filas[$uno]['attachmentName'] ?? '') === "{$prefijo}-uno-renombrado" && ($filas[$uno]['fileLocation'] ?? '') === $ubicacionUno, 'b2 el renombrado cambia de nombre y conserva su ruta', json_encode($filas[$uno] ?? null) ?: '');
        $check($archivoUno !== null && is_file($archivoUno) && sha1_file($archivoUno) === $sha['a'], 'b3 y su archivo sigue en disco, el mismo', (string) $archivoUno);
        $check(!isset($filas[$dos]) && count($filas) === 1, 'b4 DISCRIMINANTE: el quitado ya no está en la tabla', json_encode(array_keys($filas)) ?: '');
        clearstatcache();
        $check($archivoDos !== null && !is_file($archivoDos), 'b5 DISCRIMINANTE: y su archivo ya no está en disco', (string) $archivoDos);

        //──── c · Bajas ajenas y ambiguas ─────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[c] Una baja de un anexo de OTRA publicación (IDOR) y una baja ambigua');
        $r = $editar($p2, ['attachmentsName_1' => "{$prefijo}-ajeno", 'attachmentsFile_1' => $subir('b')]);
        $filasP2 = $adjuntos($p2);
        $ajeno = (int) (array_keys($filasP2)[0] ?? 0);
        $archivoAjeno = $ajeno > 0 ? $archivo($p2, (string) $filasP2[$ajeno]['fileLocation']) : null;
        $check($r['success'] === true && count($filasP2) === 1 && $archivoAjeno !== null && sha1_file($archivoAjeno) === $sha['b'], 'c1 CANARIO: la segunda publicación tiene su anexo, en la tabla y en disco', $resumen($r));
        $antesP1 = $estado($p1);
        $antesP2 = $estado($p2);
        $noExiste = __(PublicationsController::LANG_GROUP, 'El anexo que intenta quitar no existe en esta publicación.');
        $r = $editar($p1, ['title' => "{$prefijo}-p1-cambiado", 'attachmentsDelete_1' => (string) $ajeno]);
        $check($r['success'] === false && str_contains($r['message'], $noExiste), "c2 DISCRIMINANTE: quitar desde la primera el anexo de la segunda se rechaza con «{$noExiste}»", $resumen($r));
        $check($estado($p2) === $antesP2, 'c3 DISCRIMINANTE: la fila y el archivo de la segunda siguen intactos', json_encode($estado($p2)) ?: '');
        $check($estado($p1) === $antesP1, 'c4 DISCRIMINANTE: y la primera no cambia, ni su título', json_encode($estado($p1)) ?: '');
        $r = $editar($p1, ['attachmentsDelete_1' => (string) $uno, 'attachmentsDelete_2' => (string) $ajeno]);
        $check($r['success'] === false && str_contains($r['message'], $noExiste) && $estado($p1) === $antesP1 && $estado($p2) === $antesP2, 'c5 DISCRIMINANTE: una baja propia junto a una ajena: se rechaza TODO, y la propia tampoco se quita', $resumen($r));
        $r = $editar($p1, ['attachmentsID_1' => (string) $ajeno, 'attachmentsName_1' => "{$prefijo}-ajeno-renombrado"]);
        $check($r['success'] === true && ($adjuntos($p2)[$ajeno]['attachmentName'] ?? '') === "{$prefijo}-ajeno" && $estado($p2) === $antesP2 && $estado($p1)['adjuntos'] === $antesP1['adjuntos'], 'c6 DISCRIMINANTE: el id ajeno en attachmentsID_N, sin archivo, guarda sin error, no renombra el de la otra ni crea nada', $resumen($r));
        $ambiguo = __(PublicationsController::LANG_GROUP, 'Un anexo no puede quitarse y conservarse a la vez.');
        $r = $editar($p1, ['attachmentsID_1' => (string) $uno, 'attachmentsName_1' => "{$prefijo}-uno-ambiguo", 'attachmentsDelete_1' => (string) $uno]);
        $check($r['success'] === false && str_contains($r['message'], $ambiguo), "c7 DISCRIMINANTE: el mismo id en attachmentsID_N y en attachmentsDelete_M se rechaza con «{$ambiguo}»", $resumen($r));
        $check($estado($p1) === $antesP1, 'c8 y no se borra ni se renombra nada', json_encode($estado($p1)) ?: '');

        //──── d · El protocolo de siempre ─────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[d] Subir uno nuevo en la edición y sustituir el archivo de uno existente');
        $r = $editar($p1, ['attachmentsName_1' => "{$prefijo}-tres", 'attachmentsFile_1' => $subir('c')]);
        $filas = $adjuntos($p1);
        $tres = (int) (array_values(array_diff(array_keys($filas), [$uno]))[0] ?? 0);
        $archivoTres = $tres > 0 ? $archivo($p1, (string) $filas[$tres]['fileLocation']) : null;
        $check($r['success'] === true && count($filas) === 2 && ($filas[$tres]['attachmentName'] ?? '') === "{$prefijo}-tres" && $archivoTres !== null && sha1_file($archivoTres) === $sha['c'], 'd1 uno nuevo (File_N + Name_N) crea su fila y su archivo', $resumen($r));
        $r = $editar($p1, ['attachmentsID_1' => (string) $uno, 'attachmentsName_1' => "{$prefijo}-uno-renombrado", 'attachmentsFile_1' => $subir('pdf')]);
        $filas = $adjuntos($p1);
        $nuevoUno = isset($filas[$uno]) ? $archivo($p1, (string) $filas[$uno]['fileLocation']) : null;
        $check($r['success'] === true && count($filas) === 2 && ($filas[$uno]['fileLocation'] ?? '') !== $ubicacionUno && $nuevoUno !== null && sha1_file($nuevoUno) === $sha['pdf'], 'd2 sustituir (ID_N + File_N + Name_N) conserva la fila y cambia su archivo por el subido', $resumen($r) . ' · ' . json_encode($filas[$uno] ?? null));
        clearstatcache();
        $check($archivoUno !== null && !is_file($archivoUno), 'd3 y el archivo anterior ya no está en disco', (string) $archivoUno);
        $check($archivoTres !== null && is_file($archivoTres) && ($filas[$tres]['attachmentName'] ?? '') === "{$prefijo}-tres", 'd4 el otro anexo no se toca');

        //Una subida que falla tras validar (carpeta sin escritura) no puede dejar aplicada la baja del mismo envío.
        $antesG = $estado($p1);
        $carpetaG = "{$carpetas[0]}/attachments";
        chmod($carpetaG, 0555); //RETORNO-IGNORADO: si no quita la escritura, la subida pasa y g1 falla
        try {
            $r = $editar($p1, ['attachmentsDelete_1' => (string) $tres, 'attachmentsName_1' => "{$prefijo}-g", 'attachmentsFile_1' => $subir('b')]);
        } finally {
            chmod($carpetaG, 0777); //RETORNO-IGNORADO: si no la devuelve, la limpieza no puede borrar y z1 lo ve
        }
        $check($r['success'] !== true && $estado($p1) === $antesG, 'g1 DISCRIMINANTE: la subida del mismo envío falla a mitad: la baja no se aplica, ni la fila ni el archivo', $resumen($r) . ' · ' . json_encode($estado($p1)));

        //Un anexo nuevo con el título de otro: la subida sobrescribe, así que cada uno necesita su nombre en disco.
        $r = $editar($p1, ['attachmentsName_1' => "{$prefijo}-tres", 'attachmentsFile_1' => $subir('a')]);
        $filas = $adjuntos($p1);
        $mismoTitulo = array_values(array_filter($filas, fn (array $fila): bool => $fila['attachmentName'] === "{$prefijo}-tres"));
        $archivoTresH = $archivo($p1, (string) ($filas[$tres]['fileLocation'] ?? ''));
        $check($r['success'] === true && count($mismoTitulo) === 2 && $mismoTitulo[0]['fileLocation'] !== $mismoTitulo[1]['fileLocation'] && $archivoTresH !== null && sha1_file($archivoTresH) === $sha['c'], 'h3 DISCRIMINANTE: un anexo nuevo con el título de otro no pisa su archivo: cada uno el suyo', $resumen($r) . ' · ' . json_encode($mismoTitulo));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            foreach ($publicaciones as $id) {
                $database->exec("DELETE FROM `{$tablaAdjuntos}` WHERE publication = " . (int) $id);
                //Las aprobaciones, si el módulo las creó; sin la tabla no hay nada que quitar.
                try {
                    $database->prepare('DELETE FROM `' . \SystemApprovals\Mappers\SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([$tablaPublicaciones, (string) $id]);
                } catch (\Throwable) {
                }
                $database->exec("DELETE FROM `{$tablaPublicaciones}` WHERE id = " . (int) $id);
            }
            foreach (array_merge($carpetas, [$temporal]) as $carpeta) {
                if (!is_dir($carpeta)) {
                    continue;
                }
                $recorrido = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($carpeta, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($recorrido as $entrada) {
                    if ($entrada instanceof \SplFileInfo) {
                        //RETORNO-IGNORADO: lo comprueba z2.
                        $entrada->isDir() ? rmdir($entrada->getPathname()) : unlink($entrada->getPathname());
                    }
                }
                //RETORNO-IGNORADO: lo comprueba z2.
                rmdir($carpeta);
            }
            foreach ($usuarios as $id) {
                $perfiles = UserProfileMapper::model();
                $perfiles->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $perfiles->delete(['belongsTo' => $id])->execute();
            }
            $modeloUsuarios = UsersModel::model();
            $modeloUsuarios->resetAll();
            //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
            $modeloUsuarios->delete(new WhereSegment([WhereItem::like('username', "{$prefijo}%")]))->execute();
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $quedan = (int) $database->query("SELECT COUNT(*) FROM `{$tablaPublicaciones}` WHERE title LIKE " . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        foreach ($publicaciones as $id) {
            $quedan += (int) $database->query("SELECT COUNT(*) FROM `{$tablaAdjuntos}` WHERE publication = " . (int) $id)->fetchColumn();
        }
        $check($quedan === 0, 'z1 no queda ninguna publicación, anexo ni usuario de la prueba', "quedan {$quedan}");
        clearstatcache();
        $restos = array_filter(array_merge($carpetas, [$temporal]), fn (string $ruta): bool => file_exists($ruta));
        $check($restos === [], 'z2 no quedan carpetas de la prueba ni el temporal', implode(', ', $restos));
    }

    return $balance();

})->setDescription('El campo de anexos: AttachmentsPayload lee como el parser anterior y sus bajas solo con enteros sin repetir; la pieza pinta data-image/data-file, escapa y lleva «Quitar» solo con removable; y en Publications, por HTTP, se añaden, renombran, sustituyen y quitan anexos (fila y archivo), y una baja de un anexo de otra publicación, o la de uno que también se conserva, rechaza la edición entera sin tocar nada.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
