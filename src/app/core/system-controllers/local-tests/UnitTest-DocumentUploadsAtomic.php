<?php

//El archivo y la imagen de un documento se guardan con su fila o no se guarda nada: en cada caso, qué queda en disco, qué
//dice la fila y qué se sirve. Por HTTP con un servidor propio. Escribe un usuario, un tipo y documentos zz-agente-dua-*, y los retira.
//@areas src/app/classes/Documents/
//@requires-module Documents\DocumentsRoutes
//@requires-module Forms\DocumentTypes\DocumentTypesRoutes

use Documents\Controllers\DocumentsController;
use Documents\Mappers\DocumentsMapper;
use EventsLog\Mappers\LogsMapper;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Forms\FormUploadHandler;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/document-uploads-atomic', function ($args) {

    echoTerminal("\e[33m[TEST:DocumentUploadsAtomic] Los archivos de un documento, con su fila o nada\e[39m");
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

    $database = (new BaseModel())->getDatabase();
    if (!$check($database !== null, 'c0 hay conexión a la base')) {
        return $balance();
    }

    $familia = 'zz-agente-dua-';
    $prefijo = $familia . bin2hex(random_bytes(3));
    $temporal = sys_get_temp_dir() . '/' . $prefijo;
    $lang = Config::get_default_lang();
    $ahora = date('Y-m-d H:i:s');
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $tabla = DocumentsMapper::TABLE;
    $usuario = null;
    $tipo = null;
    $proceso = null;
    $raizDocumentos = append_to_path_system((string) get_config('upload_dir'), DocumentsController::UPLOAD_DIR);
    $urlDocumentos = trim(str_replace(base_url(), '', append_to_url((string) get_config('upload_dir_url'), DocumentsController::UPLOAD_DIR)), '/');
    $sufijoPrivado = ProtectedUploads::suffix();
    $carpetasDeDocumentos = fn (): array => glob("{$raizDocumentos}/*", \GLOB_ONLYDIR) ?: [];
    $carpetasPropias = [];

    try {
        if (!mkdir("{$temporal}/sesiones", 0700, true)) {
            throw new \RuntimeException('No se pudo crear el temporal.');
        }
        //Las muestras: cada una con su contenido, para saber por la huella cuál quedó.
        $muestra = [];
        foreach (['pdf1', 'pdf2', 'pdf3'] as $nombre) {
            $muestra[$nombre] = "{$temporal}/{$nombre}";
            if (file_put_contents($muestra[$nombre], "%PDF-1.4\n{$prefijo} {$nombre}\n") === false) {
                throw new \RuntimeException("No se pudo escribir {$nombre}.");
            }
        }
        foreach (['jpg1' => 10, 'jpg2' => 120, 'jpg3' => 230] as $nombre => $tono) {
            $lienzo = imagecreatetruecolor(16, 16);
            $color = $lienzo !== false ? imagecolorallocate($lienzo, $tono, $tono, $tono) : false;
            $muestra[$nombre] = "{$temporal}/{$nombre}";
            if ($lienzo === false || $color === false || !imagefill($lienzo, 0, 0, $color) || !imagejpeg($lienzo, $muestra[$nombre])) {
                throw new \RuntimeException("No se pudo dibujar {$nombre}.");
            }
        }
        $muestra['mala'] = "{$temporal}/mala";
        if (file_put_contents($muestra['mala'], '<html><body>zz</body></html>') === false) {
            throw new \RuntimeException('No se pudo escribir la mala.');
        }
        $huellas = array_map(fn (string $archivo): string => (string) md5_file($archivo), $muestra);
        $check(count(array_unique($huellas)) === count($muestra), 'c1 CANARIO: cada muestra tiene su propia huella');

        $u = new UsersModel();
        $u->username = "{$prefijo}-root";
        $u->email = "{$prefijo}-root@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Subidas';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_ROOT;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuario = (int) $u->id;
        $meta = json_encode(['baseLang' => $lang, 'langData' => new \stdClass]);
        $database->prepare('INSERT INTO `' . DocumentTypesMapper::TABLE . '` (documentTypeName, folder, status, createdAt, createdBy, meta) VALUES (?, ?, 1, ?, ?, ?)')->execute(["{$prefijo}-tipo", "{$prefijo}-tipo", $ahora, $usuario, $meta]);
        $tipo = (int) $database->lastInsertId();

        $sonda = stream_socket_server('tcp://127.0.0.1:0');
        if ($sonda === false) {
            throw new \RuntimeException('Sin puerto libre.');
        }
        $puerto = (int) substr((string) strrchr((string) stream_socket_get_name($sonda, false), ':'), 1);
        //RETORNO-IGNORADO: la sonda solo servía para que el sistema diera un puerto.
        fclose($sonda);
        $raiz = rtrim(str_replace('\\', '/', basepath('')), '/');
        //Con un nombre con punto, el servidor de PHP da la URL como SCRIPT_NAME y la aplicación deduce mal su base: se le corrige.
        if (file_put_contents("{$temporal}/router.php", "<?php\n\$_SERVER['SCRIPT_NAME'] = \$_SERVER['PHP_SELF'] = '/index.php';\nrequire " . var_export("{$raiz}/index.php", true) . ";\n") === false) {
            throw new \RuntimeException('No se pudo escribir el enrutador.');
        }
        //Con ARRAY, sin shell intermedio: proc_terminate() mata al servidor. Las subidas quedan de este usuario.
        $proceso = proc_open([PHP_BINARY, '-d', "session.save_path={$temporal}/sesiones", '-S', "127.0.0.1:{$puerto}", '-t', $raiz, "{$temporal}/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias);
        $vivo = false;
        for ($espera = 0; $espera < 100 && !$vivo; $espera++) {
            $conexion = @fsockopen('127.0.0.1', $puerto, $errno, $errstr, 0.2);
            $vivo = $conexion !== false;
            if ($conexion === false) {
                usleep(50000);
            } else {
                //RETORNO-IGNORADO: solo se preguntaba si el puerto responde.
                fclose($conexion);
            }
        }
        if (!$check($vivo, 'c2 CANARIO: el servidor propio escucha')) {
            throw new \RuntimeException('Sin servidor propio no hay subida real.');
        }
        set_config('current_user', (object) ['id' => $usuario]);
        set_config('pcsphp_current_user_stored', null);
        //RETORNO-IGNORADO: fija el usuario de la prueba, el que da permiso a routeName().
        getLoggedFrameworkUser(true);
        $token = UserSessions::issueToken($usuario);
        $prefijoCli = rtrim((string) parse_url(baseurl(), \PHP_URL_PATH), '/');
        $prepara = function (string $url, ?array $campos = null) use ($puerto, $token, $prefijoCli): \CurlHandle {
            $ruta = (string) parse_url($url, \PHP_URL_PATH);
            $ruta = '/' . ltrim($prefijoCli !== '' && str_starts_with($ruta, $prefijoCli) ? substr($ruta, strlen($prefijoCli)) : $ruta, '/');
            $handle = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($handle, [
                CURLOPT_URL => "http://127.0.0.1:{$puerto}{$ruta}",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => array_merge([SessionToken::headerName() . ": {$token}"], $campos !== null ? ['X-Requested-With: XMLHttpRequest'] : []),
            ] + ($campos !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $campos] : []));
            return $handle;
        };
        $lee = function (\CurlHandle $handle, string $body): array {
            $json = json_decode($body, true);
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'success' => is_array($json) ? ($json['success'] ?? null) : null, 'message' => is_array($json) ? (string) ($json['message'] ?? '') : ''];
        };
        $peticion = function (string $url, ?array $campos = null) use ($prepara, $lee): array {
            $handle = $prepara($url, $campos);
            $body = curl_exec($handle);
            return $lee($handle, is_string($body) ? $body : '');
        };
        $resumen = fn (array $r): string => "HTTP {$r['status']} " . mb_substr($r['message'] !== '' ? $r['message'] : strip_tags($r['body']), 0, 160);
        $sube = fn (string $cual, string $nombre): \CURLFile => new \CURLFile($muestra[$cual], 'application/octet-stream', $nombre);
        $cuerpo = fn (string $nombre, array $mas = []): array => $mas + ['lang' => $lang, 'documentType' => $tipo, 'documentName' => "{$prefijo}-{$nombre}", 'description' => 'zz'];
        $rutaAlta = DocumentsController::routeName('actions-add', [], true);
        $rutaEdicion = DocumentsController::routeName('actions-edit', [], true);
        //Más de lo que cabe en la columna: la base rechaza la escritura cuando los archivos ya se subieron.
        $noCabe = str_repeat('z', 70000);

        $fila = fn (int $id): array => (array) ($database->query("SELECT * FROM `{$tabla}` WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC) ?: []);
        $idDe = fn (string $nombre): int => (int) $database->query("SELECT id FROM `{$tabla}` WHERE documentName = " . $database->quote("{$prefijo}-{$nombre}"))->fetchColumn();
        $cual = fn (string|false $huella): string => (string) (array_search($huella, $huellas, true) ?: '?');
        //Qué hay en la carpeta (nombre público => qué muestra es) y qué sirve cada ruta de la fila.
        $enDisco = function (array $fila) use ($raizDocumentos, $sufijoPrivado, $cual): array {
            $archivos = [];
            //También lo oculto: así se llama lo apartado mientras se guarda.
            foreach (glob("{$raizDocumentos}/{$fila['folder']}/{,.}*", \GLOB_BRACE) ?: [] as $archivo) {
                if (is_file($archivo)) {
                    $archivos[basename($archivo, $sufijoPrivado)] = $cual(md5_file($archivo));
                }
            }
            ksort($archivos);
            return $archivos;
        };
        $servido = function (array $fila) use ($peticion, $cual): array {
            $servidos = [];
            foreach (['document', 'documentImage'] as $campo) {
                $ruta = (string) $fila[$campo];
                $r = $ruta !== '' ? $peticion($ruta) : null;
                $servidos[$campo] = $r === null ? '' : ($r['status'] === 200 ? $cual(md5($r['body'])) : "HTTP {$r['status']}");
            }
            return $servidos;
        };
        $foto = fn (int $id): array => ['fila' => $fila($id), 'disco' => $enDisco($fila($id)), 'servido' => $servido($fila($id))];
        $dice = fn (array $foto): string => (string) json_encode(['disco' => $foto['disco'], 'fila' => [basename((string) $foto['fila']['document']), basename((string) $foto['fila']['documentImage'])], 'servido' => array_values($foto['servido'])], \JSON_UNESCAPED_SLASHES);
        //Un documento con doc.pdf (pdf1) e imagen.jpg (jpg1), por el alta de verdad.
        $crea = function (string $nombre) use ($peticion, $rutaAlta, $cuerpo, $sube, $idDe, $foto): array {
            $r = $peticion($rutaAlta, $cuerpo($nombre, ['document' => $sube('pdf1', 'doc.pdf'), 'documentImage' => $sube('jpg1', 'imagen.jpg')]));
            $id = $idDe($nombre);
            if ($r['success'] !== true || $id < 1) {
                throw new \RuntimeException("El alta de {$nombre} falló: " . mb_substr($r['body'], 0, 200));
            }
            return [$id, $foto($id)];
        };
        $intacto = function (string $caso, int $id, array $antes, array $r) use ($check, $foto, $dice, $resumen): void {
            $despues = $foto($id);
            echoTerminal("   [MEDIDA] {$dice($despues)}");
            $check($r['success'] === false, "{$caso}: se rechaza", $resumen($r));
            $check($despues['disco'] === $antes['disco'], "{$caso}: en disco, lo de antes y nada más", $dice($despues));
            $check($despues['fila'] === $antes['fila'], "{$caso}: la fila no cambia", $dice($despues));
            $check($despues['servido'] === $antes['servido'] && array_values($despues['servido']) === ['pdf1', 'jpg1'], "{$caso}: se sirve lo que dice la fila", $dice($despues));
        };
        $queda = function (string $caso, int $id, array $r, array $disco, array $servido) use ($check, $foto, $dice, $resumen): void {
            $despues = $foto($id);
            echoTerminal("   [MEDIDA] {$dice($despues)}");
            $check($r['success'] === true, "{$caso}: se guarda", $resumen($r));
            $check($despues['disco'] === $disco, "{$caso}: en disco, lo esperado y nada más", $dice($despues));
            $check(array_values($despues['servido']) === $servido, "{$caso}: se sirve lo que dice la fila", $dice($despues));
        };

        echoTerminal('[a] El alta: con su fila, o ni archivo ni carpeta');
        [$id, $inicial] = $crea('alta');
        $check($inicial['disco'] === ['doc.pdf' => 'pdf1', 'imagen.jpg' => 'jpg1'] && $inicial['servido'] === ['document' => 'pdf1', 'documentImage' => 'jpg1'], 'a1 CANARIO: las dos buenas quedan en disco, en la fila y se sirven', $dice($inicial));
        $altasMalas = [
            'a2 archivo bueno e imagen mala' => ['document' => $sube('pdf1', 'doc.pdf'), 'documentImage' => $sube('mala', 'imagen.jpg')],
            'a3 archivo malo e imagen buena' => ['document' => $sube('mala', 'doc.pdf'), 'documentImage' => $sube('jpg1', 'imagen.jpg')],
            'a4 sin el archivo obligatorio y con imagen buena' => ['documentImage' => $sube('jpg1', 'imagen.jpg')],
            'a5 las dos buenas y la base falla al guardar' => ['document' => $sube('pdf1', 'doc.pdf'), 'documentImage' => $sube('jpg1', 'imagen.jpg'), 'description' => $noCabe],
        ];
        foreach ($altasMalas as $caso => $campos) {
            $antes = $carpetasDeDocumentos();
            $r = $peticion($rutaAlta, $cuerpo('alta-mala', $campos));
            $nuevas = array_values(array_diff($carpetasDeDocumentos(), $antes));
            $carpetasPropias = array_merge($carpetasPropias, $nuevas);
            $restos = array_merge(...array_map(fn (string $carpeta): array => array_map('basename', glob("{$carpeta}/*") ?: []), $nuevas));
            echoTerminal('   [MEDIDA] carpetas nuevas ' . count($nuevas) . ', archivos ' . json_encode($restos) . ', filas ' . ($idDe('alta-mala') > 0 ? 1 : 0));
            $check($r['success'] === false && $idDe('alta-mala') === 0, "{$caso}: se rechaza y no hay fila", $resumen($r));
            $check($nuevas === [], "{$caso}: ni archivo ni carpeta", (string) json_encode($restos));
        }
        $r = $peticion($rutaAlta, $cuerpo('alta-iguales', ['document' => $sube('jpg2', 'igual.jpg'), 'documentImage' => $sube('jpg1', 'igual.jpg')]));
        $queda('a6 el archivo y la imagen con el mismo nombre', $idDe('alta-iguales'), $r, ['igual.jpg' => 'jpg2', 'igual_2.jpg' => 'jpg1'], ['jpg2', 'jpg1']);
        echoTerminal('');

        echoTerminal('[b] La edición que no se guarda deja todo como estaba');
        [$id, $antes] = $crea('edita');
        $edita = fn (array $campos): array => $peticion($rutaEdicion, $cuerpo('edita', $campos + ['id' => $id]));
        //La fecha de la carpeta cambia con solo mover y quitar un archivo: así se ve que ni se llegó a mover.
        $carpeta = "{$raizDocumentos}/{$antes['fila']['folder']}";
        $fechada = mktime(0, 0, 0, 1, 1, 2020);
        $check($fechada !== false && touch($carpeta, $fechada), 'b0 CANARIO: la carpeta queda con una fecha conocida');
        $fecha = function () use ($carpeta): int {
            clearstatcache(true, $carpeta);
            return (int) filemtime($carpeta);
        };
        $intacto('b1 archivo bueno e imagen mala', $id, $antes, $edita(['document' => $sube('pdf2', 'nuevo.pdf'), 'documentImage' => $sube('mala', 'nueva.jpg')]));
        $check($fecha() === $fechada, 'b1 archivo bueno e imagen mala: no se llegó a mover nada', date('Y-m-d H:i:s', $fecha()));
        $intacto('b2 archivo malo e imagen buena', $id, $antes, $edita(['document' => $sube('mala', 'nuevo.pdf'), 'documentImage' => $sube('jpg2', 'nueva.jpg')]));
        $intacto('b3 las dos buenas y la base falla al guardar', $id, $antes, $edita(['document' => $sube('pdf2', 'nuevo.pdf'), 'documentImage' => $sube('jpg2', 'nueva.jpg'), 'description' => $noCabe]));
        $check($fecha() !== $fechada, 'b3 CANARIO: aquí sí se movió, y la fecha lo dice');
        $intacto('b4 los mismos nombres que los vigentes y la base falla', $id, $antes, $edita(['document' => $sube('pdf2', 'doc.pdf'), 'documentImage' => $sube('jpg2', 'imagen.jpg'), 'description' => $noCabe]));
        $intacto('b5 el mismo nombre que el vigente y la imagen mala', $id, $antes, $edita(['document' => $sube('pdf2', 'doc.pdf'), 'documentImage' => $sube('mala', 'imagen.jpg')]));
        //Una carpeta con el nombre en disco de la imagen: el segundo movimiento falla con el primero ya hecho.
        $estorbo = "{$raizDocumentos}/{$antes['fila']['folder']}/estorbo.jpg{$sufijoPrivado}";
        if (!mkdir($estorbo)) {
            throw new \RuntimeException('No se pudo crear el estorbo.');
        }
        $r = $edita(['document' => $sube('pdf2', 'doc.pdf'), 'documentImage' => $sube('jpg2', 'estorbo.jpg')]);
        $check(rmdir($estorbo), 'b6 CANARIO: el estorbo seguía ahí, así que la imagen no se pudo mover');
        $intacto('b6 mover el segundo archivo falla', $id, $antes, $r);
        echoTerminal('');

        echoTerminal('[c] La edición que se guarda retira lo sustituido, y solo eso');
        $r = $edita(['document' => $sube('pdf2', 'nuevo.pdf'), 'documentImage' => $sube('jpg2', 'nueva.jpg')]);
        $queda('c1 las dos buenas', $id, $r, ['nueva.jpg' => 'jpg2', 'nuevo.pdf' => 'pdf2'], ['pdf2', 'jpg2']);
        $rutaAntes = $fila($id)['document'];
        $r = $edita(['document' => $sube('pdf3', 'nuevo.pdf')]);
        $queda('c2 el mismo nombre que el vigente', $id, $r, ['nueva.jpg' => 'jpg2', 'nuevo.pdf' => 'pdf3'], ['pdf3', 'jpg2']);
        $check($fila($id)['document'] === $rutaAntes, 'c2 el mismo nombre que el vigente: la ruta es la misma, y un enlace ya compartido sigue valiendo');
        $r = $edita([]);
        $queda('c3 sin archivos', $id, $r, ['nueva.jpg' => 'jpg2', 'nuevo.pdf' => 'pdf3'], ['pdf3', 'jpg2']);
        $r = $edita(['document' => $sube('jpg1', 'nueva.jpg')]);
        $queda('c4 el archivo con el nombre de la imagen vigente', $id, $r, ['nueva.jpg' => 'jpg2', 'nueva_2.jpg' => 'jpg1'], ['jpg1', 'jpg2']);
        echoTerminal('');

        echoTerminal('[d] Los idiomas: hoy los comparten todos, y un archivo que use otra versión no se retira');
        $otros = array_values(array_diff(Config::get_allowed_langs(), [$lang]));
        $check((new DocumentsMapper())->getTranslatableProperties() === [], 'd0 MEDIDA: ningún campo del documento se traduce; el archivo es de la fila');
        if ($otros !== []) {
            [$id, $antes] = $crea('idioma');
            $r = $peticion($rutaEdicion, $cuerpo('idioma', ['id' => $id, 'lang' => $otros[0], 'document' => $sube('pdf2', 'otro.pdf')]));
            $queda("d1 desde otro idioma ({$otros[0]})", $id, $r, ['imagen.jpg' => 'jpg1', 'otro.pdf' => 'pdf2'], ['pdf2', 'jpg1']);
            [$id, $antes] = $crea('compartido');
            $database->prepare("UPDATE `{$tabla}` SET meta = ? WHERE id = ?")->execute([json_encode(['langData' => [$otros[0] => ['document' => $antes['fila']['document']]]]), $id]);
            $r = $peticion($rutaEdicion, $cuerpo('compartido', ['id' => $id, 'document' => $sube('pdf2', 'otro.pdf')]));
            $queda('d2 otra versión usa el mismo archivo', $id, $r, ['doc.pdf' => 'pdf1', 'imagen.jpg' => 'jpg1', 'otro.pdf' => 'pdf2'], ['pdf2', 'jpg1']);
            $database->prepare("UPDATE `{$tabla}` SET meta = ?, document = ? WHERE id = ?")->execute([json_encode(['langData' => [$otros[0] => ['document' => $antes['fila']['document']]]]), $antes['fila']['document'], $id]);
            $r = $peticion($rutaEdicion, $cuerpo('compartido', ['id' => $id, 'document' => $sube('pdf3', 'doc.pdf')]));
            $queda('d3 y con su mismo nombre, tampoco se pisa', $id, $r, ['doc.pdf' => 'pdf1', 'doc_2.pdf' => 'pdf3', 'imagen.jpg' => 'jpg1', 'otro.pdf' => 'pdf2'], ['pdf3', 'jpg1']);
        }
        echoTerminal('');

        echoTerminal('[e] Otra persona cambia la fila entretanto');
        //La prueba retiene la fila; la edición espera a que la suelte, ya pasada su primera comprobación.
        $mientras = function (int $id, array $campos, \Closure $cambio) use ($database, $prepara, $lee, $rutaEdicion, $cuerpo): array {
            $handle = $prepara($rutaEdicion, $cuerpo('entretanto', $campos + ['id' => $id]));
            $multi = curl_multi_init();
            $database->beginTransaction();
            try {
                $cambio();
                //RETORNO-IGNORADO: si no entrara, `esperaba` saldría false.
                curl_multi_add_handle($multi, $handle);
                $limite = microtime(true) + 4;
                do {
                    //RETORNO-IGNORADO: el fallo se ve en la respuesta.
                    curl_multi_exec($multi, $corriendo);
                    usleep(20000);
                } while ($corriendo > 0 && microtime(true) < $limite);
                $esperaba = $corriendo > 0;
            } finally {
                $database->commit();
            }
            while ($corriendo > 0) {
                //RETORNO-IGNORADO: el fallo se ve en la respuesta.
                curl_multi_exec($multi, $corriendo);
                usleep(20000);
            }
            $r = $lee($handle, (string) curl_multi_getcontent($handle));
            curl_multi_remove_handle($multi, $handle);
            return [$esperaba, $r];
        };
        [$id, $antes] = $crea('entretanto');
        [$esperaba, $r] = $mientras($id, ['document' => $sube('pdf2', 'doc.pdf'), 'documentImage' => $sube('jpg2', 'nueva.jpg')], function () use ($database, $tabla, $id): void {
            $database->exec("UPDATE `{$tabla}` SET status = " . DocumentsMapper::STATUS_INACTIVE . " WHERE id = {$id}");
        });
        $antes['fila'] = ['status' => DocumentsMapper::STATUS_INACTIVE] + $antes['fila'];
        $despues = $foto($id);
        echoTerminal("   [MEDIDA] {$dice($despues)}");
        $check($esperaba, 'e1 CANARIO: la edición esperaba a la fila cuando se eliminó');
        $check($r['status'] === 404 && $r['success'] === false, 'e1 eliminado entretanto: responde 404', $resumen($r));
        $check($despues['disco'] === $antes['disco'] && $despues['servido'] === $antes['servido'], 'e1 eliminado entretanto: sus archivos, como estaban', $dice($despues));
        $check((int) $despues['fila']['status'] === DocumentsMapper::STATUS_INACTIVE && $despues['fila']['document'] === $antes['fila']['document'], 'e1 eliminado entretanto: y la fila, eliminada y sin tocar');

        [$id, $antes] = $crea('entretanto-otro');
        [$esperaba, $r] = $mientras($id, ['document' => $sube('pdf3', 'mio.pdf')], function () use ($database, $tabla, $id, $antes, $raizDocumentos, $urlDocumentos, $sufijoPrivado, $muestra): void {
            $carpeta = "{$raizDocumentos}/{$antes['fila']['folder']}";
            if (!copy($muestra['pdf2'], "{$carpeta}/suyo.pdf{$sufijoPrivado}") || !unlink("{$carpeta}/doc.pdf{$sufijoPrivado}")) {
                throw new \RuntimeException('No se pudo cambiar el archivo entretanto.');
            }
            $database->prepare("UPDATE `{$tabla}` SET document = ? WHERE id = ?")->execute(["{$urlDocumentos}/{$antes['fila']['folder']}/suyo.pdf", $id]);
        });
        $check($esperaba, 'e2 CANARIO: la edición esperaba a la fila cuando cambió su archivo');
        $queda('e2 otro cambió el archivo entretanto', $id, $r, ['imagen.jpg' => 'jpg1', 'mio.pdf' => 'pdf3'], ['pdf3', 'jpg1']);
        echoTerminal('');

        echoTerminal('[f] La pieza: lo aplazado se pide');
        $lanza = false;
        try {
            FormUploadHandler::forModule(DocumentsController::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE)->store($database, fn (): bool => true);
        } catch (\LogicException) {
            $lanza = true;
        }
        $check($lanza && !$database->inTransaction(), 'f1 guardar con la fila sin haberlo aplazado se niega, y no deja abierta una transacción');
        $database->beginTransaction();
        $anidada = FormUploadHandler::forModule(DocumentsController::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE)->deferred()->store($database, fn (): bool => true);
        $check($anidada && $database->inTransaction(), 'f2 dentro de una transacción abierta no abre otra ni la cierra');
        $database->rollBack();
        $check(ProtectedUploads::uploadPath('/zz', 'a', 'ñandúñandú') === '/zz/a.' . substr('ñandúñandú', 0, 8), 'f3 la ruta de una subida corta la extensión a 8 bytes, la misma cuenta al mirar y al mover');
        echoTerminal('');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        echoTerminal('[z] Limpieza');
        if (is_resource($proceso)) {
            //RETORNO-IGNORADO: si no muere, z2 lo delata con el temporal ocupado.
            proc_terminate($proceso);
            //RETORNO-IGNORADO: tras proc_terminate() el código de salida es el de la señal.
            proc_close($proceso);
        }
        set_config('current_user', false);
        set_config('pcsphp_current_user_stored', null);
        $carpetas = $carpetasPropias;
        //Por familia de prefijo: barre también lo que dejara una corrida anterior cortada.
        foreach ($database->query("SELECT id, folder FROM `{$tabla}` WHERE documentName LIKE " . $database->quote("{$familia}%"))->fetchAll(\PDO::FETCH_ASSOC) as $resto) {
            if (preg_match('/^[a-z0-9]+$/', (string) $resto['folder']) === 1) {
                $carpetas[] = "{$raizDocumentos}/{$resto['folder']}";
            }
            $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([$tabla, (string) $resto['id']]);
            $database->prepare("DELETE FROM `{$tabla}` WHERE id = ?")->execute([(int) $resto['id']]);
        }
        //Una carpeta que apareció a la vez y tiene su fila es de otro: no se toca.
        $ajenas = $database->query("SELECT folder FROM `{$tabla}`")->fetchAll(\PDO::FETCH_COLUMN);
        $carpetas = array_values(array_filter($carpetas, fn (string $carpeta): bool => !in_array(basename($carpeta), $ajenas, true)));
        if ($tipo !== null) {
            $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([DocumentTypesMapper::TABLE, (string) $tipo]);
            $database->prepare('DELETE FROM `' . DocumentTypesMapper::TABLE . '` WHERE id = ?')->execute([$tipo]);
        }
        if ($usuario !== null) {
            $database->prepare('DELETE FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND (createdBy = ? OR textMessageVariables LIKE ?)')->execute([$maxLog, $usuario, "%{$prefijo}%"]);
            $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $usuario]);
            $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$usuario]);
            $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$usuario]);
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$usuario]);
        }
        foreach (array_merge(array_unique($carpetas), ["{$temporal}/sesiones", $temporal]) as $carpeta) {
            foreach (glob("{$carpeta}/*") ?: [] as $archivo) {
                //RETORNO-IGNORADO: lo comprueba z2.
                is_dir($archivo) ? @rmdir($archivo) : unlink($archivo);
            }
            if (is_dir($carpeta)) {
                //RETORNO-IGNORADO: lo comprueba z2.
                @rmdir($carpeta);
            }
        }
        $restos = 0;
        foreach ([[$tabla, 'documentName'], [DocumentTypesMapper::TABLE, 'documentTypeName'], [UsersModel::TABLE, 'username']] as [$tablaResto, $columna]) {
            $restos += (int) $database->query("SELECT COUNT(*) FROM `{$tablaResto}` WHERE `{$columna}` LIKE " . $database->quote("{$prefijo}%"))->fetchColumn();
        }
        $check($restos === 0, 'z1 no queda ninguna fila de la prueba', "quedan {$restos}");
        $check(array_filter(array_merge($carpetas, [$temporal]), 'file_exists') === [], 'z2 ni sus carpetas ni el temporal');
    }

    return $balance();

})->setDescription('El archivo y la imagen de un documento se guardan con su fila o no se guarda nada: rechazo de uno de los dos, fallo de la base o del segundo movimiento, mismo nombre que el vigente, otros idiomas y la fila cambiada entretanto; en cada caso, qué hay en disco, qué dice la fila y qué se sirve.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES, CliActions::EFFECT_NETWORK])->register();
