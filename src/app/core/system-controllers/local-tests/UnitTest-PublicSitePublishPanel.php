<?php

//«Diseño del sitio» (ADR 0110): solo root, con testigo, sin publicar nada y sin pintar como HTML lo que viene de un zip.
//Con el módulo encendido en esta instalación pide sus rutas por HTTP con dos usuarios zz-agente-diseno-*; apagado, exige 404.
//@areas nucleo
//@requires-module Organizations\OrganizationsRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes

use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\PublicSite\Panel\Controllers\SiteDesignController;
use PiecesPHP\PublicSite\Panel\PublicationAlert;
use PiecesPHP\PublicSite\Panel\SiteDesignLang;
use PiecesPHP\PublicSite\Panel\SiteDesignRoutes;
use PiecesPHP\PublicSite\PublishSettings;
use PiecesPHP\PublicSite\SitePublisher;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use Terminal\TestRun;

CliActions::make('unit-tests:core/public-site-publish-panel', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSitePublishPanel] «Diseño del sitio»: solo root, con testigo y todo escapado\e[39m");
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
    $private = function (string $method, mixed ...$arguments): mixed {
        return (new \ReflectionMethod(SiteDesignController::class, $method))->invoke(null, ...$arguments);
    };
    $request = fn (string $method, array $body = []): RequestRoute => (new RequestRoute(
        $method,
        (new UriFactory())->createUri('http://localhost/zz-site-design'),
        new Headers(),
        [],
        [],
        (new StreamFactory())->createStream('')
    ))->withParsedBody($body);
    $payload = function (ResponseRoute $response): array {
        $data = json_decode((string) $response->getBody(), true);
        return is_array($data) ? $data : [];
    };
    $files = function (string $directory): array {
        $found = [];
        foreach (is_dir($directory) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) : [] as $file) {
            $found[] = (string) $file;
        }
        sort($found);
        return $found;
    };
    $useUser = function (?int $id): void {
        set_config('current_user', $id !== null ? (object) ['id' => $id] : null);
        set_config('pcsphp_current_user_stored', null);
    };

    $suffixes = ['view' => 'GET', 'upload' => 'POST', 'restore' => 'POST', 'ajax-status' => 'GET', 'export' => 'GET'];
    $previous = [];
    foreach (['current_user', 'pcsphp_current_user_stored', 'public_site', 'public_site_publish'] as $key) {
        $previous[$key] = get_config($key);
    }
    $previousFiles = $_FILES;
    $sandbox = sys_get_temp_dir() . '/zz-site-design-' . bin2hex(random_bytes(4));
    $created = [];

    try {
        echoTerminal('[a] El interruptor');
        $check(SiteDesignRoutes::ENABLE === SitePublisher::isEnabled(), 'a1 el módulo sigue a $config[\'public_site_publish\'][\'enabled\']');
        $isOn = SiteDesignRoutes::ENABLE;
        $registered = array_filter(array_keys($suffixes), fn (string $suffix): bool => get_route_info(SiteDesignController::fullRouteName($suffix)) !== null && array_key_exists(SiteDesignController::fullRouteName($suffix), get_routes()));
        $check(count($registered) === ($isOn ? count($suffixes) : 0), 'a2 encendido, sus cinco rutas; apagado, ninguna', (string) count($registered));
        $check((SystemAlertRegistry::get(PublicationAlert::KEY) !== null) === $isOn, 'a3 el aviso, solo encendido');
        $check(count(SiteDesignRoutes::menuItems()) === ($isOn ? 1 : 0), 'a4 la entrada del menú, solo encendido');

        //Por HTTP: la base de la matriz de permisos, como las demás pantallas del panel.
        $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
        $matrixFile = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/files/dev/permissions-matrix.json';
        if ($base === '' && is_file($matrixFile)) {
            $matrix = json_decode((string) file_get_contents($matrixFile), true);
            $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
        }
        $base = rtrim($base, '/');
        $ask = function (string $path, string $method = 'GET', ?string $jwt = null, array $body = []) use ($base): array {
            $headers = ['X-Requested-With: XMLHttpRequest'];
            if ($jwt !== null) {
                $headers[] = SessionToken::headerName() . ": {$jwt}";
            }
            $handle = TestRun::curlInit();
            TestRun::curlSetoptArray($handle, [
                CURLOPT_URL => $base . '/' . ltrim($path, '/'),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => $headers,
            ] + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($body)] : []));
            $text = curl_exec($handle);
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($text) ? $text : ''];
        };
        $panel = \PiecesPHP\Core\ProjectStart::adminPath() . '/site-design';
        $paths = ['view' => $panel, 'upload' => "{$panel}/upload", 'restore' => "{$panel}/restore", 'ajax-status' => "{$panel}/status", 'export' => "{$panel}/export/zz-nada"];

        echoTerminal(' ');
        echoTerminal('[b] Por HTTP');
        if ($base === '') {
            echoTerminal("   \e[33m[OMITIDA]\e[39m sin base HTTP (PCSPHP_WALK_BASE).");
        } elseif (!$isOn) {
            $folders = [(new SitePublisher())->inboxDirectory(), basepath('app/public-site-state')];
            $before = array_map('file_exists', $folders);
            foreach ($paths as $suffix => $path) {
                $status = $ask($path, $suffixes[$suffix])['status'];
                $check($status === 404, "b1 apagado, {$suffix} responde 404", "HTTP {$status}");
            }
            clearstatcache();
            $check(array_map('file_exists', $folders) === $before, 'b2 apagado, no se crea ninguna carpeta');
        } else {
            $prefix = 'zz-agente-diseno-' . bin2hex(random_bytes(3));
            $createUser = function (string $suffix, int $type) use ($prefix, &$created): string {
                $user = new UsersModel();
                $user->username = "{$prefix}-{$suffix}";
                $user->email = "{$prefix}-{$suffix}@example.com";
                $user->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
                $user->firstname = 'Zz';
                $user->secondname = '';
                $user->firstLastname = 'Agente';
                $user->secondLastname = '';
                $user->type = $type;
                $user->status = UsersModel::STATUS_USER_ACTIVE;
                $user->failedAttempts = 0;
                $user->organization = \Organizations\Mappers\OrganizationMapper::INITIAL_ID_GLOBAL;
                $user->createdAt = new \DateTime();
                $user->modifiedAt = $user->createdAt;
                $user->save();
                $created[] = (int) $user->id;
                return UserSessions::issueToken((int) $user->id);
            };
            $root = $createUser('root', UsersModel::TYPE_USER_ROOT);
            $admin = $createUser('admin', UsersModel::TYPE_USER_ADMIN_GRAL);
            $screen = $ask($paths['view'], 'GET', $root);
            $check($screen['status'] === 200 && str_contains($screen['body'], 'site-design-view'), 'b3 CANARIO: root abre la pantalla', "HTTP {$screen['status']}");
            foreach ($paths as $suffix => $path) {
                $status = $ask($path, $suffixes[$suffix], $admin)['status'];
                $check($status === 403, "b4 un administrador general recibe 403 en {$suffix}", "HTTP {$status}");
                $status = $ask($path, $suffixes[$suffix])['status'];
                $check($status === 401, "b5 sin sesión, 401 en {$suffix}", "HTTP {$status}");
            }
            foreach (['upload', 'restore'] as $suffix) {
                $status = $ask($paths[$suffix], 'POST', $root, ['id' => 'zz'])['status'];
                $check($status === 403, "b6 root sin el testigo, 403 en {$suffix}", "HTTP {$status}");
                $status = $ask($paths[$suffix], 'POST', $root, ['id' => 'zz', SiteDesignController::TOKEN_FIELD => str_repeat('a', 64)])['status'];
                $check($status === 403, "b7 root con un testigo inventado, 403 en {$suffix}", "HTTP {$status}");
            }
            $token = preg_match('/data-token="([0-9a-f]{64})"/', $screen['body'], $match) === 1 ? $match[1] : '';
            $answer = $ask($paths['restore'], 'POST', $root, ['id' => '../../zz', SiteDesignController::TOKEN_FIELD => $token]);
            $check($token !== '' && in_array($answer['status'], [400, 409], true), 'b8 con el testigo de la pantalla se pasa esa puerta, y un id con ../ se rechaza', "HTTP {$answer['status']}");
            foreach (['..%2F..%2Fapp%2Fconfig%2Fconfig.php', '..%2Fhistory.json', 'zz-nada'] as $id) {
                $status = $ask("{$panel}/export/{$id}", 'GET', $root)['status'];
                $check($status === 404, "b9 descargar «{$id}» da 404", "HTTP {$status}");
            }
        }

        //Las rutas en este proceso, aunque el módulo esté apagado: registradas a mano para mirar quién puede.
        echoTerminal(' ');
        echoTerminal('[c] Quién puede');
        if (!$isOn) {
            $group = SiteDesignController::routes(new RouteGroup('/' . \PiecesPHP\Core\ProjectStart::adminPath() . '/zz-publish'));
            $router = get_router();
            foreach ((new \ReflectionProperty($group, 'routes'))->getValue($group) as $route) {
                $route->register($router);
            }
        }
        foreach ($suffixes as $suffix => $method) {
            $name = SiteDesignController::fullRouteName($suffix);
            $info = get_route_info($name);
            $allowed = array_values(array_filter(array_keys(UserTypes::labels()), fn (int $type): bool => Roles::hasPermissions($name, $type)));
            $check(($info['require_login'] ?? null) === true && $allowed === [UsersModel::TYPE_USER_ROOT], "c1 {$name}: pide sesión y solo la tiene root", (string) json_encode($allowed));
            $check(in_array($method, (array) ($info['method'] ?? []), true) || ($info['method'] ?? null) === $method, "c2 {$name}: por {$method}", (string) json_encode($info['method'] ?? null));
        }

        $rootModel = UsersModel::model();
        $rootModel->resetAll();
        $rootModel->select(['id'])->where(new WhereSegment([WhereItem::isEqual('type', UsersModel::TYPE_USER_ROOT), WhereItem::isEqual('status', UsersModel::STATUS_USER_ACTIVE)]))->execute(false, 1, 1);
        $rootID = (int) (((array) (((array) $rootModel->result())[0] ?? []))['id'] ?? 0);
        $check($rootID > 0, 'c3 PRE: hay un usuario principal activo');

        echoTerminal(' ');
        echoTerminal('[d] El testigo');
        $useUser(null);
        $check(SiteDesignController::formToken() === '' && !SiteDesignController::isFormToken(''), 'd1 sin usuario no hay testigo, y uno vacío no vale');
        $useUser($rootID);
        $token = SiteDesignController::formToken();
        $check(strlen($token) === 64 && SiteDesignController::isFormToken($token), 'd2 CANARIO: el suyo vale');
        $check(!SiteDesignController::isFormToken(null) && !SiteDesignController::isFormToken('') && !SiteDesignController::isFormToken([$token]) && !SiteDesignController::isFormToken(strrev($token)), 'd3 ausente, vacío, en una lista o cambiado, no');

        //Un sitio de mentira y las dos carpetas en un temporal: nada de la instalación.
        $check(mkdir($sandbox . '/inbox', 0770, true) && mkdir($sandbox . '/state', 0770, true), 'd3b PRE: las dos carpetas de la prueba');
        set_config('public_site_publish', ['enabled' => true, 'inbox' => $sandbox . '/inbox', 'state' => $sandbox . '/state']);
        $controller = new SiteDesignController();
        $before = $files($sandbox);
        foreach (['upload', 'restore'] as $method) {
            $response = $controller->{$method}($request('POST', ['id' => 'zz']), new ResponseRoute());
            $check($response->getStatusCode() === 403 && ($payload($response)['success'] ?? null) === false, "d4 {$method} sin testigo: 403", (string) $response->getStatusCode());
        }
        set_config('public_site', '');
        foreach (['upload', 'restore'] as $method) {
            $response = $controller->{$method}($request('POST', ['id' => 'zz', SiteDesignController::TOKEN_FIELD => $token]), new ResponseRoute());
            $check($response->getStatusCode() === 409, "d5 {$method} con testigo y sin sitio activo: 409", (string) $response->getStatusCode());
        }
        //Lo que no subió PHP no se toca, aunque el formulario lo nombre.
        $_FILES = ['site' => ['name' => 'zz.zip', 'type' => 'application/zip', 'tmp_name' => basepath('app/config/config.php'), 'error' => \UPLOAD_ERR_OK, 'size' => 10]];
        $activeSite = is_string($previous['public_site']) && $previous['public_site'] !== '' ? $previous['public_site'] : null;
        if ($activeSite !== null) {
            set_config('public_site', $activeSite);
            $response = $controller->upload($request('POST', [SiteDesignController::TOKEN_FIELD => $token]), new ResponseRoute());
            $check($response->getStatusCode() === 400, 'd6 un tmp_name que no es una subida de PHP: 400', (string) $response->getStatusCode());
        } else {
            echoTerminal("   \e[33m[OMITIDA]\e[39m d6: esta instalación no tiene un sitio público activo.");
        }
        $_FILES = $previousFiles;
        $check($files($sandbox) === $before, 'd7 y en la carpeta vigilada no aparece nada', implode(', ', $files($sandbox)));

        echoTerminal(' ');
        echoTerminal('[e] La descarga');
        foreach (['../config/config.php', '../../../app/config/config.php', '..', '', '/etc/hostname', "zz\0", 'zz-nada'] as $id) {
            $status = 0;
            try {
                $status = $controller->export($request('GET'), new ResponseRoute(), ['id' => $id])->getStatusCode();
            } catch (HttpNotFoundException $e) {
                $status = 404;
            }
            $check($status === 404, 'e1 el id ' . json_encode($id) . ' no descarga nada', (string) $status);
        }

        echoTerminal(' ');
        echoTerminal('[f] Lo que viene de un zip se pinta como texto');
        $poison = '<img src=x onerror=zz(1)>"\'';
        $entry = [
            'id' => 'zz-1', 'date' => '2026-01-02T03:04:05+00:00', 'origin' => SitePublisher::ORIGIN_FOLDER, 'kind' => SitePublisher::KIND_ZIP, 'name' => "n{$poison}",
            'who' => ['id' => 1, 'username' => "u{$poison}"], 'restores' => null, 'result' => SitePublisher::RESULT_REJECTED,
            'changes' => ['first' => false, 'added' => ["a{$poison}"], 'changed' => ["c{$poison}"], 'removed' => ["r{$poison}"], 'counts' => ['added' => 3, 'changed' => 1, 'removed' => 1]],
            'problems' => [['level' => 'error', 'file' => "f{$poison}", 'line' => 7, 'message' => "m{$poison}", 'fix' => "x{$poison}"]],
            'moreProblems' => 2, 'restorable' => true, 'downloadable' => true,
        ];
        $published = ['id' => 'zz-2', 'result' => SitePublisher::RESULT_PUBLISHED, 'problems' => [], 'moreProblems' => 0] + $entry;
        $initial = ['id' => 'zz-0', 'origin' => SitePublisher::ORIGIN_INITIAL, 'who' => null, 'changes' => null] + $published;
        $view = function (array $history, array $extra = [], ?string $installedID = null) use ($controller, $private, $poison): \DOMXPath {
            $html = (string) $controller->render('design', $extra + [
                'langGroup' => SiteDesignLang::LANG_GROUP, 'title' => 'Zz', 'description' => '', 'hasSite' => true, 'inboxProblem' => null, 'stateProblem' => null,
                'sftpDirectory' => "/zz{$poison}", 'sftpProblem' => null, 'taskNotes' => [], 'isSftpServed' => false, 'tooBigText' => "t{$poison}", 'isServerLimit' => true, 'maxUploadText' => '1', 'maxUploadBytes' => 1048576,
                'state' => ['pending' => [['name' => "p{$poison}", 'detail' => 'zz']], 'stale' => false, 'scheduleLine' => '', 'latest' => 'zz-1'],
                'history' => array_map(fn (array $row): array => $private('historyRow', $row, array_column($history, 'date', 'id'), $installedID), $history),
                'uploadURL' => '/zz', 'restoreURL' => '/zz', 'statusURL' => '/zz', 'viewURL' => '/zz-esta', 'tokenField' => 'zz', 'token' => 'zz',
                'helpController' => new \PiecesPHP\AdminPanel\Controllers\HelperController(),
            ], false);
            $document = new \DOMDocument();
            @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
            return new \DOMXPath($document);
        };
        $xpath = $view([$published, $entry, $initial]);
        $count = fn (\DOMXPath $xpath, string $query): int => ($nodes = $xpath->query($query)) !== false ? $nodes->length : -1;
        $text = (string) $xpath->evaluate('string(//section)');
        $check($count($xpath, '//img') === 0 && $count($xpath, '//*[@onerror]') === 0, 'f1 DISCRIMINANTE: ninguna etiqueta del zip llega como etiqueta', $count($xpath, '//img') . ' img');
        $missing = array_filter(['n', 'u', 'a', 'c', 'r', 'f', 'm', 'x', '/zz'], fn (string $mark): bool => !str_contains($text, $mark . $poison));
        $check($missing === [5 => 'f'] || $missing === [], 'f2 CANARIO: y sus textos sí están, enteros', implode(', ', $missing));
        $check(str_contains($text, "f{$poison}:7"), 'f3 el archivo de un problema, con su línea');
        $state = json_decode((string) $xpath->evaluate('string(//section/@data-state)'), true);
        $check(($state['pending'][0]['name'] ?? null) === "p{$poison}", 'f4 la cola llega al JavaScript como dato, no como marcado');
        $script = (string) file_get_contents(basepath('app/classes/PiecesPHP/PublicSite/Panel/Statics/js/site-design.js'));
        $check($script !== '' && preg_match('/innerHTML|insertAdjacentHTML|outerHTML|\.html\(|document\.write/', $script) === 0, 'f5 y el JavaScript no escribe HTML en ningún sitio');
        $check($count($xpath, '//*[@data-site-design-restore]') === 3 && $count($xpath, '//form[@data-site-design-form]') === 1 && $count($xpath, '//*[@data-site-design-reminder]') === 1, 'f6 volver a cada versión, el formulario y el recordatorio');
        $check($count($view([$initial]), '//*[@data-site-design-reminder]') === 0, 'f7 sin nada publicado desde aquí, sin recordatorio');

        $restored = ['id' => 'zz-9', 'origin' => SitePublisher::ORIGIN_RESTORE, 'name' => '', 'restores' => 'zz-2'] + $published;
        $gone = ['id' => 'zz-8', 'restores' => '20250607080910-abcdef'] + $restored;
        $forged = ['id' => 'zz-7', 'restores' => "x{$poison}"] + $restored;
        $marked = $view([$restored, $gone, $forged, $published, $entry, $initial], [], 'zz-9');
        $installedQuery = '//*[@data-site-design-installed]';
        $check($count($marked, $installedQuery) === 1 && $count($marked, '//*[@data-site-design-entry="zz-9" and @data-site-design-installed]') === 1 && substr_count((string) $marked->evaluate('string(//section)'), __(SiteDesignLang::LANG_GROUP, 'Publicada ahora')) === 1 && str_contains((string) $marked->evaluate("string({$installedQuery})"), __(SiteDesignLang::LANG_GROUP, 'Publicada ahora')), 'f8 «Publicada ahora», solo en la que hay instalada');
        $downloadQuery = '//*[@data-site-design-reminder]//a[@href]';
        $older = $view([$restored, $published, $initial], [], 'zz-2');
        $check($count($marked, $downloadQuery) === 1 && str_contains((string) $older->evaluate("string({$downloadQuery}/@href)"), 'zz-2') && $count($xpath, '//*[@data-site-design-reminder]') === 1 && $count($xpath, $downloadQuery) === 0 && str_contains((string) $xpath->evaluate('string(//*[@data-site-design-reminder])'), __(SiteDesignLang::LANG_GROUP, 'El sitio que hay puesto no es ninguna versión de este historial: llegó por un despliegue o una importación. Comprueba que el repositorio del proyecto tiene el diseño que quieres: el próximo despliegue pondrá el que haya allí.')), 'f8b el recordatorio descarga la versión que hay puesta, aunque no sea la última; si no es ninguna, no ofrece otra y lo dice');
        $check($count($xpath, $installedQuery) === 0, 'f9 GUARDA: y si no es ninguna, en ninguna');
        $rawText = fn (string $id): string => (string) $marked->evaluate("string(//*[@data-site-design-entry=\"{$id}\"])");
        $rowText = fn (string $id): string => str_replace("\u{2060}", '', $rawText($id));
        $check(preg_match('/\d-\d/', $rawText('zz-9')) === 0 && substr_count($rawText('zz-9'), "-\u{2060}") === 4, 'f9b ninguna fecha del historial se puede partir por el guion', $rawText('zz-9'));
        $versionText = fn (string $date): string => sprintf(__(SiteDesignLang::LANG_GROUP, 'Vuelta a la versión del %s'), $date);
        $check(str_contains($rowText('zz-9'), $versionText(SiteDesignController::dateText($published['date']))) && str_contains($rowText('zz-8'), $versionText('07-06-2025 08:09')) && str_contains($rowText('zz-7'), __(SiteDesignLang::LANG_GROUP, 'Vuelta a una versión')) && $count($marked, '//img') === 0, 'f10 una vuelta atrás dice a qué versión, con su fecha, también si ya salió del historial', $rowText('zz-8'));

        echoTerminal(' ');
        echoTerminal('[g] Lo que falta se dice');
        $withoutSite = $view([$published], ['hasSite' => false]);
        $check($count($withoutSite, '//*[@data-site-design-no-site]') === 1 && $count($withoutSite, '//form') === 0 && $count($withoutSite, '//*[@data-site-design-restore]') === 0, 'g1 sin sitio activo: qué falta, sin formulario y sin volver atrás');
        $withoutSftp = $view([], ['sftpDirectory' => null]);
        $badSftp = $view([], ['sftpDirectory' => null, 'sftpProblem' => "zz{$poison}"]);
        $servedSftp = $view([], ['isSftpServed' => true]);
        $problemQuery = '//*[@data-site-design-sftp-problem]';
        $check($count($withoutSftp, '//*[@data-site-design-inbox]') === 0 && $count($withoutSftp, $problemQuery) === 0 && $count($withoutSftp, '//form') === 1, 'g1b sin carpeta del diseñador, no se ofrece, y el formulario sigue');
        $check($count($badSftp, $problemQuery) === 1 && $count($badSftp, '//form') === 1 && $count($badSftp, '//img') === 0 && $count($servedSftp, $problemQuery) === 1, 'g1c si no vale, o está en lo que sirve la web, se dice en rojo, y lo del panel sigue');
        $served = [SiteDesignController::isServed('/srv/web/buzon', '/srv/web'), SiteDesignController::isServed('/srv/web', '/srv/web/'), SiteDesignController::isServed('/srv/web2/buzon', '/srv/web'), SiteDesignController::isServed('', '/srv/web'), SiteDesignController::isServed('/srv/buzon', ''), SiteDesignController::isServed('/srv/buzon', null), SiteDesignController::isServed('/srv/buzon', '/')];
        $check($served === [true, true, false, false, false, false, false], 'g1d GUARDA: dentro de lo que sirve la web, y no en una carpeta vecina', (string) json_encode($served));
        $texts = function (int $maxUpload): array {
            PublishSettings::configForTesting(['max_upload' => $maxUpload]);
            return [SiteDesignController::isServerLimit(), SiteDesignController::tooBigText('/srv/buzon'), SiteDesignController::tooBigText(null)];
        };
        $byServer = $texts(\PHP_INT_MAX);
        $byProject = $texts(1048576);
        PublishSettings::configForTesting(null);
        //Sin tope en PHP no hay nada que ganar por SFTP: solo queda el del proyecto.
        $hasServerLimit = FileValidator::defaultMaxBytes((string) ini_get('post_max_size'), (string) ini_get('upload_max_filesize')) !== null;
        $check($byServer[0] === $hasServerLimit && (!$hasServerLimit || (str_contains($byServer[1], '/srv/buzon') && !str_contains($byServer[2], 'súbelo') && $byServer[2] !== '')), 'g1e si el tope es de PHP: a la carpeta, si la hay; si no, a quién pedirla', (string) json_encode($byServer));
        $check(!$byProject[0] && !str_contains($byProject[1], '/srv/buzon') && $byProject[1] === $byProject[2] && $count($view([], ['isServerLimit' => false]), '//*[@data-site-design-inbox]') === 0, 'g1f GUARDA: si es del proyecto, no se manda a SFTP, que lo rechazaría igual', (string) json_encode($byProject));
        $noted = $view([], ['taskNotes' => ["zz{$poison}"]]);
        $check($count($noted, '//*[@data-site-design-notes]//li') === 1 && $count($noted, '//img') === 0 && $count($withoutSftp, '//*[@data-site-design-notes]') === 0, 'g1g lo que avisó la tarea se ve, como texto');
        $check($count($noted, '//*[@data-site-design-news]//a[@href="/zz-esta"]') === 1 && $count($noted, '//a[@href=""]') === 0, 'g1h GUARDA: «Verlo» lleva a esta pantalla');
        $withoutInbox = $view([], ['inboxProblem' => "zz{$poison}"]);
        $check($count($withoutInbox, '//*[@data-site-design-inbox-problem]') === 1 && $count($withoutInbox, '//form') === 0 && $count($withoutInbox, '//img') === 0, 'g2 sin poder escribir en la carpeta: el motivo, y sin formulario');
        $staleHidden = fn (bool $stale): int => $count($view([], ['state' => ['pending' => [], 'stale' => $stale, 'scheduleLine' => 'zz', 'latest' => '']]), '//*[@data-site-design-stale and @hidden]');
        $check($staleHidden(false) === 1 && $staleHidden(true) === 0, 'g3 la línea del programador, a la vista solo si la tarea no corre');
        $check($count($view([], ['stateProblem' => 'zz']), '//*[@data-site-design-state-problem]') === 1, 'g4 el historial que no se puede leer se dice');

        echoTerminal(' ');
        echoTerminal('[h] La línea del programador');
        $check(SiteDesignController::scheduleLine('/home/zz/public_html') === '* * * * * cd /home/zz/public_html && php8.5 index.php cli public-site-inbox > /dev/null 2>&1', 'h1 en un servidor', SiteDesignController::scheduleLine('/home/zz/public_html'));
        $check(preg_match('#^\* \* \* \* \* cd \'?/#', SiteDesignController::scheduleLine()) === 1, 'h2 aquí, con la carpeta absoluta delante', SiteDesignController::scheduleLine());
        $check(SiteDesignController::scheduleLine('/home/z%z/public_html') === "* * * * * cd '/home/z\\%z/public_html' && php8.5 index.php cli public-site-inbox > /dev/null 2>&1", 'h3 un % va escapado: en un crontab cortaría la orden', SiteDesignController::scheduleLine('/home/z%z/public_html'));

        echoTerminal(' ');
        echoTerminal('[i] El aviso');
        $unchanged = ['id' => 'zz-3', 'result' => SitePublisher::RESULT_UNCHANGED] + $published;
        $check((PublicationAlert::lastEntry([$unchanged, $entry, $published])['id'] ?? null) === 'zz-1', 'i1 avisa lo último publicado o rechazado; «sin cambios», no');
        $check(PublicationAlert::lastEntry([$unchanged, $initial]) === null, 'i2 ni lo que había antes de la primera publicación');
        $check(PublicationAlert::isPending($entry, '') && !PublicationAlert::isPending($entry, 'zz-1') && !PublicationAlert::isPending(null, ''), 'i3 encendido hasta que se ve ESA publicación');
        $check(PublicationAlert::message($entry) !== PublicationAlert::message($published), 'i4 y dice si se publicó o se rechazó', PublicationAlert::message($entry));

        echoTerminal(' ');
        echoTerminal('[j] El tamaño');
        $check(SiteDesignController::maxUploadBytes() <= SitePublisher::limits()['max_upload'] && SiteDesignController::maxUploadBytes() > 0, 'j1 nunca más que el tope de la configuración', (string) SiteDesignController::maxUploadBytes());
        set_config('public_site_publish', ['enabled' => true, 'max_upload' => 1048576, 'inbox' => $sandbox . '/inbox', 'state' => $sandbox . '/state']);
        $check(SitePublisher::limits()['max_upload'] !== 1048576 || SiteDesignController::maxUploadBytes() === 1048576, 'j2 un tope más bajo que el de PHP manda', (string) SiteDesignController::maxUploadBytes());
    } catch (\Throwable $e) {
        $check(false, 'z0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        foreach ($previous as $key => $value) {
            set_config($key, $value);
        }
        $_FILES = $previousFiles;
        foreach (array_reverse($files($sandbox)) as $file) {
            //RETORNO-IGNORADO: lo comprueba z1 mirando que no quede nada.
            unlink($file);
        }
        foreach (["{$sandbox}/inbox", "{$sandbox}/state", $sandbox] as $directory) {
            if (is_dir($directory)) {
                //RETORNO-IGNORADO: lo comprueba z1 mirando que no quede nada.
                @rmdir($directory);
            }
        }
        $check(!file_exists($sandbox), 'z1 el temporal de la prueba, borrado', $sandbox);
        foreach ($created as $id) {
            $profiles = UserProfileMapper::model();
            $profiles->resetAll();
            //RETORNO-IGNORADO: lo comprueba z2 contando los usuarios que quedan.
            $profiles->delete(['belongsTo' => $id])->execute();
            //SystemApprovalManager::init() anota cada usuario nuevo al servir: esa fila no cae con él.
            $approvals = SystemApprovalsMapper::model();
            $approvals->resetAll();
            //RETORNO-IGNORADO: lo comprueba z2 contando los usuarios que quedan.
            $approvals->delete(new WhereSegment([
                new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, UsersModel::TABLE),
                new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
            ]))->execute();
            $users = UsersModel::model();
            $users->resetAll();
            //RETORNO-IGNORADO: lo comprueba z2 contando los usuarios que quedan.
            $users->delete(new WhereSegment([WhereItem::isEqual('id', $id)]))->execute();
            $users = UsersModel::model();
            $users->resetAll();
            $users->select(['id'])->where(new WhereSegment([WhereItem::isEqual('id', $id)]))->execute();
            $check((array) $users->result() === [], "z2 el usuario {$id} de la prueba, borrado");
        }
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('ADR 0110: «Diseño del sitio», solo root y con testigo; apagado, 404; lo que viene de un zip se pinta como texto; la línea del programador, con su carpeta.')->setEffects([CliActions::EFFECT_DATABASE])->register();
