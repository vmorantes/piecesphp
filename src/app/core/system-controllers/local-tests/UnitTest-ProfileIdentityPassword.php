<?php

//Mi perfil (y la pestaña «Cuenta» del panel lateral) pide la contraseña actual para cambiar usuario o correo (P206); ven
//borradores solo quienes pueden editarlas (P207). En proceso; crea usuarios zz-perfil-* y zz-agente-jrm-* y los borra.
//@areas nucleo
//@areas src/app/classes/Publications/

use API\Controllers\APIController;
use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserDataPackage;
use Publications\Mappers\PublicationMapper;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:core/profile-identity-password', function ($args) {

    echoTerminal("\e[33m[TEST:ProfileIdentityPassword] Mi perfil pide la contraseña para el usuario y el correo; borradores, solo quien edita\e[39m");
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
    if ($database === null) {
        $check(false, 'p0 hay conexión a la base');
        return $balance();
    }
    $tablaUsuarios = UsersModel::TABLE;
    $prefijo = 'zz-perfil-' . bin2hex(random_bytes(3));
    $global = OrganizationMapper::INITIAL_ID_GLOBAL;
    /** @var array<string, int> $usuarios */
    $usuarios = [];
    /** @var array<string, string> $claves */
    $claves = [];
    $previoUsuario = get_config('current_user');
    $previoGuardado = get_config('pcsphp_current_user_stored');
    $mensajeErronea = __(UsersController::LANG_GROUP, 'La contraseña es errónea.');
    $mensajePideClave = __(UsersController::LANG_GROUP, 'Para cambiar tu usuario o tu correo, escribe tu contraseña actual.');
    $mensajePideActual = __(UsersController::LANG_GROUP, 'Escribe tu contraseña actual.');
    $mensajeSinCambios = __(UsersController::LANG_GROUP, 'No hay cambios que guardar.');
    $mensajeEditado = __(UsersController::LANG_GROUP, 'Usuario editado.');
    //Se comprueba contra el hash; la contraseña ni se lee en claro ni se imprime.
    $claveEs = function (int $id, string $clave) use ($database, $tablaUsuarios): bool {
        $consulta = $database->prepare("SELECT password FROM `{$tablaUsuarios}` WHERE id = ?");
        $consulta->execute([$id]);
        return password_verify($clave, (string) $consulta->fetchColumn());
    };
    $prefijoLateral = 'zz-agente-jrm-' . bin2hex(random_bytes(3));
    $prefijoAlta = 'zz-agente-jrn-' . bin2hex(random_bytes(3));

    //La contraseña se comprueba, nunca se lee ni se imprime.
    $fila = function (int $id) use ($database, $tablaUsuarios): array {
        $consulta = $database->prepare("SELECT username, email, firstname, secondname, firstLastname AS first_lastname, secondLastname AS second_lastname FROM `{$tablaUsuarios}` WHERE id = ?");
        $consulta->execute([$id]);
        $resultado = $consulta->fetch(\PDO::FETCH_ASSOC);
        return is_array($resultado) ? $resultado : [];
    };
    //Lo que manda el formulario de perfil: usuario, correo y nombres siempre, con los valores de hoy.
    $cuerpoPerfil = function (string $sufijo, array $cambios) use ($fila, &$usuarios, $global): array {
        $actual = $fila($usuarios[$sufijo]);
        return array_merge([
            'id' => $usuarios[$sufijo], 'is_profile' => 'yes', 'username' => $actual['username'], 'email' => $actual['email'],
            'firstname' => $actual['firstname'], 'first_lastname' => 'Perfil', 'status' => UsersModel::STATUS_USER_ACTIVE,
            'organization' => $global, 'current-password' => '', 'password' => '', 'password2' => '',
        ], $cambios);
    };
    //Estado y mensaje; un error de PHP se devuelve como 500 con su clase, para que el caso lo cuente y no tumbe la suite.
    $pedir = function (string $como, array $cuerpo) use (&$usuarios): array {
        set_config('current_user', (object) ['id' => $usuarios[$como]]);
        set_config('pcsphp_current_user_stored', null);
        $peticion = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz'), new Headers(), [], [], (new StreamFactory())->createStream('')))
            ->withParsedBody($cuerpo);
        try {
            $respuesta = (new UsersController())->edit($peticion, new ResponseRoute());
        } catch (\Throwable $e) {
            return [500, get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200)];
        }
        $json = json_decode((string) $respuesta->getBody(), true);
        return [$respuesta->getStatusCode(), is_array($json) ? (string) ($json['message'] ?? '') : ''];
    };
    $pedirApi = function (array $cuerpo) use (&$usuarios): array {
        set_config('current_user', (object) ['id' => $usuarios['lateral']]);
        set_config('pcsphp_current_user_stored', null);
        $peticion = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz'), new Headers(), [], [], (new StreamFactory())->createStream('')))
            ->withAttribute('actionType', 'edit')->withParsedBody($cuerpo);
        try {
            $respuesta = (new APIController())->usersActions($peticion, new ResponseRoute());
        } catch (\Throwable $e) {
            return [500, get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200)];
        }
        $json = json_decode((string) $respuesta->getBody(), true);
        return [$respuesta->getStatusCode(), is_array($json) ? (string) ($json['message'] ?? '') : ''];
    };
    $editar = function (string $como, array $cuerpo) use (&$usuarios): string {
        set_config('current_user', (object) ['id' => $usuarios[$como]]);
        set_config('pcsphp_current_user_stored', null);
        $peticion = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz'), new Headers(), [], [], (new StreamFactory())->createStream('')))
            ->withParsedBody($cuerpo);
        $respuesta = json_decode((string) (new UsersController())->edit($peticion, new ResponseRoute())->getBody(), true);
        return is_array($respuesta) ? (string) ($respuesta['message'] ?? '') : '';
    };

    try {
        $crear = function (string $sufijo, int $tipo) use ($prefijo, $global, &$usuarios, &$claves): void {
            $clave = bin2hex(random_bytes(12));
            $u = new UsersModel();
            $u->username = "{$prefijo}-{$sufijo}";
            $u->email = "{$prefijo}-{$sufijo}@example.com";
            $u->password = password_hash($clave, \PASSWORD_DEFAULT);
            $u->firstname = 'Zz';
            $u->secondname = '';
            $u->firstLastname = 'Perfil';
            $u->secondLastname = '';
            $u->type = $tipo;
            $u->status = UsersModel::STATUS_USER_ACTIVE;
            $u->failedAttempts = 0;
            $u->organization = $global;
            $u->createdAt = new \DateTime();
            $u->modifiedAt = $u->createdAt;
            $u->save();
            $usuarios[$sufijo] = (int) $u->id;
            $claves[$sufijo] = $clave;
        };
        $crear('general', UsersModel::TYPE_USER_GENERAL);
        $crear('admin-general', UsersModel::TYPE_USER_ADMIN_GRAL);
        $crear('admin-org', UsersModel::TYPE_USER_ADMIN_ORG);
        $crear('institucional', UsersModel::TYPE_USER_INSTITUCIONAL);
        $crear('comunicaciones', UsersModel::TYPE_USER_COMUNICACIONES);
        $check(count($usuarios) === 5, 'p1 cinco usuarios zz en la organización global', $prefijo);

        echoTerminal(' ');
        echoTerminal('[a] El correo, desde Mi perfil');
        $sinPerfil = \Terminal\ConfigConditions::unmet('general-profile');
        if ($sinPerfil !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m a1 a b3: {$sinPerfil}.");
        } else {
            $correo = "{$prefijo}-general-nuevo@example.com";
            $antes = $fila($usuarios['general']);
            $mensaje = $editar('general', $cuerpoPerfil('general', ['email' => $correo]));
            $check($mensaje === $mensajePideClave && $fila($usuarios['general']) === $antes, 'a1 DISCRIMINANTE: sin la contraseña actual, rechazado con el mensaje que la pide y el correo intacto', $mensaje);
            $mensaje = $editar('general', $cuerpoPerfil('general', ['email' => $correo, 'current-password' => 'no-es-la-suya']));
            $check($mensaje === $mensajeErronea && $fila($usuarios['general']) === $antes, 'a2 con una contraseña que no es la suya, rechazado', $mensaje);
            $mensaje = $editar('general', $cuerpoPerfil('general', ['email' => $correo, 'current-password' => $claves['general']]));
            $check(($fila($usuarios['general'])['email'] ?? '') === $correo, 'a3 CANARIO: con la suya, guardado', $mensaje);

            echoTerminal(' ');
            echoTerminal('[b] El nombre de usuario, desde Mi perfil');
            $nombreUsuario = "{$prefijo}-general-otro";
            $antes = $fila($usuarios['general']);
            $mensaje = $editar('general', $cuerpoPerfil('general', ['username' => $nombreUsuario]));
            $check($mensaje === $mensajePideClave && $fila($usuarios['general']) === $antes, 'b1 DISCRIMINANTE: sin la contraseña actual, rechazado con el mensaje que la pide y el usuario intacto', $mensaje);
            $mensaje = $editar('general', $cuerpoPerfil('general', ['username' => $nombreUsuario, 'current-password' => 'no-es-la-suya']));
            $check($mensaje === $mensajeErronea && $fila($usuarios['general']) === $antes, 'b2 con una contraseña que no es la suya, rechazado', $mensaje);
            $mensaje = $editar('general', $cuerpoPerfil('general', ['username' => $nombreUsuario, 'current-password' => $claves['general']]));
            $check(($fila($usuarios['general'])['username'] ?? '') === $nombreUsuario, 'b3 CANARIO: con la suya, guardado', $mensaje);
        }

        echoTerminal(' ');
        echoTerminal('[f] El correo, desde la pestaña «Cuenta» del panel lateral (topbar.php)');
        //El formulario tiene que pintar el campo: sin él, el JS (configurations.js, formAction) no lo manda nunca.
        $vista = (string) file_get_contents(app_basepath('view/panel/layout/topbar.php'));
        $inicio = strpos($vista, '<form profile-information-form');
        $formulario = $inicio === false ? '' : substr($vista, $inicio, (int) strpos($vista, '</form>', $inicio) - $inicio);
        $check(str_contains($formulario, "'inputName' => 'current-password'"), 'f0 el formulario «Cuenta» pinta el campo current-password');
        $inicio = strpos($vista, '<form user-password-form');
        $formulario = $inicio === false ? '' : substr($vista, $inicio, (int) strpos($vista, '</form>', $inicio) - $inicio);
        $check(str_contains($formulario, "'inputName' => 'current-password'") && str_contains($formulario, 'password-field.php'), 'f0b el formulario «Contraseña» pinta current-password con password-field.php');
        $ocultos = array_filter(['firstname', 'secondname', 'first_lastname', 'second_lastname'], fn(string $campo): bool => str_contains($formulario, '<input type="hidden" name="' . $campo . '"'));
        $check(count($ocultos) === 4, 'f0c el formulario «Contraseña» manda ocultos los cuatro nombres (edit() vacía los segundos que no llegan)', implode(', ', $ocultos));
        if ($sinPerfil !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m f1 a f5: {$sinPerfil}.");
        } else {
            $claveLateral = bin2hex(random_bytes(12));
            $u = new UsersModel();
            $u->username = "{$prefijoLateral}-general";
            $u->email = "{$prefijoLateral}-general@example.com";
            $u->password = password_hash($claveLateral, \PASSWORD_DEFAULT);
            $u->firstname = 'Zz';
            $u->secondname = 'Segundo';
            $u->firstLastname = 'Lateral';
            $u->secondLastname = 'Segundoap';
            $u->type = UsersModel::TYPE_USER_GENERAL;
            $u->status = UsersModel::STATUS_USER_ACTIVE;
            $u->failedAttempts = 0;
            $u->organization = $global;
            $u->createdAt = new \DateTime();
            $u->modifiedAt = $u->createdAt;
            $u->save();
            $usuarios['lateral'] = (int) $u->id;
            //Los campos del formulario «Cuenta», más el is_profile que pone el JS; sin estado ni organización.
            $cuerpoLateral = function (array $cambios) use ($fila, &$usuarios): array {
                $actual = $fila($usuarios['lateral']);
                return array_merge([
                    'id' => (string) $usuarios['lateral'], 'firstname' => $actual['firstname'], 'secondname' => $actual['secondname'],
                    'first_lastname' => $actual['first_lastname'], 'second_lastname' => $actual['second_lastname'], 'username' => $actual['username'],
                    'email' => $actual['email'], 'current-password' => '', 'is_profile' => 'yes',
                ], $cambios);
            };
            $correo = "{$prefijoLateral}-general-nuevo@example.com";
            $antes = $fila($usuarios['lateral']);
            $mensaje = $editar('lateral', $cuerpoLateral(['email' => $correo]));
            $check($mensaje === $mensajePideClave && $fila($usuarios['lateral']) === $antes, 'f1 DISCRIMINANTE: vacía, el mensaje que la pide y no guarda', $mensaje);
            $sinCampo = $cuerpoLateral(['email' => $correo]);
            unset($sinCampo['current-password']);
            $mensaje = $editar('lateral', $sinCampo);
            $check($mensaje === $mensajePideClave && $fila($usuarios['lateral']) === $antes, 'f2 sin el campo (una página de antes), el mismo mensaje y no guarda', $mensaje);
            $mensaje = $editar('lateral', $cuerpoLateral(['email' => $correo, 'current-password' => 'no-es-la-suya']));
            $check($mensaje === $mensajeErronea && $fila($usuarios['lateral']) === $antes, 'f3 mala, «La contraseña es errónea.» y no guarda', $mensaje);
            $mensaje = $editar('lateral', $cuerpoLateral(['email' => $correo, 'current-password' => $claveLateral]));
            $check(($fila($usuarios['lateral'])['email'] ?? '') === $correo, 'f4 CANARIO: buena, guarda el correo', $mensaje);
            $mensaje = $editar('lateral', $cuerpoLateral(['firstname' => 'SoloNombre']));
            $check(($fila($usuarios['lateral'])['firstname'] ?? '') === 'SoloNombre', 'f5 CANARIO: solo el nombre, vacía, guarda como hoy', $mensaje);

            echoTerminal(' ');
            echoTerminal('[h] Guardar sin cambios');
            $antes = $fila($usuarios['lateral']);
            $mensaje = $editar('lateral', $cuerpoLateral([]));
            $check($mensaje === $mensajeSinCambios && $fila($usuarios['lateral']) === $antes, 'h1 DISCRIMINANTE: «Cuenta» sin cambios, «No hay cambios que guardar.» y nada cambia', $mensaje);
            $mensaje = $editar('lateral', $cuerpoLateral(['firstname' => 'OtroNombre']));
            $check($mensaje === $mensajeEditado && ($fila($usuarios['lateral'])['firstname'] ?? '') === 'OtroNombre', 'h2 CANARIO: con un cambio, «Usuario editado.»', $mensaje);

            echoTerminal(' ');
            echoTerminal('[g] La contraseña, desde la pestaña «Contraseña» del panel lateral');
            //Los campos del formulario «Contraseña», más el is_profile del JS. Los nombres, solo los que la vista manda ocultos
            //(f0c), con lo guardado: si la vista deja de mandarlos, g3 lo ve.
            $cuerpoClave = function (string $actual, string $nueva) use ($fila, &$usuarios, $ocultos): array {
                $guardado = $fila($usuarios['lateral']);
                $nombres = [];
                foreach ($ocultos as $campo) {
                    $nombres[$campo] = $guardado[$campo];
                }
                return array_merge(['id' => (string) $usuarios['lateral']], $nombres, [
                    'current-password' => $actual, 'password' => $nueva, 'password2' => $nueva, 'is_profile' => 'yes',
                ]);
            };
            $claveNueva = bin2hex(random_bytes(12));
            $mensaje = $editar('lateral', $cuerpoClave('', $claveNueva));
            $check($mensaje === $mensajePideActual && $claveEs($usuarios['lateral'], $claveLateral), 'g1 DISCRIMINANTE: actual vacía, «Escribe tu contraseña actual.» y no guarda', $mensaje);
            $mensaje = $editar('lateral', $cuerpoClave('no-es-la-suya', $claveNueva));
            $check($mensaje === $mensajeErronea && $claveEs($usuarios['lateral'], $claveLateral), 'g2 mala, «La contraseña es errónea.» y no guarda', $mensaje);
            $antes = $fila($usuarios['lateral']);
            $mensaje = $editar('lateral', $cuerpoClave($claveLateral, $claveNueva));
            $despues = $fila($usuarios['lateral']);
            $check($claveEs($usuarios['lateral'], $claveNueva) && $despues === $antes && ($despues['secondname'] ?? '') === 'Segundo' && ($despues['second_lastname'] ?? '') === 'Segundoap',
                'g3 DISCRIMINANTE: buena, guarda la nueva y conserva el segundo nombre y el segundo apellido, que no manda', $mensaje . ' · segundo nombre «' . ($despues['secondname'] ?? '') . '», segundo apellido «' . ($despues['second_lastname'] ?? '') . '»');
            $mensaje = $editar('lateral', $cuerpoClave($claveNueva, $claveLateral));
            $check($claveEs($usuarios['lateral'], $claveLateral), 'g4 vuelve a la contraseña de antes', $mensaje);
            $mensaje = $editar('lateral', $cuerpoClave('', ''));
            $check($mensaje === $mensajeSinCambios, 'g5 «Contraseña» sin escribir nada: «No hay cambios que guardar.»', $mensaje);

            echoTerminal(' ');
            echoTerminal('[i] El formulario completo y el contrato publicado de la API (source-docs/api/docs/usuarios.md)');
            //Como user-form.php en modo perfil: manda los cuatro nombres, el estado y la organización.
            $actual = $fila($usuarios['lateral']);
            $mensaje = $editar('lateral', [
                'id' => (string) $usuarios['lateral'], 'is_profile' => 'yes', 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => $global,
                'username' => $actual['username'], 'email' => $actual['email'], 'firstname' => $actual['firstname'], 'secondname' => '',
                'first_lastname' => $actual['first_lastname'], 'second_lastname' => $actual['second_lastname'],
                'current-password' => '', 'password' => '', 'password2' => '',
            ]);
            $despues = $fila($usuarios['lateral']);
            $check(($despues['secondname'] ?? null) === '' && ($despues['second_lastname'] ?? '') === 'Segundoap', 'i1 el formulario completo con el segundo nombre vacío lo borra y deja el segundo apellido', $mensaje);
            //La API (APIController, action edit): omitir secondname o second_lastname los vacía. Es el contrato publicado
            //en la 10.x; cambiarlo es romper a los clientes que ya lo usan.
            $editar('lateral', $cuerpoLateral(['secondname' => 'Otravez', 'second_lastname' => 'Otroap']));
            [$estadoApi, $mensajeApi] = $pedirApi(['id' => (string) $usuarios['lateral'], 'firstname' => 'PorApi']);
            $despues = $fila($usuarios['lateral']);
            $check(($despues['firstname'] ?? '') === 'PorApi' && ($despues['secondname'] ?? null) === '' && ($despues['second_lastname'] ?? null) === '',
                'i2 CONTRATO de la API: sin secondname ni second_lastname, se vacían', "{$estadoApi} {$mensajeApi}");

            echoTerminal(' ');
            echoTerminal('[j] Un nombre que no es texto: el error de parámetro de siempre, sin TypeError ni guardar');
            $editar('lateral', $cuerpoLateral(['firstname' => 'Zz', 'secondname' => 'Segundo', 'first_lastname' => 'Lateral', 'second_lastname' => 'Segundoap']));
            foreach (['firstname', 'secondname', 'first_lastname', 'second_lastname'] as $n => $campo) {
                $esperado = "El parámetro {$campo} ha recibido un tipo no permitido (array)";
                $antes = $fila($usuarios['lateral']);
                [$estado, $mensaje] = $pedir('lateral', $cuerpoLateral([$campo => []]));
                //El código es el de cualquier error de parámetro de edit(): hoy 200 con success false.
                $check($estado < 500 && $mensaje === $esperado && $fila($usuarios['lateral']) === $antes, 'j' . ($n + 1) . "a panel, {$campo} = []: el error de parámetro, sin TypeError, y nada cambia", "{$estado} {$mensaje}");
                [$estado, $mensaje] = $pedirApi(['id' => (string) $usuarios['lateral'], $campo => []]);
                $check($estado < 500 && $mensaje === $esperado && $fila($usuarios['lateral']) === $antes, 'j' . ($n + 1) . "b API, {$campo} = []: el error de parámetro, sin TypeError, y nada cambia", "{$estado} {$mensaje}");
            }
        }

        echoTerminal(' ');
        echoTerminal('[k] El alta (createUserFromRequest) con un nombre que no es texto: el error de parámetro, sin TypeError');
        $alta = function (string $sufijo, array $cambios) use (&$usuarios, $prefijoAlta, $global, $database, $tablaUsuarios): array {
            $clave = bin2hex(random_bytes(12));
            $cuerpo = array_merge([
                'username' => "{$prefijoAlta}-{$sufijo}", 'email' => "{$prefijoAlta}-{$sufijo}@example.com", 'password' => $clave, 'password2' => $clave,
                'firstname' => 'Zz', 'secondname' => '', 'first_lastname' => 'Alta', 'second_lastname' => '',
                'type' => UsersModel::TYPE_USER_GENERAL, 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => $global,
            ], $cambios);
            set_config('current_user', (object) ['id' => $usuarios['admin-general']]);
            set_config('pcsphp_current_user_stored', null);
            $peticion = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz'), new Headers(), [], [], (new StreamFactory())->createStream('')))
                ->withParsedBody($cuerpo);
            try {
                $respuesta = (new UsersController())->createUserFromRequest($peticion, new ResponseRoute());
                $json = json_decode((string) $respuesta->getBody(), true);
                $resultado = [$respuesta->getStatusCode(), is_array($json) ? (string) ($json['message'] ?? '') : ''];
            } catch (\Throwable $e) {
                $resultado = [500, get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200)];
            }
            //Si llegara a crearse, se borra en el finally con los demás.
            $consulta = $database->prepare("SELECT id FROM `{$tablaUsuarios}` WHERE username = ?");
            $consulta->execute(["{$prefijoAlta}-{$sufijo}"]);
            $creado = $consulta->fetchColumn();
            if ($creado !== false) {
                $usuarios["alta-{$sufijo}"] = (int) $creado;
            }
            $resultado[] = $creado !== false;
            return $resultado;
        };
        [$estado, $mensaje, $creado] = $alta('canario', []);
        $check($creado, 'k0 CANARIO: el mismo cuerpo con los nombres en texto da el alta', "{$estado} {$mensaje}");
        foreach (['firstname', 'secondname', 'first_lastname', 'second_lastname'] as $n => $campo) {
            [$estado, $mensaje, $creado] = $alta("k{$n}", [$campo => []]);
            $check($estado < 500 && $mensaje === "El parámetro {$campo} ha recibido un tipo no permitido (array)" && !$creado,
                'k' . ($n + 1) . " alta con {$campo} = []: el error de parámetro, sin TypeError, y no crea", "{$estado} {$mensaje}");
        }

        echoTerminal(' ');
        echoTerminal('[c] Lo que no pide la contraseña, como hoy');
        if ($sinPerfil !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m c1: {$sinPerfil}.");
        } else {
            $editar('general', $cuerpoPerfil('general', ['firstname' => 'SoloNombre']));
            $check(($fila($usuarios['general'])['firstname'] ?? '') === 'SoloNombre', 'c1 CANARIO: cambiar solo el nombre, con el usuario y el correo de siempre en el cuerpo, se guarda sin ella');
        }
        $sinComunicaciones = \Terminal\ConfigConditions::unmet('type:' . UsersModel::TYPE_USER_COMUNICACIONES);
        if ($sinComunicaciones !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m c2: {$sinComunicaciones}.");
        } else {
            $correoAjeno = "{$prefijo}-por-admin@example.com";
            $mensaje = $editar('admin-general', [
                'id' => $usuarios['comunicaciones'], 'username' => "{$prefijo}-comunicaciones", 'email' => $correoAjeno,
                'firstname' => 'Zz', 'first_lastname' => 'Perfil', 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => $global,
            ]);
            $check(($fila($usuarios['comunicaciones'])['email'] ?? '') === $correoAjeno, 'c2 un administrador cambia el correo de otro sin su contraseña', $mensaje);
            $mensaje = $editar('admin-general', [
                'id' => $usuarios['comunicaciones'], 'username' => "{$prefijo}-comunicaciones", 'email' => $correoAjeno,
                'firstname' => 'Zz', 'first_lastname' => 'Perfil', 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => $global,
            ]);
            $check($mensaje === $mensajeEditado, 'c3 un administrador que guarda a otro sin cambios sigue viendo «Usuario editado.» (el «sin cambios» es del perfil)', $mensaje);
        }

        echoTerminal(' ');
        echoTerminal('[d] Ver borradores: solo quien puede editar publicaciones (canBePreviewedBy, misma organización)');
        $borrador = new PublicationMapper();
        $borrador->createdBy = $usuarios['comunicaciones'];
        $check(!PublicationMapper::canBePreviewedBy($borrador, new UserDataPackage($usuarios['general'])), 'd1 DISCRIMINANTE: el usuario general, no');
        $check(!PublicationMapper::canBePreviewedBy($borrador, new UserDataPackage($usuarios['admin-org'])), 'd2 el administrador de organización, no');
        $sinInstitucional = \Terminal\ConfigConditions::unmet('type:' . UsersModel::TYPE_USER_INSTITUCIONAL);
        if ($sinInstitucional !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m d3: {$sinInstitucional}.");
        } else {
            $check(PublicationMapper::canBePreviewedBy($borrador, new UserDataPackage($usuarios['institucional'])), 'd3 CANARIO: el institucional de la misma organización, sí, como hoy');
        }
        if ($sinComunicaciones !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m d4: {$sinComunicaciones}.");
        } else {
            $check(PublicationMapper::canBePreviewedBy($borrador, new UserDataPackage($usuarios['comunicaciones'])), 'd4 CANARIO: comunicaciones, sí, como hoy');
        }
    } catch (\Throwable $e) {
        $check(false, 'e* el recorrido corre entero', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        set_config('current_user', $previoUsuario);
        set_config('pcsphp_current_user_stored', $previoGuardado);
        //Primero todo lo que apunta a ellos (el registro de la API en i2; el perfil del alta en k0, creado por
        //admin-general) y después los usuarios: con un solo bucle, la clave foránea corta el finally a medias.
        foreach ($usuarios as $id) {
            $database->exec('DELETE FROM `' . LogsMapper::TABLE . '` WHERE createdBy = ' . (int) $id);
            foreach (['belongsTo', 'createdBy', 'modifiedBy'] as $columna) {
                $perfiles = UserProfileMapper::model();
                $perfiles->resetAll();
                //RETORNO-IGNORADO: lo comprueban z1 a z3 contando lo que queda.
                $perfiles->delete([$columna => (int) $id])->execute();
            }
        }
        foreach ($usuarios as $id) {
            $database->exec("DELETE FROM `{$tablaUsuarios}` WHERE id = " . (int) $id);
        }
        $quedan = (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedan === 0, 'z1 no queda ningún usuario de la prueba', "quedan {$quedan}");
        $quedanLateral = (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijoLateral}%"))->fetchColumn();
        $check($quedanLateral === 0, 'z2 no queda ningún usuario zz-agente-jrm de la prueba', "quedan {$quedanLateral}");
        $quedanAlta = (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijoAlta}%"))->fetchColumn();
        $check($quedanAlta === 0, 'z3 no queda ningún usuario zz-agente-jrn del alta', "quedan {$quedanAlta}");
    }

    return $balance();

})->setDescription('Mi perfil, también la pestaña «Cuenta» del panel lateral, pide la contraseña actual para cambiar el usuario o el correo (sin ella, un mensaje que la pide; con otra, «errónea»; en los dos casos nada se guarda); el nombre solo, o un administrador editando a otro, no la piden. Y ven borradores solo quienes pueden editar publicaciones: ni el usuario general ni el administrador de organización.')->setEffects([CliActions::EFFECT_DATABASE])->register();
