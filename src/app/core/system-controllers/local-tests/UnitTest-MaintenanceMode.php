<?php

//El modo mantenimiento. Usa `set_config()`, memoria del proceso; solo [p] lo enciende en la base, unas peticiones, y lo apaga.
//@areas src/app/classes/PiecesPHP/Mcp/
//@areas src/app/classes/PiecesPHP/Settings/
//@areas src/app/classes/PiecesPHP/SystemStatus/
//@requires-config type:2

use PiecesPHP\Core\MaintenanceMode;
use PiecesPHP\Core\Roles;
use PiecesPHP\Mcp\Controllers\McpExternalController;
use PiecesPHP\Mcp\McpRoutes;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\SystemStatus\Controllers\SystemStatusController;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;
use PiecesPHP\UserSystem\UserTypesInUse;

CliActions::make('unit-tests:core/maintenance-mode', function ($args) {

    echoTerminal("\e[33m[TEST:MaintenanceMode] Los valores por omisión, las configuraciones inválidas y a quién detiene\e[39m");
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

    $modoPrevio = get_config(MaintenanceMode::ENABLED_CONFIG);
    $rolesPrevios = get_config(MaintenanceMode::ALLOWED_ROLES_CONFIG);

    try {

        //─── a · Por omisión, el sitio está en pie ──────────────────────────────────────────────────────
        echoTerminal('[a] Sin configuración, el modo está apagado y solo root pasaría');
        set_config(MaintenanceMode::ENABLED_CONFIG, null);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, null);
        $check(MaintenanceMode::isEnabled() === false, 'a1 isEnabled() es false sin configuración');
        $check(MaintenanceMode::allowedRoles() === [UsersModel::TYPE_USER_ROOT], 'a2 allowedRoles() es solo root', (string) json_encode(MaintenanceMode::allowedRoles()));
        $check(MaintenanceMode::blocks('users-list', null) === false, 'a3 con el modo apagado no se detiene nada, ni sin sesión');
        echoTerminal(' ');

        //─── b · El valor del modo ──────────────────────────────────────────────────────────────────────
        echoTerminal('[b] Qué se acepta como «encendido» y qué no');
        foreach ([true, 1, '1', 'true'] as $valor) {
            set_config(MaintenanceMode::ENABLED_CONFIG, $valor);
            $check(MaintenanceMode::isEnabled() === true, 'b1 enciende con ' . var_export($valor, true));
        }
        foreach ([false, 0, '0', 'false'] as $valor) {
            set_config(MaintenanceMode::ENABLED_CONFIG, $valor);
            $check(MaintenanceMode::isEnabled() === false, 'b2 no enciende con ' . var_export($valor, true));
        }
        //LO QUE IMPORTA DE LOS INVÁLIDOS: un valor que no se entiende deja el sitio EN PIE. Encender el
        //mantenimiento por un error de configuración apaga el sitio entero, que es el daño caro.
        foreach (['si', 'MANTENIMIENTO', 2, -1, 1.5, [], ['1'], new stdClass()] as $valor) {
            set_config(MaintenanceMode::ENABLED_CONFIG, $valor);
            $check(MaintenanceMode::isEnabled() === false, 'b3 un valor inválido NO enciende: ' . str_replace("\n", '', var_export($valor, true)));
        }
        echoTerminal(' ');

        //─── c · La lista de roles ──────────────────────────────────────────────────────────────────────
        echoTerminal('[c] La lista de roles permitidos, y qué hace cada caso inválido');
        set_config(MaintenanceMode::ENABLED_CONFIG, true);

        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL]);
        $check(MaintenanceMode::allowedRoles() === [0, 1], 'c1 una lista buena se usa tal cual', (string) json_encode(MaintenanceMode::allowedRoles()));

        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, ['0', '1']);
        $check(MaintenanceMode::allowedRoles() === [0, 1], 'c2 los códigos en texto valen y salen como enteros');

        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [0, 0, 1]);
        $check(MaintenanceMode::allowedRoles() === [0, 1], 'c3 un código repetido no se devuelve dos veces');

        //La lista vacía significa «SOLO ROOT», no «no pasa nadie»: dejar a root fuera no gana nada.
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, []);
        $check(MaintenanceMode::allowedRolesAreValid([]) === true, 'c4 la lista vacía es VÁLIDA');
        $check(MaintenanceMode::allowedRoles() === [], 'c5 y se guarda tal cual, vacía');
        $check(MaintenanceMode::blocks('users-list', UsersModel::TYPE_USER_ROOT) === false, 'c6 con la lista vacía ROOT PASA IGUAL, por una ruta normal');
        $check(MaintenanceMode::blocks('users-list', UsersModel::TYPE_USER_ADMIN_GRAL) === true, 'c7 y no pasa nadie más');
        $check(MaintenanceMode::blocks('users-form-login', UsersModel::TYPE_USER_ADMIN_GRAL) === false, 'c8 pero el formulario de acceso sigue pasando para todos: es la vuelta');

        //Los inválidos se descartan ENTEROS: aceptar los buenos y tirar los malos daría un reparto que
        //nadie escribió. Y los pares van en lista, no en claves: `1.5` como clave la castea PHP y aborta.
        foreach ([
            ['root', 'un texto'],
            ['0', 'un código suelto sin lista'],
            [true, 'un booleano'],
            [1.5, 'un decimal'],
            [0, 'un entero suelto sin lista'],
        ] as [$valor, $queEs]) {
            set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $valor);
            $check(MaintenanceMode::allowedRolesAreValid($valor) === false, 'c9 no es válido: ' . $queEs);
            $check(MaintenanceMode::allowedRoles() === [UsersModel::TYPE_USER_ROOT], 'c10 y cae al valor por omisión: ' . $queEs);
        }
        foreach ([[99], [0, 99], ['root'], [null], [[0]]] as $valor) {
            set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $valor);
            $check(MaintenanceMode::allowedRolesAreValid($valor) === false, 'c11 una lista con algo que no es un código existente NO es válida: ' . (string) json_encode($valor));
            $check(MaintenanceMode::allowedRoles() === [UsersModel::TYPE_USER_ROOT], 'c12 y se descarta ENTERA, no a medias: ' . (string) json_encode($valor));
        }
        echoTerminal(' ');

        //─── d · A quién detiene ────────────────────────────────────────────────────────────────────────
        echoTerminal('[d] Con el modo encendido y solo root permitido');
        set_config(MaintenanceMode::ENABLED_CONFIG, true);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT]);
        $check(MaintenanceMode::blocks('users-list', null) === true, 'd1 sin sesión se detiene');
        $check(MaintenanceMode::blocks('users-list', UsersModel::TYPE_USER_ROOT) === false, 'd2 root pasa');
        //ROOT PASA SIEMPRE, con la lista que sea: la garantía está en código, no en la configuración.
        foreach ([[], [UsersModel::TYPE_USER_GENERAL], 'corrupta', [99]] as $lista) {
            set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $lista);
            $check(MaintenanceMode::blocks('users-list', UsersModel::TYPE_USER_ROOT) === false, 'd2bis root pasa con la lista ' . str_replace("\n", '', var_export($lista, true)));
        }
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT]);
        foreach ([
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
            UsersModel::TYPE_USER_GENERAL,
            UsersModel::TYPE_USER_INSTITUCIONAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
        ] as $rol) {
            $check(MaintenanceMode::blocks('users-list', $rol) === true, 'd3 el rol ' . $rol . ' se detiene');
        }
        echoTerminal(' ');

        //─── e · Lo que pasa SIEMPRE, y que sus nombres existan ─────────────────────────────────────────
        echoTerminal('[e] Las rutas de ALWAYS_ALLOWED pasan sin sesión, y son rutas de verdad');
        foreach (MaintenanceMode::ALWAYS_ALLOWED as $nombre) {
            $check(MaintenanceMode::blocks($nombre, null) === false, 'e1 pasa sin sesión: ' . $nombre);
        }
        //UN NOMBRE MAL ESCRITO EN ESA LISTA ES UNA PUERTA QUE NO SE ABRE (el sitio, muerto), y una ruta que desaparezca la
        //deja mintiendo. Se mira en las rutas del proceso: el inventario de files/dev/ no viaja a los clones.
        $nombres = array_map('strval', array_keys((array) get_routes()));
        $check(in_array('users-login-request', $nombres, true) && in_array('admin', $nombres, true), 'e2 las rutas registradas en este proceso se pudieron leer', count($nombres) . ' rutas');
        foreach (MaintenanceMode::ALWAYS_ALLOWED as $nombre) {
            $check(in_array($nombre, $nombres, true), 'e3 y existe como ruta registrada: ' . $nombre);
        }
        echoTerminal(' ');

        //─── f · La vista que promete servir existe ─────────────────────────────────────────────────────
        echoTerminal('[f] La vista del modo');
        $vista = basepath('app/view/' . MaintenanceMode::VIEW . '.php');
        $check(is_file($vista), 'f1 existe el archivo de MaintenanceMode::VIEW', MaintenanceMode::VIEW);
        //RETRY_AFTER no se comprueba aquí: es constante y la comparación siempre da true. Va en el HTTP.

        //─── g · Una ruta sin nombre se detiene ─────────────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[g] Lo que no se puede nombrar no se puede permitir');
        $check(MaintenanceMode::blocks(null, null) === true, 'g1 una ruta sin nombre y sin sesión se detiene');
        $check(MaintenanceMode::blocks(null, UsersModel::TYPE_USER_ROOT) === false, 'g2 pero un rol permitido sigue pasando por ella');

        //─── i · El Retry-After ─────────────────────────────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[i] Los segundos del Retry-After, y qué hace cada valor inválido');
        $retryPrevio = get_config(MaintenanceMode::RETRY_AFTER_CONFIG);
        set_config(MaintenanceMode::RETRY_AFTER_CONFIG, null);
        $check(MaintenanceMode::retryAfter() === MaintenanceMode::RETRY_AFTER, 'i1 sin configurar vale ' . MaintenanceMode::RETRY_AFTER);
        foreach ([1, 60, '900', MaintenanceMode::RETRY_AFTER_MAX] as $valor) {
            set_config(MaintenanceMode::RETRY_AFTER_CONFIG, $valor);
            $check(MaintenanceMode::retryAfter() === (int) $valor, 'i2 acepta ' . var_export($valor, true));
        }
        //CERO Y NEGATIVO NO: un «vuelve ya» es lo contrario de un mantenimiento. Y pasada la cota, un
        //buscador puede dejar de volver, que es el otro extremo del mismo daño.
        foreach ([0, -1, '0', '-5', 1.5, true, 'pronto', [], MaintenanceMode::RETRY_AFTER_MAX + 1] as $valor) {
            set_config(MaintenanceMode::RETRY_AFTER_CONFIG, $valor);
            $check(MaintenanceMode::retryAfterIsValid($valor) === false, 'i3 no es válido: ' . str_replace("\n", '', var_export($valor, true)));
            $check(MaintenanceMode::retryAfter() === MaintenanceMode::RETRY_AFTER, 'i4 y cae al de por omisión');
        }
        set_config(MaintenanceMode::RETRY_AFTER_CONFIG, $retryPrevio);

        //─── h · Los mandos de la pantalla ──────────────────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[h] La pantalla del modo, que vive en las opciones de sistema y es solo de root');
        $vista = basepath('app/classes/PiecesPHP/SystemStatus/Views/site-maintenance.php');
        $vistaMandos = is_file($vista) ? (string) file_get_contents($vista) : '';
        $check($vistaMandos !== '', 'h1 la vista de la pantalla se puede leer');
        //Si alguien quita el JSON y pone un `allowed_roles[]`, un selector sin nada marcado deja de
        //poder decir «ningún rol»: la lista vacía dejaría de ser expresable.
        $check(mb_strpos($vistaMandos, 'site-maintenance-roles-json') !== false, 'h2 la lista sigue viajando como JSON');
        $check(mb_strpos($vistaMandos, 'UsersModel::getTypesUser()') !== false, 'h3 los roles del selector salen de los tipos que existen');
        $check(mb_strpos($vistaMandos, 'data-warn-off') !== false, 'h4 los textos del aviso viajan en atributos');
        $check(mb_strpos($vistaMandos, 'window.confirm') === false, 'h5 y no hay ningún confirm() del navegador');
        $jsPantalla = basepath('app/classes/PiecesPHP/SystemStatus/Statics/js/site-maintenance.js');
        $vistaJS = is_file($jsPantalla) ? (string) file_get_contents($jsPantalla) : '';
        $check($vistaJS !== '', 'h6 el JS de la pantalla se puede leer');
        //Si alguien saca el reenlace, `condition` se queda con el estado del arranque y el aviso
        //aparece —o no— según lo que hubiera al cargar, no según lo que se va a guardar.
        $check(mb_strpos($vistaJS, 'onChange') !== false && mb_strpos($vistaJS, "addEventListener('change'") !== false, 'h7 y se reenlaza cuando cambia algo');
        //LOS MANDOS YA NO ESTÁN EN «GENERALES»: dos sitios donde tocar lo mismo es peor que uno mal puesto.
        $pestana = basepath('app/classes/PiecesPHP/Settings/Views/panel/pages/app_configurations/inc/configuration-tabs/general.php');
        $vistaVieja = is_file($pestana) ? (string) file_get_contents($pestana) : '';
        $check($vistaVieja !== '' && mb_strpos($vistaVieja, 'maintenance') === false, 'h8 la pestaña de generales ya no tiene los mandos');
        $colores = basepath('app/classes/PiecesPHP/Settings/Statics/js/colors.js');
        $jsViejo = is_file($colores) ? (string) file_get_contents($colores) : '';
        $check($jsViejo !== '' && mb_strpos($jsViejo, 'maintenance') === false, 'h9 ni su JavaScript');
        //Si ALWAYS_ALLOWED nombrara la pantalla vieja, la vuelta iría a donde ya no están los mandos,
        //y la prueba de que los nombres existen no lo vería: los viejos siguen existiendo.
        $check(in_array('system-status-site-maintenance', MaintenanceMode::ALWAYS_ALLOWED, true), 'h10 ALWAYS_ALLOWED nombra la pantalla nueva');
        $check(in_array('system-status-site-maintenance-save', MaintenanceMode::ALWAYS_ALLOWED, true), 'h11 y su guardado');
        $check(!in_array('configurations-appearance-colors', MaintenanceMode::ALWAYS_ALLOWED, true), 'h12 y ya no nombra la pantalla vieja (hoy, la de colores)');
        $check(!in_array('configurations-appearance-colors-save', MaintenanceMode::ALWAYS_ALLOWED, true), 'h13 ni su guardado');
        $check(is_array(get_route_info('configurations-appearance-colors')) && is_array(get_route_info('configurations-appearance-colors-save')), 'h14 canario: esas dos rutas existen con ese nombre (si se renombran, h12 y h13 no mirarían nada)');

        //─── i · La acción de colores no puede apagar el sitio (P74) ────────────────────
        echoTerminal(' ');
        echoTerminal('[i] Las tres claves del modo no están entre lo que escribe la acción de colores');
        $controladorAjustes = \PiecesPHP\Settings\Controllers\SettingsController::class;
        foreach ([MaintenanceMode::ENABLED_CONFIG, MaintenanceMode::ALLOWED_ROLES_CONFIG, MaintenanceMode::RETRY_AFTER_CONFIG] as $clave) {
            $check(!in_array($clave, $controladorAjustes::COLOR_OPTIONS, true) && !in_array($clave, ['theme_font', 'theme_font_size', 'theme_radius'], true), "i1 «{$clave}» no es una opción de la pantalla Colores");
        }
        $fuenteAccion = (string) @file_get_contents(basepath('app/classes/PiecesPHP/Settings/Controllers/SettingsController.php'));
        $posAccion = mb_strpos($fuenteAccion, 'function saveColorsAction');
        $posValidacion = $posAccion !== false ? mb_strpos($fuenteAccion, '$expectedParameters->validate();', $posAccion) : false;
        $posEscritura = $posAccion !== false ? mb_strpos($fuenteAccion, 'SettingsModel::setConfigValue($name, $value)', $posAccion) : false;
        $check($posValidacion !== false, 'i2 la acción valida');
        //DISCRIMINANTE: validar DESPUÉS de escribir deja pasar la escritura y responde error igual. El orden es la guarda.
        $check($posValidacion !== false && $posEscritura !== false && $posValidacion < $posEscritura,
            'i3 y antes de escribir');
        $check(\PiecesPHP\Core\Roles::hasPermissions('configurations-appearance-colors-save', UsersModel::TYPE_USER_ROOT) && !\PiecesPHP\Core\Roles::hasPermissions('configurations-appearance-colors-save', UsersModel::TYPE_USER_GENERAL), 'i4 la abre el principal, no un usuario general');

        //─── j · Quien tenía la sesión abierta puede cerrarla (P299) ────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[j] Con el modo encendido, un tipo no permitido puede cerrar su sesión, y nada más');
        set_config(MaintenanceMode::ENABLED_CONFIG, true);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL]);
        $check(MaintenanceMode::blocks('user-sessions-logout', UsersModel::TYPE_USER_GENERAL) === false, 'j1 un usuario general (no permitido) llega al cierre de sesión');
        $check(is_array(get_route_info('admin')), 'j2 canario: la ruta del panel «admin» existe con ese nombre');
        $check(MaintenanceMode::blocks('admin', UsersModel::TYPE_USER_GENERAL) === true, 'j2 pero el panel le sigue detenido: la excepción es solo el cierre');
        $check(MaintenanceMode::blocks('users-login-request', UsersModel::TYPE_USER_GENERAL) === false, 'j3 llega al acceso');
        $check(MaintenanceMode::blocks('admin', UsersModel::TYPE_USER_ADMIN_GRAL) === false, 'j3 y el administrador general (permitido) vuelve a entrar al panel');
        $check(MaintenanceMode::blocks('users-login-request', null) === false, 'j4 sin sesión se llega al acceso');
        set_config(MaintenanceMode::ENABLED_CONFIG, $modoPrevio);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $rolesPrevios);

        //─── k · A qué rol detiene, la pregunta que comparten blocks() y el acceso (P299) ──────────────
        echoTerminal(' ');
        echoTerminal('[k] stopsRole(): a quién detiene el modo, y blocks() dice lo mismo fuera de ALWAYS_ALLOWED');
        set_config(MaintenanceMode::ENABLED_CONFIG, false);
        $check(MaintenanceMode::stopsRole(UsersModel::TYPE_USER_GENERAL) === false && MaintenanceMode::stopsRole(null) === false, 'k1 apagado no detiene a nadie, ni sin rol');
        set_config(MaintenanceMode::ENABLED_CONFIG, true);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL]);
        $check(MaintenanceMode::stopsRole(UsersModel::TYPE_USER_ROOT) === false, 'k2 root no se detiene');
        $check(MaintenanceMode::stopsRole(UsersModel::TYPE_USER_ADMIN_GRAL) === false, 'k3 un tipo permitido no se detiene');
        $check(MaintenanceMode::stopsRole(UsersModel::TYPE_USER_GENERAL) === true, 'k4 un tipo no permitido se detiene');
        $check(MaintenanceMode::stopsRole(null) === true, 'k5 sin rol se detiene');
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, []);
        $check(MaintenanceMode::stopsRole(UsersModel::TYPE_USER_ROOT) === false, 'k6 con la lista vacía root sigue sin detenerse');
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL]);
        //blocks() reutiliza stopsRole(): si dejaran de coincidir, el acceso y la puerta dirían cosas distintas.
        foreach ([true, false] as $encendido) {
            set_config(MaintenanceMode::ENABLED_CONFIG, $encendido);
            foreach ([null, UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL, UsersModel::TYPE_USER_GENERAL] as $rol) {
                $check(MaintenanceMode::blocks('admin', $rol) === MaintenanceMode::stopsRole($rol), 'k7 blocks() de una ruta normal = stopsRole(), encendido ' . var_export($encendido, true) . ', rol ' . var_export($rol, true));
                $check(MaintenanceMode::blocks('users-login-request', $rol) === false, 'k8 y el acceso pasa igual, encendido ' . var_export($encendido, true) . ', rol ' . var_export($rol, true));
            }
        }

        //─── l · Sin sesión, la pantalla que pide login va al acceso (P299) ──────────────────────────────
        echoTerminal(' ');
        echoTerminal('[l] sendsToLogin(): solo sin sesión, solo con require_login, solo a una pantalla');
        $infoPanel = get_route_info('admin');
        $check(is_array($infoPanel) && !empty($infoPanel['require_login']), 'l0 canario: «admin» pide login (si no, l2 no mira una ruta real)');
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL]);
        //La misma composición que src/index.php §7bis: primero blocks(), y solo si detiene, sendsToLogin().
        $alAcceso = fn (?int $rol, bool $controlAcceso = true, bool $pideLogin = true, bool $pideDatos = false, bool $terminal = false): bool => MaintenanceMode::sendsToLogin(MaintenanceMode::blocks('admin', $rol), $rol, $controlAcceso, $pideLogin, $pideDatos, $terminal);
        set_config(MaintenanceMode::ENABLED_CONFIG, false);
        $check($alAcceso(null) === false, 'l1 apagado no se manda al acceso desde aquí (lo hace §8, como siempre)');
        set_config(MaintenanceMode::ENABLED_CONFIG, true);
        $check($alAcceso(null) === true, 'l2 encendido, sin sesión, pantalla con require_login: al acceso');
        $check($alAcceso(UsersModel::TYPE_USER_ROOT) === false, 'l3 root no se detiene: ni 503 ni acceso');
        $check($alAcceso(UsersModel::TYPE_USER_ADMIN_GRAL) === false, 'l4 un tipo permitido tampoco');
        $check(MaintenanceMode::blocks('admin', UsersModel::TYPE_USER_GENERAL) === true && $alAcceso(UsersModel::TYPE_USER_GENERAL) === false, 'l5 con sesión de un tipo detenido: 503, no acceso (ya ha entrado)');
        $check($alAcceso(null, true, false) === false, 'l6 una ruta sin require_login (la zona pública): 503, no acceso');
        $check($alAcceso(null, true, true, true) === false, 'l7 quien pide datos (XHR, JSON): su JSON 503, no una redirección');
        $check($alAcceso(null, true, true, false, true) === false, 'l8 el terminal: su texto, no una redirección');
        $check($alAcceso(null, false) === false, 'l9 sin control de acceso por login, §8 no redirige y aquí tampoco');
        $check(MaintenanceMode::sendsToLogin(false, null, true, true, false, false) === false, 'l10 lo que blocks() no detiene no se manda a ningún sitio');

        //─── m · Los tres puntos donde se usa, en su sitio ──────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[m] El acceso no da sesión a un tipo detenido, §7bis redirige y la 503 enlaza al acceso');
        $fuenteUsuarios = (string) @file_get_contents(basepath('app/classes/PiecesPHP/UserSystem/Controllers/UsersController.php'));
        $inicioLogin = mb_strpos($fuenteUsuarios, 'public function login(');
        $finLogin = $inicioLogin !== false ? mb_strpos($fuenteUsuarios, 'public function verifySession(', $inicioLogin) : false;
        $login = $inicioLogin !== false && $finLogin !== false ? mb_substr($fuenteUsuarios, $inicioLogin, $finLogin - $inicioLogin) : '';
        $check($login !== '', 'm1 se lee el cuerpo de login()');
        $posContrasena = mb_strpos($login, 'password_verify($password');
        $posFactor = mb_strpos($login, 'checkValidityTOTPForUser(');
        $posRechazo = mb_strpos($login, 'MaintenanceMode::stopsRole(');
        $posGasto = mb_strpos($login, 'OTPHandler::toExpireOTPForUser(');
        $posSesion = mb_strpos($login, 'UserSessions::issueToken(');
        //DISCRIMINANTE: el rechazo antes de la contraseña delataría el tipo de una cuenta; después de la sesión, no frenaría nada.
        $check($posRechazo !== false && $posContrasena !== false && $posFactor !== false && $posRechazo > $posContrasena && $posRechazo > $posFactor, 'm2 login() rechaza al tipo detenido DESPUÉS de la contraseña y del segundo factor');
        $check($posRechazo !== false && $posGasto !== false && $posSesion !== false && $posRechazo < $posGasto && $posRechazo < $posSesion, 'm3 y ANTES de gastar el código de un uso y de crear la sesión');
        //Con un `if` en vez del `elseif`, el rechazo se anotaría y la sesión se daría igual en la rama siguiente.
        $check(str_contains($login, '} elseif (!$require2FA || $twoFactorIsValid) {'), 'm3bis el rechazo y la sesión son ramas excluyentes (elseif)');
        $check(mb_substr_count($login, 'UserSessions::issueToken(') === 1 && mb_substr_count($fuenteUsuarios, 'UserSessions::issueToken(') === 1, 'm4 canario: login() es el único sitio del controlador que crea una sesión');
        $fuenteIndice = (string) @file_get_contents(basepath('index.php'));
        $posPuerta = mb_strpos($fuenteIndice, 'MaintenanceMode::blocks(');
        $posAlAcceso = $posPuerta !== false ? mb_strpos($fuenteIndice, 'MaintenanceMode::sendsToLogin(', $posPuerta) : false;
        $posVista = $posPuerta !== false ? mb_strpos($fuenteIndice, 'render(MaintenanceMode::VIEW, [], false)', $posPuerta) : false;
        $check($posAlAcceso !== false && $posVista !== false && $posAlAcceso < $posVista, 'm5 §7bis pregunta sendsToLogin() antes de servir la 503');
        $check(mb_substr_count($fuenteIndice, '($redirectToLogin)()') === 2, 'm6 §7bis y §8 redirigen con la misma closure');
        $vista503 = (string) @file_get_contents(basepath('app/view/' . MaintenanceMode::VIEW . '.php'));
        $check(str_contains($vista503, "routeName('form-login')") && str_contains($vista503, "get_config('current_user') instanceof \\stdClass"), 'm7 la 503 enlaza al acceso, condicionado a no tener sesión');

        //─── n · Entrar con 2FA o con el código de un uso (P299) ───────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[n] Lo que el formulario de acceso pide antes de entrar pasa con el modo encendido, y ya era público');
        set_config(MaintenanceMode::ENABLED_CONFIG, true);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT]);
        foreach ([
            'user-system-features-two-factor-auth-status' => 'n1 el estado del 2FA: sin él, nadie con 2FA entra',
            'user-system-features-generate-otp' => 'n2 el código de un uso: la otra forma de entrar',
        ] as $nombre => $motivo) {
            $info = get_route_info($nombre);
            $check(is_array($info), "{$motivo} — canario: la ruta existe con ese nombre");
            //SI PIDIERA SESIÓN, la usaría con la suya un tipo que el modo detiene (blocks() mira la lista antes que el rol).
            $check(is_array($info) && empty($info['require_login']), "{$motivo} — y no pide sesión");
            $check(in_array($nombre, MaintenanceMode::ALWAYS_ALLOWED, true) && MaintenanceMode::blocks($nombre, null) === false, "{$motivo} — pasa sin sesión");
        }

        //─── o · Root que suplanta pasa el modo (H215) ──────────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[o] roleThatCounts(): suplantando cuenta root; sin sesión viva, nadie');
        $general = UsersModel::TYPE_USER_GENERAL;
        $check(MaintenanceMode::roleThatCounts($general, true, false) === $general, 'o1 sin suplantar, el tipo del usuario');
        $check(MaintenanceMode::roleThatCounts($general, true, true) === UsersModel::TYPE_USER_ROOT, 'o2 suplantando a un tipo detenido, cuenta root');
        $check(MaintenanceMode::roleThatCounts($general, false, true) === null && MaintenanceMode::roleThatCounts($general, false, false) === null, 'o3 sin sesión viva no hay rol, suplante o no');
        $check(MaintenanceMode::roleThatCounts(null, false, false) === null, 'o4 sin usuario, nada');
        set_config(MaintenanceMode::ENABLED_CONFIG, true);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT]);
        $check(MaintenanceMode::blocks('admin', MaintenanceMode::roleThatCounts($general, true, true)) === false, 'o5 y así el panel no le detiene');
        $check(MaintenanceMode::blocks('admin', MaintenanceMode::roleThatCounts($general, true, false)) === true, 'o6 pero el propio tipo detenido, con su sesión, sigue detenido');
        $fuenteIndice = (string) @file_get_contents(basepath('index.php'));
        $check(str_contains($fuenteIndice, '$maintenanceRole = MaintenanceMode::roleThatCounts(') && str_contains($fuenteIndice, 'Impersonation::isImpersonating());'), 'o7 §7bis saca el rol de roleThatCounts() con la suplantación de la petición');

        //─── q · Los tipos que ya no se crean (H784) ──────────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[q] La lista de roles: el tipo que no se crea y no tiene usuarios no sale; con usuarios, de solo lectura; root, siempre; guardar conserva lo de los dos');
        $mostrar = fn(mixed $valor): string => (string) json_encode($valor);
        $raiz = UsersModel::TYPE_USER_ROOT;
        $conUsuarios = UserTypesInUse::typesWithUsers();
        //El de solo lectura tiene que tener usuarios: se toma uno que ya los tenga en la base (no se crea ninguno).
        $congelado = null;
        foreach (array_keys(UsersModel::getTypesUser()) as $codigo) {
            if ((int) $codigo !== $raiz && in_array((int) $codigo, $conUsuarios, true)) {
                $congelado = (int) $codigo;
                break;
            }
        }
        //Un tipo propio de juguete, sin usuarios: un código libre que nadie usa en la base ni en los tipos de hoy.
        $oculto = 900;
        while (in_array($oculto, $conUsuarios, true) || in_array($oculto, UserTypes::codes(), true) || in_array($oculto, UserTypes::RESERVED, true)) {
            $oculto++;
        }
        $check($congelado !== null, 'q0 CANARIO: hay en la base un tipo con usuarios además de root (sin él, la fila de solo lectura no se puede medir)', $mostrar($conUsuarios));
        if ($congelado !== null) {
            $rolesAntesQ = Roles::getRoles();
            $guardar = new \ReflectionMethod(SystemStatusController::class, 'allowedRolesToSave');
            $vistaQ = function (array $permitidos): string {
                $langGroup = SystemStatusController::LANG_GROUP;
                $title = 'zz';
                $saveURL = '';
                $enabled = false;
                $allowedRoles = $permitidos;
                $retryAfter = MaintenanceMode::RETRY_AFTER;
                $retryAfterMax = MaintenanceMode::RETRY_AFTER_MAX;
                $rootCode = UsersModel::TYPE_USER_ROOT;
                $currentRole = UsersModel::TYPE_USER_ROOT;
                ob_start();
                include basepath('app/classes/PiecesPHP/SystemStatus/Views/site-maintenance.php');
                return (string) ob_get_clean();
            };
            $leerQ = function (string $html): array {
                $dom = new \DOMDocument();
                //RETORNO-IGNORADO: el HTML del panel trae etiquetas que libxml no conoce; lo que cuenta es lo que se busca después.
                @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
                $xpath = new \DOMXPath($dom);
                $opciones = [];
                foreach ($xpath->query('//select[@site-maintenance-roles]/option') ?: [] as $nodo) {
                    $opciones[] = $nodo instanceof \DOMElement ? (int) $nodo->getAttribute('value') : -1;
                }
                $congelados = [];
                foreach ($xpath->query('//*[@data-site-maintenance-frozen-role]') ?: [] as $nodo) {
                    if ($nodo instanceof \DOMElement) {
                        $casilla = $xpath->query('.//input', $nodo);
                        $input = $casilla !== false ? $casilla->item(0) : null;
                        $congelados[(int) $nodo->getAttribute('data-site-maintenance-frozen-role')] = [
                            'checked' => $input instanceof \DOMElement && $input->hasAttribute('checked'),
                            'disabled' => $input instanceof \DOMElement && $input->hasAttribute('disabled'),
                            'name' => $input instanceof \DOMElement && $input->hasAttribute('name'),
                        ];
                    }
                }
                return ['options' => $opciones, 'frozen' => $congelados];
            };
            try {
                UserTypes::fromArray(['types' => [], 'retire' => []]);
                $todos = $leerQ($vistaQ([$raiz]));
                $check(in_array($congelado, $todos['options'], true) && in_array($raiz, $todos['options'], true) && $todos['frozen'] === [], "q1 CANARIO: con todos los tipos activos, el {$congelado} y root son opciones y no hay filas de solo lectura", $mostrar($todos));

                Roles::registerRole('zz-mantenimiento-oculto', $oculto, []);
                UserTypes::fromArray(['types' => [
                    ['id' => $oculto, 'label' => 'zz-mantenimiento-oculto', 'priority' => 3, 'creatable' => false],
                    ['id' => $congelado, 'creatable' => false],
                    ['id' => $raiz, 'creatable' => false],
                ], 'retire' => []]);
                $filas = UserTypesInUse::rows(UsersModel::getTypesUser());
                $check(UserTypes::errors() === [] && $filas['frozen'] === [$congelado] && in_array($oculto, $filas['hidden'], true) && isset($filas['painted'][$raiz]), "q2 CANARIO: el juguete aplica (el {$congelado} de solo lectura, el {$oculto} oculto, root pintado aunque se declare no creable)", $mostrar([UserTypes::errors(), $filas]));

                $vistaJuguete = $vistaQ([$raiz, $congelado, $oculto]);
                $juguete = $leerQ($vistaJuguete);
                $check(!in_array($oculto, $juguete['options'], true) && !isset($juguete['frozen'][$oculto]) && !str_contains($vistaJuguete, 'zz-mantenimiento-oculto'), "q3 DISCRIMINANTE: el {$oculto}, que no se crea y no tiene usuarios, no sale", $mostrar($juguete));
                $check(!in_array($congelado, $juguete['options'], true) && ($juguete['frozen'][$congelado] ?? null) === ['checked' => true, 'disabled' => true, 'name' => false], "q4 DISCRIMINANTE: el {$congelado} no es una opción; sale de solo lectura, marcado, deshabilitado y sin name", $mostrar($juguete));
                $nota = htmlspecialchars(__(SystemStatusController::LANG_GROUP, 'Tipo que el proyecto ya no crea: conserva lo que tenga'), ENT_QUOTES, 'UTF-8');
                $check(substr_count($vistaJuguete, $nota) === 1, 'q5 la nota sale una vez, en su fila', (string) substr_count($vistaJuguete, $nota));
                $check(in_array($raiz, $juguete['options'], true), 'q6 root sigue siendo una opción editable', $mostrar($juguete['options']));

                //El guardado: lo que usa siteMaintenanceSave() con la lista ya validada.
                set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [$raiz, $congelado, $oculto]);
                $quita = $guardar->invoke(null, []);
                $check(in_array($congelado, $quita, true) && in_array($oculto, $quita, true) && !in_array($raiz, $quita, true), "q7 DISCRIMINANTE: un POST sin el {$congelado} ni el {$oculto} no se los quita (root, editable, sí sale)", $mostrar($quita));
                set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [$raiz]);
                $pone = $guardar->invoke(null, [(string) $raiz, (string) $congelado, (string) $oculto]);
                $check($pone === [$raiz], "q8 DISCRIMINANTE: un POST que nombra el {$congelado} y el {$oculto} no se los da: solo root", $mostrar($pone));
                $accion = new \ReflectionMethod(SystemStatusController::class, 'siteMaintenanceSave');
                $cuerpoAccion = implode('', array_slice((array) file((string) $accion->getFileName()), (int) $accion->getStartLine() - 1, (int) $accion->getEndLine() - (int) $accion->getStartLine() + 1));
                $check(str_contains($cuerpoAccion, 'self::allowedRolesToSave('), 'q9 CANARIO: siteMaintenanceSave() guarda lo que da allowedRolesToSave() (si no, q7 y q8 no miden la acción)');
            } finally {
                UserTypes::reload();
                Roles::registerRoles($rolesAntesQ, true);
                set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $rolesPrevios);
            }
        }

        //─── r · Las rutas que siempre responden datos (H742) ────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[r] Las rutas que siempre responden datos: las que lo declaran, y siguen detenidas');
        $check(MaintenanceMode::answersData(null) === false, 'r1 una ruta sin nombre no responde datos');
        $check(MaintenanceMode::answersData('admin') === false, 'r2 una pantalla que no lo declaró, tampoco');
        $rutasMcp = [McpExternalController::ROUTE_NAME, McpExternalController::ROUTE_NAME_OTHER_METHODS, McpExternalController::ROUTE_NAME_UPLOAD, McpExternalController::ROUTE_NAME_UPLOAD_INFO];
        set_config(MaintenanceMode::ENABLED_CONFIG, true);
        foreach ($rutasMcp as $nombre) {
            $check(MaintenanceMode::answersData($nombre) === (bool) McpRoutes::ENABLE, "r3 {$nombre}: responde datos si y solo si el módulo MCP está encendido");
            $check(MaintenanceMode::blocks($nombre, null) === true, "r4 y el modo la detiene igual: {$nombre}");
        }
        $check(MaintenanceMode::answersData(McpExternalController::ROUTE_NAME_UPLOAD_PAGE) === false, 'r5 la página de subida no: la abre una persona');

        //─── p · La 503 por HTTP: código, Retry-After y la página entera (H418) ─────────────────────────────
        echoTerminal(' ');
        echoTerminal('[p] Sin sesión, la 503 sale con su código, su Retry-After y la página entera en el cuerpo');
        //`base_url` en el terminal es `http://localhost`: no sirve. Igual que core/error-status.
        $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
        $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        if ($base === '') {
            $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
            $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
        }
        $base = rtrim($base, '/');
        $check($base !== '', 'p0 hay una base HTTP para pedir', $base);
        if ($base !== '') {
            $existia = SettingsModel::optionExists(MaintenanceMode::ENABLED_CONFIG);
            $previo = SettingsModel::readFromDatabase(MaintenanceMode::ENABLED_CONFIG);
            $status = 0;
            $cabeceras = '';
            $cuerpo = '';
            //Un cliente MCP manda los dos tipos en su `Accept`; «Accept:» sin valor le quita a curl el suyo.
            $acceptMcp = 'Accept: application/json, text/event-stream';
            $rutaDe = function (string $nombre): string {
                $url = (string) get_route($nombre, [], true);
                $camino = '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
                return $camino;
            };
            $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
            $otras = !McpRoutes::ENABLE ? [] : [
                'la entrada, con el Accept de un cliente MCP' => ['POST', McpExternalController::ROUTE_NAME, $acceptMcp, true],
                'la entrada, sin Accept' => ['POST', McpExternalController::ROUTE_NAME, 'Accept:', true],
                'la entrada, por GET' => ['GET', McpExternalController::ROUTE_NAME_OTHER_METHODS, 'Accept: text/event-stream', true],
                'la subida' => ['POST', McpExternalController::ROUTE_NAME_UPLOAD, 'Accept:', true],
                'los campos de la subida' => ['POST', McpExternalController::ROUTE_NAME_UPLOAD_INFO, $acceptMcp, true],
                'la página de subida' => ['GET', McpExternalController::ROUTE_NAME_UPLOAD_PAGE, 'Accept: text/html,application/xhtml+xml', false],
            ];
            $recibidas = [];
            try {
                //ENCIENDE EL MODO DE LA INSTALACIÓN el tiempo de estas peticiones: se apaga en el finally de justo debajo.
                //RETORNO-IGNORADO: si no se enciende, p3 cae.
                SettingsModel::setConfigValue(MaintenanceMode::ENABLED_CONFIG, true);
                $handle = \Terminal\TestRun::curlInit();
                \Terminal\TestRun::curlSetoptArray($handle, [
                    CURLOPT_URL => $base . '/',
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HEADER => true,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_TIMEOUT => 30,
                    CURLOPT_HTTPHEADER => [],
                ]);
                $respuesta = curl_exec($handle);
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                $tamCabeceras = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
                //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
                $respuesta = is_string($respuesta) ? $respuesta : '';
                $cabeceras = substr($respuesta, 0, $tamCabeceras);
                $cuerpo = substr($respuesta, $tamCabeceras);
                foreach ($otras as $que => [$metodo, $nombre, $accept]) {
                    $camino = $rutaDe($nombre);
                    $camino = $prefijoBase !== '' && str_starts_with($camino, $prefijoBase . '/') ? substr($camino, strlen($prefijoBase)) : $camino;
                    $handle = \Terminal\TestRun::curlInit();
                    \Terminal\TestRun::curlSetoptArray($handle, [
                        CURLOPT_URL => $base . $camino,
                        CURLOPT_CUSTOMREQUEST => $metodo,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_HEADER => true,
                        CURLOPT_SSL_VERIFYPEER => false,
                        CURLOPT_SSL_VERIFYHOST => 0,
                        CURLOPT_FOLLOWLOCATION => false,
                        CURLOPT_TIMEOUT => 10,
                        CURLOPT_HTTPHEADER => [$accept],
                    ]);
                    $texto = curl_exec($handle);
                    $texto = is_string($texto) ? $texto : '';
                    $tam = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
                    $recibidas[$que] = ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'headers' => substr($texto, 0, $tam), 'body' => substr($texto, $tam)];
                }
            } finally {
                if ($existia) {
                    //RETORNO-IGNORADO: lo comprueba p1.
                    SettingsModel::setConfigValue(MaintenanceMode::ENABLED_CONFIG, $previo);
                } else {
                    //RETORNO-IGNORADO: lo comprueba p1.
                    SettingsModel::model()->delete(['name' => MaintenanceMode::ENABLED_CONFIG])->execute();
                }
            }
            echoTerminal("      · GET / → HTTP {$status}, " . strlen($cuerpo) . ' B');
            $check(SettingsModel::optionExists(MaintenanceMode::ENABLED_CONFIG) === $existia && json_encode(SettingsModel::readFromDatabase(MaintenanceMode::ENABLED_CONFIG)) === json_encode($previo), 'p1 el modo de la instalación queda como estaba');
            $check(strlen($cuerpo) > 4096, 'p2 CANARIO: la 503 sin sesión pesa más de 4096 B (si no, el búfer la tapa y la prueba no discrimina)', strlen($cuerpo) . ' B');
            $check($status === 503, 'p3 DISCRIMINANTE: sale con 503', "HTTP {$status}");
            $check(preg_match('/^Retry-After: *' . MaintenanceMode::retryAfter() . '\r?$/mi', $cabeceras) === 1, 'p4 y con su Retry-After', trim(strtok($cabeceras, "\n") ?: ''));
            $check(str_contains($cuerpo, 'id="error-page-title"') && str_contains($cuerpo, '</html>'), 'p5 y la página entera en el cuerpo');
            if (!McpRoutes::ENABLE) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m p6-p7: esta instalación tiene el módulo MCP apagado (McpRoutes::ENABLE).");
            }
            foreach ($otras as $que => [$metodo, $nombre, $accept, $daDatos]) {
                $r = $recibidas[$que] ?? ['status' => 0, 'headers' => '', 'body' => ''];
                $json = json_decode($r['body'], true);
                $conRetry = preg_match('/^Retry-After: *' . MaintenanceMode::retryAfter() . '\r?$/mi', $r['headers']) === 1;
                if ($daDatos) {
                    $check($r['status'] === 503 && $conRetry && is_array($json) && ($json['success'] ?? null) === false && ($json['error'] ?? null) === 'MAINTENANCE_MODE' && is_string($json['message'] ?? null), "p6 {$que}: 503 en JSON, con su Retry-After", "HTTP {$r['status']} · " . mb_substr($r['body'], 0, 120));
                } else {
                    $check($r['status'] === 503 && $conRetry && $json === null && str_contains($r['body'], 'id="error-page-title"'), "p7 {$que}: 503 con la página, no JSON", "HTTP {$r['status']} · " . mb_substr($r['body'], 0, 120));
                }
            }
        }

    } finally {
        //El modo NUNCA se queda encendido por una suite, ni aunque algo lance.
        set_config(MaintenanceMode::ENABLED_CONFIG, $modoPrevio);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $rolesPrevios);
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El modo mantenimiento: sus valores por omisión, qué hace con cada configuración inválida, a quién detiene, la lista de roles de la pantalla con los tipos que ya no se crean (H784) y la 503 por HTTP con su código y la página entera.')->setEffects([CliActions::EFFECT_DATABASE])->register();
