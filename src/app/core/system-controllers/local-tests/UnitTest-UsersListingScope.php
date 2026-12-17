<?php

//users-ajax-all no enseña usuarios de otra organización a quien no puede con todas; users-search-dropdown es solo de root y el selector de autor (publications-author-search) fija sus tipos en el servidor (zz-, retirados).
//@areas nucleo
//@requires-module Organizations\OrganizationsRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes
//@requires-module Publications\PublicationsRoutes

use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;
use Publications\Controllers\PublicationsController;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/users-listing-scope', function ($args) {

    echoTerminal("\e[33m[TEST:UsersListingScope] users-ajax-all acotado como el listado; users-search-dropdown solo de root; selector de autor con tipos fijos\e[39m");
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

    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que la pantalla de respaldos.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $cabeceraToken = SessionToken::headerName();
    $camino = function (string $url): string {
        return '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
    };
    $pedir = function (string $path, string $jwt, array $query) use ($base, $prefijoBase, $cabeceraToken): array {
        $path = $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($path, '/') . '?' . http_build_query($query),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwt}"],
        ]);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        $body = is_string($body) ? $body : '';
        $json = json_decode($body, true);
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'json' => is_array($json) ? $json : []];
    };

    //Los ids que devuelve cada ruta, ordenados: se comparan fila a fila.
    $idsListado = function (string $jwt) use ($pedir, $camino): array {
        $r = $pedir($camino((string) UsersController::routeName('datatables', [], true)), $jwt, ['draw' => 1, 'start' => 0, 'length' => 5000]);
        $ids = array_map(fn ($fila): int => (int) ($fila[0] ?? 0), is_array($r['json']['data'] ?? null) ? $r['json']['data'] : []);
        sort($ids);
        return [$r['status'], $ids];
    };
    $idsTodos = function (string $jwt) use ($pedir, $camino): array {
        $r = $pedir($camino((string) UsersController::routeName('ajax-all', [], true)), $jwt, ['page' => 1, 'per_page' => 5000]);
        $ids = array_map(fn ($fila): int => (int) ($fila['id'] ?? 0), is_array($r['json']['elements'] ?? null) ? $r['json']['elements'] : []);
        sort($ids);
        return [$r['status'], $ids, mb_substr($r['body'], 0, 300)];
    };
    $idsSelector = function (string $jwt, ?string $buscar) use ($pedir, $camino): array {
        $r = $pedir($camino((string) UsersController::routeName('search-dropdown', [], true)), $jwt, $buscar !== null ? ['search' => $buscar] : []);
        $ids = array_map(fn ($fila): int => (int) ($fila['value'] ?? 0), is_array($r['json']['results'] ?? null) ? $r['json']['results'] : []);
        sort($ids);
        return [$r['status'], $ids];
    };

    //El selector de autor de Publicaciones: sin ignoreTypes/ignoreStatuses del cliente salvo que la prueba los mande.
    $filasAutor = function (string $jwt, ?string $buscar, array $extra = []) use ($pedir, $camino): array {
        $r = $pedir($camino((string) PublicationsController::routeName('author-search', [], true)), $jwt, ($buscar !== null ? ['search' => $buscar] : []) + $extra);
        $filas = is_array($r['json']['results'] ?? null) ? $r['json']['results'] : [];
        $ids = array_map(fn ($fila): int => (int) ($fila['value'] ?? 0), $filas);
        sort($ids);
        return [$r['status'], $ids, $filas];
    };

    //La limpieza barre la familia entera: también lo que dejara una corrida interrumpida.
    $familia = 'zz-prueba-users-scope-';
    $prefijo = $familia . bin2hex(random_bytes(3));
    //Nombre único: el selector de autor busca por nombre visible, no por usuario, y los zz- ajenos no entran en la cuenta.
    $marca = 'Zzus' . bin2hex(random_bytes(3));
    $crearUsuario = function (string $sufijo, int $tipo, ?int $organizacion) use ($prefijo, $marca): UsersModel {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = $marca;
        $u->secondname = '';
        $u->firstLastname = 'Alcance de usuarios';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        if ($organizacion !== null) {
            $u->organization = $organizacion;
        }
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        return new UsersModel((int) $u->id);
    };
    $crearOrganizacion = function (string $sufijo) use ($prefijo): int {
        $o = new OrganizationMapper();
        $o->name = "{$prefijo}-org-{$sufijo}";
        $o->nit = "{$prefijo}-nit-{$sufijo}";
        $o->folder = "{$prefijo}-{$sufijo}";
        $o->status = OrganizationMapper::ACTIVE;
        $o->activitySector = 'Sector de prueba';
        $o->informativeEmail = "{$prefijo}-org-{$sufijo}@example.com";
        $o->save();
        return (int) $o->id;
    };
    //Los criterios del listado de quien mira, sin petición: el controlador sin constructor y con su usuario puesto.
    $visible = new \ReflectionMethod(UsersController::class, 'visibleUsersWhereItems');
    $propia = new \ReflectionMethod(UsersController::class, 'ownOrganizationWhereItem');
    $criteriosDe = function (UsersModel $quien) use ($visible): array {
        $controlador = (new \ReflectionClass(UsersController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AdminPanelController::class, 'user'))->setValue($controlador, (object) ['id' => $quien->id]);
        return $visible->invoke($controlador);
    };
    $idsDe = function (array $filas): array {
        $ids = array_map(fn ($fila): int => (int) $fila->id, $filas);
        sort($ids);
        return $ids;
    };

    $interruptor = OrganizationsRoutes::swapEnabledForTesting(null);

    try {
        //──── Datos ───────────────────────────────────────────────────────────────────────────
        $orgA = $crearOrganizacion('a');
        $orgB = $crearOrganizacion('b');
        $editor3A = $crearUsuario('editor3-a', UsersModel::TYPE_USER_INSTITUCIONAL, $orgA);
        $editor4A = $crearUsuario('editor4-a', UsersModel::TYPE_USER_COMUNICACIONES, $orgA);
        $encargadoA = $crearUsuario('encargado-a', UsersModel::TYPE_USER_ADMIN_ORG, $orgA);
        $generalA = $crearUsuario('general-a', UsersModel::TYPE_USER_GENERAL, $orgA);
        $rootZ = $crearUsuario('root-a', UsersModel::TYPE_USER_ROOT, $orgA);
        $adminGralZ = $crearUsuario('admin-gral-a', UsersModel::TYPE_USER_ADMIN_GRAL, $orgA);
        $conHtml = $crearUsuario('con-html', UsersModel::TYPE_USER_COMUNICACIONES, $orgA);
        $conHtml->firstname = $marca . '<i>x</i>';
        $conHtml->update();
        $generalB = $crearUsuario('general-b', UsersModel::TYPE_USER_GENERAL, $orgB);
        $editor3B = $crearUsuario('editor3-b', UsersModel::TYPE_USER_INSTITUCIONAL, $orgB);
        $global = $crearUsuario('global', UsersModel::TYPE_USER_GENERAL, OrganizationMapper::INITIAL_ID_GLOBAL);
        //Tipos que UserTypes::codes() no enumera: una lista negra sacada de ella los dejaría pasar al selector de autor.
        $tipoInexistente = 77;
        $googlePlayA = $crearUsuario('google-play-a', UsersModel::TYPE_USER_GOOGLE_PLAY, $orgA);
        $inexistenteA = $crearUsuario('tipo-inexistente-a', $tipoInexistente, $orgA);
        $sinEtiqueta = [(int) $googlePlayA->id, (int) $inexistenteA->id];
        $mapperA = new OrganizationMapper($orgA);
        $mapperA->administrator = (int) $encargadoA->id;
        $mapperA->update();
        $deA = array_map(fn (UsersModel $u): int => (int) $u->id, [$editor3A, $editor4A, $encargadoA, $generalA, $rootZ, $adminGralZ, $conHtml]);
        $deB = [(int) $generalB->id, (int) $editor3B->id];
        $deGlobal = [(int) $global->id];
        $masRango = [(int) $rootZ->id, (int) $adminGralZ->id];
        $check($editor3A->id !== null && $global->id !== null && (new OrganizationMapper($orgA))->administrator !== null, '0 CANARIO: usuarios y organizaciones de la prueba existen');
        $check((int) $googlePlayA->type === UsersModel::TYPE_USER_GOOGLE_PLAY && (int) $inexistenteA->type === $tipoInexistente && !in_array(UsersModel::TYPE_USER_GOOGLE_PLAY, UserTypes::codes(), true) && !in_array($tipoInexistente, UserTypes::codes(), true), '0.1 CANARIO: hay un usuario de tipo 50 y otro de tipo 77, y ninguno de los dos está en UserTypes::codes()');

        //El universo de toda la base, para saber de qué organización es cada id que devuelva una ruta.
        $database = (new BaseModel())->getDatabase();
        $organizacionDe = [];
        foreach ($database->query('SELECT id, organization FROM `' . UsersModel::TABLE . '`')->fetchAll(\PDO::FETCH_ASSOC) as $fila) {
            $organizacionDe[(int) $fila['id']] = $fila['organization'] !== null ? (int) $fila['organization'] : null;
        }
        $reparto = function (array $ids) use ($deA, $deB, $deGlobal, $masRango, $organizacionDe, $orgA): string {
            $deOtras = count(array_filter($ids, fn (int $id): bool => ($organizacionDe[$id] ?? null) !== $orgA));
            return sprintf('total %d · zz de A %d · zz de B %d · zz de -10 %d · zz de más rango %d · de otra organización (toda la base) %d', count($ids), count(array_intersect($ids, $deA)), count(array_intersect($ids, $deB)), count(array_intersect($ids, $deGlobal)), count(array_intersect($ids, $masRango)), $deOtras);
        };

        //──── 1. Por HTTP, con el interruptor real ────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[1] Por HTTP (Organizaciones ' . (OrganizationsRoutes::ENABLE ? 'encendido' : 'apagado') . ' en la configuración)');
        if (!$check($base !== '' && (bool) OrganizationsRoutes::ENABLE, '1 CANARIO: hay base HTTP y el módulo está encendido en la configuración', $base)) {
            throw new \RuntimeException('Sin base HTTP o con el módulo apagado: lo de HTTP no mide nada.');
        }

        $restringidos = ['editor 3' => $editor3A, 'editor 4' => $editor4A, 'encargado 12' => $encargadoA];
        foreach ($restringidos as $nombre => $quien) {
            $jwt = UserSessions::issueToken((int) $quien->id);
            [$estadoListado, $listado] = $idsListado($jwt);
            [$estadoTodos, $todos] = $idsTodos($jwt);
            echoTerminal("   · {$nombre} de A, listado: " . $reparto($listado));
            echoTerminal("   · {$nombre} de A, users-ajax-all: " . $reparto($todos));
            $check($estadoListado === 200 && $estadoTodos === 200 && $todos === $listado && count($listado) > 0, "1a {$nombre} de A: users-ajax-all devuelve fila a fila lo mismo que su listado", "{$estadoTodos}/{$estadoListado}; " . count($todos) . ' contra ' . count($listado));
            $check(array_intersect($todos, array_merge($deB, $deGlobal, $masRango)) === [], "1b {$nombre} de A: users-ajax-all sin nadie de B, de -10 ni de más rango");

            //El selector de autor: solo tipos 3 y 4 de A, nunca root, administración general, 12, 2 ni otra organización.
            [$estadoAutor, $autores] = $filasAutor($jwt, $marca);
            [$estadoAutorSin, $autoresSin] = $filasAutor($jwt, null);
            echoTerminal("   · {$nombre} de A, selector de autor (buscando la marca): " . $reparto($autores));
            $esperadosAutor = array_map(fn (UsersModel $u): int => (int) $u->id, [$editor3A, $editor4A, $conHtml]);
            sort($esperadosAutor);
            $prohibidosAutor = array_map(fn (UsersModel $u): int => (int) $u->id, [$rootZ, $adminGralZ, $encargadoA, $generalA, $generalB, $editor3B, $global]);
            $check($estadoAutor === 200 && $autores === $esperadosAutor && array_intersect($autores, $prohibidosAutor) === [], "1c {$nombre} de A: el selector de autor trae solo los de tipo 3 y 4 de A", (string) json_encode([$estadoAutor, $autores]));
            $check($estadoAutorSin === 200 && $autoresSin === [], "1c.1 DISCRIMINANTE {$nombre} de A: sin buscar, el selector de autor devuelve la lista vacía", (string) json_encode([$estadoAutorSin, count($autoresSin)]));
            foreach (['search vacío' => ['search' => ''], 'search con espacios' => ['search' => '   '], 'search[]=ab' => ['search' => ['ab']]] as $caso => $consulta) {
                $r = $pedir($camino((string) PublicationsController::routeName('author-search', [], true)), $jwt, $consulta);
                $check($r['status'] === 200 && ($r['json']['results'] ?? null) === [], "1c.1 DISCRIMINANTE {$nombre} de A: con {$caso}, el selector de autor devuelve 200 y la lista vacía", "HTTP {$r['status']} · " . mb_substr($r['body'], 0, 200));
            }
            $check(array_intersect($autores, $sinEtiqueta) === [], "1c.4 DISCRIMINANTE {$nombre} de A: el selector de autor no trae al de tipo 50 ni al de tipo 77, que tienen la marca y son de A", (string) json_encode($autores));

            //PROVOCACIÓN en la prueba: el cliente manda los filtros vaciados o cambiados; el servidor no los lee.
            foreach ([['ignoreTypes' => '', 'ignoreStatuses' => ''], ['ignoreTypes' => '99', 'ignoreStatuses' => '999'], ['ignoreTypes' => '3,4', 'ignoreStatuses' => '']] as $i => $manipulado) {
                [$estadoMan, $autoresMan] = $filasAutor($jwt, $marca, $manipulado);
                $check($estadoMan === 200 && $autoresMan === $autores, "1c.2 DISCRIMINANTE {$nombre} de A: con ignoreTypes/ignoreStatuses manipulados (" . ($i + 1) . ') el selector de autor no amplía ni cambia', (string) json_encode([$estadoMan, $autoresMan]));
            }
            $r = $pedir($camino((string) UsersController::routeName('search-dropdown', [], true)), $jwt, ['search' => $marca]);
            $check($r['status'] === 403 && ($r['json']['results'] ?? []) === [], "1c.3 {$nombre} de A: el selector viejo (users-search-dropdown) es de root: 403 y sin filas", (string) $r['status']);
        }

        //La matriz pedida: 1, 2, 3, 4, 12 y root contra las dos rutas.
        $matriz = [
            'administrador general' => [$adminGralZ, 403, 200],
            'general 2' => [$generalA, 403, 403],
            'editor 3' => [$editor3A, 403, 200],
            'editor 4' => [$editor4A, 403, 200],
            'encargado 12' => [$encargadoA, 403, 200],
            'root' => [$rootZ, 200, 200],
        ];
        foreach ($matriz as $nombre => [$quien, $esperadoViejo, $esperadoNuevo]) {
            $jwt = UserSessions::issueToken((int) $quien->id);
            $viejo = $pedir($camino((string) UsersController::routeName('search-dropdown', [], true)), $jwt, ['search' => $marca]);
            $nuevo = $pedir($camino((string) PublicationsController::routeName('author-search', [], true)), $jwt, ['search' => $marca]);
            $check($viejo['status'] === $esperadoViejo && $nuevo['status'] === $esperadoNuevo, "1f MATRIZ {$nombre}: users-search-dropdown {$esperadoViejo}, publications-author-search {$esperadoNuevo}", "{$viejo['status']}/{$nuevo['status']}");
        }

        foreach (['root' => $rootZ, 'administrador general' => $adminGralZ] as $nombre => $quien) {
            $jwt = UserSessions::issueToken((int) $quien->id);
            [$estadoTodos, $todos, $cuerpoTodos] = $idsTodos($jwt);
            [$estadoSelector, $selector] = $idsSelector($jwt, $prefijo);
            echoTerminal("   · {$nombre}, users-ajax-all: " . $reparto($todos));
            echoTerminal("   · {$nombre}, selector viejo (buscando el prefijo): HTTP {$estadoSelector}, " . $reparto($selector));
            $esperados = $idsDe(UsersController::_all(1, 5000)->elements());
            $check($estadoTodos === 200 && $todos === $esperados && array_diff(array_merge($deA, $deB, $deGlobal), $todos) === [], "1d {$nombre}: users-ajax-all sigue trayendo todos, de todas las organizaciones", count($todos) . ' contra ' . count($esperados) . "; {$cuerpoTodos}");
            if ($quien === $rootZ) {
                $check($estadoSelector === 200 && array_diff(array_merge($deA, $deB, $deGlobal), $selector) === [], "1e {$nombre}: el selector viejo sigue trayendo a los de todas las organizaciones", count($selector) . ' filas');
            } else {
                $check($estadoSelector === 403 && $selector === [], "1e {$nombre}: el selector viejo es de root: 403 y sin filas", (string) $estadoSelector);
                [$estadoAutor, $autoresGral] = $filasAutor($jwt, $marca);
                $check($estadoAutor === 200 && array_intersect($autoresGral, [(int) $editor3A->id, (int) $editor3B->id, (int) $editor4A->id]) !== [] && array_intersect($autoresGral, [(int) $rootZ->id, (int) $adminGralZ->id, (int) $encargadoA->id, (int) $generalA->id]) === [], "1e.1 {$nombre}: el selector de autor ve todas las organizaciones, pero solo tipos 3 y 4", (string) json_encode([$estadoAutor, $autoresGral]));
            }
        }

        //──── 3. El selector de autor: tope de 15, búsqueda mínima de 2 y comodines literales ─────────
        echoTerminal('');
        echoTerminal('[3] publications-author-search: como mucho 15, nada por debajo de 2 caracteres, «%» y «_» literales, sin buscar por usuario, nombre escapado');
        for ($i = 1; $i <= 17; $i++) {
            $u = new UsersModel();
            $u->username = sprintf('%s-lote-%02d', $prefijo, $i);
            $u->email = "{$u->username}@example.com";
            $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
            //Uno con «_» de verdad en el nombre: la búsqueda con «_» tiene que encontrarlo.
            $u->firstname = $i === 17 ? 'Zz_guion' : 'Zz';
            $u->secondname = '';
            $u->firstLastname = 'Tope del selector';
            $u->secondLastname = '';
            $u->type = UsersModel::TYPE_USER_COMUNICACIONES;
            $u->status = UsersModel::STATUS_USER_ACTIVE;
            $u->failedAttempts = 0;
            $u->organization = $orgA;
            $u->createdAt = new \DateTime();
            $u->modifiedAt = $u->createdAt;
            $u->save();
        }
        $jwtA = UserSessions::issueToken((int) $editor3A->id);
        [$estadoLote, $idsLote] = $filasAutor($jwtA, 'zz tope');
        [$estadoUno, $idsUno] = $filasAutor($jwtA, 'z');
        [$estadoPorcentaje, $idsPorcentaje] = $filasAutor($jwtA, 'zz%');
        [$estadoGuion, $idsGuion] = $filasAutor($jwtA, 'z_');
        [$estadoConGuion, $idsConGuion] = $filasAutor($jwtA, 'zz_');
        $check($estadoLote === 200 && count($idsLote) === 15, '3a DISCRIMINANTE: 17 coincidencias, 15 resultados (el mismo tope que sin búsqueda)', (string) count($idsLote));
        $check($estadoUno === 200 && $idsUno === [], '3b una búsqueda de 1 carácter devuelve la lista vacía, sin error', (string) json_encode([$estadoUno, count($idsUno)]));
        $check($estadoPorcentaje === 200 && $idsPorcentaje === [] && $estadoGuion === 200 && $idsGuion === [], '3c DISCRIMINANTE: «zz%» y «z_» buscan esos caracteres tal cual: nadie (sin escapar, traían a todos los «zz…»)', (string) json_encode([count($idsPorcentaje), count($idsGuion)]));
        $check($estadoConGuion === 200 && count($idsConGuion) === 1, '3d DISCRIMINANTE: un «_» que sí está en un nombre lo encuentra (el escape no lo convierte en otra cosa)', (string) json_encode([$estadoConGuion, count($idsConGuion)]));
        //El usuario de inicio de sesión no se busca: solo está en el username, así que el prefijo no encuentra a nadie.
        [$estadoUsuario, $idsUsuario] = $filasAutor($jwtA, $prefijo);
        $check($estadoUsuario === 200 && $idsUsuario === [], '3e DISCRIMINANTE: buscar por el usuario de inicio de sesión (solo está en el username) no encuentra a nadie', (string) json_encode([$estadoUsuario, count($idsUsuario)]));
        $jwtRoot = UserSessions::issueToken((int) $rootZ->id);
        foreach (['sin search' => [], 'search vacío' => ['search' => ''], 'search con espacios' => ['search' => '   '], 'search[]=ab' => ['search' => ['ab']]] as $caso => $consulta) {
            $r = $pedir($camino((string) UsersController::routeName('search-dropdown', [], true)), $jwtRoot, $consulta);
            $check($r['status'] === 200 && ($r['json']['results'] ?? null) === [], "3h DISCRIMINANTE root: con {$caso}, el selector viejo devuelve 200 y la lista vacía", "HTTP {$r['status']} · " . mb_substr($r['body'], 0, 200));
        }
        [$estadoRootTipos, $idsRootTipos] = $idsSelector($jwtRoot, $marca);
        $check($estadoRootTipos === 200 && array_diff($sinEtiqueta, $idsRootTipos) === [], '3i CANARIO: el selector de root sí trae a los de tipo 50 y 77 (los usuarios existen y llevan la marca; 1c.4 mide algo)', (string) json_encode([$estadoRootTipos, count($idsRootTipos)]));
        [$estadoRootViejo, $idsRootViejo] = $idsSelector($jwtRoot, "{$prefijo}-editor3-a");
        $check($estadoRootViejo === 200 && in_array((int) $editor3A->id, $idsRootViejo, true), '3e.1 CANARIO: el mismo prefijo sí lo encuentra el selector de root, que busca por usuario (la prueba 3e mide algo)');
        //Solo el id y el nombre visible, y el nombre escapado (Fomantic lo pinta como HTML).
        [, , $filasHtml] = $filasAutor($jwtA, $marca);
        $conHtmlFila = array_values(array_filter($filasHtml, fn ($f): bool => (int) ($f['value'] ?? 0) === (int) $conHtml->id));
        $nombreHtml = (string) ($conHtmlFila[0]['name'] ?? '');
        $check(count($conHtmlFila) === 1 && str_contains($nombreHtml, '&lt;i&gt;') && !str_contains($nombreHtml, '<'), '3f el nombre sale escapado', $nombreHtml);
        $clavesFuera = array_filter($filasHtml, fn ($f): bool => array_keys((array) $f) !== ['value', 'name']);
        $check($filasHtml !== [] && $clavesFuera === [], '3g solo salen `value` y `name` (ni usuario, ni correo, ni tipo)', (string) json_encode(array_keys((array) ($filasHtml[0] ?? []))));

        //──── 2. En proceso, con el interruptor forzado ───────────────────────────────────────
        echoTerminal('');
        echoTerminal('[2] En proceso: encendido acota por organización; apagado, solo el rango (P384 a)');
        OrganizationsRoutes::swapEnabledForTesting(true);
        $encendido = $idsDe(UsersController::_all(1, 5000, null, [], $criteriosDe($editor3A))->elements());
        $check(array_intersect($encendido, array_merge($deB, $deGlobal, $masRango)) === [] && in_array((int) $editor4A->id, $encendido, true), '2a ENCENDIDO: _all() con los criterios del editor 3 trae a los de A de menor rango y a nadie de fuera');
        $check($propia->invoke(null, $editor3A) instanceof WhereItem, '2b ENCENDIDO: el selector recibe el criterio de su organización');
        OrganizationsRoutes::swapEnabledForTesting(false);
        $apagado = $idsDe(UsersController::_all(1, 5000, null, [], $criteriosDe($editor3A))->elements());
        $check(array_diff(array_merge($deB, $deGlobal), $apagado) === [] && array_intersect($apagado, $masRango) === [] && !in_array((int) $editor3A->id, $apagado, true), '2c APAGADO: la organización no recorta (salen B y -10), el rango sí (ni root ni el administrador general, ni él mismo)');
        $check($propia->invoke(null, $editor3A) === null, '2d APAGADO: el selector no recibe criterio de organización');
        //El selector de autor, en proceso: la organización la pone el módulo; los tipos, siempre.
        $autoresProceso = fn (): array => $idsDe(UsersController::dropdownRows($editor3A, $marca, [], PublicationsController::AUTHOR_EXCLUDED_STATUSES, false, PublicationsController::AUTHOR_TYPES));
        $trio = [(int) $editor3A->id, (int) $editor4A->id, (int) $conHtml->id];
        sort($trio);
        OrganizationsRoutes::swapEnabledForTesting(true);
        $check($autoresProceso() === $trio, '2e ENCENDIDO: dropdownRows para un 3 de A trae solo tipos 3 y 4 de A');
        OrganizationsRoutes::swapEnabledForTesting(false);
        $apagadoAutores = $autoresProceso();
        $check(in_array((int) $editor3B->id, $apagadoAutores, true) && array_diff($trio, $apagadoAutores) === [], '2f APAGADO: dropdownRows trae los tipos 3 y 4 de todas las organizaciones (sale el de B)', (string) json_encode($apagadoAutores));
        $prohibidosApagado = array_map(fn (UsersModel $u): int => (int) $u->id, [$rootZ, $adminGralZ, $encargadoA, $generalA, $generalB, $global]);
        $check(array_intersect($apagadoAutores, $prohibidosApagado) === [], '2g APAGADO: nunca root, administración general, 12 ni 2', (string) json_encode($apagadoAutores));
        $check(UsersController::dropdownRows($editor3A, null, [], [], false, PublicationsController::AUTHOR_TYPES) === [] && UsersController::dropdownRows($editor3A, $marca, [], [], false, []) === [], '2h dropdownRows sin búsqueda, o con la lista blanca vacía, devuelve la lista vacía');
        OrganizationsRoutes::swapEnabledForTesting(null);
    } catch (\Throwable $e) {
        $check(false, 'sin excepciones', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        OrganizationsRoutes::swapEnabledForTesting($interruptor);
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        $quedanSesiones = null;
        try {
            //Quien guarda queda en `modifiedBy` de la organización, con clave foránea al usuario: se suelta antes.
            $soltar = OrganizationMapper::model();
            $soltar->resetAll();
            //RETORNO-IGNORADO: si no soltara, el borrado de usuarios lanzaría y lo diría z0.
            $soltar->update(['modifiedBy' => null])->where(new WhereSegment([WhereItem::like('name', "{$familia}%")]))->execute();
            $buscar = UsersModel::model();
            $buscar->resetAll();
            $buscar->select([UsersModel::TABLE . '.id'])->where(new WhereSegment([WhereItem::like('username', "{$familia}%")]))->execute();
            $ids = array_map(fn ($fila): int => (int) $fila->id, (array) $buscar->result());
            $buscarOrganizaciones = OrganizationMapper::model();
            $buscarOrganizaciones->resetAll();
            $buscarOrganizaciones->select([OrganizationMapper::TABLE . '.id'])->where(new WhereSegment([WhereItem::like('name', "{$familia}%")]))->execute();
            $organizaciones = array_map(fn ($fila): int => (int) $fila->id, (array) $buscarOrganizaciones->result());
            $database = (new BaseModel())->getDatabase();
            $aprobaciones = SystemApprovalsMapper::model();
            $quedanSesiones = 0;
            foreach ($ids as $id) {
                $aprobaciones->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $aprobaciones->delete(new WhereSegment([
                    new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, UsersModel::TABLE),
                    new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
                ]))->execute();
                $perfiles = UserProfileMapper::model();
                $perfiles->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $perfiles->delete(['belongsTo' => $id])->execute();
                $database->prepare('DELETE FROM `' . UserSessions::TABLE . '` WHERE userID = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . LoginAttemptsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $cuenta = $database->prepare('SELECT COUNT(*) FROM `' . UserSessions::TABLE . '` WHERE userID = ?');
                $cuenta->execute([$id]);
                $quedanSesiones += (int) $cuenta->fetchColumn();
            }
            $usuarios = UsersModel::model();
            $usuarios->resetAll();
            //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
            $usuarios->delete(new WhereSegment([WhereItem::like('username', "{$familia}%")]))->execute();
            foreach ($organizaciones as $id) {
                $aprobaciones->resetAll();
                //RETORNO-IGNORADO: lo comprueba z2 contando lo que queda.
                $aprobaciones->delete(new WhereSegment([
                    new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, OrganizationMapper::TABLE),
                    new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
                ]))->execute();
            }
            $organizacionesModelo = OrganizationMapper::model();
            $organizacionesModelo->resetAll();
            //RETORNO-IGNORADO: lo comprueba z2 contando lo que queda.
            $organizacionesModelo->delete(new WhereSegment([WhereItem::like('name', "{$familia}%")]))->execute();
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $usuarios = UsersModel::model();
        $usuarios->resetAll();
        $usuarios->select()->where(new WhereSegment([WhereItem::like('username', "{$familia}%")]))->execute();
        $check(count((array) $usuarios->result()) === 0 && $quedanSesiones === 0, 'z1 no queda ningún usuario de la prueba ni sesión suya');
        $restos = OrganizationMapper::model();
        $restos->resetAll();
        $restos->select()->where(new WhereSegment([WhereItem::like('name', "{$familia}%")]))->execute();
        $check(count((array) $restos->result()) === 0, 'z2 no queda ninguna organización de la prueba');
        $check(OrganizationsRoutes::enabled() === (bool) OrganizationsRoutes::ENABLE, 'z3 el interruptor vuelve a ENABLE');
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('users-ajax-all con Organizaciones encendido: un editor 3 o 4 o un encargado 12 recibe fila a fila lo de su listado; users-search-dropdown es solo de root (403 al resto) y publications-author-search trae solo tipos 3 y 4 de su organización, con los tipos fijados en el servidor, tope 15, mínimo 2, comodines literales, sin buscar por usuario y con el nombre escapado; root y el administrador general, todos en users-ajax-all. En proceso, apagado, la organización no recorta y el rango sí. Por HTTP con el estado real; crea zz- y lo retira.')->setEffects([CliActions::EFFECT_DATABASE])->register();
