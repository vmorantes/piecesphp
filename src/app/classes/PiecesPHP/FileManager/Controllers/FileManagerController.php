<?php

/**
 * FileManagerController.php
 */

namespace PiecesPHP\FileManager\Controllers;

use elFinder;
use elFinderConnector;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\FileManager\FileManagerLang;
use PiecesPHP\FileManager\FileManagerRoutes;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;

/**
 * FileManagerController.
 *
 * @package     PiecesPHP\FileManager\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 */
class FileManagerController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'filemanager';
    /**
     * @var string
     */
    protected static $baseRouteName = 'filemanager-admin';
    /**
     * @var string
     */
    protected static $title = 'Gestor de archivos';

    /**
     * @var HelperController
     */
    protected $helpController = null;

    const BASE_VIEW_DIR = '';
    const BASE_JS_DIR = 'js';
    const BASE_CSS_DIR = 'css';
    const LANG_GROUP = FileManagerLang::LANG_GROUP;

    /**
     * Extensiones que un servidor web puede EJECUTAR o INTERPRETAR: el gestor las rechaza en cualquier posición.
     * Por nombre y no por tipo: un `shell.php` con cabecera de imagen pasa cualquier filtro de contenido.
     */
    //Las de PHP, las mismas que niega el .htaccess de las subidas (ProtectedUploads::SERVER_SCRIPT_EXTENSIONS, H284).
    const NOT_ACCEPTED_EXTENSIONS = [
        'php', 'php0', 'php1', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'php9', 'phtml', 'phtm', 'phps', 'phar', 'pht',
        'cgi', 'fcgi', 'asp', 'aspx', 'jsp', 'jspx', 'shtml', 'shtm', 'htaccess', 'htpasswd', 'var', 'asis', 'map',
    ];

    /**
     * Lo único que se sube por la ruta del editor, que abren todos los tipos de usuario: una lista cerrada por MIME
     * detectado, así que un `.jpg` con otro contenido queda fuera. `audio/x-wav` es como el sistema detecta un `.wav`.
     */
    const EDITOR_UPLOAD_ALLOWED = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'application/pdf',
        'text/plain',
        'text/csv',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'video/mp4',
        'video/webm',
        'audio/mpeg',
        'audio/ogg',
        'audio/wav',
        'audio/x-wav',
    ];

    //Lista CERRADA de extensiones del editor, una por tipo de EDITOR_UPLOAD_ALLOWED: ninguna que el servidor web sirva como documento activo.
    const EDITOR_ACCEPTED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods',
        'mp4', 'webm', 'mp3', 'ogg', 'wav',
    ];

    /**
     * Los comandos que la ruta del editor no necesita: escriben contenido sin pasar por la lista de subida. `edit` guarda
     * con `put`: encendido, sería un botón que falla al guardar.
     */
    const EDITOR_DISABLED_COMMANDS = [
        'chmod',
        'extract',
        'archive',
        'mkfile',
        'put',
        'edit',
    ];

    //Listas CERRADAS de lo que cada conector ejecuta: un comando que traiga una versión nueva de elFinder queda fuera hasta escribirlo aquí.
    const SCREEN_ALLOWED_COMMANDS = [
        'open',
        'parents',
        'tree',
        'subdirs',
        'ls',
        'info',
        'tmb',
        'dim',
        'size',
        'file',
        'get',
        'search',
        'upload',
        'mkdir',
        'mkfile',
        'rename',
        'paste',
        'duplicate',
        'resize',
        'rm',
        'archive',
        'extract',
        'zipdl',
        'put',
        'abort',
    ];

    const EDITOR_ALLOWED_COMMANDS = [
        'open',
        'parents',
        'tree',
        'subdirs',
        'ls',
        'info',
        'tmb',
        'dim',
        'size',
        'file',
        'get',
        'search',
        'upload',
        'mkdir',
        'rename',
        'paste',
        'duplicate',
        'resize',
        'rm',
        'zipdl',
        'abort',
    ];

    //Desde el editor, quien no tiene la pantalla del gestor sube y elige, nada más: no crea carpetas, ni renombra, ni mueve, ni borra.
    const EDITOR_CONTRIBUTOR_COMMANDS = [
        'open',
        'parents',
        'tree',
        'subdirs',
        'ls',
        'info',
        'tmb',
        'dim',
        'size',
        'file',
        'get',
        'search',
        'upload',
        'zipdl',
        'abort',
    ];

    //Los tipos que tienen la pantalla del gestor: los roles de sus rutas, que valen también con la pantalla apagada.
    const SCREEN_ROLES = [
        UsersModel::TYPE_USER_ROOT,
    ];

    public function __construct()
    {
        parent::__construct();

        self::$title = __(self::LANG_GROUP, self::$title);

        $this->model = null;
        set_title(self::$title);

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());
        $this->setInstanceViewDir(__DIR__ . '/../Views/');

    }

    /**
     * @return void
     */
    public function fileManager()
    {

        $backLink = \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName('');
        $configurationRoute = self::routeName('filemanager-configuration');

        $title = self::$title;

        $data = [];
        $data['langGroup'] = self::LANG_GROUP;
        $data['backLink'] = $backLink;
        $data['configurationRoute'] = $configurationRoute;
        $data['title'] = $title;
        $data['breadcrumbs'] = [
            __(ADMIN_MENU_LANG_GROUP, 'Inicio') => [
                'url' => $backLink,
            ],
            $title,
        ];

        import_elfinder();
        import_jqueryui();

        set_custom_assets([
            FileManagerRoutes::staticRoute(self::BASE_CSS_DIR . '/elfinder-theme.css'),
        ], 'css');
        set_custom_assets([
            FileManagerRoutes::staticRoute(self::BASE_JS_DIR . '/file-manager.js'),
        ], 'js');

        $this->helpController->render('panel/layout/header');
        self::view('file-manager', $data);
        $this->helpController->render('panel/layout/footer');

    }

    /**
     * @return void
     */
    public function fileManagerRichEditor()
    {

        $backLink = \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName('');
        $configurationRoute = self::routeName('filemanager-configuration-rich-editor');

        $title = self::$title;

        $data = [];
        $data['langGroup'] = self::LANG_GROUP;
        $data['backLink'] = $backLink;
        $data['configurationRoute'] = $configurationRoute;
        $data['title'] = $title;

        import_elfinder();
        import_jqueryui();

        set_custom_assets([
            FileManagerRoutes::staticRoute(self::BASE_CSS_DIR . '/elfinder-theme.css'),
        ], 'css');
        set_custom_assets([
            FileManagerRoutes::staticRoute(self::BASE_JS_DIR . '/file-manager-rich-editor.js'),
        ], 'js');

        $this->helpController->render('panel/layout/header-no-sidebar', [
            'noTopBar' => true,
        ]);
        self::view('file-manager-rich-editor', $data);
        $this->helpController->render('panel/layout/footer-no-sidebar');

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function fileManagerConfiguration(Request $request, Response $response)
    {

        $dirs = [
            [
                'alias' => __(self::LANG_GROUP, 'Archivos'),
                'relativePath' => 'files',
            ],
            [
                'alias' => __(self::LANG_GROUP, 'Documentos (Editor de texto)'),
                'relativePath' => 'documents',
                'trashHash' => 't2_Lw',
                'uploadDeny' => [],
                'uploadAllow' => ['all'],
            ],
            [
                'alias' => __(self::LANG_GROUP, 'Cargas'),
                'relativePath' => 'statics/uploads',
                'withBasePath' => false,
            ],
            [
                'alias' => __(self::LANG_GROUP, 'Temporales'),
                'relativePath' => 'tmp',
                'withBasePath' => false,
            ],
        ];
        $trashes = [
            [
                'id' => '1',
                'relativePath' => '.trash',
            ],
            [
                'id' => '2',
                'relativePath' => '.trash-documents',
                'alias' => __(self::LANG_GROUP, 'Papelera (Documentos - Editor de texto)'),
                'uploadDeny' => [],
                'uploadAllow' => ['all'],
            ],
        ];

        $opts = [
            'roots' => self::structureOptions($dirs, $trashes),
        ];

        //Montar los volúmenes ya lee la petición: la construcción va dentro del respaldo.
        $outputLevel = ob_get_level();
        try {
            $elFinder = new elFinder($opts);
            $connector = new elFinderConnector($elFinder);
            self::allowOnlyCommands($elFinder, self::SCREEN_ALLOWED_COMMANDS);
            self::rejectDuplicateSuffix($elFinder);
            if (self::isMalformedRequest($request)) {
                return $response->withJson(['error' => [elFinder::ERROR_UNKNOWN_CMD]]);
            }
            $connector->run();
        } catch (\TypeError|\ValueError $e) {
            //Respaldo de isMalformedRequest(): un parámetro con otra forma que la esperada. Con la salida empezada, no se tapa.
            if (headers_sent()) {
                throw $e;
            }
            self::releaseElFinderState($outputLevel);
            return $response->withJson(['error' => [elFinder::ERROR_UNKNOWN_CMD]]);
        }

        return $response;

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function fileManagerConfigurationRichEditor(Request $request, Response $response)
    {

        $allowedCommands = self::editorAllowedCommands(getLoggedFrameworkUserOrFail()->type);
        //Lo que el conector no atiende tampoco se ofrece: elFinder no pinta sus botones ni sus entradas del menú.
        $disabled = array_values(array_unique(array_merge(self::EDITOR_DISABLED_COMMANDS, array_diff(self::EDITOR_ALLOWED_COMMANDS, $allowedCommands))));
        //Copiar solo sirve para pegar, y en la papelera es «Restaurar» (mkdir y paste): sin ellos, tampoco se ofrece.
        if (!in_array('paste', $allowedCommands, true)) {
            $disabled[] = 'copy';
        }
        $restricted = [
            'uploadDeny' => ['all'],
            'uploadAllow' => self::EDITOR_UPLOAD_ALLOWED,
            'uploadOrder' => ['deny', 'allow'],
            //Un nombre repetido se guarda con otro nombre, al subir y al pegar: desde el editor no se reemplaza un archivo.
            'uploadOverwrite' => false,
            'copyOverwrite' => false,
            'disabled' => $disabled,
            'acceptedName' => self::editorAcceptedNamePattern(),
            //Las carpetas no llevan extensión: siguen con el patrón común, que elFinder aplica a mkdir y a las carpetas pegadas.
            'acceptedDirname' => self::acceptedNamePattern(),
        ];
        $dirs = [
            [
                'alias' => __(self::LANG_GROUP, 'Documentos'),
                'relativePath' => 'documents',
                'trashHash' => 't2_Lw',
            ] + $restricted,
        ];
        $trashes = [
            [
                'id' => '2',
                'relativePath' => '.trash-documents',
                'alias' => __(self::LANG_GROUP, 'Papelera (Documentos)'),
                //La papelera conserva lo que su driver deshabilita, además de lo que el editor apaga.
                'disabled' => array_values(array_unique(array_merge($disabled, self::trashDriverDisabledCommands()))),
            ] + $restricted,
        ];

        $opts = [
            'roots' => self::structureOptions($dirs, $trashes),
            //Un editor de texto no trae archivos de otro servidor: lo suyo se sube desde el equipo.
            'urlUploadFilter' => fn (): bool => false,
        ];

        //Montar los volúmenes ya lee la petición: la construcción va dentro del respaldo.
        $outputLevel = ob_get_level();
        try {
            $elFinder = new elFinder($opts);
            $connector = new elFinderConnector($elFinder);
            self::allowOnlyCommands($elFinder, $allowedCommands);
            self::rejectDuplicateSuffix($elFinder);
            self::rejectUploadFromAddress($elFinder);
            self::rejectReplace($elFinder);
            if (self::isMalformedRequest($request)) {
                return $response->withJson(['error' => [elFinder::ERROR_UNKNOWN_CMD]]);
            }
            $connector->run();
        } catch (\TypeError|\ValueError $e) {
            //Respaldo de isMalformedRequest(): un parámetro con otra forma que la esperada. Con la salida empezada, no se tapa.
            if (headers_sent()) {
                throw $e;
            }
            self::releaseElFinderState($outputLevel);
            return $response->withJson(['error' => [elFinder::ERROR_UNKNOWN_CMD]]);
        }

        return $response;

    }

    /**
     * Lo que el conector del editor atiende a un tipo de usuario: todo, si tiene la pantalla del gestor; si no, subir y
     * elegir. Solo un entero (o sus dígitos) cuenta: un nulo o un texto convertido daría 0, que es root.
     *
     * @param mixed $userType
     * @return string[]
     */
    public static function editorAllowedCommands(mixed $userType): array
    {
        $type = is_string($userType) && preg_match('/^\d+$/D', $userType) === 1 ? (int) $userType : $userType;
        return is_int($type) && in_array($type, self::SCREEN_ROLES, true) ? self::EDITOR_ALLOWED_COMMANDS : self::EDITOR_CONTRIBUTOR_COMMANDS;
    }

    /**
     * Deja la petición como estaba antes de elFinder cuando este se corta a medias: su manejador de errores y las
     * cabeceras que ya puso para servir un archivo.
     *
     * @param int $outputLevel Los búferes de salida abiertos antes de elFinder
     * @return void
     */
    private static function releaseElFinderState(int $outputLevel): void
    {
        //elFinder vacía TODOS los búferes antes de servir un archivo, también los del framework, que luego los cierra.
        while (ob_get_level() < $outputLevel) {
            ob_start();
        }
        //Solo se retira el manejador de elFinder; si el activo es otro (el del framework), se queda.
        for ($i = 0; $i < 3; $i++) {
            $current = set_error_handler(static fn (): bool => false);
            restore_error_handler();
            if ($current !== 'elFinder::phpErrorHandler') {
                break;
            }
            restore_error_handler();
        }
        //Las cabeceras de un archivo a medio servir no van con la respuesta de error, y esta no se guarda en caché.
        foreach (['Content-Length', 'Content-Disposition', 'Content-Transfer-Encoding', 'Content-Range', 'Accept-Ranges', 'Last-Modified', 'Connection', 'Cache-Control', 'Expires', 'Pragma'] as $name) {
            header_remove($name);
        }
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
    }

    /**
     * Restringe el conector a una lista cerrada de comandos.
     *
     * Se engancha a `*.pre` de elFinder, que llega con el comando ya resuelto (de la consulta, del cuerpo, del cuerpo
     * crudo o de la ruta): lo que no está en la lista responde como un comando desconocido, sin ejecutarse.
     *
     * Antes corren las comprobaciones del conector (comando, CSRF, argumentos) y `abort` y el `reqid` de `exec()`: lo que
     * deba frenarse antes va en `isMalformedRequest()`.
     *
     * @param elFinder $elFinder
     * @param string[] $allowed
     * @return void
     */
    private static function allowOnlyCommands(elFinder $elFinder, array $allowed): void
    {
        $elFinder->bind('*.pre', function (string $cmd) use ($elFinder, $allowed): ?array {
            if (in_array($cmd, $allowed, true)) {
                return null;
            }
            return [
                'preventexec' => true,
                'results' => [
                    'error' => $elFinder->error(elFinder::ERROR_UNKNOWN_CMD),
                ],
            ];
        });
    }

    /**
     * `duplicate` solo con el sufijo de elFinder: uno propio se rechaza como nombre no válido, sin ejecutarse. El cliente
     * no lo manda.
     *
     * @param elFinder $elFinder
     * @return void
     */
    private static function rejectDuplicateSuffix(elFinder $elFinder): void
    {
        $elFinder->bind('duplicate.pre', function (string $cmd, array &$args) use ($elFinder): ?array {
            //El mismo criterio que elFinder::duplicate(): lo que él usaría como sufijo, aquí se rechaza.
            if (empty($args['suffix'])) {
                return null;
            }
            return [
                'preventexec' => true,
                'results' => [
                    'error' => $elFinder->error(elFinder::ERROR_INVALID_NAME),
                ],
            ];
        });
    }

    /**
     * En el editor, `upload` solo con archivos del equipo: una subida por dirección se rechaza sin ejecutarse. Siguen la
     * subida normal, la de trozos (`chunk`) y las de `data:`, que no salen del servidor.
     *
     * @param elFinder $elFinder
     * @return void
     */
    private static function rejectUploadFromAddress(elFinder $elFinder): void
    {
        $elFinder->bind('upload.pre', function (string $cmd, array &$args) use ($elFinder): ?array {
            $files = $args['FILES']['upload'] ?? null;
            $addresses = $args['upload'] ?? null;
            if (!empty($files) || !empty($args['chunk']) || !is_array($addresses)) {
                return null;
            }
            foreach ($addresses as $address) {
                if (!is_string($address) || !str_starts_with($address, 'data:')) {
                    return [
                        'preventexec' => true,
                        'results' => [
                            'error' => $elFinder->error(elFinder::ERROR_UPLOAD, elFinder::ERROR_PERM_DENIED),
                        ],
                    ];
                }
            }
            return null;
        });
    }

    /**
     * En el editor, ni `upload` ni `paste` reemplazan: se vacían `renames` y `hashes`, con los que elFinder apartaría el
     * archivo existente, y en `upload` se fuerza `overwrite` a 0. Se vacían en vez de rechazar: sigue, con otro nombre.
     *
     * @param elFinder $elFinder
     * @return void
     */
    private static function rejectReplace(elFinder $elFinder): void
    {
        $elFinder->bind('upload.pre paste.pre', function (string $cmd, array &$args): ?array {
            //elFinder lee `overwrite` del cliente y, si no es '', sustituye la opción del volumen.
            if ($cmd === 'upload') {
                $args['overwrite'] = '0';
            }
            $args['renames'] = false;
            $args['hashes'] = false;
            return null;
        });
    }

    /**
     * Si la petición trae `cmd`, `reqid` o `cpath` con otra forma que la que manda el cliente: `cmd` y `cpath`, cadenas
     * (`cpath` sin caracteres de control); `reqid`, dígitos hexadecimales, también en la cabecera `X-elFinderReqid`.
     *
     * Mira lo que lee el conector (`$_GET`, `$_POST`, el cuerpo crudo) y lo que analiza el enrutador. `PATH_INFO` la cierra
     * el enrutador; si un día la ruta admite segmentos, elFinder los pasa a `$_GET` y se miran aquí.
     *
     * @param Request $request
     * @return bool
     */
    private static function isMalformedRequest(Request $request): bool
    {
        $raw = [];
        foreach (explode('&', (string) $request->getBody()) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $key = rawurldecode($key);
            //El conector lee `nombre[...]` del cuerpo crudo como una lista.
            if (preg_match('/^(.+?)\[([^\[\]]*)\]$/', $key, $m) === 1) {
                $raw[$m[1]] = [rawurldecode($value)];
            } elseif ($key !== '') {
                $raw[$key] = rawurldecode($value);
            }
        }
        $parsed = $request->getParsedBody();
        $sources = [$_GET, $_POST, $request->getQueryParams(), is_array($parsed) ? $parsed : [], $raw];
        $reqidHeader = $request->getHeaderLine('X-elFinderReqid');
        if ($reqidHeader !== '') {
            $sources[] = ['reqid' => $reqidHeader];
        }
        foreach ($sources as $source) {
            if (array_key_exists('cmd', $source) && !is_string($source['cmd'])) {
                return true;
            }
            if (array_key_exists('reqid', $source) && (!is_string($source['reqid']) || preg_match('/^[0-9a-f]*$/iD', $source['reqid']) !== 1)) {
                return true;
            }
            if (array_key_exists('cpath', $source) && (!is_string($source['cpath']) || preg_match('/[\x00-\x1F\x7F]/', $source['cpath']) === 1)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Los comandos que el driver `Trash` de elFinder deshabilita por omisión.
     *
     * @return string[]
     */
    private static function trashDriverDisabledCommands(): array
    {
        $options = (new \ReflectionProperty(\elFinderVolumeTrash::class, 'options'))->getValue(new \elFinderVolumeTrash());
        $disabled = is_array($options) ? ($options['disabled'] ?? []) : [];
        return is_array($disabled) ? array_values(array_filter($disabled, 'is_string')) : [];
    }

    /**
     * El patrón de `acceptedName` de los volúmenes de subida del gestor.
     *
     * Declarar la opción SUSTITUYE la del driver local, que es distinta en cada plataforma, así
     * que el juego de caracteres prohibidos se arma desde `DIRECTORY_SEPARATOR`: sin esto,
     * Windows perdería `\ : * ? " < > |`. Y las extensiones se rechazan en CUALQUIER posición
     * del nombre, porque un servidor con `AddHandler` ejecuta `shell.php.jpg`.
     *
     * @return string
     */
    public static function acceptedNamePattern(): string
    {
        $extensions = array_map(fn (string $e): string => preg_quote($e, '/'), self::NOT_ACCEPTED_EXTENSIONS);
        $extensions = implode('|', $extensions);
        $forbidden = DIRECTORY_SEPARATOR === '/' ? '\/\x00' : '\/\x00\\\:*?"<>|';
        return '/^(?![\.' . $forbidden . '])(?!.*\.(?:' . $extensions . ')(?:\.|$))[^' . $forbidden . ']+$/i';
    }

    /**
     * El patrón de `acceptedName` de los volúmenes del editor: el común, y además el nombre tiene que terminar en una
     * extensión de `EDITOR_ACCEPTED_EXTENSIONS`.
     *
     * elFinder lo aplica al subir, renombrar y pegar desde otro volumen (la papelera); las carpetas van por `acceptedDirname`.
     *
     * @return string
     */
    public static function editorAcceptedNamePattern(): string
    {
        $allowed = implode('|', array_map(fn (string $e): string => preg_quote($e, '/'), self::EDITOR_ACCEPTED_EXTENSIONS));
        //D: sin él, `$` casa antes de un salto de línea final y la extensión real sería otra.
        return '/^(?=.*\.(?:' . $allowed . ')$)' . substr(self::acceptedNamePattern(), 2) . 'D';
    }

    /**
     * @param array $dirs
     * @param array $trashes
     * @param string $base
     * @return array
     */
    public static function structureOptions(array $dirs, array $trashes, string $base = 'statics/filemanager')
    {

        //https://github.com/Studio-42/elFinder/wiki/Connector-configuration-options

        $basePath = basepath($base);

        $createOrder = [
            $basePath,
        ];

        $accessControlDefault = self::class . '::accessElFinderHandler';

        $options = [];

        foreach ($dirs as $i) {

            $expectedOptions = [
                'driver' => 'LocalFileSystem',
                'trashHash' => 't1_Lw',
                'winHashFix' => DIRECTORY_SEPARATOR !== '/',
                'uploadDeny' => [],
                'uploadAllow' => ['all'],
                'uploadOrder' => [
                    'deny',
                    'allow',
                ],
                'accessControl' => $accessControlDefault,
                'acceptedName' => self::acceptedNamePattern(),
                //Lo privado lleva el sufijo en disco: elFinder no deja renombrarlo, moverlo ni quitárselo.
                'attributes' => [
                    [
                        'pattern' => '/' . preg_quote(\PiecesPHP\Core\Statics\ProtectedUploads::suffix(), '/') . '$/',
                        'read' => true,
                        'write' => false,
                        'locked' => true,
                    ],
                ],
            ];

            foreach ($expectedOptions as $expectedOption => $defaultOptionValue) {
                if (!isset($i[$expectedOption])) {
                    if ($defaultOptionValue !== 'NO_VALUE') {
                        $i[$expectedOption] = $defaultOptionValue;
                    }
                }
            }

            $withBasePath = isset($i['withBasePath']) ? $i['withBasePath'] === true : true;

            $i['path'] = $withBasePath ? basepath("{$base}/{$i['relativePath']}") : basepath("{$i['relativePath']}");
            $i['URL'] = $withBasePath ? baseurl("{$base}/{$i['relativePath']}") : baseurl("{$i['relativePath']}");

            $createOrder[] = $i['path'];

            $options[] = $i;

        }

        foreach ($trashes as $i) {

            $expectedOptions = [
                'driver' => 'Trash',
                'winHashFix' => DIRECTORY_SEPARATOR !== '/',
                'uploadDeny' => [],
                'uploadAllow' => ['all'],
                'uploadOrder' => [
                    'deny',
                    'allow',
                ],
                'accessControl' => $accessControlDefault,
            ];

            foreach ($expectedOptions as $expectedOption => $defaultOptionValue) {
                if (!isset($i[$expectedOption])) {
                    if ($defaultOptionValue !== 'NO_VALUE') {
                        $i[$expectedOption] = $defaultOptionValue;
                    }
                }
            }

            $withBasePath = isset($i['withBasePath']) ? $i['withBasePath'] === true : true;

            $i['path'] = $withBasePath ? basepath("{$base}/{$i['relativePath']}") : basepath("{$i['relativePath']}");
            $i['tmbURL'] = $withBasePath ? baseurl("{$base}/{$i['relativePath']}/.tmb") : baseurl("{$i['relativePath']}/.tmb");

            $createOrder[] = $i['path'];

            $options[] = $i;

        }

        $removeKeys = [
            'relativePath',
            'withBasePath',
            'permissions',
        ];
        foreach ($options as $k => $i) {
            foreach ($i as $ik => $j) {
                if (in_array($ik, $removeKeys)) {
                    unset($options[$k][$ik]);
                }
            }
        }
        foreach ($createOrder as $iPath) {
            if (!file_exists($iPath)) {
                //RETORNO-IGNORADO: si no se pudo, avisa, y elFinder no monta ese volumen.
                InheritedDirectory::createOrWarn($iPath);
            }
        }
        foreach ($options as $k => $i) {
            $options[$k] += self::volumeModes($i['path']);
        }

        //Lo que se sube aquí se sirve por su URL: un SVG o un HTML no puede ejecutarse en nuestro origen.
        if (!\PiecesPHP\Core\Statics\ProtectedUploads::writeDenyHtaccess($basePath)) {
            log_soft_error('El .htaccess de statics/filemanager no se pudo escribir: lo subido al gestor se sirve sin sandbox.');
        }

        return $options;

    }

    /**
     * Los modos con los que elFinder crea dentro de un volumen, copiados de su carpeta: sin ellos usa los suyos (0777 en las
     * miniaturas). Vacío si la carpeta no se puede leer.
     *
     * @param string $path
     * @return array{dirMode?:int,tmbPathMode?:int,fileMode?:int}
     */
    public static function volumeModes(string $path): array
    {
        $directoryMode = is_dir($path) ? InheritedDirectory::modeInside($path) : null;
        if ($directoryMode === null) {
            return [];
        }
        return ['dirMode' => $directoryMode, 'tmbPathMode' => $directoryMode, 'fileMode' => $directoryMode & 0664];
    }

    /**
     * Simple function to demonstrate how to control file access using "accessControl" callback.
     * This method will disable accessing files/folders starting from '.' (dot)
     *
     * @param  string    $attr    attribute name (read|write|locked|hidden)
     * @param  string    $path    absolute file path
     * @param  string    $data    value of volume option `accessControlData`
     * @param  object    $volume  elFinder volume driver object
     * @param  bool|null $isDir   path is directory (true: directory, false: file, null: unknown)
     * @param  string    $relpath file path relative to volume root directory started with directory separator
     * @return bool|null
     **/
    public static function accessElFinderHandler($attr, $path, $data, $volume, $isDir, $relpath)
    {
        $basename = basename($path);
        return $basename[0] === '.' // if file/folder begins with '.' (dot)
            && strlen($relpath) !== 1// but with out volume root
            ? !($attr == 'read' || $attr == 'write') // set read+write to false, other (locked+hidden) set to true
            : null; // else elFinder decide it itself
    }

    /**
     * @param string $name
     * @param array $data
     * @param bool $mode
     * @param bool $format
     * @return void|string
     */
    public static function view(string $name, array $data = [], bool $mode = true, bool $format = true)
    {
        $name = trim(self::BASE_VIEW_DIR . '/' . trim($name, '/'), '/');
        return (new FileManagerController)->render($name, $data, $mode, $format);
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $routes = [];

        $groupSegmentURL = $group->getGroupSegment();

        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = ($lastIsBar ? '' : '/') . self::$URLDirectory;

        $classname = self::class;

        /**
         * @var int[]
         */
        $allRoles = UserTypes::codes();

        $totalManagement = self::SCREEN_ROLES;
        $richEditorManagement = $allRoles;

        //──── GET ───────────────────────────────────────────────────────────────────────────────
        //HTML
        if (FileManagerRoutes::FILE_MANAGER_ENABLE) {
            $routes[] = new Route( //Vista del listado
                "{$startRoute}[/]",
                $classname . ':fileManager',
                self::$baseRouteName . '-filemanager',
                'GET',
                true,
                null,
                $totalManagement
            );
        }
        if (FileManagerRoutes::RICH_EDITOR_ENABLE) {
            $routes[] = new Route( //Vista del listado
                "{$startRoute}/rich-editor[/]",
                $classname . ':fileManagerRichEditor',
                self::$baseRouteName . '-filemanager-rich-editor',
                'GET',
                true,
                null,
                $richEditorManagement
            );
        }
        //JSON
        if (FileManagerRoutes::FILE_MANAGER_ENABLE) {
            $routes[] = new Route(
                "{$startRoute}/configuration[/]",
                $classname . ':fileManagerConfiguration',
                self::$baseRouteName . '-filemanager-configuration',
                'GET|POST',
                true,
                null,
                $totalManagement
            );
        }
        if (FileManagerRoutes::RICH_EDITOR_ENABLE) {
            $routes[] = new Route(
                "{$startRoute}/rich-editor/configuration[/]",
                $classname . ':fileManagerConfigurationRichEditor',
                self::$baseRouteName . '-filemanager-configuration-rich-editor',
                'GET|POST',
                true,
                null,
                $richEditorManagement
            );
        }

        $group->register($routes);

        return $group;
    }

    /**
     * Verificar si una ruta es permitida y determinar pasos para permitirla o no
     *
     * PUNTO DE VARIACIÓN DEL MÓDULO. Aquí, y en ningún otro sitio, van las reglas de negocio
     * que oculten una ruta que los roles SÍ permiten. Está vacío a propósito: es la plantilla,
     * y su presencia dice dónde se escribe la regla el día que aparezca.
     *
     * Devolver `false` ESTRECHA lo que ya concedieron los roles; nunca ensancha. `routeName()`
     * llama a este método SIEMPRE, y `allowedRoute()` no hace más que preguntarle a
     * `routeName()` si devolvió cadena.
     *
     * @param string $name
     * @param string $route
     * @param array $params
     * @return bool
     */
    protected static function _allowedRoute(string $name, string $route, array $params = [])
    {
        return true;
    }
}
