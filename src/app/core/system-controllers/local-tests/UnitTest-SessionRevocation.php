<?php

//La revocación de sesiones (ADR 0026) medida por HTTP: la comprobación vive en `src/index.php` y solo corre al servir.
//Crea usuarios y organizaciones zz-prueba-rev-*, un borrador de publicación y mueve la marca global; lo retira todo y lo comprueba.
//@areas src/app/classes/EventsLog/
//@areas src/app/classes/MySpace/
//@areas src/app/classes/Organizations/
//@areas src/app/classes/PiecesPHP/Settings/
//@areas src/app/classes/Publications/
//@areas src/app/classes/SystemApprovals/
//@requires-module EventsLog\LogsRoutes
//@requires-module Organizations\OrganizationsRoutes
//@requires-module PiecesPHP\Notifications\NotificationsRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes

use EventsLog\Mappers\LogsMapper;
use Organizations\Controllers\OrganizationsController;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseToken;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use Publications\Mappers\PublicationMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\SystemApprovalsMiddleware;

//Con $revokeAllReal, también cierra TODAS las sesiones de la instalación con la tarea de verdad (g3-g6): echa a quien esté dentro,
//así que va en su propia suite, que gates no corre si no se le pide (CliActions::EFFECT_SESSIONS).
$sessionRevocation = function (bool $revokeAllReal) {

    echoTerminal("\e[33m[TEST:SessionRevocation] Un token revocado deja de valer, y nadie cierra lo que no le toca\e[39m");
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

    //`base_url` en el terminal es `http://localhost` (bootstrap.php fuerza HTTP_HOST): no sirve. Igual que access-without-session.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrixPath = $proyecto . '/files/dev/permissions-matrix.json';
        if (is_file($matrixPath)) {
            $matrix = json_decode((string) file_get_contents($matrixPath), true);
            $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
        }
    }
    $base = rtrim($base, '/');

    //La ruta de cada nombre la resuelve el enrutador, no un literal: si alguien la mueve, la prueba la sigue. Igual que
    //`route-inventory`; en el terminal sale sin host, y si saliera con él se queda solo la ruta.
    $ruta = function (string $nombre, array $parametros = []): ?string {
        $url = get_route($nombre, $parametros, true);
        if (!is_string($url) || $url === '') {
            return null;
        }
        $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        return '/' . ltrim($path, '/');
    };

    $nombres = [
        'propia' => 'my-space-admin-revoke-my-sessions',
        'ajena' => 'users-revoke-sessions-request',
        'protegida' => 'my-space-admin-user-security',
        'acceso' => 'users-form-login',
        'publica' => 'publications-single',
    ];

    //─── Canario ────────────────────────────────────────────────────────────────────────────────
    echoTerminal('[canario] Lo que esta prueba da por hecho');
    $check($base !== '', 'c1 hay una base con la que pedir', 'ni PCSPHP_WALK_BASE ni files/dev/permissions-matrix.json');
    foreach ($nombres as $nombre) {
        $check(is_array(get_route_info($nombre)), "c2 existe la ruta {$nombre}");
    }
    $infoPublica = get_route_info($nombres['publica']);
    $infoProtegida = get_route_info($nombres['protegida']);
    $check(is_array($infoPublica) && ($infoPublica['require_login'] ?? true) === false, "c3 {$nombres['publica']} sigue SIN exigir sesión");
    $check(is_array($infoProtegida) && ($infoProtegida['require_login'] ?? false) === true, "c4 {$nombres['protegida']} sigue exigiendo sesión");
    $check(in_array(UsersModel::TYPE_USER_ADMIN_GRAL, PublicationMapper::CAN_VIEW_DRAFT), 'c5 el administrador general sigue viendo borradores');
    if ($failed > 0) {
        echoTerminal("\e[31m Lo que la prueba da por hecho no se cumple: lo que midiera no significaría nada. \e[39m");
        return $balance();
    }
    echoTerminal(' ');

    $cabeceraToken = SessionToken::headerName();

    /**
     * @return array{status:int,body:string,location:string,cookies:list<string>,json:mixed}
     */
    $pedir = function (string $metodo, string $path, ?string $jwt = null, array $datos = [], bool $xhr = true, array $cookiesEnviadas = []) use ($base, $cabeceraToken): array {
        $cabeceras = [];
        if ($jwt !== null) {
            $cabeceras[] = "{$cabeceraToken}: {$jwt}";
        }
        if ($xhr) {
            $cabeceras[] = 'X-Requested-With: XMLHttpRequest';
        }
        $cookies = [];
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($path, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            //Sin esto una redirección al acceso se seguiría sola y un 302 se leería como 200.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $cabeceras,
            CURLOPT_HEADERFUNCTION => function (\CurlHandle $h, string $linea) use (&$cookies): int {
                if (stripos($linea, 'Set-Cookie:') === 0) {
                    $cookies[] = trim(substr($linea, 11));
                }
                return strlen($linea);
            },
        ]);
        if ($cookiesEnviadas !== []) {
            \Terminal\TestRun::curlSetopt($handle, CURLOPT_COOKIE, implode('; ', array_map(fn($n, $v) => "{$n}={$v}", array_keys($cookiesEnviadas), $cookiesEnviadas)));
        }
        if ($metodo === 'POST') {
            \Terminal\TestRun::curlSetopt($handle, CURLOPT_POST, true);
            \Terminal\TestRun::curlSetopt($handle, CURLOPT_POSTFIELDS, http_build_query($datos));
        }
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $location = (string) curl_getinfo($handle, CURLINFO_REDIRECT_URL);
        //Sin curl_close(): deprecado desde PHP 8.5 y sin efecto desde la 8.0, y aquí una deprecación aborta.
        $body = is_string($body) ? $body : '';
        return ['status' => $status, 'body' => $body, 'location' => $location, 'cookies' => $cookies, 'json' => json_decode($body, true)];
    };

    //Un token como los del producto: solo el id (`generateToken()` pone la hora de creación).
    $token = fn(int $id): string => UserSessions::issueToken($id);
    //DENTRO es que la ruta protegida no lo manda al acceso: un general con el perfil sin completar recibe un 302 a su
    //perfil, y eso también es estar identificado. FUERA es el 302 al acceso.
    $ultimaEntrada = '';
    $acceso = (string) $ruta($nombres['acceso']);
    $entra = function (?string $jwt) use ($pedir, $ruta, $nombres, $acceso, &$ultimaEntrada): string {
        $r = $pedir('GET', (string) $ruta($nombres['protegida']), $jwt, [], false);
        $ultimaEntrada = 'HTTP ' . $r['status'] . ($r['location'] !== '' ? " → {$r['location']}" : '');
        if ($r['status'] === 302 && str_contains($r['location'], $acceso)) {
            return 'FUERA';
        }
        return in_array($r['status'], [200, 302], true) ? 'DENTRO' : "HTTP {$r['status']}";
    };
    $marcaDe = function (int $id): ?string {
        $fila = UsersModel::model();
        $fila->resetAll();
        $fila->select('sessionsValidFrom')->where(['id' => $id])->execute();
        $valor = ((array) $fila->result())[0]->sessionsValidFrom ?? null;
        return is_string($valor) ? $valor : null;
    };
    //Espera a que empiece un segundo nuevo: separa lo que debe nacer DESPUÉS de una marca, que tiene resolución de segundo.
    $siguienteSegundo = function (int $despuesDe): void {
        while (time() <= $despuesDe) {
            usleep(20000);
        }
    };
    $pareceToken = fn(string $texto): bool => preg_match('/eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+/', $texto) === 1;

    $prefijo = 'zz-prueba-rev-' . bin2hex(random_bytes(3));
    $usuariosDelPrefijo = function () use ($prefijo): array {
        $m = UsersModel::model();
        $m->resetAll();
        $m->select()->where(new WhereSegment([WhereItem::like('username', "{$prefijo}%")]))->execute();
        return array_values((array) $m->result());
    };
    $crear = function (string $sufijo, int $tipo, int $estado = UsersModel::STATUS_USER_ACTIVE, ?int $organizacion = null) use ($prefijo): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Nadie entra con contraseña: los tokens los fabrica la prueba. Aleatoria y solo en memoria.
        //Coste 4 y no el de producción: password_verify() acepta cualquier coste y en src/app no hay password_needs_rehash(), así que el acceso sigue el mismo camino; solo se ahorra el hash lento.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_BCRYPT, ['cost' => 4]);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Prueba';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = $estado;
        $u->failedAttempts = 0;
        $u->organization = $organizacion ?? OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        return (int) $u->id;
    };
    //QUIÉN LA CREA IMPORTA: la que firma root o un administrador general queda aprobada sola, y el terminal firma como
    //root. Para una organización SIN aprobar se le presta un general como creador, como en el alta pública.
    $organizacion = function (string $sufijo, int $estado, ?int $creador = null) use ($prefijo): int {
        $usuarioPrevio = get_config('current_user');
        $guardadoPrevio = get_config('pcsphp_current_user_stored');
        try {
            if ($creador !== null) {
                set_config('current_user', (object) ['id' => $creador]);
                set_config('pcsphp_current_user_stored', null);
            }
            $nueva = OrganizationsController::createOrganization(['name' => "{$prefijo}-{$sufijo}", 'nit' => "{$prefijo}-{$sufijo}"]);
        } finally {
            set_config('current_user', $usuarioPrevio);
            set_config('pcsphp_current_user_stored', $guardadoPrevio);
        }
        if ($nueva === null || $nueva->id === null) {
            return 0;
        }
        $o = new OrganizationMapper((int) $nueva->id);
        $o->status = $estado;
        $o->update();
        return (int) $o->id;
    };

    $marcaGlobalExistia = SettingsModel::optionExists(SessionToken::MINIMUM_DATE_CONFIG);
    $marcaGlobalPrevia = SettingsModel::getConfigValue(SessionToken::MINIMUM_DATE_CONFIG);
    $ultimoLog = (function (): int {
        $m = LogsMapper::model();
        $m->resetAll();
        $m->select('MAX(id) AS ultimo')->execute();
        return (int) (((array) $m->result())[0]->ultimo ?? 0);
    })();
    $publicacionID = null;
    $ids = [];

    try {
        $ids['general'] = $crear('general', UsersModel::TYPE_USER_GENERAL);
        $ids['otro'] = $crear('otro', UsersModel::TYPE_USER_GENERAL);
        $ids['admin'] = $crear('admin', UsersModel::TYPE_USER_ADMIN_GRAL);
        $ids['lector'] = $crear('lector', UsersModel::TYPE_USER_ADMIN_GRAL);
        $ids['rootA'] = $crear('root-a', UsersModel::TYPE_USER_ROOT);
        $ids['rootB'] = $crear('root-b', UsersModel::TYPE_USER_ROOT);
        $check(count(array_filter($ids, fn($id) => $id > 0)) === 6, 'banco: los seis primeros usuarios de la prueba creados', (string) json_encode($ids));
        $check($entra($token($ids['general'])) === 'DENTRO', 'banco: un token recién fabricado entra (sin él, todo rechazo sería gratis)', $ultimaEntrada);
        echoTerminal(' ');

        //─── A · El usuario cierra sus sesiones ─────────────────────────────────────────────────
        echoTerminal('[A] Cerrar mis sesiones: el token con el que se pide y uno anterior dejan de valer');
        $anterior = $token($ids['general']);
        $siguienteSegundo(time());
        $actual = $token($ids['general']);
        $check($entra($anterior) === 'DENTRO' && $entra($actual) === 'DENTRO', 'a1 los dos tokens entran antes de cerrar');
        $r = $pedir('POST', (string) $ruta($nombres['propia']), $actual);
        $marca = $marcaDe($ids['general']);
        $check($r['status'] === 200 && ($r['json']['success'] ?? null) === true, 'a2 cerrar mis sesiones responde 200 con éxito', 'HTTP ' . $r['status'] . ' ' . mb_substr($r['body'], 0, 120));
        $check($marca !== null, 'a3 y la marca del usuario queda puesta', 'marca ' . var_export($marca, true));
        $check(!$pareceToken($r['body']) && !$pareceToken(implode("\n", $r['cookies'])), 'a4 la respuesta NO trae un token nuevo, ni en el cuerpo ni en una cookie');
        $check(str_contains((string) ($r['json']['values']['redirect_to'] ?? ''), (string) $ruta($nombres['acceso'])), 'a5 y manda al cliente al acceso', (string) ($r['json']['values']['redirect_to'] ?? 'sin redirect_to'));
        $borraCookie = count(array_filter($r['cookies'], fn($c) => str_starts_with($c, "{$cabeceraToken}=;") || str_starts_with($c, "{$cabeceraToken}=deleted"))) > 0;
        $check($borraCookie, 'a6 y caduca la cookie de sesión', implode(' | ', $r['cookies']));
        $check($entra($actual) === 'FUERA', 'a7 el MISMO token ya no entra: va al acceso', $ultimaEntrada);
        $check($entra($anterior) === 'FUERA', 'a8 el token anterior tampoco');
        $check($pedir('GET', (string) $ruta($nombres['protegida']), $actual)['status'] === 401, 'a9 y una petición de datos con él recibe 401');
        echoTerminal(' ');

        //─── B · Mismo segundo ──────────────────────────────────────────────────────────────────
        echoTerminal('[B] Un token del MISMO segundo que la marca queda revocado; uno del segundo siguiente, no');
        $siguienteSegundo(time());
        $mismo = $token($ids['general']);
        $r = $pedir('POST', (string) $ruta($nombres['propia']), $mismo);
        $marca = (string) $marcaDe($ids['general']);
        $creado = BaseToken::getCreated($mismo);
        $check($r['status'] === 200, 'b1 cerrar con un token recién fabricado responde 200', 'HTTP ' . $r['status']);
        $check(is_int($creado) && $creado === strtotime($marca), 'b2 el token nació en el mismo segundo que la marca', "token {$creado}, marca " . strtotime($marca));
        $check($entra($mismo) === 'FUERA', 'b3 y aun así queda revocado (la comparación es <=)');
        $siguienteSegundo((int) strtotime($marca));
        $despues = $token($ids['general']);
        $check($entra($despues) === 'DENTRO', 'b4 DISCRIMINANTE: un token nacido después de la marca sí entra');
        echoTerminal(' ');

        //─── C · El administrador ───────────────────────────────────────────────────────────────
        echoTerminal('[C] Cerrar las sesiones de otro: códigos de error y la guarda de root');
        $admin = $token($ids['admin']);
        $general = $token($ids['general']);
        $ajena = (string) $ruta($nombres['ajena']);
        $c = $pedir('POST', $ajena, $admin, []);
        $check($c['status'] === 400, 'c1 sin id → 400', 'HTTP ' . $c['status']);
        $c = $pedir('POST', $ajena, $admin, ['id' => 'abc']);
        $check($c['status'] === 400, 'c2 id que no es un entero → 400', 'HTTP ' . $c['status']);
        $c = $pedir('POST', $ajena, $admin, ['id' => '999999999']);
        $check($c['status'] === 404, 'c3 id que no existe → 404', 'HTTP ' . $c['status']);
        $c = $pedir('POST', $ajena, $general, ['id' => (string) $ids['otro']]);
        $check($c['status'] === 403, 'c4 un usuario general → 403, no 200 con success false', 'HTTP ' . $c['status']);
        $check($marcaDe($ids['otro']) === null, 'c5 y la víctima sigue sin marca');
        $c = $pedir('POST', $ajena, $admin, ['id' => (string) $ids['rootB']]);
        $check($c['status'] === 403, 'c6 el administrador general contra un root → 403', 'HTTP ' . $c['status']);
        $check($marcaDe($ids['rootB']) === null, 'c7 y el root sigue sin marca');
        $rootB = $token($ids['rootB']);
        $c = $pedir('POST', $ajena, $token($ids['rootA']), ['id' => (string) $ids['rootB']]);
        $check($c['status'] === 200 && ($c['json']['success'] ?? null) === true, 'c8 root contra root → 200', 'HTTP ' . $c['status'] . ' ' . mb_substr($c['body'], 0, 120));
        $check($marcaDe($ids['rootB']) !== null && $entra($rootB) === 'FUERA', 'c9 y el token del root B deja de valer');
        $otro = $token($ids['otro']);
        $c = $pedir('POST', $ajena, $admin, ['id' => (string) $ids['otro']]);
        $check($c['status'] === 200 && !$pareceToken($c['body']) && !$pareceToken(implode("\n", $c['cookies'])), 'c10 el administrador contra un general → 200, sin token en la respuesta', 'HTTP ' . $c['status']);
        $check($entra($otro) === 'FUERA' && $entra($admin) === 'DENTRO', 'c11 cae el token del general, y el del administrador sigue');
        //El aviso se pinta como HTML en el panel y el nombre lo elige el propio usuario: tiene que llegar escapado.
        $conHTML = $crear('agente-<img src=x onerror=1>', UsersModel::TYPE_USER_GENERAL);
        $c = $pedir('POST', $ajena, $admin, ['id' => (string) $conHTML]);
        $mensajeHTML = (string) ($c['json']['message'] ?? '');
        $check($c['status'] === 200 && str_contains($mensajeHTML, '&lt;img src=x onerror=1&gt;') && !str_contains($mensajeHTML, '<img'), 'c12 DISCRIMINANTE: el nombre con HTML llega escapado en el aviso, no como etiqueta', mb_substr($mensajeHTML, 0, 160));
        echoTerminal(' ');

        //─── D · El cuerpo no elige al sujeto ───────────────────────────────────────────────────
        echoTerminal('[D] Cerrar MIS sesiones con el id de otro en el cuerpo solo cierra las mías');
        $siguienteSegundo((int) strtotime((string) $marcaDe($ids['otro'])));
        $otroNuevo = $token($ids['otro']);
        $marcaOtro = $marcaDe($ids['otro']);
        $siguienteSegundo((int) strtotime((string) $marcaDe($ids['general'])));
        $mio = $token($ids['general']);
        $d = $pedir('POST', (string) $ruta($nombres['propia']), $mio, ['id' => (string) $ids['otro']]);
        $check($d['status'] === 200, 'd1 la petición responde 200', 'HTTP ' . $d['status']);
        $check($marcaDe($ids['otro']) === $marcaOtro && $entra($otroNuevo) === 'DENTRO', 'd2 la marca del otro NO se movió y su token sigue entrando', var_export($marcaDe($ids['otro']), true) . ' / ' . var_export($marcaOtro, true));
        $check($entra($mio) === 'FUERA', 'd3 y el que pidió sí quedó fuera');
        echoTerminal(' ');

        //─── E · P78: una ruta sin require_login ────────────────────────────────────────────────
        echoTerminal("[E] P78: con un token revocado, {$nombres['publica']} trata al usuario como visitante");
        //La categoría sale de las categorías, no de una publicación: sin publicaciones en la base, eso daba 0 y la clave foránea fallaba.
        $molde = \Publications\Mappers\PublicationCategoryMapper::model();
        $molde->resetAll();
        $molde->select('id')->execute(false, 1);
        $categoria = (int) (((array) $molde->result())[0]->id ?? \Publications\Mappers\PublicationCategoryMapper::uncategorizedCategory()->id);
        $p = new PublicationMapper();
        $lang = get_config('default_lang');
        $p->baseLang = $lang;
        $p->setLangData($lang, 'title', "{$prefijo} borrador");
        $p->setLangData($lang, 'content', 'Borrador de la prueba de revocación.');
        $p->setLangData($lang, 'seoDescription', '');
        $p->setLangData($lang, 'publicDate', new \DateTime());
        $p->setLangData($lang, 'startDate', null);
        $p->setLangData($lang, 'endDate', null);
        $p->setLangData($lang, 'category', $categoria);
        $p->setLangData($lang, 'visits', 0);
        $p->setLangData($lang, 'author', $ids['lector']);
        $p->setLangData($lang, 'folder', str_replace('.', '', uniqid()));
        $p->setLangData($lang, 'featured', PublicationMapper::UNFEATURED);
        $p->setLangData($lang, 'mainImage', 'statics/images/zz-prueba.jpg');
        $p->setLangData($lang, 'thumbImage', 'statics/images/zz-prueba.jpg');
        $p->setLangData($lang, 'ogImage', '');
        $p->status = PublicationMapper::DRAFT;
        //`save()` exige un usuario en sesión, y el terminal no tiene: se le presta el autor y se devuelve el que había.
        $usuarioPrevio = get_config('current_user');
        $guardadoPrevio = get_config('pcsphp_current_user_stored');
        try {
            set_config('current_user', (object) ['id' => $ids['lector']]);
            set_config('pcsphp_current_user_stored', null);
            $p->save();
        } finally {
            set_config('current_user', $usuarioPrevio);
            set_config('pcsphp_current_user_stored', $guardadoPrevio);
        }
        $publicacionID = $p->id !== null ? (int) $p->id : null;
        $check($publicacionID !== null, 'e0 banco: un borrador de publicación creado', (string) $publicacionID);
        $rutaPublica = (string) $ruta($nombres['publica'], ['slug' => $p->getSlug()]);
        $lector = $token($ids['lector']);
        $e1 = $pedir('GET', $rutaPublica, $lector, [], false);
        $check($e1['status'] === 200, 'e1 DISCRIMINANTE: con sesión válida el administrador ve el borrador', "HTTP {$e1['status']} en {$rutaPublica}");
        $e2 = $pedir('GET', $rutaPublica, null, [], false);
        $check($e2['status'] === 404, 'e2 un visitante no lo ve', 'HTTP ' . $e2['status']);
        $check((new UsersModel())->revokeSessions($ids['lector']), 'e3 banco: se revocan las sesiones del administrador');
        $e4 = $pedir('GET', $rutaPublica, $lector, [], false);
        $check($e4['status'] === 404, 'e4 con su token REVOCADO tampoco: la ruta lo trata como visitante', 'HTTP ' . $e4['status']);
        echoTerminal(' ');

        //─── F · Cerrar sesión con un token revocado ────────────────────────────────────────────
        echoTerminal('[F] Con un token revocado se llega al formulario de acceso (cerrar sesión sigue funcionando)');
        $f1 = $pedir('GET', (string) $ruta($nombres['acceso']), $lector, [], false);
        $check($f1['status'] === 200, 'f1 el formulario de acceso responde 200 con el token revocado', 'HTTP ' . $f1['status'] . ($f1['location'] !== '' ? " → {$f1['location']}" : ''));
        $siguienteSegundo((int) strtotime((string) $marcaDe($ids['lector'])));
        $f2 = $pedir('GET', (string) $ruta($nombres['acceso']), $token($ids['lector']), [], false);
        $check($f2['status'] === 302, 'f2 DISCRIMINANTE: con uno válido, el acceso redirige al panel', 'HTTP ' . $f2['status']);
        echoTerminal(' ');

        //─── P · Los accesos parciales ──────────────────────────────────────────────────────────
        echoTerminal('[P] Accesos parciales: qué estados siguen entrando, cuáles no, y el recorte del no aprobado');
        //`index.php` fija el usuario actual SOLO con la sesión viva: aquí se congela qué estados NO la matan y cuáles sí.
        //Y el recorte del NO APROBADO (`SystemApprovalsMiddleware`), que depende de ese usuario actual.
        $orgPendiente = $organizacion('org-pendiente', OrganizationMapper::PENDING_APPROVAL);
        $orgInactiva = $organizacion('org-inactiva', OrganizationMapper::INACTIVE);
        $orgConJefe = $organizacion('org-jefe', OrganizationMapper::ACTIVE);
        $check($orgPendiente > 0 && $orgInactiva > 0 && $orgConJefe > 0, 'p0 banco: tres organizaciones de la prueba', "{$orgPendiente}, {$orgInactiva}, {$orgConJefe}");
        //Administradores generales, para que la ruta pública (el borrador) distinga identificado de visitante.
        $tipoP = UsersModel::TYPE_USER_ADMIN_GRAL;
        foreach (['pA' => 'p-activo', 'pB' => 'p-por-aprobar', 'pC' => 'p-rechazado', 'pD' => 'p-bloqueado', 'pG' => 'p-inactivo'] as $clave => $sufijo) {
            $ids[$clave] = $crear($sufijo, $tipoP);
        }
        $ids['pE'] = $crear('p-org-pendiente', $tipoP, UsersModel::STATUS_USER_ACTIVE, $orgPendiente);
        $ids['pF'] = $crear('p-org-inactiva', $tipoP, UsersModel::STATUS_USER_ACTIVE, $orgInactiva);
        //El administrador de una organización es un GENERAL: lo que gana por serlo son las rutas de usuarios.
        $ids['pI'] = $crear('p-jefe', UsersModel::TYPE_USER_GENERAL, UsersModel::STATUS_USER_ACTIVE, $orgConJefe);
        $ids['pJ'] = $crear('p-raso', UsersModel::TYPE_USER_GENERAL, UsersModel::STATUS_USER_ACTIVE, $orgConJefe);
        //El no aprobado: general, por aprobar, en una organización que tampoco lo está. Y su control, en la global, antes.
        $ids['pL'] = $crear('p-aprobado', UsersModel::TYPE_USER_GENERAL);
        $orgSinAprobar = $organizacion('org-sin-aprobar', OrganizationMapper::PENDING_APPROVAL, $ids['pL']);
        $ids['pK'] = $crear('p-no-aprobado', UsersModel::TYPE_USER_GENERAL, UsersModel::STATUS_USER_APPROVED_PENDING, $orgSinAprobar);
        $check($orgSinAprobar > 0, 'p0 banco: una organización creada por un general, que no se aprueba sola', (string) $orgSinAprobar);
        $conJefe = new OrganizationMapper($orgConJefe);
        $conJefe->administrator = $ids['pI'];
        $conJefe->update();

        //TRAMPA DEL BANCO: `SystemApprovalManager::init()` PONE ACTIVO, en su primera petición, al usuario nuevo de una
        //organización aprobada. Por eso: alta, una petición para que corra ese registro, y DESPUÉS el estado.
        $pedir('GET', $acceso, null, [], false);
        $estados = [
            'pB' => UsersModel::STATUS_USER_APPROVED_PENDING,
            'pC' => UsersModel::STATUS_USER_REJECTED,
            'pD' => UsersModel::STATUS_USER_ATTEMPTS_BLOCK,
            'pG' => UsersModel::STATUS_USER_INACTIVE,
        ];
        foreach ($estados as $clave => $estado) {
            (new UsersModel())->changeStatus($estado, $ids[$clave]);
        }
        $estados['pK'] = UsersModel::STATUS_USER_APPROVED_PENDING;
        $estadoDe = function (int $id): ?int {
            $fila = UsersModel::model();
            $fila->resetAll();
            $fila->select('status')->where(['id' => $id])->execute();
            $valor = ((array) $fila->result())[0]->status ?? null;
            return $valor !== null ? (int) $valor : null;
        };
        $bancoEnPie = function () use ($estados, $ids, $estadoDe, $orgPendiente, $orgInactiva, $orgSinAprobar): string {
            $mal = [];
            foreach ($estados as $clave => $estado) {
                if ($estadoDe($ids[$clave]) !== $estado) {
                    $mal[] = "{$clave}: " . var_export($estadoDe($ids[$clave]), true) . " en vez de {$estado}";
                }
            }
            foreach ([$orgPendiente => OrganizationMapper::PENDING_APPROVAL, $orgInactiva => OrganizationMapper::INACTIVE, $orgSinAprobar => OrganizationMapper::PENDING_APPROVAL] as $id => $estado) {
                $guardado = (new OrganizationMapper($id))->status;
                if ((int) $guardado !== $estado) {
                    $mal[] = "organización {$id}: " . var_export($guardado, true) . " en vez de {$estado}";
                }
            }
            return implode('; ', $mal);
        };
        $check($bancoEnPie() === '', 'p0 banco: los estados de usuarios y organizaciones están como se pidieron ANTES de medir', $bancoEnPie());

        $listado = (string) $ruta('users-list');
        $medir = function (string $caso, string $jwt) use ($entra, $pedir, $rutaPublica, $listado, &$ultimaEntrada): array {
            $protegida = $entra($jwt);
            $detalle = $ultimaEntrada;
            $publica = $pedir('GET', $rutaPublica, $jwt, [], false)['status'];
            $datos = $pedir('GET', $listado, $jwt)['status'];
            echoTerminal("      MEDIDA {$caso}: protegida {$protegida} ({$detalle}) · pública HTTP {$publica} · listado de usuarios (XHR) HTTP {$datos}");
            return [$protegida, $publica, $datos];
        };
        $casos = [
            'A activo, organización activa' => [$token($ids['pA']), 'DENTRO', 200],
            'B usuario por aprobar' => [$token($ids['pB']), 'DENTRO', 200],
            'C usuario rechazado' => [$token($ids['pC']), 'DENTRO', 200],
            'D usuario bloqueado por intentos' => [$token($ids['pD']), 'DENTRO', 200],
            'E organización pendiente' => [$token($ids['pE']), 'DENTRO', 200],
            'F organización inactiva' => [$token($ids['pF']), 'FUERA', 404],
            'G usuario inactivo' => [$token($ids['pG']), 'FUERA', 404],
            'H token caducado de un activo' => [SessionToken::generateToken(['id' => $ids['pA']], null, -60, false), 'FUERA', 404],
        ];
        foreach ($casos as $caso => [$jwt, $protegidaEsperada, $publicaEsperada]) {
            [$protegida, $publica] = $medir($caso, $jwt);
            $letra = strtolower($caso[0]);
            $check($protegida === $protegidaEsperada, "p{$letra}1 {$caso}: la ruta protegida lo deja {$protegidaEsperada}", $protegida);
            $check($publica === $publicaEsperada, "p{$letra}2 {$caso}: la ruta pública " . ($publicaEsperada === 200 ? 'lo ve como identificado' : 'lo trata como visitante'), "HTTP {$publica}");
        }
        [$jefeProtegida, , $jefeListado] = $medir('I administrador de su organización', $token($ids['pI']));
        [, , $rasoListado] = $medir('J general de la misma organización (control de I)', $token($ids['pJ']));
        $check($jefeProtegida === 'DENTRO', 'pi1 I: el administrador de una organización entra', $jefeProtegida);
        $check($jefeListado === 200, 'pi2 I: y abre el listado de usuarios, que gana por serlo', "HTTP {$jefeListado}");
        $check($rasoListado === 403, 'pi3 DISCRIMINANTE: un general de la misma organización que no la administra, no', "HTTP {$rasoListado}");

        //K: la ruta recortada se ELIGE midiendo: una GET sin parámetros que el rol general tiene, que el recorte del
        //no aprobado no conserva, y que al general aprobado le responde 200.
        $noAprobado = $token($ids['pK']);
        $aprobado = $token($ids['pL']);
        $generales = (array) (get_config('roles')['baseInitialSegmentedPermissions']['generals'] ?? []);
        $candidatas = [];
        foreach (get_routes() as $nombreRuta => $info) {
            $nombreRuta = (string) $nombreRuta;
            if (($info['method'] ?? '') === 'GET' && ($info['require_login'] ?? false) === true && count((array) ($info['parameters'] ?? [])) === 0
                && !SystemApprovalsMiddleware::keepsWhenNotApproved($nombreRuta) && !in_array($nombreRuta, $generales, true)
                && !str_starts_with($nombreRuta, 'terminal-')) {
                $candidatas[] = $nombreRuta;
            }
        }
        sort($candidatas);
        $recortada = null;
        foreach ($candidatas as $candidata) {
            $url = $ruta($candidata);
            if ($url !== null && $pedir('GET', $url, $aprobado)['status'] === 200) {
                $recortada = $candidata;
                break;
            }
        }
        $check($recortada !== null, 'pk0 banco: hay una ruta del rol general fuera del recorte que el aprobado abre', count($candidatas) . ' candidatas');
        [$kProtegida] = $medir('K general NO aprobado, organización pendiente', $noAprobado);
        //Sin pk2 (JC): ningún tipo que ve borradores puede quedar sin aprobar (UsersApprovalHandler los aprueba solos), y
        //ninguna salida pública distingue la sesión de un general: lo que pk2 medía no se ve por HTTP.
        $kRecortada = $recortada !== null ? $pedir('GET', (string) $ruta($recortada), $noAprobado)['status'] : 0;
        echoTerminal("      MEDIDA K, ruta recortada {$recortada} (XHR): no aprobado HTTP {$kRecortada} · aprobado HTTP 200");
        $check($kProtegida === 'DENTRO', 'pk1 K: el no aprobado ENTRA: conserva su espacio', $kProtegida);
        $check($kRecortada === 403, "pk3 K: pero {$recortada}, que su rol tiene, le responde 403: el recorte sigue aplicándose", "HTTP {$kRecortada}");
        //La lista de lo que conserva el no aprobado nombra rutas por su nombre: si una se renombra y la lista no, la pierde sin ruido.
        $kMapbox = $pedir('GET', (string) $ruta('configurations-integrations-mapbox-key'), $noAprobado)['status'];
        $check($kMapbox === 200, 'pk4 K: y conserva la clave de Mapbox, que el recorte le deja por nombre', "HTTP {$kMapbox}");
        $check($bancoEnPie() === '', 'p9 banco: los estados siguen como se pidieron DESPUÉS de medir (nada los movió por el camino)', $bancoEnPie());
        echoTerminal(' ');

        //─── X · La regla de las dos marcas, y quién la pregunta antes de renovar ────────────────
        echoTerminal('[X] Un token vale si nació DESPUÉS de las marcas; y un caducado no se renueva sin preguntarlo');
        //La marca global de este proceso, para fabricar los casos alrededor de ella.
        $global = SessionToken::minimumDateCreated()->getTimestamp();
        $marca = date('Y-m-d H:i:s', $global + 3600);
        $casos = [
            'limpio: posterior a la global y sin marca de usuario' => [$global + 10, null, true],
            'marca de usuario vacía' => [$global + 10, '   ', true],
            'posterior a las dos marcas' => [$global + 3601, $marca, true],
            'revocado: anterior a la marca del usuario' => [$global + 10, $marca, false],
            'el mismo segundo que la marca del usuario' => [$global + 3600, $marca, false],
            'anterior a la marca global' => [$global - 1, null, false],
            'el mismo segundo que la marca global' => [$global, null, false],
            'sin fecha entera' => [null, null, false],
            'marca de usuario que no es una fecha: falla cerrado' => [$global + 10, 'no-es-una-fecha', false],
            //El dato llega del token caducado: si ese camino se rompe, llega NULO o en cero, y las dos
            //formas tienen que NEGAR. Es lo que impide que un dato ausente se lea como permiso.
            'dato vacío: el cero de la época' => [0, null, false],
            'dato vacío con marca de usuario' => [null, $marca, false],
            'dato vacío y marca ilegible' => [null, 'no-es-una-fecha', false],
        ];
        foreach ($casos as $nombre => [$creado, $marcaUsuario, $esperado]) {
            $obtenido = SessionToken::isCreatedAfterMarks($creado, $marcaUsuario);
            $check($obtenido === $esperado, "x1 {$nombre} → " . ($esperado ? 'vale' : 'no vale'), var_export($obtenido, true));
        }
        //El bloque que renueva un token caducado tiene que preguntarlo ANTES de fabricar el nuevo: el nuevo nace
        //después de cualquier marca, y con él un revocado entraba. Por tokens, para que un comentario no cuente.
        $fuente = (string) file_get_contents(basepath('index.php'));
        $desde = mb_strpos($fuente, 'if ($ignoreExpired && ');
        $hasta = $desde !== false ? mb_strpos($fuente, '//Verifica la validez del usuario activo', $desde) : false;
        $check($desde !== false && $hasta !== false, 'x2 canario: el bloque que renueva un token caducado se encuentra en src/index.php');
        $llamadas = [];
        if ($desde !== false && $hasta !== false) {
            $tokens = array_values(array_filter(token_get_all('<?php ' . mb_substr($fuente, $desde, $hasta - $desde)), fn($t) => !is_array($t) || !in_array($t[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)));
            foreach ($tokens as $k => $t) {
                if (is_array($t) && $t[0] === \T_STRING && in_array($t[1], ['isCreatedAfterMarks', 'generateToken'], true) && ($tokens[$k + 1] ?? null) === '(') {
                    $llamadas[] = $t[1];
                }
            }
        }
        $check($llamadas === ['isCreatedAfterMarks', 'generateToken'], 'x3 y pregunta por las marcas ANTES de fabricar el token nuevo', (string) json_encode($llamadas));
        //LA PRUEBA DEL ACOPLAMIENTO (300.2): el dato de la revocación tiene que decodificarse FUERA del
        //`if` del registro, que está apagado de serie. Por tokens: un comentario no cuenta.
        $bloqueCaducada = mb_strpos($fuente, 'if (!$isActiveSession) {');
        $finCaducada = $bloqueCaducada !== false ? mb_strpos($fuente, 'if ($ignoreExpired && ', $bloqueCaducada) : false;
        $check($bloqueCaducada !== false && $finCaducada !== false, 'x3b canario: el bloque de la sesión caducada se encuentra en src/index.php');
        $decodificaFuera = false;
        $decodificaDentro = false;
        if ($bloqueCaducada !== false && $finCaducada !== false) {
            $trozo = mb_substr($fuente, $bloqueCaducada, $finCaducada - $bloqueCaducada);
            $profundidad = 0;
            $profundidadDeLaDecodificacion = null;
            foreach (token_get_all('<?php ' . $trozo) as $k => $t) {
                $texto = is_array($t) ? $t[1] : $t;
                if (is_array($t) && in_array($t[0], [\T_COMMENT, \T_DOC_COMMENT], true)) {
                    continue;
                }
                if ($texto === '{') {
                    $profundidad++;
                } elseif ($texto === '}') {
                    $profundidad--;
                } elseif (is_array($t) && $t[0] === \T_VARIABLE && $t[1] === '$expiredToken' && $profundidadDeLaDecodificacion === null) {
                    //La primera aparición es su asignación: ahí se mide la profundidad.
                    $profundidadDeLaDecodificacion = $profundidad;
                }
            }
            //Profundidad 1 es el cuerpo del `if (!$isActiveSession)`; 2 o más, dentro de otro `if`.
            $decodificaFuera = $profundidadDeLaDecodificacion === 1;
            $decodificaDentro = is_int($profundidadDeLaDecodificacion) && $profundidadDeLaDecodificacion > 1;
        }
        $check($decodificaFuera && !$decodificaDentro,
            'x3c el token caducado se decodifica FUERA del `if` del registro, así que la revocación nunca decide sin dato',
            'profundidad medida: ' . var_export($profundidadDeLaDecodificacion ?? null, true));
        //Y `isActiveSession()` dice lo mismo con la marca global: se le pone la marca en el segundo exacto del token.
        $marcaEstatica = new \ReflectionProperty(SessionToken::class, 'minimumDateCreated');
        $marcaEstaticaPrevia = $marcaEstatica->getValue();
        try {
            $tokenX = $token($ids['admin']);
            $creadoX = (int) BaseToken::getCreated($tokenX);
            SessionToken::setMinimumDateCreated(new \DateTime(date('Y-m-d H:i:s', $creadoX)));
            $check(SessionToken::isActiveSession($tokenX) === false, 'x4 isActiveSession(): un token del mismo segundo que la marca global NO vale');
            SessionToken::setMinimumDateCreated(new \DateTime(date('Y-m-d H:i:s', $creadoX - 1)));
            $check(SessionToken::isActiveSession($tokenX) === true, 'x5 DISCRIMINANTE: con la marca un segundo antes, sí vale');
        } finally {
            $marcaEstatica->setValue(null, $marcaEstaticaPrevia);
        }
        //INFORMATIVO, no es un fallo: un clon puede declararlo, y con x3 ya no abre nada.
        $rutasQueRenuevan = [];
        foreach ((array) get_routes() as $nombreRuta => $infoRuta) {
            if (is_array($infoRuta) && ($infoRuta['renew_expired'] ?? false) === true) {
                $rutasQueRenuevan[] = (string) $nombreRuta;
            }
        }
        echoTerminal('      - rutas que declaran renew_expired hoy: ' . json_encode($rutasQueRenuevan));
        echoTerminal(' ');

        //─── G · La marca global desde el terminal ──────────────────────────────────────────────
        echoTerminal('[G] sessions-revoke-all: sin confirmación no hace nada; con ella echa a todos');
        $tarea = function (array $argumentos) use ($proyecto): array {
            $comando = escapeshellarg("{$proyecto}/bin/cli") . ' sessions-revoke-all';
            foreach ($argumentos as $argumento) {
                $comando .= ' ' . escapeshellarg($argumento);
            }
            $salida = [];
            $codigo = -1;
            //RETORNO-IGNORADO: el resultado va en $salida y $codigo; el retorno es solo la última línea.
            exec($comando . ' 2>&1', $salida, $codigo);
            return [$codigo, (string) preg_replace('/\e\[[0-9;]*m/', '', implode("\n", $salida))];
        };
        $siguienteSegundo((int) strtotime((string) $marcaDe($ids['admin']) ?: '1990-01-01'));
        $vivo = $token($ids['admin']);
        [$codigo, $salida] = $tarea([]);
        $check($codigo === 1 && SettingsModel::getConfigValue(SessionToken::MINIMUM_DATE_CONFIG) === $marcaGlobalPrevia, 'g1 sin confirm=yes → 1 y la marca no se mueve', $salida);
        $check($entra($vivo) === 'DENTRO', 'g2 y el token sigue entrando');
        //SIN separar un segundo: un token del mismo segundo que la marca global tampoco vale, como con la del usuario.
        if ($revokeAllReal) {
            [$codigo, $salida] = $tarea(['confirm=yes']);
            $nueva = SettingsModel::getConfigValue(SessionToken::MINIMUM_DATE_CONFIG);
            $check($codigo === 0 && is_string($nueva) && abs(strtotime($nueva) - time()) <= 5, 'g3 con confirm=yes → 0 y la marca queda en ahora', "código {$codigo}, marca " . var_export($nueva, true));
            $check(preg_match('/hasta \d+ usuario/', $salida) === 1, 'g4 y dice a cuántos usuarios alcanza', $salida);
            $check($entra($vivo) === 'FUERA', 'g5 el token de antes ya no entra', $ultimaEntrada);
            $siguienteSegundo(is_string($nueva) ? (int) strtotime($nueva) : time());
            $check($entra($token($ids['admin'])) === 'DENTRO', 'g6 DISCRIMINANTE: uno nacido después, sí');
        } else {
            echoTerminal('      - g3-g6 (cerrar todas las sesiones de verdad) van aparte: unit-tests:core/session-revocation-global');
        }
        echoTerminal(' ');

        //─── S · La suplantación mira al principal (P160 a) ─────────────────────────────────────
        echoTerminal('[S] root no suplanta con su marca movida ni estando inactivo; sano, sí');
        //Solo la columna: revokeSessions() también cierra las filas, y entonces lo echaría la fila y no la marca.
        $soloColumna = function (int $id, array $valores): void {
            $m = UsersModel::model();
            $m->resetAll();
            $m->update($valores)->where(['id' => $id])->execute();
        };
        //Se empieza desde el panel (P204 a) y se pide con la cookie que devuelve. Con `$cookie` ya dada, solo se pide con
        //ella: así se mide que una suplantación EMPEZADA deja de valer, que es lo de P160 a.
        $suplanta = function (string $jwt, int $objetivo, ?string &$cookie = null) use ($pedir, $ruta, $nombres, $acceso, &$ultimaEntrada): string {
            if ($cookie === null) {
                $inicio = $pedir('POST', (string) $ruta('user-impersonation-start'), $jwt, ['userID' => $objetivo]);
                foreach ($inicio['cookies'] as $linea) {
                    if (str_starts_with($linea, CONNECT_AS_ANOTHER_USER_ID_COOKIE_NAME . '=')) {
                        $cookie = (string) explode(';', substr($linea, strlen(CONNECT_AS_ANOTHER_USER_ID_COOKIE_NAME) + 1))[0];
                    }
                }
                if ($cookie === null) {
                    $ultimaEntrada = "empezar: HTTP {$inicio['status']}, sin cookie";
                    return 'SIN EMPEZAR';
                }
            }
            $r = $pedir('GET', (string) $ruta($nombres['protegida']), $jwt, [], false, [CONNECT_AS_ANOTHER_USER_ID_COOKIE_NAME => $cookie]);
            $ultimaEntrada = 'HTTP ' . $r['status'] . ($r['location'] !== '' ? " → {$r['location']}" : '');
            if ($r['status'] === 302 && str_contains($r['location'], $acceso)) {
                return 'FUERA';
            }
            return in_array($r['status'], [200, 302], true) ? 'DENTRO' : "HTTP {$r['status']}";
        };
        $ids['rootS'] = $crear('root-s', UsersModel::TYPE_USER_ROOT);
        $ids['rootI'] = $crear('root-i', UsersModel::TYPE_USER_ROOT);
        $tokenS = $token($ids['rootS']);
        $tokenI = $token($ids['rootI']);
        $cookieS = null;
        $cookieI = null;
        $check($suplanta($tokenS, $ids['otro'], $cookieS) === 'DENTRO', 's1 CANARIO: root sano suplanta y entra', $ultimaEntrada);
        $siguienteSegundo((int) BaseToken::getCreated($tokenS));
        $soloColumna($ids['rootS'], ['sessionsValidFrom' => date('Y-m-d H:i:s')]);
        $check($suplanta($tokenS, $ids['otro'], $cookieS) === 'FUERA', 's2 con SU marca movida después de su token, root ya no suplanta', $ultimaEntrada);
        $check($suplanta($tokenI, $ids['otro'], $cookieI) === 'DENTRO', 's3 CANARIO: el otro root, sano, suplanta', $ultimaEntrada);
        $soloColumna($ids['rootI'], ['status' => UsersModel::STATUS_USER_INACTIVE]);
        $check($suplanta($tokenI, $ids['otro'], $cookieI) === 'FUERA', 's4 inactivo, root ya no suplanta', $ultimaEntrada);
        echoTerminal(' ');

        //─── K · Cambiar la contraseña cierra sesiones ──────────────────────────────────────────
        echoTerminal('[K] Cambiar la contraseña: el propio usuario conserva la actual; en otro caso se cierran todas');
        $bd = (new \PiecesPHP\Core\BaseModel())->getDatabase() ?? throw new \RuntimeException('Sin conexión a la base.');
        $filas = function (int $id) use ($bd): array {
            $consulta = $bd->prepare('SELECT id, closedAt, closedBy, closeReason FROM `' . UserSessions::TABLE . '` WHERE userID = ? ORDER BY id');
            $consulta->execute([$id]);
            return $consulta->fetchAll(\PDO::FETCH_ASSOC);
        };
        $cerradaPorClave = fn(array $fila): bool => $fila['closedAt'] !== null && $fila['closeReason'] === UserSessions::REASON_PASSWORD_CHANGED;
        $describe = fn(array $lista): string => (string) json_encode(array_map(fn($f) => [$f['closedAt'] !== null ? 'cerrada' : 'abierta', $f['closeReason'], $f['closedBy']], $lista));
        $conClave = function (string $sufijo, string $clave) use ($crear): int {
            $id = $crear($sufijo, UsersModel::TYPE_USER_GENERAL);
            $m = UsersModel::model();
            $m->resetAll();
            //Coste 4 y no el de producción: password_verify() acepta cualquier coste y en src/app no hay password_needs_rehash(), así que el acceso sigue el mismo camino; solo se ahorra el hash lento.
            $m->update(['password' => password_hash($clave, \PASSWORD_BCRYPT, ['cost' => 4])])->where(['id' => $id])->execute();
            return $id;
        };
        $editar = (string) $ruta('users-edit-request');
        $clave = 'Zz-Clave-' . bin2hex(random_bytes(4)) . '-9a';
        $nueva = 'Zz-Nueva-' . bin2hex(random_bytes(4)) . '-9b';
        $perfil = fn(int $id, string $actual): array => ['id' => $id, 'is_profile' => 'yes', 'firstname' => 'Zz', 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => OrganizationMapper::INITIAL_ID_GLOBAL, 'password' => $nueva, 'password2' => $nueva, 'current-password' => $actual];
        $tokenLector = $token($ids['lector']);

        //p1 · el propio usuario, desde su perfil
        $ids['pwPropio'] = $conClave('pw-propio', $clave);
        $actualP1 = $token($ids['pwPropio']);
        $token($ids['pwPropio']);
        $token($ids['pwPropio']);
        $r = $pedir('POST', $editar, $actualP1, $perfil($ids['pwPropio'], $clave));
        $p1 = $filas($ids['pwPropio']);
        $check(($r['json']['success'] ?? null) === true, 'p1 CANARIO: el perfil cambia la contraseña', "HTTP {$r['status']} " . mb_substr($r['body'], 0, 160));
        $check(count($p1) === 3 && $p1[0]['closedAt'] === null && $cerradaPorClave($p1[1]) && $cerradaPorClave($p1[2]) && (int) $p1[1]['closedBy'] === $ids['pwPropio'],
            'p1 DISCRIMINANTE: su sesión actual sigue abierta y las otras dos, cerradas por «password-changed»', $describe($p1));
        $check((int) $bd->query('SELECT COUNT(*) FROM `' . \PiecesPHP\Notifications\Mappers\NotificationMapper::TABLE . "` WHERE `user` = {$ids['pwPropio']}")->fetchColumn() === 0, 'p1 y cambiarse la propia no le avisa');

        //p2 · un administrador sobre otro
        $ids['pwOtro'] = $crear('pw-otro', UsersModel::TYPE_USER_GENERAL);
        $token($ids['pwOtro']);
        $token($ids['pwOtro']);
        $r = $pedir('POST', $editar, $token($ids['admin']), ['id' => $ids['pwOtro'], 'username' => "{$prefijo}-pw-otro", 'email' => "{$prefijo}-pw-otro@example.com", 'firstname' => 'Zz', 'first_lastname' => 'Prueba', 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => OrganizationMapper::INITIAL_ID_GLOBAL, 'password' => $nueva, 'password2' => $nueva]);
        $p2 = $filas($ids['pwOtro']);
        $check(($r['json']['success'] ?? null) === true, 'p2 CANARIO: el administrador cambia la contraseña de otro', "HTTP {$r['status']} " . mb_substr($r['body'], 0, 160));
        $check(count($p2) === 2 && $cerradaPorClave($p2[0]) && $cerradaPorClave($p2[1]) && (int) $p2[0]['closedBy'] === $ids['admin'],
            'p2 DISCRIMINANTE: todas las del otro, cerradas por «password-changed» y a nombre del administrador', $describe($p2));

        //p3 · la recuperación, sin sesión
        $ids['pwRec'] = $crear('pw-rec', UsersModel::TYPE_USER_GENERAL);
        $token($ids['pwRec']);
        $token($ids['pwRec']);
        $codigo = (string) random_int(100000, 999999);
        $recuperacion = new \PiecesPHP\UserSystem\ORM\RecoveryPasswordModel();
        $recuperacion->email = "{$prefijo}-pw-rec@example.com";
        $recuperacion->code = $codigo;
        $recuperacion->created = new \DateTime();
        $recuperacion->expired = (new \DateTime())->modify('+10 minutes');
        $recuperacion->save();
        $r = $pedir('POST', (string) $ruta('users-new-password-create-code'), null, ['username' => "{$prefijo}-pw-rec@example.com", 'code' => $codigo, 'password' => $nueva, 'repassword' => $nueva]);
        $p3 = $filas($ids['pwRec']);
        $check(($r['json']['success'] ?? null) === true, 'p3 CANARIO: la recuperación cambia la contraseña', "HTTP {$r['status']} " . mb_substr($r['body'], 0, 160));
        $check(count($p3) === 2 && $cerradaPorClave($p3[0]) && $cerradaPorClave($p3[1]) && $p3[0]['closedBy'] === null,
            'p3 DISCRIMINANTE: la recuperación cierra todas, sin autor', $describe($p3));
        //Si el cambio no consumió el código, se retira aquí: no puede quedar.
        \PiecesPHP\UserSystem\ORM\RecoveryPasswordModel::deleteByEmail("{$prefijo}-pw-rec@example.com");

        //p4 · CANARIO: lo de otro usuario no se toca
        $lector = $filas($ids['lector']);
        $abiertasLector = array_filter($lector, fn($f) => $f['closedAt'] === null);
        $check($abiertasLector !== [] && array_filter($lector, $cerradaPorClave) === [], 'p4 CANARIO: las sesiones de otro usuario siguen como estaban', $describe($lector));

        //p5 · root suplanta y cambia la contraseña del suplantado: se cierran las del suplantado; la de root, no
        $ids['pwSup'] = $conClave('pw-sup', $clave);
        $token($ids['pwSup']);
        $ids['rootP'] = $crear('root-p', UsersModel::TYPE_USER_ROOT);
        $tokenP = $token($ids['rootP']);
        $cookieP = null;
        $suplantaP = $suplanta($tokenP, $ids['pwSup'], $cookieP);
        if ($check($suplantaP === 'DENTRO' && $cookieP !== null, 'p5 CANARIO: root suplanta al usuario', $ultimaEntrada)) {
            $r = $pedir('POST', $editar, $tokenP, $perfil($ids['pwSup'], $clave), true, [CONNECT_AS_ANOTHER_USER_ID_COOKIE_NAME => $cookieP]);
            $p5 = $filas($ids['pwSup']);
            $p5Root = $filas($ids['rootP']);
            $check(($r['json']['success'] ?? null) === true && $p5 !== [] && array_filter($p5, fn($f) => !$cerradaPorClave($f)) === [] && array_filter($p5Root, fn($f) => $f['closedAt'] !== null) === [],
                'p5 suplantando, se cierran todas las del suplantado y la de root sigue abierta', "HTTP {$r['status']} · suplantado " . $describe($p5) . ' · root ' . $describe($p5Root) . ' · ' . mb_substr($r['body'], 0, 120));
            //Suplantando, el usuario actual es el suplantado, pero quien actúa es root: el suplantado recibe el aviso.
            if (!\PiecesPHP\Notifications\NotificationsRoutes::ENABLE) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m p5 (el aviso): esta instalación tiene Notificaciones apagado y no se escriben avisos.");
            } else {
                $avisos = fn(int $id): int => (int) $bd->query('SELECT COUNT(*) FROM `' . \PiecesPHP\Notifications\Mappers\NotificationMapper::TABLE . "` WHERE `user` = {$id} AND kind = '" . \PiecesPHP\UserSystem\AccountChangeNotice::KIND . "'")->fetchColumn();
                $check($avisos($ids['pwSup']) === 1 && $avisos($ids['rootP']) === 0, 'p5 y el suplantado recibe el aviso de que un administrador cambió su contraseña; root, ninguno', $avisos($ids['pwSup']) . ' / ' . $avisos($ids['rootP']));
            }
        }
        //Los intentos que anota la recuperación apuntan al usuario: van antes que él.
        $intentos = $bd->prepare('DELETE FROM `' . \PiecesPHP\UserSystem\ORM\LoginAttemptsModel::TABLE . '` WHERE userID = ?');
        $intentos->execute([$ids['pwRec']]);
        unset($tokenLector);
        echoTerminal(' ');

        //─── K6 · Quién escribe la contraseña ───────────────────────────────────────────────────
        echoTerminal('[I] Pasar a inactivo o a eliminado cierra sus sesiones; el bloqueo por intentos, no (D10-a)');
        //El validador de los archivos protegidos (protectWithSession) solo pregunta jwtIsValid(): es lo que se mira aquí.
        $abiertas = fn(int $id): int => count(array_filter($filas($id), fn($f) => $f['closedAt'] === null));
        $cerradaPorRevocar = fn(array $fila): bool => $fila['closedAt'] !== null && $fila['closeReason'] === UserSessions::REASON_REVOKE_ALL_USER;
        $edicionOtro = fn(int $id, string $sufijo, int $estado): array => ['id' => $id, 'username' => "{$prefijo}-{$sufijo}", 'email' => "{$prefijo}-{$sufijo}@example.com", 'firstname' => 'Zz', 'first_lastname' => 'Prueba', 'status' => $estado, 'organization' => OrganizationMapper::INITIAL_ID_GLOBAL];

        //i1 · la edición de un administrador lo pasa a inactivo
        $ids['inInactivo'] = $crear('in-inactivo', UsersModel::TYPE_USER_GENERAL);
        $jwtInactivo = $token($ids['inInactivo']);
        $check(UserSessions::jwtIsValid($jwtInactivo), 'i0 CANARIO: antes de cambiar el estado, su sesión vale para los archivos protegidos');
        $r = $pedir('POST', $editar, $token($ids['admin']), $edicionOtro($ids['inInactivo'], 'in-inactivo', UsersModel::STATUS_USER_INACTIVE));
        $i1 = $filas($ids['inInactivo']);
        $check(($r['json']['success'] ?? null) === true && $abiertas($ids['inInactivo']) === 0 && $i1 !== [] && $cerradaPorRevocar($i1[0]) && !UserSessions::jwtIsValid($jwtInactivo),
            'i1 DISCRIMINANTE: pasar a inactivo por la edición cierra su sesión y los archivos protegidos la rechazan', "HTTP {$r['status']} " . $describe($i1));

        //i2 · la baja de la propia cuenta
        $ids['inBaja'] = $crear('in-baja', UsersModel::TYPE_USER_GENERAL);
        $jwtBaja = $token($ids['inBaja']);
        $token($ids['inBaja']);
        $r = $pedir('POST', (string) $ruta('users-delete-account-request'), $jwtBaja, []);
        $i2 = $filas($ids['inBaja']);
        $check(($r['json']['success'] ?? null) === true && $abiertas($ids['inBaja']) === 0 && count($i2) === 2 && !UserSessions::jwtIsValid($jwtBaja),
            'i2 DISCRIMINANTE: darse de baja cierra todas sus sesiones', "HTTP {$r['status']} " . $describe($i2));

        //i3 · el bloqueo por intentos lo provoca un tercero: no echa a nadie
        $ids['inBloqueo'] = $crear('in-bloqueo', UsersModel::TYPE_USER_GENERAL);
        $jwtBloqueo = $token($ids['inBloqueo']);
        (new UsersModel())->changeStatus(UsersModel::STATUS_USER_ATTEMPTS_BLOCK, $ids['inBloqueo']);
        $check($abiertas($ids['inBloqueo']) === 1 && UserSessions::jwtIsValid($jwtBloqueo), 'i3 el bloqueo por intentos NO cierra su sesión', $describe($filas($ids['inBloqueo'])));

        //i4 · CANARIO: una edición que lo deja activo no toca su sesión
        $ids['inActivo'] = $crear('in-activo', UsersModel::TYPE_USER_GENERAL);
        $jwtActivo = $token($ids['inActivo']);
        $r = $pedir('POST', $editar, $token($ids['admin']), $edicionOtro($ids['inActivo'], 'in-activo', UsersModel::STATUS_USER_ACTIVE));
        $check(($r['json']['success'] ?? null) === true && $abiertas($ids['inActivo']) === 1 && UserSessions::jwtIsValid($jwtActivo), 'i4 CANARIO: quien sigue activo conserva su sesión', "HTTP {$r['status']} " . $describe($filas($ids['inActivo'])));
        echoTerminal(' ');

        echoTerminal('[K6] Los sitios que escriben la contraseña de un usuario son los declarados');
        //Cada sitio, con su clase: un camino nuevo que cambie la contraseña tiene que llamar a closeAfterPasswordChange().
        $declarados = [
            'app/classes/PiecesPHP/UserSystem/Controllers/UsersController.php#createUserFromRequest' => 'usuario nuevo, sin sesiones',
            'app/classes/PiecesPHP/UserSystem/Controllers/UsersController.php#edit' => 'cierra sesiones',
            'app/classes/PiecesPHP/UserSystem/Controllers/RecoveryPasswordController.php#newPasswordCreateCode' => 'cierra sesiones',
            'app/classes/PiecesPHP/UserSystem/ORM/UsersModel.php#changePassword' => 'cierra sesiones (la llama la recuperación)',
            'app/classes/DataImportExportUtility/Definitions/UsersImportDefinition.php#persist' => 'usuario nuevo, sin sesiones',
            'app/classes/Terminal/Seeding/SeedContext.php#passwordHash' => 'siembra: fuera',
            'app/classes/Terminal/Tasks/GeoLoadFixtureTask.php#write' => 'siembra: fuera',
        ];
        //El usuario efímero de bin/recorridos (ADR 0098): nuevo y sin sesiones. Su archivo no viaja a la distribución.
        if (is_file(basepath('app/core/extensions/recorridos-datos.php'))) {
            $declarados['app/core/extensions/recorridos-datos.php#createUser'] = 'usuario nuevo efímero, sin sesiones: solo local';
        }
        $encontrados = [];
        $raizCenso = rtrim(str_replace('\\', '/', basepath('')), '/');
        foreach (['app/classes', 'app/core'] as $carpeta) {
            $iterador = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$raizCenso}/{$carpeta}", \FilesystemIterator::SKIP_DOTS));
            foreach ($iterador as $archivo) {
                $rutaArchivo = str_replace('\\', '/', (string) $archivo);
                if (!str_ends_with($rutaArchivo, '.php') || str_contains($rutaArchivo, '/local-tests/') || str_contains($rutaArchivo, '/vendor/')) {
                    continue;
                }
                $tokens = \PhpToken::tokenize((string) file_get_contents($rutaArchivo));
                $util = array_values(array_filter($tokens, fn(\PhpToken $t) => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
                $funcion = '*';
                foreach ($util as $i => $t) {
                    if ($t->is(T_FUNCTION) && isset($util[$i + 1]) && $util[$i + 1]->is(T_STRING)) {
                        $funcion = $util[$i + 1]->text;
                    }
                    $siguiente = $util[$i + 1] ?? null;
                    $escribe = ($t->is(T_OBJECT_OPERATOR) && $siguiente !== null && $siguiente->text === 'password' && ($util[$i + 2] ?? null)?->text === '=')
                        || ($t->is(T_CONSTANT_ENCAPSED_STRING) && in_array($t->text, ["'password'", '"password"'], true) && $siguiente !== null && $siguiente->is(T_DOUBLE_ARROW) && $funcion !== '*' && str_contains($rutaArchivo, '/UserSystem/ORM/UsersModel.php'))
                        || ($t->is(T_STRING) && $t->text === 'changePassword' && ($util[$i - 1] ?? null)?->is(T_OBJECT_OPERATOR) === true)
                        || ($t->is(T_STRING) && $t->text === 'password_hash' && ($util[$i - 1] ?? null)?->is(T_FUNCTION) !== true);
                    if ($escribe) {
                        $encontrados[substr($rutaArchivo, strlen($raizCenso) + 1) . "#{$funcion}"] = true;
                    }
                }
            }
        }
        $sitios = array_keys($encontrados);
        //Fuera de los usuarios: la configuración del correo y el código de seguridad del segundo factor no son la contraseña de un usuario.
        $ajenos = ['app/core/psr4/PiecesPHP/Core/ConfigHelpers/MailConfig.php', 'app/classes/API/Adapters/APIExternalAdapterExample.php', 'app/classes/PiecesPHP/UserSystem/ORM/OTPSecretsUsersMapper.php', 'app/core/Utilities.php', 'app/core/psr4/PiecesPHP/Core/StringManipulate.php', 'app/classes/PiecesPHP/UserSystem/UserDataPackage.php'];
        $sitios = array_values(array_filter($sitios, fn(string $s) => !in_array(explode('#', $s)[0], $ajenos, true)));
        $nuevos = array_values(array_diff($sitios, array_keys($declarados)));
        $desaparecidos = array_values(array_diff(array_keys($declarados), $sitios));
        $check(count($sitios) >= 5, 'p6 CANARIO: el censo ve los sitios conocidos', implode(' · ', $sitios));
        $check($nuevos === [], 'p6 DISCRIMINANTE: ningún sitio nuevo escribe la contraseña sin estar declarado', implode(' · ', $nuevos));
        $check($desaparecidos === [], 'p6 y ningún declarado desapareció (la lista no miente)', implode(' · ', $desaparecidos));

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        echoTerminal(' ');
        echoTerminal('[Z] Limpieza');
        $quedanOrganizaciones = -1;
        $quedanAprobaciones = -1;
        //Un fallo al limpiar tiene que verse como comprobación fallida, con su balance, y no tumbar la suite.
        try {
            $retirado = [];
            //La marca global vuelve a como estaba: si no existía, la fila se borra.
            if ($marcaGlobalExistia) {
                SettingsModel::setConfigValue(SessionToken::MINIMUM_DATE_CONFIG, $marcaGlobalPrevia);
            } else {
                $config = SettingsModel::model();
                $config->resetAll();
                $config->delete(['name' => SessionToken::MINIMUM_DATE_CONFIG])->execute();
            }
            $retirado[] = 'marca global ' . ($marcaGlobalExistia ? 'restaurada' : 'retirada');
            foreach ([$publicacionID] as $idPublicacion) {
                if ($idPublicacion !== null) {
                    $pub = PublicationMapper::model();
                    $pub->resetAll();
                    $pub->delete(['id' => $idPublicacion])->execute();
                    $retirado[] = "publicación {$idPublicacion}";
                }
            }
            $ahora = $usuariosDelPrefijo();
            //Los registros de acciones apuntan a los usuarios: se borran antes, solo los de esta prueba.
            $logs = LogsMapper::model();
            foreach (array_merge([1], array_map(fn($u) => (int) $u->id, $ahora)) as $autor) {
                $logs->resetAll();
                $logs->delete(new WhereSegment([
                    new WhereItem('id', WhereItem::GREATER_THAN_OPERATOR, $ultimoLog),
                    new WhereItem('createdBy', WhereItem::EQUAL_OPERATOR, $autor, WhereItem::AND_OPERATOR),
                    WhereItem::like('textMessageVariables', "%{$prefijo}%", WhereItem::AND_OPERATOR),
                ]))->execute();
            }
            $logs->resetAll();
            $logs->delete(new WhereSegment([
                new WhereItem('id', WhereItem::GREATER_THAN_OPERATOR, $ultimoLog),
                new WhereItem('textMessage', WhereItem::EQUAL_OPERATOR, LogsMapper::MESSAGES[LogsMapper::MSG_REVOKE_ALL_SESSIONS], WhereItem::AND_OPERATOR),
            ]))->execute();
            //La suplantación de [S] y la recuperación de [K] dejan su huella sin un autor de la prueba.
            foreach ([LogsMapper::MSG_IMPERSONATION_START, LogsMapper::MSG_IMPERSONATION_END, LogsMapper::MSG_TOKEN_USED] as $tipo) {
                $logs->resetAll();
                $logs->delete(new WhereSegment([
                    new WhereItem('id', WhereItem::GREATER_THAN_OPERATOR, $ultimoLog),
                    new WhereItem('textMessage', WhereItem::EQUAL_OPERATOR, LogsMapper::MESSAGES[$tipo], WhereItem::AND_OPERATOR),
                    WhereItem::like('textMessageVariables', "%{$prefijo}%", WhereItem::AND_OPERATOR),
                ]))->execute();
            }
            //La organización sin aprobar apunta a su creador, que es un usuario de la prueba: se le quita antes de borrarlo.
            $deLaPrueba = OrganizationMapper::model();
            $deLaPrueba->resetAll();
            $deLaPrueba->update(['createdBy' => 1])->where(new WhereSegment([WhereItem::like('name', "{$prefijo}%")]))->execute();
            //El alta crea un perfil para algunos tipos, y el perfil apunta al usuario: va antes.
            $perfiles = UserProfileMapper::model();
            foreach ($ahora as $u) {
                $perfiles->resetAll();
                $perfiles->delete(['belongsTo' => (int) $u->id])->execute();
            }
            $usuarios = UsersModel::model();
            $usuarios->resetAll();
            $usuarios->delete(new WhereSegment([WhereItem::like('username', "{$prefijo}%")]))->execute();
            $retirado[] = count($ahora) . " usuarios {$prefijo}-*";
            //Las organizaciones de la prueba, después de sus usuarios, que apuntan a ellas.
            $organizaciones = OrganizationMapper::model();
            $organizaciones->resetAll();
            $organizaciones->select()->where(new WhereSegment([WhereItem::like('name', "{$prefijo}%")]))->execute();
            $idsOrganizaciones = array_map(fn($o) => (int) $o->id, (array) $organizaciones->result());
            //`SystemApprovalManager::init()` anota cada usuario, organización y publicación nuevos en la tabla de
            //aprobaciones al servir una petición: esas filas no caen con su elemento y hay que retirarlas aparte.
            $aprobaciones = SystemApprovalsMapper::model();
            $referencias = [
                UsersModel::TABLE => array_map(fn($u) => (int) $u->id, $ahora),
                OrganizationMapper::TABLE => $idsOrganizaciones,
                PublicationMapper::TABLE => array_values(array_filter([$publicacionID], fn ($id) => $id !== null)),
            ];
            $quedanAprobaciones = 0;
            foreach ($referencias as $tabla => $idsDeTabla) {
                foreach ($idsDeTabla as $idReferido) {
                    $criterio = new WhereSegment([
                        new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, $tabla),
                        new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $idReferido, WhereItem::AND_OPERATOR),
                    ]);
                    $aprobaciones->resetAll();
                    $aprobaciones->delete($criterio)->execute();
                    $aprobaciones->resetAll();
                    $aprobaciones->select()->where($criterio)->execute();
                    $quedanAprobaciones += count((array) $aprobaciones->result());
                }
            }
            $retirado[] = 'sus filas de aprobación';
            $organizaciones->resetAll();
            $organizaciones->delete(new WhereSegment([WhereItem::like('name', "{$prefijo}%")]))->execute();
            $organizaciones->resetAll();
            $organizaciones->select()->where(new WhereSegment([WhereItem::like('name', "{$prefijo}%")]))->execute();
            $quedanOrganizaciones = count((array) $organizaciones->result());
            $retirado[] = "organizaciones {$prefijo}-*";
            echoTerminal('      - ' . implode('; ', $retirado));

        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }

        $quedaPublicacion = $publicacionID !== null && PublicationMapper::existsByID($publicacionID);
        $logsRestantes = LogsMapper::model();
        $logsRestantes->resetAll();
        $logsRestantes->select()->where(new WhereSegment([
            new WhereItem('id', WhereItem::GREATER_THAN_OPERATOR, $ultimoLog),
            WhereItem::like('textMessageVariables', "%{$prefijo}%", WhereItem::AND_OPERATOR),
        ]))->execute();
        $check(
            count($usuariosDelPrefijo()) === 0 && $quedanOrganizaciones === 0 && $quedanAprobaciones === 0 && !$quedaPublicacion && count((array) $logsRestantes->result()) === 0
                && SettingsModel::optionExists(SessionToken::MINIMUM_DATE_CONFIG) === $marcaGlobalExistia,
            'z1 limpieza: 0 usuarios, 0 organizaciones, 0 publicaciones, 0 filas de aprobación, 0 registros de la prueba y la marca global como estaba'
        );
    }

    return $balance();

};

CliActions::make('unit-tests:core/session-revocation', fn ($args) => $sessionRevocation(false))->setDescription('La revocación de sesiones por HTTP: el token revocado deja de valer y nadie cierra lo que no le toca. Sin confirmación, la tarea de cerrar todas no mueve la marca global.')->setEffects([CliActions::EFFECT_DATABASE])->register();

CliActions::make('unit-tests:core/session-revocation-global', fn ($args) => $sessionRevocation(true))->setDescription('Lo mismo que core/session-revocation y, además, la tarea sessions-revoke-all con confirm=yes sobre la marca global REAL: cierra las sesiones de todos mientras corre (luego la repone). Solo con gates with=external.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_SESSIONS])->register();
