<?php

//La columna «Autor» del listado de publicaciones del panel enseña el nombre visible del autor, nunca su usuario de acceso.
//En proceso, contra PublicationsController::dataTables. Siembra dos usuarios y una publicación, todos zz-, y los retira.
//@areas src/app/classes/Publications/
//@requires-module Publications\PublicationsRoutes
//@lane alone aprobaciones pendientes en el arranque

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use Publications\Controllers\PublicationsController;
use Publications\Controllers\PublicationsPublicController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/publications-list-author-name', function ($args) {

    echoTerminal("\e[33m[TEST:PublicationsListAuthorName] El listado de publicaciones enseña el nombre del autor, no su usuario de acceso\e[39m");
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
    if (!$check($database !== null, 'p1 hay conexión a la base')) {
        return $balance();
    }

    $marca = bin2hex(random_bytes(3));
    $prefijo = "zz-prueba-pub-autor-{$marca}";
    //Inconfundible: si aparece en la respuesta, salió de la columna username y de ningún otro sitio.
    $usuarioDeAcceso = "{$prefijo}-acceso-secreto";
    $nombre = "Zznombre{$marca}";
    $apellido = "Zzapellido{$marca}";
    $tablaPublicaciones = PublicationMapper::TABLE;
    $tablaUsuarios = UsersModel::TABLE;
    $usuarioPrevio = get_config('current_user');
    $claveGuardado = 'pcsphp_current_user_stored';
    $guardadoPrevio = get_config($claveGuardado);
    $usuarios = [];
    $publicacion = 0;

    try {
        $crearUsuario = function (string $username, int $tipo, string $firstname, string $lastname) use ($prefijo, &$usuarios): int {
            $u = new UsersModel();
            $u->username = $username;
            $u->email = "{$prefijo}-" . count($usuarios) . '@example.com';
            //Nadie entra con contraseña: la sesión la pone la prueba.
            $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
            $u->firstname = $firstname;
            $u->secondname = '';
            $u->firstLastname = $lastname;
            $u->secondLastname = '';
            $u->type = $tipo;
            $u->status = UsersModel::STATUS_USER_ACTIVE;
            $u->failedAttempts = 0;
            //La global: el de Comunicaciones ve las de su organización, y el autor tiene que estar en la misma.
            if (class_exists(OrganizationMapper::class)) {
                $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
            }
            $u->createdAt = new \DateTime();
            $u->modifiedAt = $u->createdAt;
            $u->save();
            $usuarios[$username] = (int) $u->id;
            return (int) $u->id;
        };
        $autor = $crearUsuario($usuarioDeAcceso, UsersModel::TYPE_USER_COMUNICACIONES, $nombre, $apellido);
        $quienMira = $crearUsuario("{$prefijo}-mira", UsersModel::TYPE_USER_COMUNICACIONES, 'Zz', 'Mira');

        $categoria = $database->query('SELECT id FROM `' . PublicationCategoryMapper::TABLE . '` ORDER BY id LIMIT 1')->fetchColumn();
        if (!$check($categoria !== false, 'p2 hay una categoría de publicaciones en la que sembrar')) {
            return $balance();
        }
        $ahora = date('Y-m-d H:i:s');
        $database->prepare("INSERT INTO `{$tablaPublicaciones}` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, createdAt, createdBy, status, featured, meta)"
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?)')
            ->execute(["{$prefijo}-publicacion", 'zz-', 'zz-', $autor, (int) $categoria, '', '', '', "{$prefijo}-publicacion", $ahora, $ahora, $autor, PublicationMapper::ACTIVE, json_encode(['baseLang' => 'es', 'langData' => new \stdClass])]);
        $publicacion = (int) $database->lastInsertId();

        $listado = function (int $usuario, string $busqueda): array {
            set_config('current_user', (object) ['id' => $usuario]);
            set_config('pcsphp_current_user_stored', null);
            $peticion = (new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/zz-prueba-pub-autor'), new Headers(), [], [], (new StreamFactory())->createStream('')))
            //Las siete columnas, buscables, como las manda DataTables: sin ellas el helper no busca en ninguna y todo casa.
                ->withQueryParams(['draw' => '1', 'start' => '0', 'length' => '100', 'search' => ['value' => $busqueda, 'regex' => 'false'], 'columns' => array_map(fn (int $i): array => ['data' => (string) $i, 'searchable' => 'true', 'orderable' => 'true'], range(0, 6)), 'order' => []]);
            $cuerpo = (string) (new PublicationsController())->dataTables($peticion, new ResponseRoute())->getBody();
            $json = json_decode($cuerpo, true);
            return ['body' => $cuerpo, 'data' => is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : null];
        };
        $filaSembrada = function (?array $data) use ($prefijo): ?array {
            foreach ($data ?? [] as $fila) {
                if (is_array($fila) && str_contains((string) ($fila[0] ?? ''), "{$prefijo}-publicacion")) {
                    return $fila;
                }
            }
            return null;
        };

        echoTerminal('[a] Quien no es root ve el listado');
        $respuesta = $listado($quienMira, "{$prefijo}-publicacion");
        $fila = $filaSembrada($respuesta['data']);
        if (!$check($fila !== null, 'a1 CANARIO: el de Comunicaciones de la misma organización ve la publicación sembrada', mb_substr($respuesta['body'], 0, 200))) {
            return $balance();
        }
        //La columna «Autor» es la cuarta (título, estado, fecha, autor), por posición como la vista.
        $check(str_contains((string) ($fila[3] ?? ''), "{$nombre} {$apellido}"), 'a2 la columna del autor trae su nombre y apellidos', var_export($fila[3] ?? null, true));
        $check(!str_contains($respuesta['body'], $usuarioDeAcceso), 'a3 la respuesta entera no contiene el usuario de acceso del autor', var_export($fila[3] ?? null, true));

        echoTerminal('');
        echoTerminal('[b] La búsqueda de la tabla');
        $check($filaSembrada($listado($quienMira, 'zz-no-casa-con-nada-' . $marca)['data']) === null, 'b0 CANARIO: la búsqueda filtra (un texto que no casa no la trae)');
        $porNombre = $filaSembrada($listado($quienMira, $nombre)['data']);
        $check($porNombre !== null, 'b1 buscar por el nombre del autor la encuentra');
        $porUsuario = $filaSembrada($listado($quienMira, 'acceso-secreto')['data']);
        $check($porUsuario === null, 'b2 buscar por su usuario de acceso no la encuentra: no sirve para adivinarlo');

        echoTerminal('');
        echoTerminal('[c] El JSON de publicaciones, el público sin sesión y el del panel');
        //Aprobada: sin su fila de aprobación el listado público no la da.
        if (class_exists(SystemApprovalsMapper::class)) {
            $database->prepare('INSERT INTO `' . SystemApprovalsMapper::TABLE . '` (referenceAlias, referenceValue, referenceTable, referenceDate, createdAt, createdBy, status) VALUES (?, ?, ?, ?, NOW(), ?, ?)')
                ->execute([$prefijo, (string) $publicacion, $tablaPublicaciones, $ahora, $autor, SystemApprovalsMapper::STATUS_APPROVED]);
        }
        $json = function (?int $usuario, bool $publico) use ($prefijo): array {
            set_config('current_user', $usuario === null ? null : (object) ['id' => $usuario]);
            set_config('pcsphp_current_user_stored', null);
            $peticion = (new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/zz-prueba-pub-autor-json'), new Headers(), [], [], (new StreamFactory())->createStream('')))
                ->withQueryParams(['page' => '1', 'per_page' => '10', 'title' => "{$prefijo}-publicacion"]);
            $respuesta = $publico ? (new PublicationsPublicController())->all($peticion, new ResponseRoute()) : (new PublicationsController())->all($peticion, new ResponseRoute());
            $cuerpo = (string) $respuesta->getBody();
            $datos = json_decode($cuerpo, true);
            $elemento = is_array($datos) && is_array($datos['elements'][0] ?? null) ? $datos['elements'][0] : null;
            return ['body' => $cuerpo, 'elemento' => $elemento];
        };
        foreach (['c1 publications-ajax-all, sin sesión' => [null, true], 'c2 publications-admin-ajax-all, con sesión' => [$quienMira, false]] as $caso => [$usuario, $publico]) {
            $r = $json($usuario, $publico);
            if (!$check($r['elemento'] !== null, "{$caso}: CANARIO, trae la publicación sembrada", mb_substr($r['body'], 0, 200))) {
                continue;
            }
            $check(!str_contains($r['body'], $usuarioDeAcceso), "{$caso}: el usuario de acceso del autor no aparece en ninguna parte de la respuesta");
            $check(($r['elemento']['authorUser'] ?? null) === "{$nombre} {$apellido}" && ($r['elemento']['authorName'] ?? null) === "{$nombre} {$apellido}", "{$caso}: authorUser y authorName traen el nombre visible", json_encode(['authorUser' => $r['elemento']['authorUser'] ?? null, 'authorName' => $r['elemento']['authorName'] ?? null]) ?: '');
        }
    } finally {
        set_config('current_user', $usuarioPrevio);
        set_config($claveGuardado, $guardadoPrevio);
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            //Por si un módulo de aprobaciones encendido abrió alguna sobre lo sembrado.
            if (class_exists(SystemApprovalsMapper::class)) {
                $aprobaciones = SystemApprovalsMapper::model();
                foreach ([[$tablaPublicaciones, $publicacion > 0 ? [$publicacion] : []], [$tablaUsuarios, $usuarios]] as [$tablaReferencia, $ids]) {
                    foreach ($ids as $id) {
                        $aprobaciones->resetAll();
                        //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                        $aprobaciones->delete(new WhereSegment([
                            new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, $tablaReferencia),
                            new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
                        ]))->execute();
                    }
                }
            }
            if ($publicacion > 0) {
                $database->exec("DELETE FROM `{$tablaPublicaciones}` WHERE id = {$publicacion}");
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
         + (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijo}%"))->fetchColumn();
        if (class_exists(SystemApprovalsMapper::class) && ($publicacion > 0 || count($usuarios) > 0)) {
            $referencias = array_merge(
                $publicacion > 0 ? [$database->quote($tablaPublicaciones) . ' = referenceTable AND referenceValue = ' . $database->quote((string) $publicacion)] : [],
                array_map(fn (int $id): string => $database->quote($tablaUsuarios) . ' = referenceTable AND referenceValue = ' . $database->quote((string) $id), array_values($usuarios))
            );
            $quedan += (int) $database->query('SELECT COUNT(*) FROM `' . SystemApprovalsMapper::TABLE . '` WHERE (' . implode(') OR (', $referencias) . ')')->fetchColumn();
        }
        $check($quedan === 0, 'z1 no queda ninguna publicación, usuario ni aprobación de la prueba', "quedan {$quedan}");
    }

    return $balance();

})->setDescription('La columna «Autor» del listado de publicaciones del panel enseña el nombre visible del autor y no su usuario de acceso, también en la búsqueda. En proceso.')->setEffects([CliActions::EFFECT_DATABASE])->register();
