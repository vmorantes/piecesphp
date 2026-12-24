<?php

//Cada guarda, con el código tal como es y con un doble sin ella, que solo carga el servidor propio y tiene que caer.
//Escribe un usuario y filas zz-agente-uag-*, sube a una carpeta propia y deja la opción de la portada como estaba.
//@areas src/app/classes/News/
//@areas src/app/classes/PiecesPHP/BuiltIn/
//@areas src/app/classes/Publications/
//@requires-module News\NewsRoutes
//@requires-module PiecesPHP\BuiltIn\Banner\BuiltInBannerRoutes
//@requires-module Publications\PublicationsRoutes
//@requires-config constant:HOME_IMAGE_BANNER

use News\Controllers\NewsCategoryController;
use News\Mappers\NewsCategoryMapper;
use PiecesPHP\BuiltIn\Banner\Controllers\BuiltInBannerController;
use PiecesPHP\BuiltIn\Banner\Mappers\BuiltInBannerMapper;
use PiecesPHP\BuiltIn\Helpers\Controllers\GenericContentController;
use PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Forms\FormUploadHandler;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\AttachmentPublicationMapper;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\Util\PublicationAttachmentStore;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/upload-guards', function ($args) {

    echoTerminal("\e[33m[TEST:UploadGuards] Las guardas de los archivos con su fila, una a una\e[39m");
    echoTerminal('');
    $bench = new UploadBench('zz-agente-uag-');
    $bench->ownUploads = true;
    $lanza = "if (@MARCA(%s)) { throw new \\RuntimeException('zz: fallo de la prueba'); }\n";
    //Lo que da PDO de verdad al confirmar por una conexión cortada: lo deja escrito el doble, solo con su marca puesta.
    $codigos = sys_get_temp_dir() . "/{$bench->prefix}/codigo.json";
    $bench->overrides = [
        FormUploadHandler::class => [
            ['$stored = $accepted && (!$ownTransaction || $connection->commit());', 'if (@MARCA(corta-conexion)) { try { $connection->exec("KILL " . (int) $connection->query("SELECT CONNECTION_ID()")->fetchColumn()); } catch (\Throwable) {} } $stored = $accepted && (!$ownTransaction || $connection->commit());'],
            ['$undecided = !self::commitWasRefused($e);', 'if (@MARCA(corta-conexion)) { file_put_contents(' . var_export($codigos, true) . ', json_encode([get_class($e), $e->errorInfo ?? null, $connection->inTransaction()])); } $undecided = !@MARCA(sin-distinguir) && !self::commitWasRefused($e);'],
            ["foreach (\$pending['created'] as \$created) {", "foreach (@MARCA(sin-revertir) ? [] : \$pending['created'] as \$created) {"],
            ['if ($handler->phase === self::PHASE_STORING) {', 'if ($handler->phase === self::PHASE_STORING && !@MARCA(sin-cierre)) {'],
            ['$ownTransaction = !$connection->inTransaction();', '$ownTransaction = !@MARCA(sin-transaccion) && !$connection->inTransaction();'],
        ],
        GenericContentController::class => [["WHERE name = :name FOR UPDATE'", "WHERE name = :name' . (@MARCA(sin-bloqueo) ? '' : ' FOR UPDATE')"]],
        GenericContentPseudoMapper::class => [["        \$saveResult = false;\n", sprintf($lanza, 'falla-portada') . "        \$saveResult = false;\n"]],
        NewsCategoryController::class => [
            ["\$uploads->check('iconImage', \$iconTypes);", "@MARCA(sin-comprobar) || \$uploads->check('iconImage', \$iconTypes);"],
            ["\$mapper = new NewsCategoryMapper((int) \$id);\n                    \$exists", "\$GLOBALS['zzAntes'] = \$mapper = new NewsCategoryMapper((int) \$id);\n                    \$exists"],
            ["\$mapper = new NewsCategoryMapper((int) \$id);\n                            \$mapper->setLangData", "\$mapper = @MARCA(sin-releer) ? \$GLOBALS['zzAntes'] : new NewsCategoryMapper((int) \$id);\n                            \$mapper->setLangData"],
        ],
        PublicationsController::class => [
            ["if (\$attachmentUploaded['nameOnFiles'] !== null) {", "if (\$attachmentUploaded['nameOnFiles'] !== null && !@MARCA(sin-comprobar)) {"],
            ["if (!\$updated) {\n                                try {", "if (!\$updated && !@MARCA(sin-resincronizar)) {\n                                try {"],
        ],
        PublicationMapper::class => [["        return parent::update();\n", "        \$zz = parent::update();\n        " . sprintf($lanza, 'falla-publicacion') . "        return \$zz;\n"]],
        AttachmentPublicationMapper::class => [["        \$this->createdAt = new \\DateTime();\n        if (\$this->createdBy === null) {", sprintf($lanza, 'falla-anexo') . "        \$this->createdAt = new \\DateTime();\n        if (\$this->createdBy === null) {"]],
        PublicationAttachmentStore::class => [['$current = $this->isShared($attachment) ? null', '$current = !@MARCA(sin-compartidos) && $this->isShared($attachment) ? null']],
        BuiltInBannerMapper::class => [["    public function update(bool \$noDateUpdate = false)\n    {\n", "    public function update(bool \$noDateUpdate = false)\n    {\n        if (@MARCA(muere)) { exit(1); }\n"]],
    ];
    $lang = Config::get_default_lang();
    $raiz = append_to_path_system((string) get_config('upload_dir'), $bench->prefix);
    $numero = 0;
    //El caso, con el código tal como es y sin la guarda: tiene que valer y dejar de valer. Las marcas de $siempre van en los dos.
    $guarda = function (string $nombre, string $quita, \Closure $caso, array $siempre = []) use ($bench, &$numero): void {
        foreach ([false, true] as $sin) {
            //Se siembra con el código tal como es; las marcas las pone el caso justo antes de lo que prueba.
            $pone = fn () => $bench->mark(...$siempre, ...($sin ? [$quita] : []));
            [$bien, $detalle] = $caso("{$bench->prefix}-" . ++$numero, $pone);
            $bench->mark();
            $detalle = mb_substr((string) json_encode($detalle, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 400);
            $bench->check($sin ? !$bien : $bien, $nombre . ($sin ? ' — y sin su guarda CAE' : ''), $detalle);
            if ($sin) {
                echoTerminal("      [DOBLE] {$detalle}");
            }
        }
    };

    try {
        $bench->open(PublicationsController::authorTypes()[0]);
        $db = $bench->database;
        $idDe = fn (string $tabla, string $columna, string $nombre): int => (int) $bench->value("SELECT id FROM `{$tabla}` WHERE `{$columna}` = " . $db->quote($nombre));

        echoTerminal('[g, f] Publicaciones y sus anexos');
        $publicaciones = PublicationMapper::TABLE;
        $anexos = AttachmentPublicationMapper::TABLE;
        $bench->owns(PublicationCategoryMapper::TABLE, 'name');
        $bench->owns($publicaciones, 'title');
        $bench->owns($anexos, 'attachmentName');
        $db->prepare('INSERT INTO `' . PublicationCategoryMapper::TABLE . '` (name, meta) VALUES (?, ?)')->execute(["{$bench->prefix}-categoria", json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $categoria = (int) $db->lastInsertId();
        $raizPublicaciones = "{$raiz}/" . PublicationsController::UPLOAD_DIR;
        $alta = PublicationsController::routeName('actions-add', [], true);
        $edicion = PublicationsController::routeName('actions-edit', [], true);
        $campos = fn (string $titulo, array $mas = []): array => $mas + ['lang' => $lang, 'baseLang' => $lang, 'author' => $bench->userID, 'title' => $titulo, 'content' => 'zz', 'seoDescription' => 'zz', 'category' => $categoria, 'publicDate' => date('d-m-Y'), 'draft' => 'yes'];
        $imagenes = fn (): array => ['mainImage' => $bench->file('uno', 'uno.jpg'), 'thumbImage' => $bench->file('dos', 'dos.jpg')];
        $anexo = fn (int $indice, string $muestra, string $nombre): array => ["attachmentsName_{$indice}" => $nombre, "attachmentsFile_{$indice}" => $bench->file($muestra, 'anexo.jpg')];
        $crea = function (string $titulo, array $mas = []) use ($bench, $alta, $campos, $imagenes, $idDe, $publicaciones, $raizPublicaciones): array {
            $r = $bench->request($alta, $campos($titulo, $imagenes() + $mas));
            $id = $idDe($publicaciones, 'title', $titulo);
            if ($r['success'] !== true || $id < 1) {
                throw new \RuntimeException("El alta falló: HTTP {$r['status']} " . mb_substr(strip_tags($r['body']), 0, 200));
            }
            return [$id, "{$raizPublicaciones}/" . $bench->row($publicaciones, $id)['folder']];
        };
        $crea("{$bench->prefix}-canario");
        $fecha = (int) mktime(0, 0, 0, 1, 1, 2020);
        $movido = function (string $carpeta) use ($fecha): bool {
            clearstatcache();
            return filemtime($carpeta) !== $fecha;
        };
        $guarda('g1 en el alta, un segundo anexo malo se rechaza sin haber movido el primero', 'sin-comprobar', function (string $titulo, \Closure $pone) use ($bench, $alta, $campos, $imagenes, $anexo, $raizPublicaciones, $fecha, $movido, $idDe, $publicaciones): array {
            $pone();
            //RETORNO-IGNORADO: sin esa fecha, el caso sin doble sale en rojo.
            touch($raizPublicaciones, $fecha);
            $r = $bench->request($alta, $campos($titulo, $imagenes() + $anexo(0, 'tres', "{$titulo}-a") + $anexo(1, 'mala', "{$titulo}-b")));
            return [$r['success'] === false && $idDe($publicaciones, 'title', $titulo) === 0 && !$movido($raizPublicaciones), ['mensaje' => $r['message'], 'se movió' => $movido($raizPublicaciones)]];
        });
        $guarda('g2 en la edición, un anexo malo se rechaza sin haber movido la imagen', 'sin-comprobar', function (string $titulo, \Closure $pone) use ($bench, $crea, $edicion, $campos, $anexo, $fecha, $movido): array {
            [$id, $carpeta] = $crea($titulo);
            //RETORNO-IGNORADO: sin esa fecha, el caso sin doble sale en rojo.
            touch($carpeta, $fecha);
            $pone();
            $r = $bench->request($edicion, $campos($titulo, ['id' => $id, 'mainImage' => $bench->file('tres', 'nueva.jpg')] + $anexo(0, 'mala', "{$titulo}-a")));
            return [$r['success'] === false && !$movido($carpeta) && $bench->onDisk($carpeta) === ['dos.jpg' => 'dos', 'uno.jpg' => 'uno'], ['mensaje' => $r['message'], 'se movió' => $movido($carpeta)]];
        });
        $guarda('f1 si falla guardar el anexo, con la publicación ya insertada, no queda ninguna de las dos', 'sin-transaccion', function (string $titulo, \Closure $pone) use ($bench, $alta, $campos, $imagenes, $anexo, $raizPublicaciones, $idDe, $publicaciones, $anexos): array {
            $pone();
            $antes = scandir($raizPublicaciones);
            $r = $bench->request($alta, $campos($titulo, $imagenes() + $anexo(0, 'tres', "{$titulo}-a")));
            $filas = [$idDe($publicaciones, 'title', $titulo) > 0, $idDe($anexos, 'attachmentName', "{$titulo}-a") > 0];
            return [$r['success'] === false && $filas === [false, false] && scandir($raizPublicaciones) === $antes, ['fila de la publicación' => $filas[0], 'fila del anexo' => $filas[1], 'carpetas nuevas' => count(array_diff(scandir($raizPublicaciones) ?: [], $antes ?: []))]];
        }, ['falla-anexo']);
        $guarda('f2 un archivo que comparten dos anexos no se retira al sustituir uno', 'sin-compartidos', function (string $titulo, \Closure $pone) use ($bench, $crea, $edicion, $campos, $anexo, $db, $anexos): array {
            [$id, $carpeta] = $crea($titulo, $anexo(0, 'tres', "{$titulo}-a"));
            $fila = $bench->row($anexos, (int) $bench->value("SELECT id FROM `{$anexos}` WHERE publication = {$id}"));
            $copia = ['attachmentName' => "{$titulo}-b"] + array_diff_key($fila, ['id' => 1]);
            $db->prepare("INSERT INTO `{$anexos}` (`" . implode('`, `', array_keys($copia)) . '`) VALUES (' . implode(', ', array_fill(0, count($copia), '?')) . ')')->execute(array_values($copia));
            $pone();
            $r = $bench->request($edicion, $campos($titulo, ['id' => $id, 'attachmentsID_0' => (string) $fila['id']] + $anexo(0, 'cuatro', "{$titulo}-a")));
            $nueva = $bench->row($anexos, (int) $fila['id']);
            $sirve = [$bench->served((string) $fila['fileLocation']), $bench->served((string) $nueva['fileLocation'])];
            return [$r['success'] === true && $sirve === ['tres', 'cuatro'], ['el compartido' => $sirve[0], 'el nuevo' => $sirve[1]]];
        });
        $guarda('h4 si deja de verse mientras se guarda y el guardado falla, lo de antes vuelve privado', 'sin-resincronizar', function (string $titulo, \Closure $pone) use ($bench, $crea, $edicion, $campos, $db, $publicaciones): array {
            [$id, $carpeta] = $crea($titulo);
            $db->exec("UPDATE `{$publicaciones}` SET status = " . PublicationMapper::ACTIVE . " WHERE id = {$id}");
            $estado = fn (string $cual) => $db->prepare('UPDATE `' . SystemApprovalsMapper::TABLE . '` SET status = ? WHERE referenceTable = ? AND referenceValue = ?')->execute([$cual, $publicaciones, (string) $id]);
            $estado(SystemApprovalsMapper::STATUS_APPROVED);
            ProtectedUploads::setFolderVisibility($carpeta, true);
            $aLaVista = is_file("{$carpeta}/uno.jpg");
            $cuerpo = array_diff_key($campos($titulo, ['id' => $id, 'mainImage' => $bench->file('tres', 'uno.jpg')]), ['draft' => 1]);
            $pone();
            [$esperaba, $r] = $bench->requestBeforeCommit($edicion, $cuerpo, function () use ($estado, $carpeta): void {
                $estado(SystemApprovalsMapper::STATUS_PENDING);
                ProtectedUploads::setFolderVisibility($carpeta, false);
            });
            $hay = array_values(array_diff(scandir($carpeta) ?: [], ['.', '..']));
            $sufijo = ProtectedUploads::suffix();
            return [$aLaVista && $esperaba && $r['success'] === false && $hay === ["dos.jpg{$sufijo}", "uno.jpg{$sufijo}"] && $bench->onDisk($carpeta) === ['dos.jpg' => 'dos', 'uno.jpg' => 'uno'], ['a la vista' => $aLaVista, 'esperaba' => $esperaba, 'en disco' => $hay]];
        }, ['falla-publicacion']);
        echoTerminal('');

        echoTerminal('[e] Categorías de noticias');
        $categorias = NewsCategoryMapper::TABLE;
        $bench->owns($categorias, 'name');
        $raizIconos = "{$raiz}/" . NewsCategoryController::UPLOAD_DIR;
        $altaCategoria = NewsCategoryController::routeName('actions-add', [], true);
        $edicionCategoria = NewsCategoryController::routeName('actions-edit', [], true);
        $camposCategoria = fn (string $nombre, array $mas): array => $mas + ['lang' => $lang, 'baseLang' => $lang, 'name' => $nombre, 'color' => '#ff0000'];
        $guarda('e1 un icono que no vale se dice, con lo que se admite', 'sin-comprobar', function (string $nombre, \Closure $pone) use ($bench, $altaCategoria, $camposCategoria): array {
            $pone();
            $r = $bench->request($altaCategoria, $camposCategoria($nombre, ['iconImage' => $bench->file('mala', 'icono.jpg')]));
            return [$r['success'] === false && str_contains($r['message'], '.jpg') && str_contains($r['message'], '.png'), $r['message']];
        });
        $guarda('e2 si otra persona cambia el icono entretanto, se retira el suyo', 'sin-releer', function (string $nombre, \Closure $pone) use ($bench, $altaCategoria, $edicionCategoria, $camposCategoria, $idDe, $categorias, $db, $raizIconos): array {
            $bench->request($altaCategoria, $camposCategoria($nombre, ['iconImage' => $bench->file('uno', 'icono.jpg')]));
            $id = $idDe($categorias, 'name', $nombre);
            $icono = (string) ($bench->row($categorias, $id)['iconImage'] ?? '');
            $carpeta = "{$raizIconos}/" . basename(dirname($icono));
            $sufijo = ProtectedUploads::suffix();
            $pone();
            [$esperaba, $r] = $bench->requestWhile($edicionCategoria, $camposCategoria($nombre, ['id' => $id, 'iconImage' => $bench->file('tres', 'icono.jpg')]), function () use ($bench, $db, $categorias, $id, $icono, $carpeta, $sufijo): void {
                $db->prepare("UPDATE `{$categorias}` SET iconImage = ? WHERE id = ?")->execute([dirname($icono) . '/suyo.jpg', $id]);
                if (!copy($bench->sample('dos'), "{$carpeta}/suyo.jpg{$sufijo}") || !unlink("{$carpeta}/" . basename($icono) . $sufijo)) {
                    throw new \RuntimeException('No se pudo cambiar el icono entretanto.');
                }
            });
            $queda = $bench->onDisk($carpeta);
            return [$esperaba && $r['success'] === true && $queda === [] && $bench->served((string) $bench->row($categorias, $id)['iconImage']) === 'tres', ['en la carpeta de antes' => $queda]];
        });
        echoTerminal('');

        echoTerminal('[d] Portada');
        //La acción es solo del usuario principal: la prueba pasa a serlo.
        $db->prepare('UPDATE `' . \PiecesPHP\UserSystem\ORM\UsersModel::TABLE . '` SET type = ? WHERE id = ?')->execute([\PiecesPHP\UserSystem\ORM\UsersModel::TYPE_USER_ROOT, $bench->userID]);
        $opcion = GenericContentPseudoMapper::CONTENT_HOME_IMAGE;
        $nombreOpcion = GenericContentPseudoMapper::nameFor($opcion);
        $bench->borrowSetting($nombreOpcion);
        $ajustes = (new SettingsModel())->getModel()->getTable();
        $raizPortada = "{$raiz}/" . GenericContentController::UPLOAD_DIR;
        $guardaPortada = GenericContentController::routeName('actions-edit', [], true);
        $portada = fn (string $muestra): array => ['configName' => $opcion, "{$opcion}[{$lang}]" => $bench->file($muestra, 'portada.jpg')];
        $ruta = fn (): string => (string) (new GenericContentPseudoMapper($opcion))->getLangData($lang, $opcion);
        $foto = fn (): array => ['disco' => array_values($bench->onDisk($raizPortada)), 'ruta' => $ruta()];
        $guarda('d1 si falla guardar la opción con la imagen ya movida, se quita la nueva y sigue la vigente', 'sin-revertir', function (string $nombre, \Closure $pone) use ($bench, $guardaPortada, $portada, $foto): array {
            $sembrada = $bench->request($guardaPortada, $portada('uno'));
            $antes = $foto();
            $pone();
            $r = $bench->request($guardaPortada, $portada('dos'));
            return [$sembrada['success'] === true && in_array('uno', $antes['disco'], true) && $r['success'] === false && $foto() === $antes, ['antes' => $antes['disco'], 'después' => $foto()['disco']]];
        }, ['falla-portada']);
        $guarda('d2 si otra persona la cambia entretanto, espera a su cambio y retira la suya', 'sin-bloqueo', function (string $nombre, \Closure $pone) use ($bench, $guardaPortada, $portada, $raizPortada, $ruta, $db, $ajustes, $nombreOpcion, $opcion): array {
            foreach (glob("{$raizPortada}/home_image_*") ?: [] as $resto) {
                //RETORNO-IGNORADO: si quedara, el caso lo ve en disco.
                unlink($resto);
            }
            $sembrada = $bench->request($guardaPortada, $portada('uno'));
            $antes = $ruta();
            $pone();
            [$esperaba, $r] = $bench->requestWhile($guardaPortada, $portada('tres'), function () use ($bench, $raizPortada, $antes, $db, $ajustes, $nombreOpcion, $opcion): void {
                if (!copy($bench->sample('dos'), "{$raizPortada}/home_image_suya.jpg") || !unlink("{$raizPortada}/" . basename($antes))) {
                    throw new \RuntimeException('No se pudo cambiar la portada entretanto.');
                }
                $db->prepare("UPDATE `{$ajustes}` SET value = ? WHERE name = ?")->execute([json_encode([$opcion => dirname($antes) . '/home_image_suya.jpg', 'langData' => new \stdClass]), $nombreOpcion]);
            });
            $queda = array_values($bench->onDisk($raizPortada));
            return [$sembrada['success'] === true && $esperaba && $r['success'] === true && $queda === ['tres'], ['en disco' => $queda, 'esperaba' => $esperaba]];
        });
        echoTerminal('');

        echoTerminal('[c] El proceso muere guardando un banner');
        $banners = BuiltInBannerMapper::TABLE;
        $bench->owns($banners, 'title');
        $altaBanner = BuiltInBannerController::routeName('actions-add', [], true);
        $edicionBanner = BuiltInBannerController::routeName('actions-edit', [], true);
        $camposBanner = fn (string $titulo, array $mas): array => $mas + ['lang' => $lang, 'title' => $titulo, 'orderPosition' => 9999];
        $raizBanners = "{$raiz}/" . BuiltInBannerController::UPLOAD_DIR;
        $guarda('c2 con un exit() a mitad del guardado, la vigente sigue y no queda nada nuevo', 'sin-cierre', function (string $titulo, \Closure $pone) use ($bench, $altaBanner, $edicionBanner, $camposBanner, $idDe, $banners, $raizBanners): array {
            $bench->request($altaBanner, $camposBanner($titulo, ['desktopImage' => $bench->file('uno', 'uno.jpg'), 'mobileImage' => $bench->file('dos', 'dos.jpg')]));
            $id = $idDe($banners, 'title', $titulo);
            $antes = $bench->row($banners, $id);
            $carpeta = "{$raizBanners}/" . ($antes['folder'] ?? '');
            $pone();
            $r = $bench->request($edicionBanner, $camposBanner($titulo, ['id' => $id, 'desktopImage' => $bench->file('tres', 'uno.jpg'), 'mobileImage' => $bench->file('cuatro', 'otra.jpg')]));
            $queda = $bench->onDisk($carpeta);
            return [$id > 0 && $r['success'] === null && $bench->row($banners, $id) === $antes && $queda === ['dos.jpg' => 'dos', 'uno.jpg' => 'uno'], $queda];
        }, ['muere']);
        $guarda('c3 con la conexión cortada de verdad al confirmar, los archivos de antes y los nuevos siguen', 'sin-distinguir', function (string $titulo, \Closure $pone) use ($bench, $altaBanner, $edicionBanner, $camposBanner, $idDe, $banners, $raizBanners, $codigos): array {
            $bench->request($altaBanner, $camposBanner($titulo, ['desktopImage' => $bench->file('uno', 'uno.jpg'), 'mobileImage' => $bench->file('dos', 'dos.jpg')]));
            $id = $idDe($banners, 'title', $titulo);
            $antes = $bench->row($banners, $id);
            $pone();
            $r = $bench->request($edicionBanner, $camposBanner($titulo, ['id' => $id, 'desktopImage' => $bench->file('tres', 'nueva.jpg')]));
            $queda = $bench->onDisk("{$raizBanners}/" . ($antes['folder'] ?? ''));
            $dado = is_file($codigos) ? json_decode((string) file_get_contents($codigos), true) : null;
            $codigo = is_array($dado) && is_array($dado[1] ?? null) ? (int) ($dado[1][1] ?? 0) : 0;
            return [$r['success'] !== true && $bench->row($banners, $id) === $antes && $codigo >= 2000 && $codigo < 3000 && $queda === ['dos.jpg' => 'dos', 'nueva.jpg' => 'tres', 'uno.jpg' => 'uno'], ['PDO' => $dado, 'en disco' => $queda]];
        }, ['corta-conexion']);
        echoTerminal('');
    } catch (\Throwable $e) {
        $bench->check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $bench->close();
    }

    return $bench->balance();

})->setDescription('Las guardas de los módulos que guardan archivos con su fila (Publicaciones, categorías de noticias, portada y banners), una a una: cada caso con el código tal como es y con un doble sin la guarda, cargado solo por el servidor de la prueba, que tiene que caer.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES, CliActions::EFFECT_NETWORK])->register();
