<?php

//P187: guardar el perfil propio, de una persona o de una organización, deja la posición tal como llega.
//Ausente o vacía conserva la guardada, o su nulo, nunca 0. Por HTTP. Crea usuarios y una organización zz- y los retira.
//@areas src/app/classes/MySpace/
//@areas src/app/classes/Organizations/
//@requires-module Organizations\OrganizationsRoutes
//@lane alone aprobaciones pendientes en el arranque

use MySpace\Controllers\MyProfileController;
use Organizations\Controllers\MyOrganizationProfileController;
use Organizations\Controllers\OrganizationProfileController;
use Organizations\Controllers\OrganizationsController;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsLang;
use PiecesPHP\App\Locations\Mappers\CityMapper;
use PiecesPHP\App\Locations\Mappers\StateMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;

CliActions::make('unit-tests:core/profile-coordinates', function ($args) {

    echoTerminal("\e[33m[TEST:ProfileCoordinates] La posición de un perfil se guarda tal como llega\e[39m");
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
    if (!$check($base !== '', 'c1 hay una base HTTP para pedir', $base)) {
        return $balance();
    }
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $camino = function (string $url) use ($prefijoBase): string {
        $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $cabeceraToken = SessionToken::headerName();
    $pedir = function (string $path, string $jwt, ?array $post) use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($path, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwt}"],
        ] + ($post !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []));
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };

    $database = (new BaseModel())->getDatabase();
    if (!$check($database !== null, 'c2 hay base de datos')) {
        return $balance();
    }
    $cities = CityMapper::PREFIX_TABLE . CityMapper::TABLE;
    $states = StateMapper::PREFIX_TABLE . StateMapper::TABLE;
    $lugar = $database->query("SELECT c.id AS city, s.country AS country FROM `{$cities}` c INNER JOIN `{$states}` s ON s.id = c.state ORDER BY c.id LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
    if (!$check(is_array($lugar), 'c3 hay una ciudad con su país en Ubicaciones')) {
        return $balance();
    }
    $correos = fn(): int => (int) $database->query('SELECT COUNT(*) FROM `pcsphp_mail_log`')->fetchColumn();
    $correosAntes = $correos();

    $prefijo = 'zz-prueba-coordenadas-' . bin2hex(random_bytes(3));
    $usuarios = [];
    $organizaciones = [];
    $crearUsuario = function (string $sufijo, int $tipo, int $organizacion) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.invalid";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Coordenadas';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = $organizacion;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuarios[$sufijo] = (int) $u->id;
        return (int) $u->id;
    };
    //Lejos de cualquier desplazamiento de ±0,06°: el sexto decimal basta para verlo.
    [$latitud, $longitud] = [10.987654, -74.812345];

    //Los envíos de coordenadas, sobre lo que $lee() da antes y después. $guarda(array): respuesta; $lee(): [lat, lng] o nulos.
    $casosDeCoordenadas = function (string $letra, callable $guarda, callable $lee, string $soloUna) use ($check, $latitud, $longitud): void {
        $guardo = fn(array $r): bool => ($r['success'] ?? null) === true;
        $sin = ['ausentes' => [], 'vacías' => ['latitude' => '', 'longitude' => ''], 'una vacía y otra ausente' => ['latitude' => '']];
        foreach ($sin as $como => $envio) {
            $r = $guarda($envio);
            $check($guardo($r) && $lee() === [null, null], "{$letra} sin valor previo, {$como}: guarda lo demás y quedan nulas", json_encode([$r, $lee()]) ?: '');
        }
        $soloUnaCasos = ['solo la latitud' => ['latitude' => '4.6', 'longitude' => ''], 'solo la longitud' => ['longitude' => '-74.1']];
        foreach ($soloUnaCasos as $como => $envio) {
            $r = $guarda($envio);
            $check(($r['success'] ?? null) === false && ($r['message'] ?? '') === $soloUna && $lee() === [null, null], "{$letra} {$como}: error claro y no escribe", json_encode([$r, $lee()]) ?: '');
        }
        $r = $guarda(['latitude' => (string) $latitud, 'longitude' => (string) $longitud]);
        $check($guardo($r) && $lee() === [$latitud, $longitud], "{$letra} CANARIO: con las dos se guardan", json_encode([$r, $lee()]) ?: '');
        foreach ($sin as $como => $envio) {
            $r = $guarda($envio);
            $check($guardo($r) && $lee() === [$latitud, $longitud], "{$letra} con valor previo, {$como}: se conserva", json_encode([$r, $lee()]) ?: '');
        }
        foreach ($soloUnaCasos + ['una que no es número' => ['latitude' => 'zz', 'longitude' => '-74.1'], 'las dos no son número' => ['latitude' => 'zz', 'longitude' => 'zz']] as $como => $envio) {
            $r = $guarda($envio);
            $check(($r['success'] ?? null) === false && $lee() === [$latitud, $longitud], "{$letra} con valor previo, {$como}: error y se conserva", json_encode([$r, $lee()]) ?: '');
        }
        $r = $guarda(['latitude' => '0', 'longitude' => '0']);
        $check($guardo($r) && $lee() === [0.0, 0.0], "{$letra} un 0 enviado es un 0 válido", json_encode([$r, $lee()]) ?: '');
    };

    try {
        //──── [p] La persona ─────────────────────────────────────────────────────────────────
        echoTerminal('[p] El perfil propio de una persona');
        $sinPerfil = \Terminal\ConfigConditions::unmet('general-profile');
        if ($sinPerfil !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m p1 y p2: {$sinPerfil}.");
            //Sin perfil en su tipo, guardar es un rechazo claro, no un error interno con su referencia.
            $sinPerfilID = $crearUsuario('sin-perfil', UsersModel::TYPE_USER_GENERAL, OrganizationMapper::INITIAL_ID_GLOBAL);
            $guardado = $pedir($camino(MyProfileController::routeName('actions-save-profile', [], true)), UserSessions::issueToken($sinPerfilID), [
                'jobPosition' => "{$prefijo}-cargo",
                'nationality' => 'Colombiana',
                'country' => (string) $lugar['country'],
                'city' => (string) $lugar['city'],
                'latitude' => (string) $latitud,
                'longitude' => (string) $longitud,
            ]);
            $respuesta = json_decode($guardado['body'], true);
            $esperado = __(\MySpace\MySpaceLang::LANG_GROUP, 'Su tipo de usuario no tiene perfil que guardar.');
            $check($guardado['status'] === 200 && is_array($respuesta) && ($respuesta['success'] ?? null) === false && ($respuesta['message'] ?? '') === $esperado && !str_contains($guardado['body'], 'ERR-'), 'p3 con el tipo sin perfil, guardar da un rechazo claro y sin referencia de error', "HTTP {$guardado['status']} · " . mb_substr($guardado['body'], 0, 200));
        } else {
            $persona = $crearUsuario('persona', UsersModel::TYPE_USER_GENERAL, OrganizationMapper::INITIAL_ID_GLOBAL);
            $guardado = $pedir($camino(MyProfileController::routeName('actions-save-profile', [], true)), UserSessions::issueToken($persona), [
                'jobPosition' => "{$prefijo}-cargo",
                'nationality' => 'Colombiana',
                'country' => (string) $lugar['country'],
                'city' => (string) $lugar['city'],
                'latitude' => (string) $latitud,
                'longitude' => (string) $longitud,
            ]);
            $respuesta = json_decode($guardado['body'], true);
            $check($guardado['status'] === 200 && is_array($respuesta) && ($respuesta['success'] ?? false) === true, 'p1 CANARIO: el formulario guarda', "HTTP {$guardado['status']} · " . mb_substr($guardado['body'], 0, 200));
            $perfil = UserProfileMapper::getProfile($persona);
            $leidas = $perfil !== null ? [(float) $perfil->latitude, (float) $perfil->longitude] : null;
            $check($leidas === [$latitud, $longitud], 'p2 la latitud y la longitud se leen de la base idénticas', (string) json_encode($leidas));

            $otra = $crearUsuario('sin-coordenadas', UsersModel::TYPE_USER_GENERAL, OrganizationMapper::INITIAL_ID_GLOBAL);
            $token = UserSessions::issueToken($otra);
            $casosDeCoordenadas('p4', fn(array $envio): array => (array) json_decode($pedir($camino(MyProfileController::routeName('actions-save-profile', [], true)), $token, [
                'jobPosition' => "{$prefijo}-cargo",
                'nationality' => 'Colombiana',
                'country' => (string) $lugar['country'],
                'city' => (string) $lugar['city'],
            ] + $envio)['body'], true), function () use ($otra): array {
                $perfil = UserProfileMapper::getProfile($otra);
                $como = fn($valor): ?float => is_numeric($valor) ? (float) $valor : null;
                return [$como($perfil?->latitude), $como($perfil?->longitude)];
            }, __(\MySpace\MySpaceLang::LANG_GROUP, 'La latitud y la longitud van juntas: falta una de las dos.'));
        }

        //──── [o] La organización ────────────────────────────────────────────────────────────
        echoTerminal('[o] El perfil propio de una organización, por su encargado');
        $o = new OrganizationMapper();
        $o->name = "{$prefijo}-org";
        $o->nit = "{$prefijo}-nit";
        $o->folder = "{$prefijo}-org";
        $o->status = OrganizationMapper::ACTIVE;
        $o->activitySector = 'Sector de prueba';
        $o->informativeEmail = "{$prefijo}-org@example.invalid";
        //Un archivo versionado como logo: nadie lo sustituye, y la limpieza borra la fila sin pasar por el controlador.
        $o->logo = 'statics/images/default-avatar-org.jpg';
        $o->country = (int) $lugar['country'];
        $o->city = (int) $lugar['city'];
        $o->latitude = 4.6;
        $o->longitude = -74.1;
        $o->save();
        $organizaciones[] = (int) $o->id;
        $encargado = $crearUsuario('encargado', UsersModel::TYPE_USER_ADMIN_ORG, (int) $o->id);
        $conEncargado = new OrganizationMapper((int) $o->id);
        $conEncargado->administrator = $encargado;
        $conEncargado->update();
        $guardado = $pedir($camino(MyOrganizationProfileController::routeName('actions-save-profile', [], true)), UserSessions::issueToken($encargado), [
            'name' => "{$prefijo}-org",
            'latitude' => (string) $latitud,
            'longitude' => (string) $longitud,
        ]);
        $respuesta = json_decode($guardado['body'], true);
        $check($guardado['status'] === 200 && is_array($respuesta) && ($respuesta['success'] ?? false) === true, 'o1 CANARIO: el formulario guarda', "HTTP {$guardado['status']} · " . mb_substr($guardado['body'], 0, 200));
        $leida = new OrganizationMapper((int) $o->id);
        $leidas = [(float) $leida->latitude, (float) $leida->longitude];
        $check($leidas === [$latitud, $longitud], 'o2 la latitud y la longitud se leen de la base idénticas', (string) json_encode($leidas));

        //Sin coordenadas en `meta`. Se lee la fila, no el mapper: lo que cuenta es lo guardado.
        $sinCoordenadas = function () use ($database, $o): void {
            $database->prepare('UPDATE `' . OrganizationMapper::TABLE . "` SET meta = JSON_REMOVE(meta, '$.latitude', '$.longitude') WHERE id = ?")->execute([(int) $o->id]);
        };
        $lee = function () use ($database, $o): array {
            $fila = $database->prepare('SELECT meta FROM `' . OrganizationMapper::TABLE . '` WHERE id = ?');
            $fila->execute([(int) $o->id]);
            $meta = (array) json_decode((string) $fila->fetchColumn(), true);
            $como = fn(string $clave): ?float => isset($meta[$clave]) ? (float) $meta[$clave] : null;
            return [$como('latitude'), $como('longitude')];
        };
        $soloUna = __(OrganizationsLang::LANG_GROUP, 'La latitud y la longitud van juntas: falta una de las dos.');
        $token = UserSessions::issueToken($encargado);
        $sinCoordenadas();
        $casosDeCoordenadas('o4', fn(array $envio): array => (array) json_decode($pedir($camino(MyOrganizationProfileController::routeName('actions-save-profile', [], true)), $token, ['name' => "{$prefijo}-org"] + $envio)['body'], true), $lee, $soloUna);

        //Los dos formularios devuelven lo que pintan: un 0 pintado se guardaría como posición.
        $root = UserSessions::issueToken($crearUsuario('root', UsersModel::TYPE_USER_ROOT, OrganizationMapper::INITIAL_ID_GLOBAL));
        $sinCoordenadas();
        $pintadas = function (string $url) use ($pedir, $camino, $root): array {
            $html = $pedir($camino($url), $root, null)['body'];
            return array_map(fn(string $campo): ?string => preg_match("/<input[^>]*name=['\"]{$campo}['\"][^>]*value=\"([^\"]*)\"/", $html, $m) === 1 ? $m[1] : null, ['latitude', 'longitude']);
        };
        $formularios = [
            'o5 «Perfil de organización»' => MyOrganizationProfileController::routeName('my-organization-profile', ['organizationID' => (int) $o->id], true),
            'o6 «Editar organización»' => OrganizationsController::routeName('forms-edit', ['id' => (int) $o->id, 'lang' => (string) get_config('default_lang')], true),
        ];
        foreach ($formularios as $cual => $url) {
            $check($pintadas($url) === ['', ''], "{$cual} sin coordenadas las pinta vacías, no 0", (string) json_encode($pintadas($url)));
        }
        $editar = ['id' => (string) $o->id, 'lang' => (string) get_config('default_lang'), 'name' => "{$prefijo}-org", 'nit' => "{$prefijo}-nit", 'status' => (string) OrganizationMapper::ACTIVE];
        $casosDeCoordenadas('o7', fn(array $envio): array => (array) json_decode($pedir($camino(OrganizationsController::routeName('actions-edit', [], true)), $root, $editar + $envio)['body'], true), $lee, $soloUna);

        echoTerminal('[u] Guardar la organización por otro camino no le inventa una posición');
        $sinCoordenadas();
        $directa = new OrganizationMapper((int) $o->id);
        $check([$directa->latitude, $directa->longitude] === [null, null], 'u1 leída de la base, el mapper las da nulas', (string) json_encode([$directa->latitude, $directa->longitude]));
        $check($directa->update() && $lee() === [null, null], 'u2 un update() directo no escribe 0', (string) json_encode($lee()));
        $sinCoordenadas();
        $deFila = OrganizationMapper::getBy((int) $o->id, 'id', true);
        $check($deFila !== null && [$deFila->latitude, $deFila->longitude] === [null, null], 'u3 desde su fila (objectToMapper), también nulas', (string) json_encode([$deFila?->latitude, $deFila?->longitude]));
        $check($deFila !== null && $deFila->update() && $lee() === [null, null], 'u4 y su update() no escribe 0', (string) json_encode($lee()));
        $sinCoordenadas();
        $cambio = (array) json_decode($pedir($camino(MyOrganizationProfileController::routeName('actions-change-administrator', ['organizationID' => (int) $o->id], true)), $root, ['newUserAdminID' => (string) $crearUsuario('encargado-dos', UsersModel::TYPE_USER_ADMIN_ORG, (int) $o->id)])['body'], true);
        $check(($cambio['success'] ?? null) === true && $lee() === [null, null], 'u5 cambiar el encargado no escribe 0', (string) json_encode([$cambio, $lee()]));

        echoTerminal('[f] La ficha de la organización');
        $ficha = function () use ($pedir, $camino, $root, $o, $prefijo): array {
            $r = $pedir($camino(OrganizationProfileController::routeName('profile', ['organizationID' => (int) $o->id], true)), $root, null);
            return [
                'http' => $r['status'],
                'entera' => str_contains($r['body'], 'contact-data') && str_contains($r['body'], "{$prefijo}-org@example.invalid"),
                'mapas' => substr_count($r['body'], 'id="map"') + substr_count($r['body'], 'id="map-mobile"'),
                'bloques' => substr_count($r['body'], 'location-data'),
                'posicion' => preg_match_all('/(?:longitude|latitude)-mapbox-handler value="([^"]*)"/', $r['body'], $m) > 0 ? $m[1] : [],
            ];
        };
        $sinMapa = ['http' => 200, 'entera' => true, 'mapas' => 0, 'bloques' => 0, 'posicion' => []];
        $sinCoordenadas();
        $vista = $ficha();
        $check($vista === $sinMapa, 'f1 sin coordenadas se pinta entera y sin el bloque del mapa', (string) json_encode($vista));
        $ponCoordenadas = function (float $lat, float $lng) use ($database, $o): void {
            $database->prepare('UPDATE `' . OrganizationMapper::TABLE . "` SET meta = JSON_SET(meta, '$.latitude', ?, '$.longitude', ?) WHERE id = ?")->execute([$lat, $lng, (int) $o->id]);
        };
        $ponCoordenadas($latitud, $longitud);
        $vista = $ficha();
        $check($vista['entera'] && $vista['mapas'] === 2 && $vista['bloques'] === 2 && array_map('floatval', $vista['posicion']) === [$longitud, $latitud], 'f2 con coordenadas, los dos mapas en su posición', (string) json_encode($vista));
        $ponCoordenadas(0.0, 0.0);
        $vista = $ficha();
        $check($vista['entera'] && $vista['mapas'] === 2 && array_map('floatval', $vista['posicion']) === [0.0, 0.0], 'f3 con un 0, 0 guardado, los dos mapas', (string) json_encode($vista));
        $database->prepare('UPDATE `' . OrganizationMapper::TABLE . '` SET city = NULL WHERE id = ?')->execute([(int) $o->id]);
        $vista = $ficha();
        $check($vista['http'] === 200 && !$vista['entera'] && $vista['mapas'] === 0, 'f4 sin otro campo (la ciudad) sigue incompleta', (string) json_encode($vista));
        $check($correos() === $correosAntes, 'o3 guardar no escribió ningún correo', ($correos() - $correosAntes) . ' nuevos');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            //Quien guarda queda en `modifiedBy` de la organización, con clave foránea al usuario: se suelta antes.
            foreach ($organizaciones as $id) {
                $database->prepare('UPDATE `' . OrganizationMapper::TABLE . '` SET modifiedBy = NULL WHERE id = ?')->execute([$id]);
            }
            $referencias = $database->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = '" . UsersModel::TABLE . "' AND REFERENCED_COLUMN_NAME = 'id'")->fetchAll(\PDO::FETCH_NUM);
            foreach ($usuarios as $id) {
                foreach ($referencias as [$tabla, $columna]) {
                    if ($tabla !== OrganizationMapper::TABLE) {
                        $database->prepare("DELETE FROM `{$tabla}` WHERE `{$columna}` = ?")->execute([$id]);
                    }
                }
                $database->prepare("DELETE FROM `system_approvals_elements` WHERE referenceTable = ? AND referenceValue = ?")->execute([UsersModel::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$id]);
            }
            foreach ($organizaciones as $id) {
                $database->prepare("DELETE FROM `system_approvals_elements` WHERE referenceTable = ? AND referenceValue = ?")->execute([OrganizationMapper::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . OrganizationMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $quedan = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedan === 0, 'z1 no queda ningún usuario de la prueba', "quedan {$quedan}");
        $quedanOrg = (int) $database->query('SELECT COUNT(*) FROM `' . OrganizationMapper::TABLE . '` WHERE nit LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedanOrg === 0, 'z2 no queda ninguna organización de la prueba', "quedan {$quedanOrg}");
        $huerfanas = $database->prepare('SELECT COUNT(*) FROM `system_approvals_elements` WHERE (referenceTable = ? AND referenceValue IN (' . implode(',', array_fill(0, max(1, count($usuarios)), '?')) . ')) OR (referenceTable = ? AND referenceValue IN (' . implode(',', array_fill(0, max(1, count($organizaciones)), '?')) . '))');
        $huerfanas->execute(array_merge([UsersModel::TABLE], array_map('strval', array_values($usuarios) ?: [0]), [OrganizationMapper::TABLE], array_map('strval', $organizaciones ?: [0])));
        $check((int) $huerfanas->fetchColumn() === 0, 'z3 no queda ninguna aprobación de lo creado');
    }

    return $balance();

})->setDescription('P187: guardar el perfil propio de una persona (MyProfileController) y el de una organización por su encargado (MyOrganizationProfileController) deja la latitud y la longitud tal como llegan, sin desplazamiento al azar, y sin correo; ausentes o vacías conservan lo que hubiera o su nulo, nunca 0, y solo una de las dos es un error. Por HTTP; crea zz- y lo retira, con sus aprobaciones.')->setEffects([CliActions::EFFECT_DATABASE])->register();
