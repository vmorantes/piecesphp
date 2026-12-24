<?php

//Las dos capas del gestor (FILE_MANAGER_MODULE y FILE_MANAGER_RICH_EDITOR_MODULE): el código sin comentarios y las rutas con las constantes de ESTA instalación.
//Otra combinación: copia constants.php, cambia las dos constantes, corre y restaura en la misma llamada.
//@areas src/app/classes/PiecesPHP/FileManager/
//@requires-config type:2

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\FileManager\Controllers\FileManagerController;
use PiecesPHP\FileManager\FileManagerRoutes;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;

CliActions::make('unit-tests:core/file-manager-layers', function ($args) {

    echoTerminal("\e[33m[TEST:FileManagerLayers] El gestor de archivos en dos capas: la pantalla y la del editor se encienden por separado\e[39m");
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

    /** Código de un archivo sin comentarios y con los espacios colapsados: una mención en un comentario no es una guarda. */
    $code = function (string $relative): string {
        $clean = '';
        foreach (token_get_all((string) file_get_contents(basepath($relative))) as $token) {
            if (is_array($token)) {
                if ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                    $clean .= $token[1];
                }
            } else {
                $clean .= $token;
            }
        }
        return (string) preg_replace('/\s+/', ' ', $clean);
    };

    //─── a · El código: cada capa con su constante, cada ruta con su interruptor ──────────────────────
    echoTerminal('[a] El código: cada capa lee su constante y cada ruta se registra bajo la suya');
    $rutas = $code('app/classes/PiecesPHP/FileManager/FileManagerRoutes.php');
    $controlador = $code('app/classes/PiecesPHP/FileManager/Controllers/FileManagerController.php');
    $check(str_contains($rutas, 'const FILE_MANAGER_ENABLE = FILE_MANAGER_MODULE;'), 'a1 la pantalla lee FILE_MANAGER_MODULE');
    $check(str_contains($rutas, 'const RICH_EDITOR_ENABLE = FILE_MANAGER_RICH_EDITOR_MODULE;'), 'a2 la capa del editor lee FILE_MANAGER_RICH_EDITOR_MODULE');
    $check(preg_match('/if \(self::FILE_MANAGER_ENABLE\) \{ \$group = self::shared\(\$group\);/', $rutas) === 1
        && preg_match('/if \(self::RICH_EDITOR_ENABLE\) \{ \$group = self::shared\(\$group\);/', $rutas) === 1, 'a3 cada capa, al encenderse, pide lo compartido');
    $check(preg_match('/function shared\(RouteGroup \$group\) \{ if \(!self::\$sharedRegistered\) \{ \$group = FileManagerController::routes\(\$group\); self::staticResolver\(\$group\); FileManagerLang::injectLang\(\); self::\$sharedRegistered = true; \}/', $rutas) === 1,
        'a4 lo compartido (rutas, estáticos y traducciones) se registra una sola vez');
    $check(preg_match('/staticRouteModulesResolver\'\)\(self::class, \$segment, __DIR__ \. \'\/Statics\', self::\$sharedRegistered\)/', $rutas) === 1, 'a5 el resolvedor de estáticos existe si alguna capa lo registró');
    $cuerpoRutas = '';
    if ($check(preg_match('/public static function routes\(RouteGroup \$group\) \{(.*?)\$group->register\(\$routes\);/', $controlador, $m) === 1, 'a6 se localiza FileManagerController::routes()')) {
        $cuerpoRutas = $m[1] ?? '';
    }
    $capaDeRuta = ['filemanager' => 'FILE_MANAGER_ENABLE', 'filemanager-rich-editor' => 'RICH_EDITOR_ENABLE', 'filemanager-configuration' => 'FILE_MANAGER_ENABLE', 'filemanager-configuration-rich-editor' => 'RICH_EDITOR_ENABLE'];
    $resto = $cuerpoRutas;
    foreach ($capaDeRuta as $sufijo => $constante) {
        $patron = '/if \(FileManagerRoutes::' . $constante . '\) \{ \$routes\[\] = new Route\( "[^"]*", \$classname \. \'[^\']*\', self::\$baseRouteName \. \'-' . preg_quote($sufijo, '/') . '\', [^;]*?\); \}/';
        $check(preg_match($patron, $cuerpoRutas) === 1, "a7 la ruta -{$sufijo} se registra solo con {$constante}");
        $resto = (string) preg_replace($patron, '', $resto);
    }
    $check($cuerpoRutas !== '' && !str_contains($resto, 'new Route('), 'a8 DISCRIMINANTE: no queda ninguna ruta registrada fuera de un interruptor', (string) mb_substr($resto, 0, 200));
    echoTerminal(' ');

    //─── b · En marcha: las rutas que hay son las que piden las constantes de esta instalación ───────
    echoTerminal('[b] Las rutas registradas siguen a las constantes de esta instalación');
    $pantalla = FileManagerRoutes::FILE_MANAGER_ENABLE;
    $editor = FileManagerRoutes::RICH_EDITOR_ENABLE;
    $check($pantalla === FILE_MANAGER_MODULE && $editor === FILE_MANAGER_RICH_EDITOR_MODULE, 'b1 las dos banderas de la clase son las dos constantes', json_encode([$pantalla, $editor]) ?: '');
    $existe = [];
    foreach (array_keys($capaDeRuta) as $sufijo) {
        $existe[$sufijo] = FileManagerController::routeName($sufijo, [], true) !== '';
    }
    foreach ($capaDeRuta as $sufijo => $constante) {
        $esperada = $constante === 'FILE_MANAGER_ENABLE' ? $pantalla : $editor;
        $check($existe[$sufijo] === $esperada, "b2 la ruta -{$sufijo} " . ($esperada ? 'existe' : 'NO existe') . " ({$constante})");
    }
    echoTerminal(' ');

    //─── c · Por HTTP, la capa del editor sola o con la pantalla ──────────────────────────────────────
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
    $pedir = function (string $path, ?string $jwt, string $query = '') use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        $cabeceras = ['X-Requested-With: XMLHttpRequest'];
        if ($jwt !== null) {
            $cabeceras[] = "{$cabeceraToken}: {$jwt}";
        }
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($path, '/') . $query,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $cabeceras,
            CURLOPT_COOKIEFILE => '',
            CURLOPT_HTTPGET => true,
        ]);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };

    $prefijo = 'zz-agente-capas-' . bin2hex(random_bytes(3));
    $usuarios = [];
    try {
        $crear = function (string $nombre, int $tipo) use ($prefijo, &$usuarios): string {
            $usuario = new UsersModel();
            $usuario->username = "{$prefijo}-{$nombre}";
            $usuario->email = "{$prefijo}-{$nombre}@example.com";
            $usuario->password = password_hash(bin2hex(random_bytes(12)), \PASSWORD_DEFAULT);
            $usuario->firstname = 'Zz';
            $usuario->secondname = '';
            $usuario->firstLastname = 'Capas';
            $usuario->secondLastname = '';
            $usuario->type = $tipo;
            $usuario->status = UsersModel::STATUS_USER_ACTIVE;
            $usuario->failedAttempts = 0;
            $usuario->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
            $usuario->createdAt = new \DateTime();
            $usuario->modifiedAt = $usuario->createdAt;
            $usuario->save();
            $usuarios[] = (int) $usuario->id;
            return UserSessions::issueToken((int) $usuario->id);
        };
        $jwtGeneral = $crear('general', UsersModel::TYPE_USER_GENERAL);
        $jwtRoot = $crear('root', UsersModel::TYPE_USER_ROOT);

        echoTerminal('[c] La capa del editor, por HTTP');
        if ($editor) {
            $explorador = FileManagerController::routeName('filemanager-rich-editor', [], true);
            $conector = FileManagerController::routeName('filemanager-configuration-rich-editor', [], true);
            $r = $pedir($camino($explorador), $jwtGeneral);
            $check($r['status'] === 200 && str_contains($r['body'], 'elfinder'), 'c1 CANARIO: el explorador del editor abre para un usuario general', "HTTP {$r['status']}");
            //Los estáticos del módulo que el explorador referencia con URL del propio sitio deben existir (sin la pantalla, el resolvedor lo da la otra capa).
            //RETORNO-IGNORADO: sin coincidencias $m[2] queda vacío y c2 cae.
            preg_match_all('/(?:src|href)=(["\'])([^"\']*)\1/i', $r['body'], $m);
            //Los del módulo, no los del plugin elfinder: caen si el resolvedor de estáticos no se registró.
            $propios = array_values(array_unique(array_filter(array_map(fn (string $u): string => (string) preg_replace('/\?.*$/', '', $u), $m[2]), fn (string $u): bool => (str_contains($u, 'file-manager-rich-editor.js') || str_contains($u, 'elfinder-theme.css')) && !str_ends_with($u, '/'))));
            $check(count(array_filter($propios, fn (string $u): bool => str_contains($u, 'file-manager-rich-editor.js'))) === 1 && count(array_filter($propios, fn (string $u): bool => str_contains($u, 'elfinder-theme.css'))) === 1, 'c2 el explorador referencia file-manager-rich-editor.js y elfinder-theme.css del módulo', (string) json_encode($propios));
            $rotos = [];
            foreach ($propios as $url) {
                $estado = $pedir($camino($url), null)['status'];
                if ($estado !== 200) {
                    $rotos[$url] = $estado;
                }
            }
            $check($rotos === [] && $propios !== [], 'c3 DISCRIMINANTE: esos dos estáticos del módulo responden 200', (string) json_encode($rotos));
            $c = $pedir($camino($conector), $jwtGeneral, '?' . http_build_query(['cmd' => 'open', 'init' => 1, 'target' => '', 'tree' => 1]));
            $datos = json_decode($c['body'], true);
            $check($c['status'] === 200 && is_array($datos) && is_string($datos['csrf'] ?? null) && $datos['csrf'] !== '', 'c4 DISCRIMINANTE: el conector abre con JSON y trae «csrf»', "HTTP {$c['status']}");
        } else {
            $check(FileManagerController::routeName('filemanager-rich-editor', [], true) === '' && FileManagerController::routeName('filemanager-configuration-rich-editor', [], true) === '', 'c0 con la capa del editor apagada, ninguna de sus rutas existe');
        }
        echoTerminal(' ');

        echoTerminal('[d] La pantalla, por HTTP');
        if ($pantalla) {
            $r = $pedir($camino(FileManagerController::routeName('filemanager', [], true)), $jwtRoot);
            $check($r['status'] === 200 && str_contains($r['body'], 'elfinder'), 'd1 CANARIO: la pantalla del gestor abre para root', "HTTP {$r['status']}");
            $c = $pedir($camino(FileManagerController::routeName('filemanager-configuration', [], true)), $jwtRoot, '?' . http_build_query(['cmd' => 'open', 'init' => 1, 'target' => '', 'tree' => 1]));
            $datos = json_decode($c['body'], true);
            $check($c['status'] === 200 && is_array($datos) && isset($datos['csrf']), 'd2 su conector abre con «csrf»', "HTTP {$c['status']}");
        } elseif ($editor) {
            //La URL de la pantalla se deriva de la del editor: con la pantalla apagada ya no hay ruta que nombrar.
            $derivada = (string) preg_replace('#rich-editor/?#', '', $camino(FileManagerController::routeName('filemanager-rich-editor', [], true)));
            $r = $pedir($derivada, $jwtRoot);
            $check($r['status'] === 404, 'd3 DISCRIMINANTE: con la pantalla apagada, su URL no responde (404) ni a root', "HTTP {$r['status']} · {$derivada}");
            $derivadaConector = (string) preg_replace('#rich-editor/?#', '', $camino(FileManagerController::routeName('filemanager-configuration-rich-editor', [], true)));
            $r = $pedir($derivadaConector, $jwtRoot, '?cmd=open&init=1&target=');
            $check($r['status'] === 404, 'd4 y su conector tampoco', "HTTP {$r['status']} · {$derivadaConector}");
        } else {
            echoTerminal("   \e[33m[OMITIDA]\e[39m d: las dos capas están apagadas en esta instalación.");
        }
    } catch (\Throwable $e) {
        $check(false, 'la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        foreach ($usuarios as $id) {
            $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
            $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            $database->prepare('DELETE FROM `' . \SystemApprovals\Mappers\SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$id]);
        }
        $quedan = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedan === 0, 'z1 no queda ningún usuario de la prueba', "usuarios {$quedan}");
    }

    return $balance();

})->setDescription('El gestor de archivos en dos capas: la pantalla y la del editor se registran bajo su constante, y por HTTP la capa del editor abre sola (explorador, estáticos y conector con «csrf»).')->setEffects([CliActions::EFFECT_DATABASE])->register();
