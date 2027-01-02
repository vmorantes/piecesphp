<?php

/**
 * SiteDesignController.php
 */

namespace PiecesPHP\PublicSite\Panel\Controllers;

use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\AdminPanel\Controllers\HelperController;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\PublicSite\Panel\PublicationAlert;
use PiecesPHP\PublicSite\Panel\SiteDesignLang;
use PiecesPHP\PublicSite\Panel\SiteDesignRoutes;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\PublishSettings;
use PiecesPHP\PublicSite\SitePublisher;
use PiecesPHP\RoutingUtils\DefaultAccessControlModules;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\StreamFactory;
use Terminal\InstallationCommands;

/**
 * SiteDesignController - «Diseño del sitio»: deja en la carpeta vigilada un zip o la petición de volver a una versión, y
 * enseña la cola y el historial. Nunca publica: publica la tarea `public-site-inbox` (ADR 0110).
 *
 * @package     PiecesPHP\PublicSite\Panel\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class SiteDesignController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'site-design';

    /**
     * @var string
     */
    protected static $baseRouteName = 'site-design';

    /**
     * @var HelperController
     */
    protected $helpController;

    const LANG_GROUP = SiteDesignLang::LANG_GROUP;

    /** Solo root: publicar un diseño es publicar JavaScript en el mismo dominio que el panel. */
    const ALLOWED = [UsersModel::TYPE_USER_ROOT];

    /** La tarea que publica, para la línea del programador. */
    const TASK = 'public-site-inbox';

    /** El campo del testigo del formulario y el uso de la clave con que se firma. */
    const TOKEN_FIELD = 'formToken';
    const TOKEN_PURPOSE = 'site-design-form';

    public function __construct()
    {
        parent::__construct();
        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());
        $this->setInstanceViewDir(__DIR__ . '/../Views/');
    }

    /**
     * El nombre entero de una de sus rutas, sin mirar permisos.
     *
     * @param string $suffix
     * @return string
     */
    public static function fullRouteName(string $suffix): string
    {
        return self::$baseRouteName . '-' . $suffix;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function view(Request $request, Response $response)
    {
        import_simple_upload_placeholder();
        set_custom_assets([
            SiteDesignRoutes::staticRoute('js/site-design.js'),
        ], 'js');

        $title = __(self::LANG_GROUP, 'Diseño del sitio');
        set_title($title);

        $publisher = new SitePublisher();
        //La cola, antes que el historial: al revés, lo que termine entre las dos lecturas no saldría en ninguna.
        $pending = $publisher->pending();
        $history = $publisher->history();
        $dates = array_column($history, 'date', 'id');
        $installedID = $publisher->installedID($history);

        //Antes de pintar: la cabecera del panel ya no enseña el aviso de lo que se está viendo.
        $user = getLoggedFrameworkUser();
        if ($user !== null) {
            PublicationAlert::markSeen((int) $user->id, $history);
        }

        $this->helpController->render('panel/layout/header');
        $this->render('design', [
            'langGroup' => self::LANG_GROUP,
            'title' => $title,
            'description' => __(self::LANG_GROUP, 'Publica el diseño del sitio público. Se comprueba entero: si algo falla, el sitio sigue como está y aquí se dice cómo arreglarlo.'),
            'hasSite' => PublicSite::activeSite() !== null,
            'inboxProblem' => $publisher->inboxProblem(),
            'stateProblem' => $publisher->stateProblem(),
            'taskNotes' => $publisher->notes(),
            'sftpDirectory' => $publisher->sftpDirectory(),
            'sftpProblem' => $publisher->sftpProblem(),
            'isSftpServed' => self::isServed(PublishSettings::sftpDirectory(), $_SERVER['DOCUMENT_ROOT'] ?? ''),
            'tooBigText' => self::tooBigText($publisher->sftpDirectory()),
            'isServerLimit' => self::isServerLimit(),
            'maxUploadText' => SettingsController::megabytesText(self::maxUploadBytes()),
            'maxUploadBytes' => self::maxUploadBytes(),
            'state' => self::state($publisher, $pending, $history),
            'history' => array_map(fn (array $entry): array => self::historyRow($entry, $dates, $installedID), $history),
            'uploadURL' => self::routeName('upload'),
            'restoreURL' => self::routeName('restore'),
            'viewURL' => self::routeName('view'),
            'statusURL' => self::routeName('ajax-status'),
            'tokenField' => self::TOKEN_FIELD,
            'token' => self::formToken(),
            'helpController' => $this->helpController,
        ]);
        $this->helpController->render('panel/layout/footer');

        return $response;
    }

    /**
     * Deja el zip subido en la carpeta vigilada. Cuerpo: site (archivo), removePages=yes y el testigo.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function upload(Request $request, Response $response)
    {
        //Pasado post_max_size PHP vacía el formulario, testigo incluido: se mira antes, o el motivo sería otro.
        $tooBig = SettingsController::postSizeErrorMessage();
        if ($tooBig !== null) {
            return self::answer($response, false, $tooBig, 413);
        }
        $refusal = self::refusal($request, $response);
        if ($refusal !== null) {
            return $refusal;
        }
        $upload = $_FILES['site'] ?? null;
        $error = is_array($upload) && is_int($upload['error'] ?? null) ? $upload['error'] : \UPLOAD_ERR_NO_FILE;
        $temporary = is_array($upload) && is_string($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : '';
        if (in_array($error, [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) || ($error === \UPLOAD_ERR_OK && (int) ($upload['size'] ?? 0) > self::maxUploadBytes())) {
            return self::answer($response, false, self::tooBigText((new SitePublisher())->sftpDirectory()), 413);
        }
        if ($error !== \UPLOAD_ERR_OK || $temporary === '' || !is_uploaded_file($temporary)) {
            return self::answer($response, false, __(self::LANG_GROUP, 'No llegó ningún zip. Elígelo y vuelve a intentarlo.'), 400);
        }
        $user = getLoggedFrameworkUserOrFail();
        $body = (array) $request->getParsedBody();
        $result = (new SitePublisher())->enqueue($temporary, (int) $user->id, (string) $user->username, ($body['removePages'] ?? null) === 'yes', is_string($upload['name'] ?? null) ? $upload['name'] : '');
        return self::answer($response, $result['ok'], $result['ok'] ? __(self::LANG_GROUP, 'En cola: se comprueba en el próximo minuto.') : $result['message'], $result['ok'] ? 202 : 400);
    }

    /**
     * Pide volver a una versión guardada. Cuerpo: id y el testigo.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function restore(Request $request, Response $response)
    {
        $refusal = self::refusal($request, $response);
        if ($refusal !== null) {
            return $refusal;
        }
        $body = (array) $request->getParsedBody();
        $id = $body['id'] ?? null;
        $user = getLoggedFrameworkUserOrFail();
        $result = (new SitePublisher())->enqueueRestore(is_string($id) ? $id : '', (int) $user->id, (string) $user->username);
        return self::answer($response, $result['ok'], $result['ok'] ? __(self::LANG_GROUP, 'En cola: se comprueba en el próximo minuto.') : $result['message'], $result['ok'] ? 202 : 400);
    }

    /**
     * La cola, para la pantalla abierta.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function ajaxStatus(Request $request, Response $response)
    {
        $publisher = new SitePublisher();
        $pending = $publisher->pending();
        return $response->withJson(self::state($publisher, $pending, $publisher->history()))->withHeader('Cache-Control', 'no-store');
    }

    /**
     * El zip guardado de una entrada del historial. La ruta sale solo de packageOf(), y el nombre lo pone el servidor.
     *
     * @param Request $request
     * @param Response $response
     * @param array<string,mixed> $args
     * @return Response
     */
    public function export(Request $request, Response $response, array $args)
    {
        $id = is_string($args['id'] ?? null) ? $args['id'] : '';
        $package = (new SitePublisher())->packageOf($id);
        $handle = $package !== null && is_file($package) ? fopen($package, 'rb') : false;
        if ($package === null || $handle === false) {
            throw new HttpNotFoundException($request);
        }
        $name = 'diseno-del-sitio-' . preg_replace('/[^A-Za-z0-9-]/', '', $id) . '.zip';
        return $response
            ->withBody((new StreamFactory())->createStreamFromResource($handle))
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Content-Length', (string) filesize($package))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * La línea del programador de tareas: cada minuto y con la carpeta delante, porque el programador no sabe dónde está.
     *
     * @param string|null $appDirectory La carpeta de la aplicación; null, la de esta
     * @return string
     */
    public static function scheduleLine(?string $appDirectory = null): string
    {
        $command = InstallationCommands::action(self::TASK, $appDirectory);
        if (!str_starts_with($command, 'cd ')) {
            $root = dirname(rtrim(str_replace('\\', '/', $appDirectory ?? basepath('')), '/'));
            $command = 'cd ' . (preg_match('#^[\w./-]+$#D', $root) === 1 ? $root : escapeshellarg($root)) . ' && ' . $command;
        }
        //En un crontab, un % sin escapar corta la orden.
        //Sin salida: si algo dura, el programador mandaría un correo por minuto. Lo que avise la tarea se ve en esta pantalla (notes()).
        return '* * * * * ' . str_replace('%', '\\%', $command) . ' > /dev/null 2>&1';
    }

    /**
     * El testigo de sus formularios: firmado con la clave de la aplicación, vale para esta sesión y este usuario.
     *
     * @return string '' sin usuario
     */
    public static function formToken(): string
    {
        $user = getLoggedFrameworkUser();
        return $user === null ? '' : hash_hmac('sha256', (string) UserSessions::currentHash() . '|' . (int) $user->id, (string) Config::app_key_derived(self::TOKEN_PURPOSE));
    }

    /**
     * @param mixed $token Lo que mandó el formulario
     * @return bool
     */
    public static function isFormToken(mixed $token): bool
    {
        $expected = self::formToken();
        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    /**
     * Lo más que se puede subir desde el panel: lo menor entre la configuración y lo que admite PHP.
     *
     * @return int
     */
    public static function maxUploadBytes(): int
    {
        $own = SitePublisher::limits()['max_upload'];
        $php = FileValidator::defaultMaxBytes((string) ini_get('post_max_size'), (string) ini_get('upload_max_filesize'));
        return $php === null ? $own : min($own, $php);
    }

    /**
     * Si el tope lo pone PHP: solo entonces cabe más por SFTP, donde manda el del proyecto.
     *
     * @return bool
     */
    public static function isServerLimit(): bool
    {
        return self::maxUploadBytes() < SitePublisher::limits()['max_upload'];
    }

    /**
     * @param string|null $sftpDirectory La carpeta del diseñador, si la hay y vale
     * @return string
     */
    public static function tooBigText(?string $sftpDirectory): string
    {
        $size = SettingsController::megabytesText(self::maxUploadBytes());
        if (!self::isServerLimit()) {
            return sprintf(__(self::LANG_GROUP, 'El zip pesa más de %s MB, el máximo de este proyecto. Que el diseñador lo aligere.'), $size);
        }
        return $sftpDirectory !== null
            ? sprintf(__(self::LANG_GROUP, 'El zip pesa más de %1$s MB: súbelo por SFTP a la carpeta %2$s.'), $size, $sftpDirectory)
            : sprintf(__(self::LANG_GROUP, 'Pesa más de lo que admite este servidor (%s MB). Pide a quien lo lleva la entrada por SFTP.'), $size);
    }

    /**
     * Si esa carpeta cae dentro de la raíz que sirve la web. Solo lo sabe la petición, no la tarea: es un aviso, no una guarda.
     *
     * @param string $directory
     * @param mixed $documentRoot
     * @return bool
     */
    public static function isServed(string $directory, mixed $documentRoot): bool
    {
        if ($directory === '' || !is_string($documentRoot) || trim($documentRoot, '/') === '') {
            return false;
        }
        foreach ([[$directory, $documentRoot], [@realpath($directory), @realpath($documentRoot)]] as [$one, $root]) {
            if (is_string($one) && is_string($root) && str_starts_with(rtrim($one, '/') . '/', rtrim($root, '/') . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Una fecha del historial o de la cola con la forma del panel; '' si no se entiende.
     *
     * @param string|int $date ISO 8601 o los segundos de Unix
     * @return string
     */
    public static function dateText(string|int $date): string
    {
        $time = is_int($date) ? $date : strtotime($date);
        return $time === false ? '' : date('d-m-Y H:i', $time);
    }

    /**
     * Un texto con sus fechas de dateText() sin que se partan por el guion en una pantalla estrecha: tras cada uno va un «no partas
     * aquí», que no se ve (U+2060). No escapa: se le da ya escapado.
     *
     * @param string $html
     * @return string
     */
    public static function unbrokenDate(string $html): string
    {
        return (string) preg_replace('/(\d{2}-)(\d{2}-)(\d{4} \d{2}:\d{2})/', "$1\u{2060}$2\u{2060}$3", $html);
    }

    /**
     * Lo que rechaza una acción antes de mirar su contenido: el testigo, el sitio que falta y la carpeta.
     *
     * @param Request $request
     * @param Response $response
     * @return Response|null
     */
    private static function refusal(Request $request, Response $response): ?Response
    {
        $body = (array) $request->getParsedBody();
        if (!self::isFormToken($body[self::TOKEN_FIELD] ?? null)) {
            return self::answer($response, false, __(self::LANG_GROUP, 'El formulario caducó. Vuelve a cargar la página e inténtalo de nuevo.'), 403);
        }
        if (PublicSite::activeSite() === null) {
            return self::answer($response, false, __(self::LANG_GROUP, 'Aún no hay un sitio público activo'), 409);
        }
        $problem = (new SitePublisher())->inboxProblem();
        return $problem !== null ? self::answer($response, false, $problem, 409) : null;
    }

    /**
     * La respuesta que lee genericFormHandler().
     *
     * @param Response $response
     * @param bool $success
     * @param string $message
     * @param int $status
     * @return Response
     */
    private static function answer(Response $response, bool $success, string $message, int $status): Response
    {
        return $response->withJson([
            'success' => $success,
            'name' => __(self::LANG_GROUP, 'Diseño del sitio'),
            'message' => $message,
            'values' => ['reload' => $success],
        ], $status);
    }

    /**
     * Lo que pregunta la pantalla abierta: la cola ya en palabras, si la tarea no corre y lo último del historial. Sin sitio
     * activo la cola espera a que se active, no a la tarea.
     *
     * @param SitePublisher $publisher
     * @param array<int,array{id:string,kind:string,name:string,origin:string,since:int,readyIn:int,running:bool,who:array{id:int,username:string}|null,restores:string|null}> $queue SitePublisher::pending(), leída antes que el historial
     * @param array<int,array<string,mixed>> $history SitePublisher::history()
     * @return array{pending:array<int,array{name:string,detail:string}>,stale:bool,scheduleLine:string,latest:string}
     */
    private static function state(SitePublisher $publisher, array $queue, array $history): array
    {
        $hasSite = PublicSite::activeSite() !== null;
        $isStale = $hasSite && $publisher->isStale();
        $dates = array_column($history, 'date', 'id');
        $pending = [];
        foreach ($queue as $item) {
            $detail = match (true) {
                $item['running'] => __(self::LANG_GROUP, 'Se está comprobando y publicando'),
                !$hasSite => __(self::LANG_GROUP, 'Espera a que haya un sitio público activo'),
                $item['readyIn'] > 0 => sprintf(__(self::LANG_GROUP, 'Se recoge cuando lleve un minuto sin cambios: faltan %d s'), $item['readyIn']),
                $isStale => sprintf(__(self::LANG_GROUP, 'En cola desde el %s'), self::dateText($item['since'])),
                default => sprintf(__(self::LANG_GROUP, 'En cola desde el %s: se comprueba en el próximo minuto'), self::dateText($item['since'])),
            };
            $pending[] = [
                'name' => $item['kind'] === SitePublisher::KIND_RESTORE
                    ? sprintf(__(self::LANG_GROUP, 'Volver a la versión del %s'), self::versionDate((string) $item['restores'], $dates))
                    : $item['name'],
                'detail' => implode(' · ', array_filter([
                    $item['kind'] === SitePublisher::KIND_RESTORE ? '' : self::originText($item['origin']),
                    $item['who']['username'] ?? '',
                    $detail,
                ], fn (string $part): bool => $part !== '')),
            ];
        }
        return [
            'pending' => $pending,
            'stale' => $isStale,
            'scheduleLine' => $isStale ? self::scheduleLine() : '',
            'latest' => (string) ($history[0]['id'] ?? ''),
        ];
    }

    /**
     * @param string $origin SitePublisher::ORIGIN_*
     * @return string
     */
    private static function originText(string $origin): string
    {
        return match ($origin) {
            SitePublisher::ORIGIN_PANEL => __(self::LANG_GROUP, 'Desde el panel'),
            SitePublisher::ORIGIN_RESTORE => __(self::LANG_GROUP, 'Vuelta a una versión'),
            SitePublisher::ORIGIN_INITIAL => __(self::LANG_GROUP, 'El sitio que había antes de la primera publicación'),
            default => __(self::LANG_GROUP, 'Desde la carpeta'),
        };
    }

    /**
     * La fecha de una versión: la de su entrada o, si ya salió del historial, la que lleva su id; '' si no se entiende.
     *
     * @param string $id
     * @param array<string,string> $dates Id => fecha, del historial
     * @return string
     */
    private static function versionDate(string $id, array $dates): string
    {
        $fromID = \DateTimeImmutable::createFromFormat('YmdHis', substr($id, 0, 14));
        return isset($dates[$id]) ? self::dateText($dates[$id]) : ($fromID !== false ? self::dateText($fromID->getTimestamp()) : '');
    }

    /**
     * Una entrada del historial para la vista. Sin escapar: escapa la vista.
     *
     * @param array{id:string,date:string,origin:string,name:string,who:array{id:int,username:string}|null,restores:string|null,result:string,changes:array{first:bool,added:string[],changed:string[],removed:string[],counts:array{added:int,changed:int,removed:int}}|null,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,moreProblems:int,restorable:bool,downloadable:bool} $entry
     * @param array<string,string> $dates Id => fecha, del historial
     * @param string|null $installedID SitePublisher::installedID()
     * @return array{id:string,date:string,facts:string[],result:string,isInitial:bool,isInstalled:bool,changes:array<string,array{paths:string[],count:int}>,problems:array<int,array{where:string,message:string,fix:string}>,moreProblems:int,restorable:bool,downloadURL:string}
     */
    private static function historyRow(array $entry, array $dates = [], ?string $installedID = null): array
    {
        $version = $entry['restores'] !== null ? self::versionDate($entry['restores'], $dates) : '';
        $changes = [];
        $compared = $entry['changes'];
        if ($compared !== null) {
            foreach (['added', 'changed', 'removed'] as $kind) {
                if ($compared['counts'][$kind] > 0) {
                    $changes[$kind] = ['paths' => $compared[$kind], 'count' => $compared['counts'][$kind]];
                }
            }
        }
        $isInitial = $entry['origin'] === SitePublisher::ORIGIN_INITIAL;
        return [
            'id' => $entry['id'],
            'date' => self::dateText($entry['date']),
            'facts' => array_values(array_filter([
                $version !== '' ? sprintf(__(self::LANG_GROUP, 'Vuelta a la versión del %s'), $version) : self::originText($entry['origin']),
                $entry['name'],
                $entry['who']['username'] ?? '',
            ], fn (string $fact): bool => $fact !== '')),
            'result' => $entry['result'],
            'isInitial' => $isInitial,
            'isInstalled' => $entry['id'] === $installedID,
            'changes' => $changes,
            'problems' => array_map(fn (array $problem): array => [
                'where' => $problem['file'] !== '' && $problem['line'] > 0 ? "{$problem['file']}:{$problem['line']}" : $problem['file'],
                'message' => $problem['message'],
                'fix' => $problem['fix'],
            ], $entry['problems']),
            'moreProblems' => $entry['moreProblems'],
            'restorable' => $entry['restorable'],
            'downloadURL' => $entry['downloadable'] ? (string) self::routeName('export', ['id' => $entry['id']]) : '',
        ];
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $startRoute = (last_char($group->getGroupSegment()) == '/' ? '' : '/') . self::$URLDirectory;

        $group->register([
            new Route("{$startRoute}[/]", self::class . ':view', self::$baseRouteName . '-view', 'GET', true, null, self::ALLOWED),
            new Route("{$startRoute}/upload[/]", self::class . ':upload', self::$baseRouteName . '-upload', 'POST', true, null, self::ALLOWED),
            new Route("{$startRoute}/restore[/]", self::class . ':restore', self::$baseRouteName . '-restore', 'POST', true, null, self::ALLOWED),
            new Route("{$startRoute}/status[/]", self::class . ':ajaxStatus', self::$baseRouteName . '-ajax-status', 'GET', true, null, self::ALLOWED),
            new Route("{$startRoute}/export/{id}[/]", self::class . ':export', self::$baseRouteName . '-export', 'GET', true, null, self::ALLOWED),
        ]);

        $group->addMiddleware(function (Request $request, $handler) {
            return (new DefaultAccessControlModules(self::$baseRouteName . '-', function (string $name, array $params) {
                return self::routeName($name, $params);
            }))->getResponse($request, $handler);
        });

        return $group;
    }
}
