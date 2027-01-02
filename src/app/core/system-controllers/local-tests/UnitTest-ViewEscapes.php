<?php

//Lo que se pinta sin escapar (pendientes.md 396), por HTTP: las tres salidas públicas, las claves de IA que no viajan al
//HTML, el contenido de una publicación aislado en su aprobación, los dos textarea y la longitud. Siembra zz- y lo retira.
//@areas src/app/classes/Documents/
//@areas src/app/classes/News/
//@areas src/app/classes/Newsletter/
//@areas src/app/classes/Organizations/
//@areas src/app/classes/PiecesPHP/BuiltIn/
//@areas src/app/classes/PiecesPHP/Settings/
//@areas src/app/classes/Publications/
//@areas src/app/classes/SystemApprovals/
//@lane alone aprobaciones pendientes en el arranque

use Documents\Mappers\DocumentsMapper;
use Newsletter\Mappers\NewsletterSuscriberMapper;
use News\Mappers\NewsMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\BuiltIn\Banner\Mappers\BuiltInBannerMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\Crypto\Sealed;
use PiecesPHP\Core\Email\MailDelivery;
use PiecesPHP\Core\ProjectStart;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/view-escapes', function ($args) {

    echoTerminal("\e[33m[TEST:ViewEscapes] Lo que escribe un usuario se pinta escapado, y las claves de IA no viajan al HTML\e[39m");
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
    //Un manejador con sus cookies en memoria: el login recibe la URI pedida por un mensaje de sesión.
    $conCookies = \Terminal\TestRun::curlInit();
    $pedir = function (string $path, ?string $jwt, ?array $post = null, bool $cookies = false, bool $xhr = true) use ($base, $cabeceraToken, $conCookies): array {
        $handle = $cookies ? $conCookies : \Terminal\TestRun::curlInit();
        $cabeceras = $jwt !== null ? ["{$cabeceraToken}: {$jwt}"] : [];
        if ($xhr) {
            $cabeceras[] = 'X-Requested-With: XMLHttpRequest';
        }
        $opciones = [
            CURLOPT_URL => $base . '/' . ltrim($path, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $cabeceras,
            CURLOPT_POST => $post !== null,
        ];
        if ($post !== null) {
            $opciones[CURLOPT_POSTFIELDS] = http_build_query($post);
        }
        if ($cookies) {
            $opciones[CURLOPT_COOKIEFILE] = '';
        }
        \Terminal\TestRun::curlSetoptArray($handle, $opciones);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };
    $escapar = fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    //Omite un caso si alguno de sus módulos está apagado: el criterio de gates (GatesTask::moduleStates).
    $omitir = function (string $caso, string ...$clases): bool {
        $fuera = array_map(fn (string $clase): string => basename(str_replace('\\', '/', $clase), 'Routes'), array_filter($clases, fn (string $clase): bool => constant("{$clase}::ENABLE") === false));
        if ($fuera !== []) {
            echoTerminal("   [OMITIDO] {$caso}: " . implode(' y ', $fuera) . (count($fuera) > 1 ? ' apagados' : ' apagado'));
        }
        return $fuera !== [];
    };

    $prefijo = 'zz-prueba-vistas-' . bin2hex(random_bytes(3));
    $marca = '\'zzq"zzd<zzl>';
    $tablaUsuarios = UsersModel::TABLE;
    $tablaOrganizaciones = OrganizationMapper::TABLE;
    $tablaAprobaciones = SystemApprovalsMapper::TABLE;
    $tablaPaises = (new \PiecesPHP\App\Locations\Mappers\CountryMapper())->getModel()->getTable();
    $tablaDepartamentos = (new \PiecesPHP\App\Locations\Mappers\StateMapper())->getModel()->getTable();
    $tablaCiudades = (new \PiecesPHP\App\Locations\Mappers\CityMapper())->getModel()->getTable();
    $tablaLocalidades = (new \PiecesPHP\App\Locations\Mappers\PointMapper())->getModel()->getTable();
    $usuarios = [];
    $organizaciones = [];
    $publicaciones = [];
    $banners = [];
    $suscriptores = [];
    //Las altas anónimas gastan el tope por hora de esta máquina: sus intentos se borran al terminar.
    $ultimoIntento = (int) $database->query('SELECT MAX(id) FROM `' . LoginAttemptsModel::TABLE . '`')->fetchColumn();
    //Las claves de IA de verdad se guardan en memoria para reponerlas, y NUNCA se imprimen.
    $clavesOriginales = [];
    //Las opciones de secretos, CRUDAS (el correo va cifrado): se reponen tal cual. null = no existía la fila.
    $opcionesCrudas = [];
    $noticias = [];
    $categoriasNoticias = [];
    $documentos = [];
    $tiposDocumento = [];

    try {
        $ahora = date('Y-m-d H:i:s');
        $root = new UsersModel();
        $root->username = "{$prefijo}-root";
        $root->email = "{$prefijo}-root@example.com";
        $root->password = password_hash(bin2hex(random_bytes(12)), \PASSWORD_DEFAULT);
        $root->firstname = 'Zz';
        $root->secondname = '';
        $root->firstLastname = 'Vistas';
        $root->secondLastname = '';
        $root->type = UsersModel::TYPE_USER_ROOT;
        $root->status = UsersModel::STATUS_USER_ACTIVE;
        $root->failedAttempts = 0;
        $root->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $root->createdAt = new \DateTime();
        $root->modifiedAt = $root->createdAt;
        $root->save();
        $rootID = (int) $root->id;
        $usuarios[] = $rootID;
        $jwtRoot = UserSessions::issueToken($rootID);

        //──── [a] Las tres públicas ─────────────────────────────────────────────────────────
        echoTerminal('[a] Las salidas públicas pintan escapada la URL pedida y el correo del suscriptor');
        $marcaURL = "?zz={$marca}";
        $r = $pedir('/' . ProjectStart::adminPath() . "/about/{$marcaURL}", null, null, true, false);
        $check($r['status'] === 302, 'a0 banco: una ruta protegida sin sesión redirige al login y deja la URI pedida', "HTTP {$r['status']}");
        $login = $pedir($camino(\PiecesPHP\UserSystem\Controllers\UsersController::routeName('form-login', [], true)), null, null, true, false);
        //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
        preg_match("#last-uri='([^']*)'#", $login['body'], $atributo);
        $valor = $atributo[1] ?? '';
        $check($valor !== '' && str_contains($valor, $escapar($marca)) && !str_contains($login['body'], "?zz={$marca}"), 'a1 el login pinta la URI pedida escapada dentro de last-uri', "HTTP {$login['status']}, atributo " . mb_substr($valor, -60));
        if (!PUBLIC_AREA_CONTACT_FORMS) {
            echoTerminal('   [OMITIDO] a2: PUBLIC_AREA_CONTACT_FORMS apagado');
        } elseif (($sinPublicas = \Terminal\ConfigConditions::unmet('public-pages')) !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m a2: {$sinPublicas}.");
        } else {
            $contacto = $pedir("/contact/{$marcaURL}", null, null, false, false);
            $check($contacto['status'] === 200 && str_contains($contacto['body'], $escapar($marca)) && !str_contains($contacto['body'], "?zz={$marca}"), 'a2 el formulario de contacto pinta la URL actual escapada', "HTTP {$contacto['status']}");
        }
        $suscriptor = 0;
        if (!$omitir('a3', \Newsletter\NewsletterRoutes::class)) {
            $database->prepare('INSERT INTO `newsletter_sucribers` (name, email, acceptUpdates, createdAt) VALUES (?, ?, ?, ?)')->execute(["{$prefijo}-suscriptor", "{$prefijo}{$marca}@example.com", 1, $ahora]);
            $suscriptor = (int) $database->lastInsertId();
            $suscriptores[] = $suscriptor;
            $edicion = $pedir($camino(\Newsletter\Controllers\NewsletterController::routeName('forms-edit', ['id' => $suscriptor], true)), $jwtRoot, null, false, false);
            $check($edicion['status'] === 200 && str_contains($edicion['body'], $escapar("{$prefijo}{$marca}@example.com")) && !str_contains($edicion['body'], "{$prefijo}{$marca}"), 'a3 la edición del suscriptor pinta su correo escapado', "HTTP {$edicion['status']}");
        }

        //──── [b] Las claves de IA ──────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[b] Las claves de IA no viajan al HTML, y vacías al guardar se conservan');
        $claves = ['OpenAIApiKey', 'MistralAIApiKey'];
        foreach ($claves as $nombre) {
            $clavesOriginales[$nombre] = SettingsModel::getConfigValue($nombre);
        }
        $falsa = 'zz-clave-falsa-' . bin2hex(random_bytes(8));
        $ponerClave = function (string $nombre, string $valor): void {
            $opcion = new SettingsModel($nombre);
            $opcion->value = $valor;
            if ($opcion->id !== null) {
                $opcion->update();
            } else {
                $opcion->name = $nombre;
                $opcion->save();
            }
        };
        foreach ($claves as $nombre) {
            $ponerClave($nombre, "{$falsa}-{$nombre}");
        }
        //Las claves se guardan selladas (P310 a, ConfigOptions::SHAPE_SECRET): lo guardado se compara ABIERTO, y además
        //se exige que esté sellado. La plantada en claro la sella la primera carga.
        $guardadaAbierta = function (string $nombre): ?string {
            $valor = SettingsModel::getConfigValue($nombre);
            return is_string($valor) && Sealed::isSealed($valor) ? Sealed::open($valor, Sealed::PURPOSE_CONFIG_SECRET) : null;
        };
        $rutaIA = $camino(\PiecesPHP\Settings\Controllers\SettingsController::routeName('integrations-ai', [], true));
        $pagina = $pedir($rutaIA, $jwtRoot, null, false, false);
        $check($pagina['status'] === 200 && !str_contains($pagina['body'], $falsa), 'b1 la página de IA no contiene las claves guardadas en la base', "HTTP {$pagina['status']}, contiene " . var_export(str_contains($pagina['body'], $falsa), true));
        //Lo que pintaba la vista vieja es la clave EN USO, que sale de secure-keys y pisa la de la base (api-keys.php,
        //override): se compara con esa, sin imprimirla. Sin clave en uso no hay nada que medir, y se dice.
        foreach ($claves as $nombre) {
            $enUso = (string) get_config($nombre);
            if ($enUso === '') {
                echoTerminal("   medido: {$nombre} no tiene clave en uso (sin secure-keys): b1b no mide nada para ella");
                continue;
            }
            $check(!str_contains($pagina['body'], $enUso), "b1b la página no contiene la clave en uso de {$nombre} (comparada, no impresa)", "HTTP {$pagina['status']}");
        }
        //La de OpenAI (ADR 0077, revisión del 14): su fila de registro convertido, con el archivo de claves «del archivo» y sin
        //casilla; si no, su campo de clave, vacío. Los campos de clave de todos los registros, siempre vacíos.
        $inicioOpenAI = mb_strpos($pagina['body'], 'data-ai-provider-id="openai"');
        $filaOpenAI = $inicioOpenAI === false ? '' : mb_substr($pagina['body'], $inicioOpenAI, 6000);
        $filaOpenAI = mb_substr($filaOpenAI, 0, (int) (mb_strpos($filaOpenAI, 'data-ai-provider-remove') ?: mb_strlen($filaOpenAI)));
        $campoOpenAI = $inicioOpenAI === false || (\PiecesPHP\Core\ConfigHelpers\ConfigOptions::isFixedByFile('OpenAIApiKey')
            ? str_contains($filaOpenAI, "<option selected value='file'>") && !str_contains($filaOpenAI, '[clear_key]')
            : preg_match('/\[key\]" value=""/', $filaOpenAI) === 1);
        $valoresDeClave = preg_match_all('/\[key\]" value="([^"]*)"/', $pagina['body'], $encontrados) > 0 ? $encontrados[1] : [];
        $check($campoOpenAI && $valoresDeClave !== [] && array_filter($valoresDeClave, fn(string $valor): bool => $valor !== '') === [], 'b2 la fila de OpenAI: si la fija el archivo de claves, «del archivo» y sin casilla; si no, su campo vacío; los campos de clave de todos los registros, vacíos', "HTTP {$pagina['status']}, fijada por el archivo: " . var_export(\PiecesPHP\Core\ConfigHelpers\ConfigOptions::isFixedByFile('OpenAIApiKey'), true));
        //El resto de los campos, con su valor de ahora: el guardado no debe cambiar nada más.
        $resto = [];
        foreach (['modelOpenAI', 'modelMistral', 'translationAI'] as $nombre) {
            $resto[$nombre] = (string) (SettingsModel::getConfigValue($nombre) ?? get_config($nombre) ?? '');
        }
        $traduccion = SettingsModel::getConfigValue('translationAIEnable') ?? get_config('translationAIEnable');
        if ($traduccion === true || $traduccion === 1 || $traduccion === '1') {
            $resto['translationAIEnable'] = 1;
        }
        //Configuración › IA ya no escribe las opciones de antes (ADR 0077, revisión del 14): un POST con los campos viejos no
        //escribe NADA, ni en ellas ni en las de los registros (sin providers_sent no hay conversión).
        $filasIA = function () use ($database): string {
            $consulta = $database->prepare('SELECT `name`, `value` FROM `pcsphp_app_config` WHERE `name` IN (?, ?, ?) ORDER BY `name`');
            $consulta->execute([\PiecesPHP\AI\AIGateway::CONFIG_NAME, \PiecesPHP\AI\Providers\AIProviderRegistry::KEYS_CONFIG_NAME, \PiecesPHP\AI\AIGateway::MODELS_CONFIG_NAME]);
            return sha1((string) json_encode($consulta->fetchAll(\PDO::FETCH_ASSOC)));
        };
        $filasIAAntes = $filasIA();
        $guardar = $pedir($rutaIA, $jwtRoot, $resto + ['OpenAIApiKey' => '', 'MistralAIApiKey' => '']);
        $check($guardadaAbierta('OpenAIApiKey') === "{$falsa}-OpenAIApiKey" && $guardadaAbierta('MistralAIApiKey') === "{$falsa}-MistralAIApiKey" && $filasIA() === $filasIAAntes, 'b3 un POST con las claves de antes vacías: OpenAIApiKey y MistralAIApiKey idénticas (selladas), y ai_center, ai_provider_keys y ai_provider_models idénticas (sha1)', "HTTP {$guardar['status']}");
        $guardar = $pedir($rutaIA, $jwtRoot, $resto + ['OpenAIApiKey' => "{$falsa}-nueva", 'MistralAIApiKey' => "{$falsa}-nueva"]);
        $check($guardadaAbierta('OpenAIApiKey') === "{$falsa}-OpenAIApiKey" && $guardadaAbierta('MistralAIApiKey') === "{$falsa}-MistralAIApiKey" && $filasIA() === $filasIAAntes, 'b4 CANARIO: un POST con otras claves en los campos de antes no escribe nada: las dos opciones y las tres de los registros, idénticas', "HTTP {$guardar['status']}");

        //──── [c] El contenido de una publicación, en su aprobación y en su edición ──────────
        echoTerminal('');
        echoTerminal('[c] El contenido se lee aislado en la aprobación, y en los textarea no se sale del campo');
        $contenido = '<p>zz-contenido</p></textarea><script>zzScript()</script><img src="x" onerror="zzOnerror()">';
        $categoria = (int) (PublicationCategoryMapper::uncategorizedCategory()->id ?? 0);
        $lang = (string) get_config('default_lang');
        $publicacion = new PublicationMapper();
        $publicacion->baseLang = $lang;
        foreach (['title' => "{$prefijo} publicación", 'content' => $contenido, 'seoDescription' => '</textarea><script>zzSeo()</script>', 'publicDate' => new \DateTime(), 'startDate' => null, 'endDate' => null, 'category' => $categoria, 'visits' => 0, 'author' => $rootID, 'folder' => str_replace('.', '', uniqid()), 'featured' => PublicationMapper::UNFEATURED, 'mainImage' => 'statics/images/zz-prueba.jpg', 'thumbImage' => 'statics/images/zz-prueba.jpg', 'ogImage' => ''] as $campo => $valor) {
            $publicacion->setLangData($lang, $campo, $valor);
        }
        $publicacion->status = PublicationMapper::DRAFT;
        //`save()` exige un usuario en sesión, y el terminal no tiene: se le presta el autor y se devuelve el que había.
        $usuarioPrevio = get_config('current_user');
        $guardadoPrevio = get_config('pcsphp_current_user_stored');
        try {
            set_config('current_user', (object) ['id' => $rootID]);
            set_config('pcsphp_current_user_stored', null);
            $publicacion->save();
        } finally {
            set_config('current_user', $usuarioPrevio);
            set_config('pcsphp_current_user_stored', $guardadoPrevio);
        }
        $idPublicacion = (int) $publicacion->id;
        $publicaciones[] = $idPublicacion;
        if (!$omitir('c1-c2b', \SystemApprovals\SystemApprovalsRoutes::class)) {
            $database->prepare("INSERT INTO `{$tablaAprobaciones}` (referenceAlias, referenceValue, referenceTable, referenceDate, createdAt, createdBy, status) VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute(["{$prefijo}-publicacion", (string) $idPublicacion, PublicationMapper::TABLE, $ahora, $ahora, $rootID, SystemApprovalsMapper::STATUS_PENDING]);
            $filaPublicacion = (int) $database->lastInsertId();
            $aprobacion = $pedir($camino(\SystemApprovals\Controllers\SystemApprovalsController::routeName('forms-approval', ['id' => $filaPublicacion], true)), $jwtRoot, null, false, false);
            //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
            preg_match('#<iframe[^>]*srcdoc="[^"]*"[^>]*>#', $aprobacion['body'], $marco);
            $marco = $marco[0] ?? '';
            $check($marco !== '' && str_contains($marco, 'sandbox=""') && !str_contains($marco, 'allow-scripts'), 'c1 la aprobación pinta el contenido en un iframe sandbox sin allow-scripts', "HTTP {$aprobacion['status']}, iframe " . var_export($marco !== '', true));
            $check(str_contains($marco, $escapar($contenido)) && !str_contains($aprobacion['body'], '<script>zzScript()'), 'c2 y dentro de srcdoc va escapado: el script no entra en la página', "HTTP {$aprobacion['status']}");
            //G3-h: la política va al principio del srcdoc, antes del contenido, y solo deja imágenes del sitio y data:.
            $politica = $escapar('<meta http-equiv="Content-Security-Policy" content="img-src \'self\' data:">');
            $check(str_starts_with((string) (preg_match('#srcdoc="([^"]*)"#', $marco, $srcdoc) === 1 ? $srcdoc[1] : ''), $politica), 'c2b el srcdoc empieza por la política de imágenes (solo del sitio y data:)', mb_substr($marco, 0, 200));
        }
        if (!\Publications\PublicationsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m c3, c4: esta instalación tiene Publicaciones apagado.");
        } else {
            $edicion = $pedir($camino(\Publications\Controllers\PublicationsController::routeName('forms-edit', ['id' => $idPublicacion], true)), $jwtRoot, null, false, false);
            //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
            preg_match('#<textarea name="content"[^>]*>(.*?)</textarea>#s', $edicion['body'], $campo);
            $dentro = $campo[1] ?? null;
            $check($edicion['status'] === 200 && !str_contains($edicion['body'], '</textarea><script>zzScript()'), 'c3 la edición de la publicación no deja que el contenido se salga del textarea', "HTTP {$edicion['status']}");
            //El navegador decodifica el texto de un textarea: lo que el editor carga es lo que se guardó.
            $check($dentro !== null && html_entity_decode($dentro, ENT_QUOTES | ENT_HTML5, 'UTF-8') === $contenido, 'c4 y lo que hay dentro, decodificado, es el contenido guardado tal cual', 'campo ' . var_export($dentro !== null, true));
        }
        if (!$omitir('c5', \PiecesPHP\BuiltIn\Banner\BuiltInBannerRoutes::class)) {
            $database->prepare('INSERT INTO `' . BuiltInBannerMapper::TABLE . '` (title, content, link, desktopImage, mobileImage, orderPosition, folder, createdAt, createdBy, status, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(["{$prefijo}-banner", $contenido, '', 'statics/images/zz-prueba.jpg', '', 0, "{$prefijo}-banner", $ahora, $rootID, BuiltInBannerMapper::ACTIVE, json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
            $banner = (int) $database->lastInsertId();
            $banners[] = $banner;
            $edicion = $pedir($camino(\PiecesPHP\BuiltIn\Banner\Controllers\BuiltInBannerController::routeName('forms-edit', ['id' => $banner, 'lang' => $lang], true)), $jwtRoot, null, false, false);
            //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
            preg_match('#<textarea name="content"[^>]*>(.*?)</textarea>#s', $edicion['body'], $campo);
            $dentro = $campo[1] ?? null;
            $check($edicion['status'] === 200 && !str_contains($edicion['body'], '</textarea><script>zzScript()') && $dentro !== null && html_entity_decode($dentro, ENT_QUOTES | ENT_HTML5, 'UTF-8') === $contenido, 'c5 la edición del banner tampoco: dentro, decodificado, el contenido tal cual', "HTTP {$edicion['status']}, campo " . var_export($dentro !== null, true));
        }

        //Los otros textarea: el seoDescription de la publicación, las noticias y los documentos.
        if (!\Publications\PublicationsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m c6: esta instalación tiene Publicaciones apagado.");
        } else {
            $edicion = $pedir($camino(\Publications\Controllers\PublicationsController::routeName('forms-edit', ['id' => $idPublicacion], true)), $jwtRoot, null, false, false);
            //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
            preg_match('#<textarea name="seoDescription"[^>]*>(.*?)</textarea>#s', $edicion['body'], $campo);
            $dentro = $campo[1] ?? null;
            $check(!str_contains($edicion['body'], '</textarea><script>zzSeo()') && $dentro !== null && html_entity_decode($dentro, ENT_QUOTES | ENT_HTML5, 'UTF-8') === '</textarea><script>zzSeo()</script>', 'c6 el seoDescription de la publicación no se sale de su textarea', "HTTP {$edicion['status']}, campo " . var_export($dentro !== null, true));
        }
        if (!$omitir('c7', \News\NewsRoutes::class)) {
            $database->prepare('INSERT INTO `news_categories` (name, iconImage, color, meta) VALUES (?, ?, ?, ?)')->execute(["{$prefijo}-categoria", 'statics/images/zz-prueba.jpg', '#000000', json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
            $categoriaNoticia = (int) $database->lastInsertId();
            $categoriasNoticias[] = $categoriaNoticia;
            $database->prepare('INSERT INTO `' . NewsMapper::TABLE . '` (newsTitle, profilesTarget, content, category, folder, createdAt, createdBy, status, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(["{$prefijo}-noticia", '[]', $contenido, $categoriaNoticia, "{$prefijo}-noticia", $ahora, $rootID, 1, json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
            $noticia = (int) $database->lastInsertId();
            $noticias[] = $noticia;
            $edicion = $pedir($camino(\News\Controllers\NewsController::routeName('forms-edit', ['id' => $noticia], true)), $jwtRoot, null, false, false);
            //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
            preg_match('#<textarea name="content\[[a-z_-]+\]"[^>]*>(.*?)</textarea>#s', $edicion['body'], $campo);
            $dentro = $campo[1] ?? null;
            //El div del editor de noticias pinta el contenido crudo (fuera de esta ronda): aquí solo se mira el textarea.
            $check($edicion['status'] === 200 && $dentro !== null && str_contains($dentro, '&lt;/textarea&gt;') && html_entity_decode($dentro, ENT_QUOTES | ENT_HTML5, 'UTF-8') === $contenido, 'c7 el textarea de la noticia lleva el contenido escapado y, decodificado, tal cual', "HTTP {$edicion['status']}, campo " . var_export($dentro !== null, true));
        }
        if (!$omitir('c8', \Documents\DocumentsRoutes::class)) {
            $database->prepare('INSERT INTO `forms_document_types` (documentTypeName, folder, status, createdAt, createdBy, meta) VALUES (?, ?, ?, ?, ?, ?)')->execute(["{$prefijo}-tipo", "{$prefijo}-tipo", 1, $ahora, $rootID, json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
            $tipoDocumento = (int) $database->lastInsertId();
            $tiposDocumento[] = $tipoDocumento;
            $descripcion = '</textarea><script>zzDoc()</script>';
            $database->prepare('INSERT INTO `' . DocumentsMapper::TABLE . '` (documentType, documentName, description, document, documentImage, folder, status, createdAt, createdBy, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$tipoDocumento, "{$prefijo}-documento", $descripcion, 'statics/images/zz-prueba.jpg', 'statics/images/zz-prueba.jpg', "{$prefijo}-documento", 1, $ahora, $rootID, json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
            $documento = (int) $database->lastInsertId();
            $documentos[] = $documento;
            $edicion = $pedir($camino(\Documents\Controllers\DocumentsController::routeName('forms-edit', ['id' => $documento, 'lang' => $lang], true)), $jwtRoot, null, false, false);
            //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
            preg_match('#<textarea name="description"[^>]*>(.*?)</textarea>#s', $edicion['body'], $campo);
            $dentro = $campo[1] ?? null;
            $check($edicion['status'] === 200 && !str_contains($edicion['body'], '</textarea><script>zzDoc()') && $dentro !== null && html_entity_decode($dentro, ENT_QUOTES | ENT_HTML5, 'UTF-8') === $descripcion, 'c8 la descripción del documento no se sale de su textarea', "HTTP {$edicion['status']}, campo " . var_export($dentro !== null, true));
        }

        //──── [e] El boletín ───────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[e] La suscripción pública exige un correo válido, y el listado del panel lo escapa');
        $rutaAlta = '';
        if (!$omitir('e1-e3', \Newsletter\NewsletterRoutes::class)) {
            $rutaAlta = $camino(\Newsletter\Controllers\NewsletterController::routeName('add', [], true));
            $malo = '<img src=x onerror=zzNl()>@zz.test';
            //El alta es un formulario público: sin páginas públicas responde 404 y e1 pasaría sin probar nada.
            $altaSinPublicas = \Terminal\ConfigConditions::unmet('public-data');
            if ($altaSinPublicas !== null) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m e1, e2: {$altaSinPublicas}.");
            } else {
                $alta = $pedir($rutaAlta, null, ['email' => $malo]);
                $guardados = (int) $database->query('SELECT COUNT(*) FROM `newsletter_sucribers` WHERE email = ' . $database->quote($malo))->fetchColumn();
                $datos = json_decode($alta['body'], true);
                $check($guardados === 0 && ($datos['success'] ?? null) !== true, 'e1 un alta anónima con «<img …>@zz.test» se rechaza y no se guarda', "HTTP {$alta['status']}, guardados {$guardados}");
                //El alta no envía correo (addSuscriber solo guarda): el buzón es de mailinator igual.
                $bueno = $prefijo . '@mailinator.com';
                echoTerminal("   correo del alta válida (no se envía nada): {$bueno}");
                $alta = $pedir($rutaAlta, null, ['email' => $bueno]);
                $idBueno = (int) $database->query('SELECT id FROM `newsletter_sucribers` WHERE email = ' . $database->quote($bueno))->fetchColumn();
                if ($idBueno > 0) {
                    $suscriptores[] = $idBueno;
                }
                $check($idBueno > 0, 'e2 CANARIO: un correo válido se suscribe', "HTTP {$alta['status']}");
            }
            //Un registro de antes de la validación, con ese correo: el listado lo pinta escapado.
            $viejo = new NewsletterSuscriberMapper();
            $viejo->name = "{$prefijo}-viejo<b>";
            $viejo->email = $malo;
            $viejo->acceptUpdates = NewsletterSuscriberMapper::ACCEPT_UPDATES_YES;
            $viejo->save();
            $idViejo = (int) $database->query('SELECT id FROM `newsletter_sucribers` WHERE email = ' . $database->quote($malo))->fetchColumn();
            if ($idViejo > 0) {
                $suscriptores[] = $idViejo;
            }
            $listado = $pedir($camino(\Newsletter\Controllers\NewsletterController::routeName('datatables', [], true)) . '?' . http_build_query(['draw' => 1, 'start' => 0, 'length' => 5000]), $jwtRoot);
            $filas = json_decode($listado['body'], true);
            $celdas = '';
            foreach ((is_array($filas) && is_array($filas['data'] ?? null) ? $filas['data'] : []) as $fila) {
                $celdas .= implode(' ', array_map(fn ($c) => is_scalar($c) ? (string) $c : '', is_array($fila) ? $fila : []));
            }
            $check($idViejo > 0 && !str_contains($celdas, $malo) && str_contains($celdas, $escapar($malo)) && str_contains($celdas, $escapar("{$prefijo}-viejo<b>")), 'e3 el listado pinta escapados el correo y el nombre de un registro viejo', "HTTP {$listado['status']}, crudo " . var_export(str_contains($celdas, $malo), true));
        }

        //──── [f] La contraseña SMTP y la clave de osTicket ─────────────────────────────────
        echoTerminal('');
        echoTerminal('[f] La contraseña SMTP y la clave de osTicket no viajan al HTML, y vacías se conservan');
        //La columna CRUDA, por SQL: el mapper decodifica el JSON, y reponer lo decodificado cambiaría el formato guardado.
        $tablaOpciones = (new SettingsModel())->getModel()->getTable();
        $clavesSoloRoot = [\PiecesPHP\Core\Utilities\Helpers\ExtraScripts::CONFIG_NAME, \PiecesPHP\Core\SessionToken::MINIMUM_DATE_CONFIG, \PiecesPHP\Core\Backups\BackupPolicy::CONFIG_NAME, \DataImportExportUtility\Controllers\DataTransferController::DISABLED_CONFIG, \PiecesPHP\SystemStatus\SystemAlertRegistry::HIDDEN_CONFIG];
        $coloresMarca = \PiecesPHP\Settings\Controllers\SettingsController::COLOR_OPTIONS;
        $fueraDeLista = ['roles', \PiecesPHP\Core\Utilities\Helpers\ExtraScripts::CONFIG_NAME, \Terminal\Tasks\SettingsMigrateExtraScriptsTask::OLD_OPTION, 'GoogleReCaptchaV3Controller', \Terminal\Tasks\RepairEscapedTextTask::MARKER, 'zz_inventado_' . bin2hex(random_bytes(3))];
        foreach (array_unique(array_merge(['mail', MailDelivery::CONFIG_NAME, 'osTicketAPI', 'osTicketAPIKey', 'owner'], $clavesSoloRoot, $coloresMarca, ['theme_font', 'theme_font_size', 'theme_radius'], $fueraDeLista)) as $nombre) {
            $consulta = $database->prepare("SELECT value FROM `{$tablaOpciones}` WHERE name = ?");
            $consulta->execute([$nombre]);
            $crudo = $consulta->fetchColumn();
            $opcionesCrudas[$nombre] = $crudo === false ? null : (string) $crudo;
        }
        //MailConfig lee `mail` de la configuración cargada al arrancar: para medir lo guardado hay que volcar antes la base.
        $correoEnBase = function (): MailConfig {
            set_config('mail', (new SettingsModel('mail'))->value);
            return new MailConfig();
        };
        //Los getters de MailConfig devuelven el valor o el propio objeto: se estrecha por tipo, no con un cast.
        $texto = fn ($valor): string => is_string($valor) ? $valor : '';
        $entero = fn ($valor): int => is_int($valor) ? $valor : 0;
        $correo = $correoEnBase();
        $contrasena = $texto($correo->password());
        $rutaCorreo = $camino(\PiecesPHP\Settings\Controllers\SettingsController::routeName('integrations-mail', [], true));
        $pagina = $pedir($rutaCorreo, $jwtRoot, null, false, false);
        if ($contrasena === '') {
            echoTerminal('   medido: no hay contraseña SMTP guardada: f1 no mide nada');
        } else {
            $check(!str_contains($pagina['body'], $escapar($contrasena)) && !str_contains($pagina['body'], htmlentities($contrasena)), 'f1 la página de correo no contiene la contraseña guardada (comparada, no impresa)', "HTTP {$pagina['status']}");
        }
        $check(str_contains($pagina['body'], 'name="password" value=""'), 'f2 y su campo va vacío', "HTTP {$pagina['status']}");
        $camposCorreo = [
            'auto_tls' => $correo->autoTls() ? 1 : 0,
            'auth' => $correo->auth() ? 1 : 0,
            'host' => $texto($correo->host()),
            //Uno de la lista: un texto libre de antes (la base local guarda «STARTTLS») se rechaza al guardar.
            'protocol' => in_array(mb_strtolower(trim($texto($correo->protocol()))), \PiecesPHP\Settings\Controllers\SettingsController::MAIL_PROTOCOLS, true) ? mb_strtolower(trim($texto($correo->protocol()))) : 'tls',
            'port' => $entero($correo->port()),
            'user' => $texto($correo->user()),
            'name' => $texto($correo->name()),
            'mail_delivery' => (string) (SettingsModel::getConfigValue(MailDelivery::CONFIG_NAME) ?? MailDelivery::AUTO),
            'test_host' => $texto($correo->testHost()),
            'test_port' => $entero($correo->testPort()),
        ];
        $guardar = $pedir($rutaCorreo, $jwtRoot, $camposCorreo + ['password' => '']);
        $check((json_decode($guardar['body'], true)['success'] ?? null) === true && $texto($correoEnBase()->password()) === $contrasena, 'f3 guardar el correo con la contraseña vacía la conserva', "HTTP {$guardar['status']}");
        $falsaSmtp = 'zz-contrasena-falsa-' . bin2hex(random_bytes(6));
        $guardar = $pedir($rutaCorreo, $jwtRoot, $camposCorreo + ['password' => $falsaSmtp]);
        $check($texto($correoEnBase()->password()) === $falsaSmtp, 'f4 CANARIO: guardar otra contraseña la cambia', "HTTP {$guardar['status']}, mensaje " . mb_substr((string) (json_decode($guardar['body'], true)['message'] ?? ''), 0, 160));
        $conEspacios = "zz-clave  con\tespacios\u{00A0}raros-" . bin2hex(random_bytes(3));
        $guardar = $pedir($rutaCorreo, $jwtRoot, $camposCorreo + ['password' => $conEspacios]);
        $guardada = $texto($correoEnBase()->password());
        $check($guardada === $conEspacios, 'f4b DISCRIMINANTE: la contraseña del correo se guarda tal cual se escribe (dos espacios, tabulador, espacio duro)',
            "HTTP {$guardar['status']} · longitud guardada " . mb_strlen($guardada) . ' de ' . mb_strlen($conEspacios));
        $claveOsGuardada = (string) (SettingsModel::getConfigValue('osTicketAPIKey') ?? '');
        $claveOs = Sealed::isSealed($claveOsGuardada) ? (string) $guardadaAbierta('osTicketAPIKey') : $claveOsGuardada;
        $rutaOs = $camino(\PiecesPHP\Settings\Controllers\SettingsController::routeName('integrations-osticket', [], true));
        if ($claveOs === '') {
            $ponerClave('osTicketAPIKey', "{$falsa}-osticket");
            $claveOs = "{$falsa}-osticket";
        }
        $pagina = $pedir($rutaOs, $jwtRoot, null, false, false);
        $check($pagina['status'] === 200 && !str_contains($pagina['body'], $claveOs) && str_contains($pagina['body'], 'name="key" value=""'), 'f5 la página de osTicket no contiene la clave guardada y su campo va vacío', "HTTP {$pagina['status']}");
        $urlOs = (string) (SettingsModel::getConfigValue('osTicketAPI') ?? '');
        $guardar = $pedir($rutaOs, $jwtRoot, ['url' => $urlOs, 'key' => '']);
        $check($guardadaAbierta('osTicketAPIKey') === $claveOs, 'f6 guardar osTicket con la clave vacía la conserva (sellada en la base)', "HTTP {$guardar['status']}");
        $guardar = $pedir($rutaOs, $jwtRoot, ['url' => $urlOs, 'key' => "{$falsa}-osticket-nueva"]);
        $check($guardadaAbierta('osTicketAPIKey') === "{$falsa}-osticket-nueva", 'f7 CANARIO: guardar otra clave de osTicket la cambia, sellada', "HTTP {$guardar['status']}");
        $urlMala = 'https://zz-osticket.example/"><script>zzOs()</script>';
        $guardar = $pedir($rutaOs, $jwtRoot, ['url' => $urlMala, 'key' => '']);
        $pagina = $pedir($rutaOs, $jwtRoot, null, false, false);
        $check($pagina['status'] === 200 && !str_contains($pagina['body'], '"><script>zzOs()') && str_contains($pagina['body'], escape_html($urlMala)), 'f8 la URL de osTicket guardada sale escapada en su pantalla', "HTTP {$guardar['status']} / {$pagina['status']}");

        //f9: una instalación nueva no siembra las filas de osTicket (P444); guardar tiene que crearlas, no fallar.
        $crudoOs = [];
        foreach (['osTicketAPI', 'osTicketAPIKey'] as $nombre) {
            $consulta = $database->prepare("SELECT value FROM `{$tablaOpciones}` WHERE name = ?");
            $consulta->execute([$nombre]);
            $crudo = $consulta->fetchColumn();
            $crudoOs[$nombre] = $crudo === false ? null : (string) $crudo;
        }
        $huellaOs = sha1((string) json_encode($crudoOs));
        $existe = function (string $nombre) use ($database, $tablaOpciones): bool {
            $consulta = $database->prepare("SELECT COUNT(*) FROM `{$tablaOpciones}` WHERE name = ?");
            $consulta->execute([$nombre]);
            return (int) $consulta->fetchColumn() > 0;
        };
        try {
            $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE name IN ('osTicketAPI', 'osTicketAPIKey')")->execute();
            echoTerminal('   tocado: filas osTicketAPI y osTicketAPIKey de ' . $tablaOpciones . ' borradas (se reponen al terminar el caso)');
            $urlSinFila = 'https://zz-osticket-sin-fila.example';
            $guardar = $pedir($rutaOs, $jwtRoot, ['url' => $urlSinFila, 'key' => "{$falsa}-osticket-sin-fila"]);
            $check(
                $existe('osTicketAPI') && $existe('osTicketAPIKey') && (json_decode($guardar['body'], true)['success'] ?? null) === true
                    && SettingsModel::getConfigValue('osTicketAPI') === $urlSinFila && $guardadaAbierta('osTicketAPIKey') === "{$falsa}-osticket-sin-fila",
                'f9 DISCRIMINANTE: guardar osTicket sin sus filas en la base las crea, con la clave sellada',
                "HTTP {$guardar['status']}"
            );
        } finally {
            foreach ($crudoOs as $nombre => $crudo) {
                if ($crudo === null) {
                    $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE name = ?")->execute([$nombre]);
                } elseif ($existe($nombre)) {
                    $database->prepare("UPDATE `{$tablaOpciones}` SET value = ? WHERE name = ?")->execute([$crudo, $nombre]);
                } else {
                    $database->prepare("INSERT INTO `{$tablaOpciones}` (name, value) VALUES (?, ?)")->execute([$nombre, $crudo]);
                }
            }
            $despuesOs = [];
            foreach (array_keys($crudoOs) as $nombre) {
                $consulta = $database->prepare("SELECT value FROM `{$tablaOpciones}` WHERE name = ?");
                $consulta->execute([$nombre]);
                $crudo = $consulta->fetchColumn();
                $despuesOs[$nombre] = $crudo === false ? null : (string) $crudo;
            }
            echoTerminal('   restaurado: osTicketAPI y osTicketAPIKey a su valor de antes del caso (comparado por sha1, sin imprimirlo)');
            $check(sha1((string) json_encode($despuesOs)) === $huellaOs, 'f9b las dos filas vuelven a su valor de antes del caso');
        }

        //──── [g] El boletín, por marcador; el nombre; y las credenciales, solo del principal ──
        echoTerminal('');
        echoTerminal('[g] Un correo con comilla se guarda y se reconoce por marcador; el nombre sale escapado; las credenciales, solo del principal');
        //Una comilla simple es legal en la parte local de un correo: con la consulta concatenada, rompía el literal.
        if (!$omitir('g1-g4', \Newsletter\NewsletterRoutes::class)) {
            $conComilla = "{$prefijo}.o'brien@mailinator.com";
            //g3 busca el correo que guarda el alta de g1.
            $altaSinPublicas = \Terminal\ConfigConditions::unmet('public-data');
            if ($altaSinPublicas !== null) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m g1, g2, g3: {$altaSinPublicas}.");
            } else {
                echoTerminal("   correo con comilla del alta (no se envía nada): {$conComilla}");
                $alta = $pedir($rutaAlta, null, ['email' => $conComilla]);
                $datos = json_decode($alta['body'], true);
                $idComilla = (int) $database->query('SELECT id FROM `newsletter_sucribers` WHERE email = ' . $database->quote($conComilla))->fetchColumn();
                if ($idComilla > 0) {
                    $suscriptores[] = $idComilla;
                }
                $check($idComilla > 0 && ($datos['success'] ?? null) === true, 'g1 un alta anónima con o\'brien en la parte local se guarda', "HTTP {$alta['status']}");
                $otra = $pedir($rutaAlta, null, ['email' => $conComilla]);
                $datos = json_decode($otra['body'], true);
                $repetidos = (int) $database->query('SELECT COUNT(*) FROM `newsletter_sucribers` WHERE email = ' . $database->quote($conComilla))->fetchColumn();
                $check($otra['status'] === 200 && ($datos['success'] ?? null) !== true && $repetidos === 1, 'g2 la segunda igual no se guarda otra vez y responde sin error de servidor', "HTTP {$otra['status']}, filas {$repetidos}");
                $check(NewsletterSuscriberMapper::existByEmail($conComilla) && !NewsletterSuscriberMapper::existByEmail("{$prefijo}.otro'@mailinator.com"), 'g3 existByEmail reconoce el correo con comilla, y no otro con comilla que no existe');
            }
            $database->prepare('UPDATE `newsletter_sucribers` SET name = ? WHERE id = ?')->execute(["{$prefijo}-suscriptor{$marca}", $suscriptor]);
            $edicion = $pedir($camino(\Newsletter\Controllers\NewsletterController::routeName('forms-edit', ['id' => $suscriptor], true)), $jwtRoot, null, false, false);
            $check($edicion['status'] === 200 && str_contains($edicion['body'], $escapar("{$prefijo}-suscriptor{$marca}")) && !str_contains($edicion['body'], "-suscriptor{$marca}"), 'g4 la edición del suscriptor pinta su nombre escapado', "HTTP {$edicion['status']}");
        }
        //La acción de colores solo escribe sus opciones: un nombre y un valor de más, o una clave con el nombre de otra
        //opción, no llegan a ninguna fila. Cambiar el destino del correo y dejar el secreto vacío lo enviaría a otro servidor.
        $admin = new UsersModel();
        $admin->username = "{$prefijo}-admin";
        $admin->email = "{$prefijo}-admin@example.com";
        $admin->password = password_hash(bin2hex(random_bytes(12)), \PASSWORD_DEFAULT);
        $admin->firstname = 'Zz';
        $admin->secondname = '';
        $admin->firstLastname = 'Vistas';
        $admin->secondLastname = '';
        $admin->type = UsersModel::TYPE_USER_ADMIN_GRAL;
        $admin->status = UsersModel::STATUS_USER_ACTIVE;
        $admin->failedAttempts = 0;
        $admin->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $admin->createdAt = new \DateTime();
        $admin->modifiedAt = $admin->createdAt;
        $admin->save();
        $usuarios[] = (int) $admin->id;
        $jwtAdmin = UserSessions::issueToken((int) $admin->id);
        $rutaColores = $camino(\PiecesPHP\Settings\Controllers\SettingsController::routeName('appearance-colors-save', [], true));
        $crudoDe = function (string $nombre) use ($database, $tablaOpciones): ?string {
            $consulta = $database->prepare("SELECT value FROM `{$tablaOpciones}` WHERE BINARY name = ?");
            $consulta->execute([$nombre]);
            $valor = $consulta->fetchColumn();
            return $valor === false ? null : (string) $valor;
        };
        //Un cuerpo válido, para que lo que se mide sea lo de más: las filas se reponen en crudo al final (z3).
        $cuerpoColores = ['main_brand_color' => '#00008B', 'second_brand_color' => '#0B7A77', 'third_brand_color' => '#E8730C', 'browser_bar' => 'accent', 'theme_font' => 'atkinson-hyperlegible-next', 'theme_font_size' => '14', 'theme_radius' => '8'];
        $intrusa = fn (string $nombre): array => $cuerpoColores + ['name' => $nombre, 'value' => 'zz-no-debe-guardarse', $nombre => 'zz-no-debe-guardarse'];
        foreach (['mail', MailDelivery::CONFIG_NAME, 'osTicketAPI', 'osTicketAPIKey'] as $n => $nombre) {
            $antes = $crudoDe($nombre);
            $r = $pedir($rutaColores, $jwtAdmin, $intrusa($nombre));
            $check($crudoDe($nombre) === $antes, 'g' . (5 + $n) . " un administrador general no escribe «{$nombre}» por la acción de colores", "HTTP {$r['status']}");
        }
        //Tampoco el principal: osTicket tiene su pantalla.
        $antes = $crudoDe('osTicketAPI');
        $r = $pedir($rutaColores, $jwtRoot, $intrusa('osTicketAPI'));
        $check($crudoDe('osTicketAPI') === $antes, 'g9 y el principal tampoco: osTicket tiene su pantalla', "HTTP {$r['status']}");

        //──── [h] La pantalla del correo, solo del principal; y la lista contra la fila que se escribe ──
        echoTerminal('');
        echoTerminal('[h] La pantalla del correo es solo del principal, y la lista de solo root se compara con la fila que se escribe');
        $r = $pedir($rutaCorreo, $jwtAdmin, null, false, false);
        $check($r['status'] === 403, 'h1 el administrador general no abre la pantalla del correo (GET)', "HTTP {$r['status']}");
        $r = $pedir($rutaCorreo, $jwtAdmin, $camposCorreo + ['password' => '']);
        $check($r['status'] === 403, 'h2 ni la guarda (POST)', "HTTP {$r['status']}");
        $r = $pedir($rutaCorreo, $jwtRoot, null, false, false);
        $check($r['status'] === 200, 'h3 CANARIO: el principal sí la abre', "HTTP {$r['status']}");
        //Con utf8mb4_bin (PAD SPACE), «mail » encontraría la fila «mail»: la acción no escribe por nombre, y aquí se comprueba.
        //Lo de antes, leído ahora: f4 ya cambió la contraseña (se repone al final).
        $mailAntes = $crudoDe('mail');
        $r = $pedir($rutaColores, $jwtAdmin, ['name' => 'mail ', 'value' => 'zz-no-debe-guardarse']);
        $datos = json_decode($r['body'], true);
        $check(($datos['success'] ?? null) !== true && $crudoDe('mail') === $mailAntes, 'h4 «mail » con espacio final, que la base iguala a «mail», se rechaza y no la toca', "HTTP {$r['status']}");
        //En mayúsculas tampoco llega a la fila «mail», y no crea una suelta.
        $r = $pedir($rutaColores, $jwtAdmin, $intrusa('MAIL'));
        $check($crudoDe('mail') === $mailAntes && $crudoDe('MAIL') === null, 'h5 «MAIL» en mayúsculas no llega a la fila «mail» ni crea otra', "HTTP {$r['status']}");
        $database->exec("DELETE FROM `{$tablaOpciones}` WHERE BINARY name = 'MAIL'");

        //──── [i] Las claves con pantalla o tarea solo del principal, y los nombres que no son de clave ──
        echoTerminal('');
        echoTerminal('[i] La acción de colores no escribe las claves del principal, y un nombre de más no crea fila');
        $n = 1;
        foreach ($clavesSoloRoot as $nombre) {
            $antes = $crudoDe($nombre);
            $r = $pedir($rutaColores, $jwtAdmin, $intrusa($nombre));
            $check($crudoDe($nombre) === $antes, "i{$n} un administrador general no escribe «{$nombre}» (la fila no cambia)", "HTTP {$r['status']}");
            $n++;
        }
        //Tampoco el principal: esas claves tienen su pantalla (los colores, en [k], son el canario).
        $sistemaOcultos = \PiecesPHP\SystemStatus\SystemAlertRegistry::HIDDEN_CONFIG;
        $antes = $crudoDe($sistemaOcultos);
        $r = $pedir($rutaColores, $jwtRoot, $intrusa($sistemaOcultos));
        $check($crudoDe($sistemaOcultos) === $antes, "i{$n} y el principal tampoco escribe «{$sistemaOcultos}» por aquí", "HTTP {$r['status']}");
        $n++;
        $r = $pedir($rutaColores, $jwtRoot, $intrusa('zz_clave_prueba '));
        $filas = (int) $database->query("SELECT COUNT(*) FROM `{$tablaOpciones}` WHERE name LIKE 'zz_clave_prueba%'")->fetchColumn();
        $check($filas === 0, "i{$n} un nombre con espacio final no crea fila", "HTTP {$r['status']}, filas {$filas}");
        $n++;
        $r = $pedir($rutaColores, $jwtRoot, $intrusa('zz_clave_prueba'));
        $filas = (int) $database->query("SELECT COUNT(*) FROM `{$tablaOpciones}` WHERE BINARY name = 'zz_clave_prueba'")->fetchColumn();
        $check($filas === 0, "i{$n} un nombre de clave inventado no crea fila", "HTTP {$r['status']}, filas {$filas}");
        $database->exec("DELETE FROM `{$tablaOpciones}` WHERE name LIKE 'zz_clave_prueba%'");
        $n++;
        //Sin la lista de reservadas, la frontera es esta: ninguna clave del principal entra en lo que declara la pantalla.
        $reservadasEnColores = array_intersect(array_merge(['mail', MailDelivery::CONFIG_NAME, 'osTicketAPI', 'osTicketAPIKey', \PiecesPHP\Core\MaintenanceMode::ENABLED_CONFIG, \PiecesPHP\Core\MaintenanceMode::ALLOWED_ROLES_CONFIG, \PiecesPHP\Core\MaintenanceMode::RETRY_AFTER_CONFIG], $clavesSoloRoot), $coloresMarca);
        $check($reservadasEnColores === [] && count($coloresMarca) > 0, "i{$n} ninguna clave del principal está en COLOR_OPTIONS", implode(', ', $reservadasEnColores));
        $n++;
        $avisoCorreo = \PiecesPHP\SystemStatus\SystemAlertRegistry::all()['mail-test-mode'] ?? null;
        $check($avisoCorreo !== null && $avisoCorreo->audience() === [UsersModel::TYPE_USER_ROOT], "i{$n} el aviso del correo retenido es solo para el principal", $avisoCorreo !== null ? (string) json_encode($avisoCorreo->audience()) : 'sin aviso');

        //──── [k] La acción de colores: solo colores válidos ─────────────────────────────────
        echoTerminal('');
        echoTerminal('[k] La acción de colores solo guarda sus opciones, y solo con valores válidos');
        //CANARIO: un #hex se guarda, y en mayúsculas. La fila se repone en crudo al final (z3).
        $r = $pedir($rutaColores, $jwtRoot, ['second_brand_color' => '#abcdef'] + $cuerpoColores);
        $datos = json_decode($r['body'], true);
        $check($r['status'] === 200 && ($datos['success'] ?? null) === true, 'k1 CANARIO: el cuerpo válido se guarda', "HTTP {$r['status']}");
        $marcaHex = SettingsModel::getConfigValue('second_brand_color');
        $check($marcaHex === '#ABCDEF', 'k-hex CANARIO: un #hex, en mayúsculas', var_export($marcaHex, true));
        //Parámetros de la acción genérica que ya no existen: se ignoran, ni fusionan ni reinterpretan el valor.
        $r = $pedir($rutaColores, $jwtRoot, ['second_brand_color' => '#FFFFFF', 'merge' => 'true', 'parse' => 'json_decode'] + $cuerpoColores);
        $check(SettingsModel::getConfigValue('second_brand_color') === '#FFFFFF', 'k-parse merge y parse no cambian lo que se guarda', "HTTP {$r['status']}");
        //Si una guarda faltara, la fila se repone AL MOMENTO: una fila «roles» apagaría el control por roles del sitio.
        $reponerAhora = function (string $nombre, ?string $crudo) use ($database, $tablaOpciones): void {
            if ($crudo === null) {
                $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE BINARY name = ?")->execute([$nombre]);
            } else {
                $database->prepare("UPDATE `{$tablaOpciones}` SET value = ? WHERE BINARY name = ?")->execute([$crudo, $nombre]);
            }
        };
        $n = 2;
        foreach ($fueraDeLista as $nombre) {
            $antes = $crudoDe($nombre);
            $r = $pedir($rutaColores, $jwtRoot, $intrusa($nombre));
            $despues = $crudoDe($nombre);
            $reponerAhora($nombre, $antes);
            $check($despues === $antes, "k{$n} «{$nombre}» no se escribe: su fila no cambia", "HTTP {$r['status']}");
            $n++;
        }
        //A1: el valor tiene que ser un color. Nada de esto escribe.
        $malos = [
            'una lista' => ['second_brand_color', ['zz']],
            'un cierre de estilo' => ['second_brand_color', '#FFF</style><b>zz'],
            '#FFF donde va #RRGGBB' => ['main_brand_color', '#FFF'],
            'un rgba()' => ['second_brand_color', 'rgba(1, 2, 3, 0.5)'],
            'rgba con texto' => ['second_brand_color', 'rgba(1, 2, 3, 0.5) zz'],
            'vacío donde va #RRGGBB (main_brand_color)' => ['main_brand_color', ''],
            'vacío donde va #RRGGBB (second_brand_color)' => ['second_brand_color', ''],
        ];
        foreach ($malos as $como => [$nombre, $valor]) {
            $antes = $crudoDe($nombre);
            $r = $pedir($rutaColores, $jwtRoot, [$nombre => $valor] + $cuerpoColores);
            $despues = $crudoDe($nombre);
            $reponerAhora($nombre, $antes);
            $datos = json_decode($r['body'], true);
            $check(($datos['success'] ?? null) !== true && $despues === $antes, "k{$n} un color con {$como} se rechaza y la fila no cambia", "HTTP {$r['status']}");
            $n++;
        }
        $check(\PiecesPHP\Settings\Controllers\SettingsController::isBrandColorValue('main_brand_color', '#6435C9') && \PiecesPHP\Settings\Controllers\SettingsController::isBrandColorValue('data_color_2', ''), "k{$n} CANARIO: un #RRGGBB y el vacío de una serie casan");
        $n++;
        //Sin pasar por HTTP: la lista de arriba tiene que fallar por la gramática, no por otra guarda.
        $check(!\PiecesPHP\Settings\Controllers\SettingsController::isBrandColorValue('main_brand_color', '') && !\PiecesPHP\Settings\Controllers\SettingsController::isBrandColorValue('second_brand_color', 'rgba(255, 255, 255, 0.2)'), "k{$n} el vacío no casa en un acento, y un rgba() en ninguno");
        $n++;
        $rolesAntes = $crudoDe('roles');
        $r = $pedir($rutaColores, $jwtAdmin, $intrusa('roles'));
        $despues = $crudoDe('roles');
        $reponerAhora('roles', $rolesAntes);
        $check($despues === $rolesAntes, "k{$n} y el administrador general tampoco escribe «roles»: la fila no cambia", "HTTP {$r['status']}");
        $n++;
        //Lo que envía el formulario es lo que la acción lee: un campo nuevo sin su parámetro se perdería con todo en verde.
        $pantalla = $pedir($camino(\PiecesPHP\Settings\Controllers\SettingsController::routeName('appearance-colors', [], true)), $jwtRoot, null, false, false);
        //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
        preg_match('#<form colors-form.*?</form>#s', $pantalla['body'], $formularioColores);
        //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
        preg_match_all('#<(?:input|select)\s[^>]*\bname="([^"]+)"#', $formularioColores[0] ?? '', $enviados);
        $nombresEnviados = array_values(array_unique($enviados[1]));
        $esperados = array_merge(array_diff($coloresMarca, ['meta_theme_color']), ['browser_bar', 'theme_font', 'theme_font_size', 'theme_radius', 'harmony']);
        $fuera = array_merge(array_diff($nombresEnviados, $esperados), array_diff($esperados, $nombresEnviados));
        $check(count($nombresEnviados) > 0 && $fuera === [], "k{$n} los " . count($nombresEnviados) . ' nombres que envía el formulario son los que lee la acción', implode(', ', $fuera));

        //──── [l] Las plantillas de correo escapan la marca ───────────────────────────────────
        echoTerminal('');
        echoTerminal('[l] La plantilla de los correos escapa el propietario y el color de marca, aunque la fila venga plantada de antes');
        $ponerCrudo = function (string $nombre, string $valor) use ($database, $tablaOpciones, $crudoDe): void {
            if ($crudoDe($nombre) === null) {
                $database->prepare("INSERT INTO `{$tablaOpciones}` (name, value) VALUES (?, ?)")->execute([$nombre, $valor]);
            } else {
                $database->prepare("UPDATE `{$tablaOpciones}` SET value = ? WHERE BINARY name = ?")->execute([$valor, $nombre]);
            }
        };
        $ownerAntes = $crudoDe('owner');
        $colorAntes = $crudoDe('main_brand_color');
        $ponerCrudo('owner', 'Zz' . $marca);
        $ponerCrudo('main_brand_color', '#123456</style><b>zzColor');
        $muestra = $pedir($camino(\PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName('design-sheet-resources', ['source' => 'mail-users-template'], true)), $jwtRoot, null, false, false);
        $reponerAhora('owner', $ownerAntes);
        $reponerAhora('main_brand_color', $colorAntes);
        $check($muestra['status'] === 200 && !str_contains($muestra['body'], 'Zz' . $marca) && str_contains($muestra['body'], $escapar('Zz' . $marca)), 'l1 la muestra de correo pinta el propietario escapado', "HTTP {$muestra['status']}");
        $check(!str_contains($muestra['body'], '</style><b>zzColor') && str_contains($muestra['body'], $escapar('#123456</style><b>zzColor')), 'l2 y el color de marca, escapado dentro del estilo', "HTTP {$muestra['status']}");
        //El pie por defecto de las dos plantillas (la muestra pasa el suyo): en proceso, con owner fijado y devuelto.
        $ownerEnUso = get_config('owner');
        set_config('owner', 'Zz' . $marca);
        try {
            $plantillas = [];
            foreach (['mailing/template_base', 'mailing/template_base_no_style'] as $plantilla) {
                $plantillas[$plantilla] = (string) (new \PiecesPHP\Components\Controllers\HelperController())->render($plantilla, [], false, false);
            }
        } finally {
            set_config('owner', $ownerEnUso);
        }
        foreach ($plantillas as $plantilla => $html) {
            $check(!str_contains($html, 'Zz' . $marca) && str_contains($html, $escapar('Zz' . $marca)), "l4 el pie por defecto de {$plantilla} pinta el propietario escapado", 'longitud ' . strlen($html));
        }
        $check(htmlspecialchars('#6435C9', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') === '#6435C9' && htmlspecialchars('rgba(255, 255, 255, 0.2)', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') === 'rgba(255, 255, 255, 0.2)', 'l3 CANARIO: un color válido no cambia al escaparlo');

        //──── [m] La acción SEO solo acepta los idiomas de la instalación ───────────────────
        echoTerminal('');
        echoTerminal('[m] La acción SEO rechaza un idioma que no es de la instalación sin crear fila');
        //Foto de la tabla entera: el canario guarda opciones de SEO, y todo se repone tal cual al momento.
        $fotoOpciones = $database->query("SELECT name, value FROM `{$tablaOpciones}`")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $reponerTabla = function () use ($database, $tablaOpciones, $fotoOpciones): void {
            $ahora = $database->query("SELECT name, value FROM `{$tablaOpciones}`")->fetchAll(\PDO::FETCH_KEY_PAIR);
            foreach ($ahora as $nombre => $valor) {
                if (!array_key_exists($nombre, $fotoOpciones)) {
                    $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE BINARY name = ?")->execute([$nombre]);
                } elseif ($fotoOpciones[$nombre] !== $valor) {
                    $database->prepare("UPDATE `{$tablaOpciones}` SET value = ? WHERE BINARY name = ?")->execute([$fotoOpciones[$nombre], $nombre]);
                }
            }
        };
        $rutaSeo = $camino(\PiecesPHP\Settings\Controllers\SettingsController::routeName('appearance-seo', [], true));
        //Con todos los campos, como el formulario: lo único que falla es el idioma.
        $r = $pedir($rutaSeo, $jwtRoot, ['lang' => 'zz', 'titleApp' => 'zz-no-debe-guardarse', 'owner' => 'zz', 'description' => 'zz', 'keywords' => ['zz']]);
        $nuevas = array_diff(array_keys($database->query("SELECT name, value FROM `{$tablaOpciones}`")->fetchAll(\PDO::FETCH_KEY_PAIR)), array_keys($fotoOpciones));
        $reponerTabla();
        $datos = json_decode($r['body'], true);
        $check(($datos['success'] ?? null) !== true && $nuevas === [], 'm1 «lang=zz» se rechaza y no crea ninguna fila', "HTTP {$r['status']}, filas nuevas " . count($nuevas));
        $idiomaBase = (string) get_config('default_lang');
        $valorSeo = function (string $nombre, string $respaldo) use ($idiomaBase): string {
            $valor = SettingsModel::getConfigValue("{$nombre}_{$idiomaBase}") ?? get_config($nombre);
            return is_string($valor) && $valor !== '' ? $valor : $respaldo;
        };
        $r = $pedir($rutaSeo, $jwtRoot, ['lang' => $idiomaBase, 'titleApp' => $valorSeo('title_app', 'PiecesPHP'), 'owner' => $valorSeo('owner', 'PiecesPHP'), 'description' => $valorSeo('description', 'PiecesPHP'), 'keywords' => (function () use ($idiomaBase): array {
            $lista = SettingsModel::getConfigValue("keywords_{$idiomaBase}") ?? get_config('keywords');
            $lista = is_array($lista) ? array_values(array_filter($lista, 'is_string')) : [];
            return $lista !== [] ? $lista : ['PiecesPHP'];
        })()]);
        $reponerTabla();
        $datos = json_decode($r['body'], true);
        $check(($datos['success'] ?? null) === true, "m2 CANARIO: con el idioma de la instalación ({$idiomaBase}) guarda (y se repone)", "HTTP {$r['status']}, " . mb_substr((string) ($datos['message'] ?? ''), 0, 80));
        $quedaIgual = $database->query("SELECT name, value FROM `{$tablaOpciones}`")->fetchAll(\PDO::FETCH_KEY_PAIR) == $fotoOpciones;
        $check($quedaIgual, 'm3 y la tabla de opciones queda como estaba');
        //Solo se escribe lo que cambia (G7-5): un valor igual, guardado en crudo con otra escritura JSON, no se reescribe.
        $opcionTitulo = \PiecesPHP\Settings\Controllers\SettingsController::SEO_OPTION_TITLE_APP;
        $crudoTitulo = function () use ($database, $tablaOpciones, $opcionTitulo): ?string {
            $consulta = $database->prepare("SELECT value FROM `{$tablaOpciones}` WHERE BINARY name = ?");
            $consulta->execute([$opcionTitulo]);
            $valor = $consulta->fetchColumn();
            return $valor === false ? null : (string) $valor;
        };
        $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE BINARY name = ?")->execute([$opcionTitulo]);
        $database->prepare("INSERT INTO `{$tablaOpciones}` (name, value) VALUES (?, ?)")->execute([$opcionTitulo, '"\\u005aZ-titulo-igual"']);
        $mismos = ['lang' => $idiomaBase, 'titleApp' => 'ZZ-titulo-igual', 'owner' => $valorSeo('owner', 'PiecesPHP'), 'description' => $valorSeo('description', 'PiecesPHP'), 'keywords' => ['PiecesPHP']];
        $r = $pedir($rutaSeo, $jwtRoot, $mismos);
        $check(($crudoTitulo() ?? '') === '"\\u005aZ-titulo-igual"', 'm4 guardar un título igual no reescribe su fila', "HTTP {$r['status']}, en la base " . var_export($crudoTitulo(), true));
        $r = $pedir($rutaSeo, $jwtRoot, ['titleApp' => 'ZZ-titulo-otro'] + $mismos);
        $check(str_contains((string) $crudoTitulo(), 'ZZ-titulo-otro'), 'm5 CANARIO: uno distinto, sí', "HTTP {$r['status']}, en la base " . var_export($crudoTitulo(), true));
        $reponerTabla();
        $check($database->query("SELECT name, value FROM `{$tablaOpciones}`")->fetchAll(\PDO::FETCH_KEY_PAIR) == $fotoOpciones, 'm6 y la tabla vuelve a quedar como estaba');

        //──── [d] La longitud ──────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[d] La aprobación de una organización pinta su longitud en «Longitud»');
        if (!$omitir('d1', \Organizations\OrganizationsRoutes::class, \SystemApprovals\SystemApprovalsRoutes::class)) {
            $database->prepare("INSERT INTO `{$tablaOrganizaciones}` (code, name, nit, folder, createdAt, createdBy, status, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute(['zz' . bin2hex(random_bytes(4)), "{$prefijo}-organizacion", 'zz-' . bin2hex(random_bytes(4)), "{$prefijo}-organizacion", $ahora, $rootID, OrganizationMapper::ACTIVE, json_encode(['baseLang' => $lang, 'langData' => new \stdClass, 'latitude' => 1.25, 'longitude' => 7.75])]);
            $organizacion = (int) $database->lastInsertId();
            $organizaciones[] = $organizacion;
            $database->prepare("INSERT INTO `{$tablaAprobaciones}` (referenceAlias, referenceValue, referenceTable, referenceDate, createdAt, createdBy, status) VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute(["{$prefijo}-organizacion", (string) $organizacion, $tablaOrganizaciones, $ahora, $ahora, $rootID, SystemApprovalsMapper::STATUS_PENDING]);
            $filaOrganizacion = (int) $database->lastInsertId();
            $aprobacion = $pedir($camino(\SystemApprovals\Controllers\SystemApprovalsController::routeName('forms-approval', ['id' => $filaOrganizacion], true)), $jwtRoot, null, false, false);
            //RETORNO-IGNORADO: cuenta la captura; si no casa, queda vacía y el caso de abajo falla.
            preg_match('#Longitud</div>\s*<div class="base-text">([^<]*)</div>#', $aprobacion['body'], $longitud);
            $check(trim($longitud[1] ?? '') === '7.75', 'd1 «Longitud» pinta 7.75, la longitud, y no la latitud (1.25)', "HTTP {$aprobacion['status']}, pinta " . var_export($longitud[1] ?? null, true));
        }

        //──── [n] Ubicaciones pinta escapado lo que viene de la base ─────────────────────────
        echoTerminal('');
        echoTerminal('[n] Ubicaciones pinta escapados los nombres en los cuatro listados y en el desplegable de regiones');
        $nombreUbicacion = "{$prefijo}-ubicacion{$marca}";
        $regionUbicacion = "{$prefijo}-region{$marca}";
        $database->prepare("INSERT INTO `{$tablaPaises}` (code, name, region, active) VALUES (?, ?, ?, 1)")->execute(['zz' . bin2hex(random_bytes(3)), $nombreUbicacion, $regionUbicacion]);
        $paisUbicacion = (int) $database->lastInsertId();
        $database->prepare("INSERT INTO `{$tablaDepartamentos}` (country, code, name, active) VALUES (?, ?, ?, 1)")->execute([$paisUbicacion, $marca, $nombreUbicacion]);
        $departamentoUbicacion = (int) $database->lastInsertId();
        $database->prepare("INSERT INTO `{$tablaCiudades}` (state, code, name, active) VALUES (?, ?, ?, 1)")->execute([$departamentoUbicacion, $marca, $nombreUbicacion]);
        $ciudadUbicacion = (int) $database->lastInsertId();
        $database->prepare("INSERT INTO `{$tablaLocalidades}` (city, address, name, latitude, longitude, active) VALUES (?, ?, ?, 4.6, -74.1, 1)")->execute([$ciudadUbicacion, $nombreUbicacion, $nombreUbicacion]);
        //Las columnas que DataTables pide, con la búsqueda por el prefijo: sin ellas el listado da 500.
        $consultaListado = function (int $columnas) use ($prefijo): string {
            $parametros = ['draw' => 1, 'start' => 0, 'length' => 50, 'search' => ['value' => $prefijo, 'regex' => 'false'], 'order' => [['column' => 0, 'dir' => 'asc']], 'columns' => []];
            for ($c = 0; $c < $columnas; $c++) {
                $parametros['columns'][] = ['data' => $c, 'name' => '', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']];
            }
            return '?' . http_build_query($parametros);
        };
        $listados = [
            'n1 países' => [\PiecesPHP\App\Locations\Controllers\Country::class, 6],
            'n2 departamentos' => [\PiecesPHP\App\Locations\Controllers\State::class, 6],
            'n3 ciudades' => [\PiecesPHP\App\Locations\Controllers\City::class, 7],
            'n4 localidades' => [\PiecesPHP\App\Locations\Controllers\Point::class, 9],
        ];
        //La siembra va igual (las tablas son del núcleo) para que la limpieza no cambie; solo se omiten las peticiones.
        if (!LOCATIONS_ENABLED) {
            echoTerminal('   [OMITIDO] n1-n6: LOCATIONS_ENABLED apagado');
            $listados = [];
        }
        foreach ($listados as $caso => [$controlador, $columnas]) {
            $r = $pedir($camino($controlador::routeName('datatables', [], true)) . $consultaListado($columnas), $jwtRoot);
            $filas = json_decode($r['body'], true)['data'] ?? [];
            $celdas = is_array($filas) ? implode("\n", array_map(fn ($fila) => is_array($fila) ? implode("\n", array_map('strval', $fila)) : '', $filas)) : '';
            $check($r['status'] === 200 && !str_contains($celdas, $marca) && str_contains($celdas, $escapar($nombreUbicacion)), "{$caso}: el listado manda el nombre escapado al DataTable", "HTTP {$r['status']}, " . (is_array($filas) ? count($filas) : 0) . ' filas');
        }
        //La clave de la opción se compara con lo guardado para marcarla: escapada una y no lo otro, se pierde la selección.
        if (LOCATIONS_ENABLED) {
            $edicion = $pedir($camino(\PiecesPHP\App\Locations\Controllers\Country::routeName('forms-edit', ['id' => $paisUbicacion], true)), $jwtRoot, null, false, false);
            $check($edicion['status'] === 200 && !str_contains($edicion['body'], $regionUbicacion) && str_contains($edicion['body'], "<option selected value='" . $escapar($regionUbicacion) . "'>" . $escapar($regionUbicacion) . '</option>'), 'n5 la edición del país pinta su región escapada y SELECCIONADA', "HTTP {$edicion['status']}");
            $alta = $pedir($camino(\PiecesPHP\App\Locations\Controllers\Country::routeName('forms-add', [], true)), $jwtRoot, null, false, false);
            $check($alta['status'] === 200 && !str_contains($alta['body'], $regionUbicacion) && str_contains($alta['body'], "value='" . $escapar($regionUbicacion) . "'>"), 'n6 el alta del país pinta la región escapada en el desplegable', "HTTP {$alta['status']}");
        }
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            //Las claves de IA, a como estaban: la fila se repone o, si no existía, se borra. Sin imprimirlas.
            foreach ($clavesOriginales as $nombre => $original) {
                $opcion = new SettingsModel($nombre);
                if ($original === null) {
                    if ($opcion->id !== null) {
                        $database->prepare('DELETE FROM `' . (new SettingsModel())->getModel()->getTable() . '` WHERE name = ?')->execute([$nombre]);
                    }
                } elseif ($opcion->id !== null) {
                    $opcion->value = $original;
                    $opcion->update();
                }
            }
            //Las opciones de secretos, a su valor crudo de antes (el correo, cifrado tal cual), sin imprimirlas.
            $tablaOpciones = (new SettingsModel())->getModel()->getTable();
            foreach ($opcionesCrudas as $nombre => $crudo) {
                if ($crudo === null) {
                    $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE name = ?")->execute([$nombre]);
                } else {
                    //INSERT si falta: f9 borra filas que existían, y un fallo a medias no puede dejarlas borradas.
                    $consulta = $database->prepare("SELECT COUNT(*) FROM `{$tablaOpciones}` WHERE name = ?");
                    $consulta->execute([$nombre]);
                    $sql = (int) $consulta->fetchColumn() > 0 ? "UPDATE `{$tablaOpciones}` SET value = ? WHERE name = ?" : "INSERT INTO `{$tablaOpciones}` (value, name) VALUES (?, ?)";
                    $database->prepare($sql)->execute([$crudo, $nombre]);
                }
            }
            $database->exec("DELETE FROM `{$tablaOpciones}` WHERE name LIKE 'zz_clave_prueba%'");
            foreach ($noticias as $id) {
                $database->exec('DELETE FROM `' . NewsMapper::TABLE . "` WHERE id = {$id}");
            }
            foreach ($categoriasNoticias as $id) {
                $database->exec("DELETE FROM `news_categories` WHERE id = {$id}");
            }
            foreach ($documentos as $id) {
                $database->exec("DELETE FROM `{$tablaAprobaciones}` WHERE referenceTable = '" . DocumentsMapper::TABLE . "' AND referenceValue = '{$id}'");
                $database->exec('DELETE FROM `' . DocumentsMapper::TABLE . "` WHERE id = {$id}");
            }
            foreach ($tiposDocumento as $id) {
                $database->exec("DELETE FROM `forms_document_types` WHERE id = {$id}");
            }
            foreach ($publicaciones as $id) {
                $database->exec("DELETE FROM `{$tablaAprobaciones}` WHERE referenceTable = '" . PublicationMapper::TABLE . "' AND referenceValue = '{$id}'");
                $database->exec('DELETE FROM `' . PublicationMapper::TABLE . "` WHERE id = {$id}");
            }
            foreach ($banners as $id) {
                $database->exec('DELETE FROM `' . BuiltInBannerMapper::TABLE . "` WHERE id = {$id}");
            }
            $database->prepare('DELETE FROM `' . LoginAttemptsModel::TABLE . '` WHERE id > ? AND usernameAttempt = ? AND extraData LIKE ?')->execute([$ultimoIntento, '', '%"' . OTPRateLimiter::VIA_PUBLIC_SUBSCRIPTION . '"%']);
            foreach ($suscriptores as $id) {
                $database->exec("DELETE FROM `newsletter_sucribers` WHERE id = {$id}");
            }
            //Y el alta mala si llegó a guardarse (solo pasa si falta la validación): no tiene id apuntado.
            $database->prepare('DELETE FROM `newsletter_sucribers` WHERE email = ?')->execute(['<img src=x onerror=zzNl()>@zz.test']);
            foreach ($organizaciones as $id) {
                $database->exec("DELETE FROM `{$tablaAprobaciones}` WHERE referenceTable = '{$tablaOrganizaciones}' AND referenceValue = '{$id}'");
                $database->exec("DELETE FROM `{$tablaOrganizaciones}` WHERE id = {$id}");
            }
            foreach ($usuarios as $id) {
                $database->exec("DELETE FROM `{$tablaAprobaciones}` WHERE referenceTable = '{$tablaUsuarios}' AND referenceValue = '{$id}'");
                $perfiles = UserProfileMapper::model();
                $perfiles->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $perfiles->delete(['belongsTo' => $id])->execute();
            }
            //Ubicaciones, de la hija al padre: las claves foráneas no dejan otro orden.
            foreach ([$tablaLocalidades, $tablaCiudades, $tablaDepartamentos, $tablaPaises] as $tablaUbicacion) {
                $database->exec("DELETE FROM `{$tablaUbicacion}` WHERE name LIKE " . $database->quote("{$prefijo}%"));
            }
            $database->exec("DELETE FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijo}%"));
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $quedan = (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query("SELECT COUNT(*) FROM `{$tablaOrganizaciones}` WHERE name LIKE " . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query('SELECT COUNT(*) FROM `newsletter_sucribers` WHERE name LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query('SELECT COUNT(*) FROM `' . BuiltInBannerMapper::TABLE . '` WHERE title LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query("SELECT COUNT(*) FROM `{$tablaAprobaciones}` WHERE referenceAlias LIKE " . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query('SELECT COUNT(*) FROM `newsletter_sucribers` WHERE email LIKE ' . $database->quote("{$prefijo}%") . ' OR email = ' . $database->quote('<img src=x onerror=zzNl()>@zz.test'))->fetchColumn()
         + (int) $database->query('SELECT COUNT(*) FROM `' . NewsMapper::TABLE . '` WHERE newsTitle LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query('SELECT COUNT(*) FROM `' . DocumentsMapper::TABLE . '` WHERE documentName LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $quedanUbicaciones = 0;
        foreach ([$tablaLocalidades, $tablaCiudades, $tablaDepartamentos, $tablaPaises] as $tablaUbicacion) {
            $quedanUbicaciones += (int) $database->query("SELECT COUNT(*) FROM `{$tablaUbicacion}` WHERE name LIKE " . $database->quote("{$prefijo}%"))->fetchColumn();
        }
        $check($quedanUbicaciones === 0, 'z4 no queda ningún país, departamento, ciudad ni localidad de la prueba', "quedan {$quedanUbicaciones}");
        $check($quedan === 0, 'z1 no queda ningún usuario, organización, suscriptor, banner ni fila de aprobación de la prueba', "quedan {$quedan}");
        $reponer = true;
        foreach ($clavesOriginales as $nombre => $original) {
            $reponer = $reponer && SettingsModel::getConfigValue($nombre) === $original;
        }
        $check($reponer, 'z2 las claves de IA quedan como estaban (comparadas, no impresas)');
        $opcionesIguales = true;
        $tablaOpciones = (new SettingsModel())->getModel()->getTable();
        foreach ($opcionesCrudas as $nombre => $crudo) {
            $consulta = $database->prepare("SELECT value FROM `{$tablaOpciones}` WHERE name = ?");
            $consulta->execute([$nombre]);
            $ahoraCrudo = $consulta->fetchColumn();
            $opcionesIguales = $opcionesIguales && ($ahoraCrudo === false ? null : (string) $ahoraCrudo) === $crudo;
        }
        $check($opcionesIguales, 'z3 el correo y osTicket quedan con su valor crudo de antes (comparado, no impreso)');
    }

    return $balance();

})->setDescription('Lo que escribe un usuario se pinta escapado (URL pedida, boletín, textarea, plantillas de correo) y los secretos no viajan al HTML; el boletín comprueba el correo por marcador; la pantalla del correo y osTicket son del principal; la acción genérica solo guarda colores de marca válidos; y el SEO solo acepta los idiomas de la instalación. Por HTTP.')->setEffects([CliActions::EFFECT_DATABASE])->register();
