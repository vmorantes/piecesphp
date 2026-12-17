<?php

//El explorador de archivos del editor enriquecido: sus URL las da el servidor, no las arma el navegador (armadas a mano
//perdían el prefijo admin/ y daban 404 desde v6.3.0). Por HTTP, como root; siembra un usuario zz- y lo retira.
//@areas src/app/classes/PiecesPHP/FileManager/

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;

CliActions::make('unit-tests:core/rich-editor-file-manager-urls', function ($args) {

    echoTerminal("\e[33m[TEST:RichEditorFileManagerUrls] El explorador del editor enriquecido abre: el servidor da sus URL\e[39m");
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

    //─── a · El adaptador no arma las URL ─────────────────────────────────────────────────────────────
    echoTerminal('[a] El adaptador lee las URL del servidor y no las arma');
    $rutaJs = 'statics/core/own-plugins/RichEditorAdapterComponent.js';
    $leido = @file_get_contents(basepath($rutaJs));
    $js = is_string($leido) ? $leido : '';
    if ($check($js !== '', 'a1 se puede leer ' . $rutaJs)) {
        $check(!str_contains($js, 'filemanager/rich-editor'), 'a2 no hay una ruta del explorador escrita en el adaptador');
        $check(str_contains($js, 'richEditorFileManagerURLs'), 'a3 y lee la configuración que manda el servidor');
        //El adaptador de subida (JS, sin navegador): cada línea frena una avería real del editor con el gestor en dos capas.
        $check(preg_match('/if \(fileManagerConfigURL\.length === 0\) \{\s*toolbarOptions = [^\n]*filter\(\(item\) => item !== \'imageUpload\'\)/', $js) === 1, 'a4 DISCRIMINANTE: sin URL del conector se quita imageUpload de la barra');
        $check(preg_match('/postRequest\(uploadURL, formUploadData, \{ \'X-elFinder-CSRF\': token \}\)/', $js) === 1, 'a5 DISCRIMINANTE: la subida manda el token en X-elFinder-CSRF');
        $check(preg_match('/if \(!retried && response !== null && typeof response == \'object\' && response\.csrfReload === true\) \{\s*requestCSRFToken\(token\)\.then\(newToken => send\(newToken, true\)/', $js) === 1, 'a6 DISCRIMINANTE: con csrfReload se pide otro token y se repite UNA vez (retried)');
        $posSinURL = strpos($js, "if (fileManagerConfigURL.length === 0) {\n\t\t\t\thandleError(");
        $posPeticion = strpos($js, 'postRequest(uploadURL');
        $check($posSinURL !== false && $posPeticion !== false && $posSinURL < $posPeticion, 'a7 DISCRIMINANTE: sin URL del conector rechaza antes de cualquier petición');
        $inicioTexto = strpos($js, 'function uploadErrorText');
        $textoAviso = $inicioTexto !== false ? substr($js, $inicioTexto, 1600) : '';
        $posMensaje = strpos($textoAviso, 'response.message');
        $posError = strpos($textoAviso, 'response.error');
        $check($posMensaje !== false && $posError !== false && $posMensaje < $posError, 'a9 DISCRIMINANTE: el aviso mira response.message antes que response.error (el 401 no dice RESTRICTED_AREA)');
        $inicioAviso = strpos($js, 'function elFinderErrorText');
        $finAviso = strpos($js, 'function UploadAdapter');
        $aviso = $inicioAviso !== false && $finAviso !== false && $finAviso > $inicioAviso ? substr($js, $inicioAviso, $finAviso - $inicioAviso) : '';
        $check($aviso !== '' && !str_contains($aviso, 'JSON.stringify') && str_contains($aviso, 'escapeNoticeText(text)'), 'a8 DISCRIMINANTE: el aviso es texto escapado y nunca un JSON.stringify');
        //El explorador con una imagen seleccionada: imageInsert está deshabilitado y el modal se cerraba sin insertar ni avisar.
        $inicioInsertar = strpos($js, 'function insertImages');
        $finInsertar = strpos($js, 'function insertLink');
        $insertar = $inicioInsertar !== false && $finInsertar !== false && $finInsertar > $inicioInsertar ? substr($js, $inicioInsertar, $finInsertar - $inicioInsertar) : '';
        $posDetras = strpos($insertar, 'writer.setSelection(writer.createPositionAfter(selectedElement))');
        $posEjecuta = strpos($insertar, "editorInstance.execute('imageInsert'");
        $check(preg_match('/if \(selectedElement !== null && model\.schema\.isObject\(selectedElement\)\) \{\s*writer\.setSelection\(writer\.createPositionAfter\(selectedElement\)\)\s*imgCmd\.refresh\(\)/', $insertar) === 1 && $posDetras !== false && $posEjecuta !== false && $posDetras < $posEjecuta, 'a10 DISCRIMINANTE: con un widget seleccionado, la selección pasa detrás de él antes de insertar');
        $textoPosicion = 'No se puede insertar la imagen en esta posición del texto.';
        $check(preg_match('/if \(imgCmd\.isEnabled\) \{\s*editorInstance\.execute\(\'imageInsert\'[^\n]*\n\s*inserted = true/', $insertar) === 1 && preg_match('/if \(!inserted\) \{\s*errorMessage\([^\n]*' . preg_quote($textoPosicion, '/') . '/', $insertar) === 1 && str_contains($js, "'{$textoPosicion}': 'The image cannot be inserted at this position in the text.'"), 'a11 DISCRIMINANTE: si aun así no se puede insertar, un aviso traducido (nunca un cierre mudo)');
        //Un escuchador por apertura sin retirar el anterior insertaba la elección una vez más por cada apertura previa.
        $inicioExplorador = strpos($js, 'function explorerHandler');
        $finExplorador = strpos($js, 'function fileManagerModalCreate');
        $explorador = $inicioExplorador !== false && $finExplorador !== false && $finExplorador > $inicioExplorador ? substr($js, $inicioExplorador, $finExplorador - $inicioExplorador) : '';
        $posRetiraAnterior = strpos($explorador, "if (explorerMessageListener !== null) {\n\t\t\t\twindow.removeEventListener('message', explorerMessageListener, false)");
        $posAnade = strpos($explorador, "window.addEventListener('message', explorerMessageListener, false)");
        $check($explorador !== '' && preg_match('/addEventListener\(\s*[\'"]message[\'"]\s*,\s*(function|\()/', $explorador) === 0 && substr_count($explorador, 'addEventListener(') === 1 && $posRetiraAnterior !== false && $posAnade !== false && $posRetiraAnterior < $posAnade && preg_match('/ckeditorSelection\) \{\s*window\.removeEventListener\(\'message\', explorerMessageListener, false\)/', $explorador) === 1, 'a14 DISCRIMINANTE: el explorador deja un solo escuchador de la elección (retira el anterior y se retira al elegir)');
        //La elección solo se acepta del iframe del explorador de esa instancia y del mismo origen.
        $posIframe = strpos($explorador, "const explorerIframe = fileManagerModal.find('#fileManagerIframe').get(0) || null");
        $posFiltro = strpos($explorador, 'if (event.origin !== window.location.origin || explorerIframe === null || event.source !== explorerIframe.contentWindow) {');
        $posSeleccion = strpos($explorador, 'event.data.ckeditorSelection');
        $check($posIframe !== false && $posFiltro !== false && $posSeleccion !== false && $posIframe < $posFiltro && $posFiltro < $posSeleccion && preg_match('/explorerIframe\.contentWindow\) \{\s*return\s*\}/', $explorador) === 1, 'a15 DISCRIMINANTE: el escuchador ignora los mensajes de otro origen o de otra ventana que no sea su iframe');
        $iframeJs = @file_get_contents(basepath('app/classes/PiecesPHP/FileManager/Statics/js/file-manager-rich-editor.js'));
        $check(is_string($iframeJs) && str_contains($iframeJs, 'parentWindow.postMessage({ ckeditorSelection: true, fileURL: fileURL }, window.location.origin)') && !str_contains($iframeJs, "'*')"), 'a16 DISCRIMINANTE: el explorador entrega la elección solo a su mismo origen');
    }
    //La frase fija del conector al rechazar el token (va detrás de errPerm, sin clave propia) se traduce como las err*.
    $fraseConector = 'Invalid request. Please reload.';
    $conector = @file_get_contents(basepath('vendor/studio-42/elfinder/php/elFinderConnector.class.php'));
    $check(is_string($conector) && str_contains($conector, "'{$fraseConector}'"), 'a12 CANARIO: el conector de elFinder sigue enviando «' . $fraseConector . '»');
    $diccionario = @include basepath('app/classes/PiecesPHP/FileManager/lang/default.php');
    $traduccion = is_array($diccionario) && is_string($diccionario[$fraseConector] ?? null) ? $diccionario[$fraseConector] : '';
    $check($traduccion !== '' && $traduccion !== $fraseConector, 'a13 DISCRIMINANTE: filemanager-lang la traduce (lang/default.php)', $traduccion);
    echoTerminal(' ');

    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que la pantalla de respaldos.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    $database = (new BaseModel())->getDatabase();
    if (!$check($base !== '' && $database !== null, 'p1 hay una base HTTP para pedir y conexión a la base', $base)) {
        return $balance();
    }
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $cabeceraToken = SessionToken::headerName();
    $camino = function (string $url) use ($prefijoBase): string {
        $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $pedir = function (string $path, string $jwt) use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($path, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwt}"],
        ]);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };

    $prefijo = 'zz-prueba-explorador-' . bin2hex(random_bytes(3));
    $usuarios = [];

    try {
        $root = new UsersModel();
        $root->username = "{$prefijo}-root";
        $root->email = "{$prefijo}-root@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $root->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $root->firstname = 'Zz';
        $root->secondname = '';
        $root->firstLastname = 'Explorador';
        $root->secondLastname = '';
        $root->type = UsersModel::TYPE_USER_ROOT;
        $root->status = UsersModel::STATUS_USER_ACTIVE;
        $root->failedAttempts = 0;
        $root->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $root->createdAt = new \DateTime();
        $root->modifiedAt = $root->createdAt;
        $root->save();
        $usuarios[] = (int) $root->id;
        $jwt = UserSessions::issueToken((int) $root->id);

        //─── b · El servidor las manda y responden ────────────────────────────────────────────────────
        echoTerminal('[b] Una pantalla del panel lleva las dos URL, y las dos responden');
        $panel = $pedir($camino(AdminPanelController::routeName('', [], true)), $jwt);
        $frente = preg_match('/<meta\s+name="front-configurations"\s+value="([^"]*)"/', $panel['body'], $m) === 1
            ? json_decode((string) base64_decode($m[1]), true) : null;
        $check($panel['status'] === 200 && is_array($frente), 'b1 CANARIO: el panel responde y trae su configuración de frente', "HTTP {$panel['status']}");
        $urls = is_array($frente) && is_array($frente['richEditorFileManagerURLs'] ?? null) ? $frente['richEditorFileManagerURLs'] : [];
        if (!\PiecesPHP\FileManager\FileManagerRoutes::RICH_EDITOR_ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m b2, b3: esta instalación tiene la capa del editor del gestor de archivos apagada (FileManagerRoutes::RICH_EDITOR_ENABLE).");
        } else {
            foreach (['explorer' => 'filemanager-rich-editor', 'configuration' => 'filemanager-configuration-rich-editor'] as $clave => $sufijo) {
                $url = is_string($urls[$clave] ?? null) ? $urls[$clave] : '';
                $check($url !== '', "b2 richEditorFileManagerURLs.{$clave} viene del servidor", (string) json_encode($urls));
                if ($url !== '') {
                    $respuesta = $pedir($camino($url), $jwt);
                    $check($respuesta['status'] === 200, "b3 y {$clave} responde 200 (la ruta {$sufijo})", "HTTP {$respuesta['status']} · " . $camino($url));
                }
            }
        }
    } catch (\Throwable $e) {
        $check(false, 'la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        foreach ($usuarios as $id) {
            $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
            $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            $database->prepare("DELETE FROM `system_approvals_elements` WHERE referenceTable = ? AND referenceValue = ?")->execute([UsersModel::TABLE, (string) $id]);
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$id]);
        }
        $quedan = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedan === 0, 'z1 no queda el usuario de la prueba', "usuarios {$quedan}");
    }

    //H686 (4): el editor enseña los avisos de elFinder con el grupo filemanager-lang; en inglés salían en español.
    echoTerminal(' ');
    echoTerminal('[c] Los avisos del gestor, en inglés');
    $carpetaLang = basepath('app/classes/PiecesPHP/FileManager/lang');
    $base = require $carpetaLang . '/default.php';
    $ingles = require $carpetaLang . '/en.php';
    $faltan = [];
    foreach ($base as $clave => $texto) {
        $traducido = $ingles[$clave] ?? null;
        $cuentaBase = preg_match_all('/\$\d/', (string) $texto, $marcasBase);
        $cuentaIngles = preg_match_all('/\$\d/', (string) $traducido, $marcasIngles);
        if (!is_string($traducido) || trim($traducido) === '' || $cuentaBase !== $cuentaIngles || $marcasBase[0] !== $marcasIngles[0]) {
            $faltan[] = $clave;
        }
    }
    $check(count($base) > 0 && $faltan === [], 'c1 DISCRIMINANTE: cada aviso de elFinder de default.php tiene su inglés en en.php, con los mismos $1, $2…', implode(', ', array_slice($faltan, 0, 12)) . (count($faltan) > 12 ? ' (+' . (count($faltan) - 12) . ')' : ''));

    return $balance();

})->setDescription('El explorador de archivos del editor enriquecido: el servidor da sus dos URL (con su prefijo admin/) y responden; el adaptador no las arma. Por HTTP, como root.')->setEffects([CliActions::EFFECT_DATABASE])->register();
