<?php

/**
 * AdminPanelController.php
 */

namespace PiecesPHP\AdminPanel\Controllers;

use News\Controllers\NewsController;
use PiecesPHP\AdminPanel\DashboardCardRegistry;
use PiecesPHP\AdminPanel\HomeDestinationRegistry;
use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\Http\Utf8InputMiddleware;
use PiecesPHP\Core\InstalledPackages;
use PiecesPHP\Core\Mailer;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Statics\ServerStatics;
use PiecesPHP\Core\Utilities\OsTicket\OsTicketAPI;
use PiecesPHP\Core\Utilities\ReturnTypes\Operation;
use PiecesPHP\Core\Utilities\ReturnTypes\ResultOperations;
use PiecesPHP\CSSVariables;
use PiecesPHP\MailCatalog\Definitions\SupportTicketMail;
use PiecesPHP\MailCatalog\MailCatalog;
use PiecesPHP\Notifications\NotificationsRoutes;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\ORM\AvatarModel;
use PiecesPHP\UserSystem\ORM\TicketsLogModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;
use Publications\Controllers\PublicationsController;
use \PiecesPHP\Core\Routing\RequestRoute as Request;
use \PiecesPHP\Core\Routing\ResponseRoute as Response;

/**
 * AdminPanelController.
 *
 * Controlador del panel administrativo
 *
 * @package     App\Controller
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 */
class AdminPanelController extends BaseController
{

    /**
     * Las tres vistas propias de este armazón viven en el módulo, y las pide ESTE ayudante, que
     * lleva el directorio del módulo. En `$this` no puede ir: lo heredarían las 42 clases que
     * extienden de aquí, y las trece que no fijan el suyo buscarían TODAS sus vistas en este
     * módulo. Medido el 2026-09-26: dos pantallas en HTTP 500 y ninguna puerta lo vio.
     *
     * Se tipa por el ancestro común porque el árbol tiene 23 clases `HelperController` distintas y
     * ninguna es covariante con otra: con un tipo concreto, 31 errores de PHPStan.
     *
     * @var BaseController
     */
    protected $moduleViews = null;

    //Va el último de los controladores del sistema: sus hijos sin trait propio heredarían el prefijo «admin».
    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $baseRouteName = 'admin';

    /**
     * Usuario logueado
     *
     * @var \stdClass
     */
    protected $user = null;

    /**
     * @var \PiecesPHP\Core\BaseModel
     */
    protected $modelUsers;

    const ADMIN_LANG_GROUP = 'adminZone';

    /**
     * El modo de color del panel de cada usuario, en su meta: claro, oscuro o el del sistema. Es el `data-theme` de
     * `<html>` que lee el tema (light, dark o auto). Sin elegir, el del sistema; el claro elegido se guarda como light.
     */
    const THEME_MODE_META = 'theme_mode';
    const THEME_MODE_LIGHT = 'light';
    const THEME_MODE_AUTO = 'auto';
    const THEME_MODES = [self::THEME_MODE_LIGHT, 'dark', self::THEME_MODE_AUTO];

    /**
     * El tamaño de letra del panel: tres niveles relativos al «Tamaño base» de Colores. Es el `data-text-size` de `<html>`.
     */
    const TEXT_SIZE_META = 'text_size';
    const TEXT_SIZE_NORMAL = 'normal';
    const TEXT_SIZES = [self::TEXT_SIZE_NORMAL, 'large', 'larger'];

    /**
     * Contraste, movimiento y foco del panel (H252, fase 2): los `data-contrast`, `data-motion` y `data-focus` de `<html>`
     * que traduce el tema. «auto» sigue a la preferencia del dispositivo (prefers-contrast, prefers-reduced-motion).
     */
    const CONTRAST_META = 'contrast';
    const CONTRASTS = ['auto', 'more'];
    const MOTION_META = 'motion';
    const MOTIONS = ['auto', 'reduce'];
    const FOCUS_META = 'focus';
    const FOCUSES = ['normal', 'strong'];
    /**
     * Espaciado del texto y transparencias (tema 0.16.0): los `data-text-spacing` y `data-transparency` de `<html>`.
     * «wide» es el espaciado de WCAG 1.4.12; «auto» sigue a prefers-reduced-transparency.
     */
    const TEXT_SPACING_META = 'text_spacing';
    const TEXT_SPACINGS = ['normal', 'wide'];
    const TRANSPARENCY_META = 'transparency';
    const TRANSPARENCIES = ['auto', 'reduce'];
    /**
     * La fuente del panel (H348): el `data-font` de `<html>` que traduce el tema (`:root[data-font]`, components/tokens.css).
     * Sin elegir no hay atributo y manda la del sitio (Colores › Fuente); por eso no tiene valor «del sitio».
     */
    const FONT_META = 'font';
    const FONTS = ['atkinson-hyperlegible-next', 'red-hat-text', 'ibm-plex-sans', 'onest'];

    /**
     * Las de la ruta admin-accessibility-preference: su meta y sus valores. La clave es el nombre del atributo de
     * `<html>` sin `data-`: el JS de «Preferencias» pone `data-<clave>` con lo que responde la ruta.
     */
    const ACCESSIBILITY_PREFERENCES = [
        'contrast' => [self::CONTRAST_META, self::CONTRASTS],
        'motion' => [self::MOTION_META, self::MOTIONS],
        'focus' => [self::FOCUS_META, self::FOCUSES],
        'text-spacing' => [self::TEXT_SPACING_META, self::TEXT_SPACINGS],
        'transparency' => [self::TRANSPARENCY_META, self::TRANSPARENCIES],
        'font' => [self::FONT_META, self::FONTS],
    ];
    /**
     * «Como el sitio» (H327): en las rutas de preferencias, este valor BORRA la meta y la persona vuelve a heredar lo
     * que el sitio pone en Configuración › Accesibilidad.
     */
    const PREFERENCE_SITE = 'site';

    /**
     * Los píxeles que suma cada nivel al «Tamaño base» de Colores.
     */
    const TEXT_SIZE_STEPS = [self::TEXT_SIZE_NORMAL => 0, 'large' => 2, 'larger' => 4];

    /**
     * @return static
     */
    public function __construct()
    {
        parent::__construct(false); //No cargar ningún modelo automáticamente
        $this->init();
        $this->moduleViews = (new HelperController($this->user, $this->getGlobalVariables()))
            ->setInstanceViewDir(__DIR__ . '/../Views/');
        //Por omisión, el nombre de la plataforma: cada página fija el suyo (H373).
        set_title((string) get_config('title_app'));
    }

    /**
     * Vista principal
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function indexView(Request $req, Response $res)
    {
        $currentUser = getLoggedFrameworkUserOrFail();
        $currentUserType = (int) $currentUser->type;

        //Adónde entra este tipo de usuario, si algún módulo lo registró (HomeDestinationRegistry); si no, las tarjetas.
        $destination = HomeDestinationRegistry::resolve($currentUser, $req, $res);
        if ($destination !== null) {
            return $destination;
        }

        //El inicio: las tarjetas que cada módulo registró y que este usuario puede ver (DashboardCardRegistry).
        $cards = [];
        foreach (DashboardCardRegistry::visibleFor($currentUserType) as $card) {
            $collapsed = DashboardCardRegistry::isCollapsed($card, (int) $currentUser->id);
            //Plegada, su contenido NO se calcula: ni cifras ni colores que enseñar.
            $body = $collapsed ? null : $card->content($currentUser);
            if (!$collapsed && $body === null) {
                continue;
            }
            $cards[] = ['card' => $card, 'collapsed' => $collapsed, 'body' => $body];
        }

        set_title(__(self::ADMIN_LANG_GROUP, 'Inicio'));
        add_global_asset('statics/core/css/graphs-and-statistics.css', 'css');
        set_custom_assets([self::staticRoute('js/dashboard.js')], 'js');

        $this->render('panel/layout/header');
        $this->moduleViews->render('panel/pages/home', [
            'langGroup' => self::ADMIN_LANG_GROUP,
            'helpController' => new HelperController($this->user, $this->getGlobalVariables()),
            'cards' => $cards,
            'collapseURL' => self::routeName('dashboard-card-collapsed'),
            'userName' => (string) $currentUser->firstname,
        ]);
        $this->render('panel/layout/footer');

        return $res;
    }

    /**
     * Pliega o despliega una tarjeta del inicio para el usuario actual.
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function dashboardCardCollapsed(Request $req, Response $res)
    {
        $key = $req->getParsedBodyParam('key', '');
        $collapsed = $req->getParsedBodyParam('collapsed', '');
        $user = getLoggedFrameworkUserOrFail();
        $card = is_string($key) ? DashboardCardRegistry::get($key) : null;
        //Solo una tarjeta que este usuario ve y que se puede plegar.
        $allowed = $card !== null && array_key_exists($card->key(), DashboardCardRegistry::visibleFor((int) $user->type)) && in_array($collapsed, ['yes', 'no'], true);
        $saved = $allowed && DashboardCardRegistry::setCollapsed($card->key(), (int) $user->id, $collapsed === 'yes');
        return $res->withJson(['success' => $saved], $saved ? 200 : 400);
    }

    /**
     * Guarda el modo de color del panel del usuario actual (THEME_MODES): 400 con cualquier otro valor.
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function themeMode(Request $req, Response $res)
    {
        $mode = $req->getParsedBodyParam('mode', '');
        $user = getLoggedFrameworkUserOrFail();
        if ($mode === self::PREFERENCE_SITE) {
            $saved = UsersModel::removeMetaValue((int) $user->id, self::THEME_MODE_META);
            return $res->withJson(['success' => $saved, 'mode' => $saved ? SettingsController::accessibilityThemeMode() : null, 'choice' => $saved ? self::PREFERENCE_SITE : null], $saved ? 200 : 400);
        }
        $allowed = is_string($mode) && in_array($mode, self::THEME_MODES, true);
        $saved = $allowed && UsersModel::setMetaValue((int) $user->id, self::THEME_MODE_META, $mode);
        return $res->withJson(['success' => $saved, 'mode' => $saved ? $mode : null, 'choice' => $saved ? $mode : null], $saved ? 200 : 400);
    }

    /**
     * Guarda el tamaño de letra del panel del usuario actual (TEXT_SIZES): 400 con cualquier otro valor. Devuelve también
     * los píxeles, para que el navegador lo aplique sin recargar.
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function textSize(Request $req, Response $res)
    {
        $size = $req->getParsedBodyParam('size', '');
        $user = getLoggedFrameworkUserOrFail();
        $choice = $size;
        if ($size === self::PREFERENCE_SITE) {
            $saved = UsersModel::removeMetaValue((int) $user->id, self::TEXT_SIZE_META);
            $size = SettingsController::accessibilityTextSize();
        } else {
            $allowed = is_string($size) && in_array($size, self::TEXT_SIZES, true);
            $saved = $allowed && UsersModel::setMetaValue((int) $user->id, self::TEXT_SIZE_META, $size);
        }
        return $res->withJson([
            'success' => $saved,
            'size' => $saved ? $size : null,
            'choice' => $saved ? $choice : null,
            'pixels' => $saved && is_string($size) ? self::textSizePixels($size) : null,
        ], $saved ? 200 : 400);
    }

    /**
     * Guarda una preferencia de accesibilidad del usuario actual (ACCESSIBILITY_PREFERENCES: contrast, motion, focus,
     * text-spacing, transparency o font):
     * 400 con otra preferencia o con un valor que no esté en su lista.
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function accessibilityPreference(Request $req, Response $res)
    {
        $preference = $req->getParsedBodyParam('preference', '');
        $value = $req->getParsedBodyParam('value', '');
        $user = getLoggedFrameworkUserOrFail();
        $definition = is_string($preference) ? (self::ACCESSIBILITY_PREFERENCES[$preference] ?? null) : null;
        $choice = $value;
        if ($definition !== null && $value === self::PREFERENCE_SITE) {
            $saved = UsersModel::removeMetaValue((int) $user->id, $definition[0]);
            $value = self::siteAccessibilityValue((string) $preference);
        } else {
            $allowed = $definition !== null && is_string($value) && in_array($value, $definition[1], true);
            $saved = $allowed && UsersModel::setMetaValue((int) $user->id, $definition[0], $value);
        }
        return $res->withJson([
            'success' => $saved,
            'preference' => $saved ? $preference : null,
            'value' => $saved ? $value : null,
            'choice' => $saved ? $choice : null,
        ], $saved ? 200 : 400);
    }

    /**
     * Lo que el sitio pone para una de ACCESSIBILITY_PREFERENCES. La fuente, vacío: sin `data-font` manda la del sitio.
     *
     * @param string $preference
     * @return string
     */
    public static function siteAccessibilityValue(string $preference): string
    {
        return match ($preference) {
            'contrast' => SettingsController::accessibilityContrast(),
            'motion' => SettingsController::accessibilityMotion(),
            'text-spacing' => SettingsController::accessibilityTextSpacing(),
            'transparency' => SettingsController::accessibilityTransparency(),
            'font' => '',
            default => SettingsController::accessibilityFocus(),
        };
    }

    /**
     * Lo que la persona eligió para una preferencia (el valor de su meta, si está en la lista) o PREFERENCE_SITE si no
     * eligió: es la opción que sale marcada en «Preferencias».
     *
     * @param int $userID
     * @param string $meta THEME_MODE_META, TEXT_SIZE_META o la meta de ACCESSIBILITY_PREFERENCES
     * @param list<string> $values Los valores de esa preferencia
     * @return string
     */
    public static function preferenceChoiceOf(int $userID, string $meta, array $values): string
    {
        $value = UsersModel::metaValue($userID, $meta);
        return is_string($value) && in_array($value, $values, true) ? $value : self::PREFERENCE_SITE;
    }

    /**
     * Las iniciales del avatar sin foto (el «MR» del marco del tema): la primera letra del nombre y la del primer
     * apellido, en mayúscula; con uno solo, una letra; sin ninguno, vacío (y el marco pinta el icono).
     *
     * @param string $firstName
     * @param string $firstLastName
     * @return string
     */
    public static function avatarInitials(string $firstName, string $firstLastName): string
    {
        $initial = fn(string $name): string => mb_strtoupper(mb_substr(trim($name), 0, 1));
        return $initial($firstName) . $initial($firstLastName);
    }

    /**
     * El modo de color guardado de un usuario; sin guardar o con un valor que ya no vale, el del sitio (Apariencia ›
     * Accesibilidad).
     *
     * @param int $userID
     * @return string Uno de THEME_MODES
     */
    public static function themeModeOf(int $userID): string
    {
        $mode = UsersModel::metaValue($userID, self::THEME_MODE_META);
        return is_string($mode) && in_array($mode, self::THEME_MODES, true) ? $mode : SettingsController::accessibilityThemeMode();
    }

    /**
     * El tamaño de letra guardado de un usuario; sin guardar o con un valor que ya no vale, el del sitio.
     *
     * @param int $userID
     * @return string Uno de TEXT_SIZES
     */
    public static function textSizeOf(int $userID): string
    {
        $size = UsersModel::metaValue($userID, self::TEXT_SIZE_META);
        return is_string($size) && in_array($size, self::TEXT_SIZES, true) ? $size : SettingsController::accessibilityTextSize();
    }

    /**
     * Los atributos de apariencia y accesibilidad del `<html>` del panel (data-theme, data-text-size, data-contrast,
     * data-motion, data-focus, data-text-spacing y data-transparency), ya escapados y con un espacio delante: los de la persona si hay sesión, los del sitio si
     * no. `data-font` solo si la persona eligió una fuente de FONTS (sin él, la del sitio). Detrás, las imágenes del
     * cargador (`data-loader-*`, SettingsController::loaderHtmlAttributes()). Los usan los encabezados del panel y las
     * páginas con `<html>` propio (el acceso, sus problemas, los tokens, el error).
     *
     * @param bool $withoutUser Los del sitio sin preguntar por la persona: la página 500 puede venir de la base caída
     * @return string
     */
    public static function htmlPreferenceAttributes(bool $withoutUser = false): string
    {
        $site = [
            'data-theme' => SettingsController::accessibilityThemeMode(),
            'data-text-size' => SettingsController::accessibilityTextSize(),
            'data-contrast' => SettingsController::accessibilityContrast(),
            'data-motion' => SettingsController::accessibilityMotion(),
            'data-focus' => SettingsController::accessibilityFocus(),
            'data-text-spacing' => SettingsController::accessibilityTextSpacing(),
            'data-transparency' => SettingsController::accessibilityTransparency(),
        ];
        //La página de error también la usa, y puede pintarse con la base caída: sin la persona, los del sitio.
        try {
            $user = $withoutUser ? null : getLoggedFrameworkUser();
            $values = $user === null ? $site : [
                'data-theme' => self::themeModeOf((int) $user->id),
                'data-text-size' => self::textSizeOf((int) $user->id),
                'data-contrast' => self::contrastOf((int) $user->id),
                'data-motion' => self::motionOf((int) $user->id),
                'data-focus' => self::focusOf((int) $user->id),
                'data-text-spacing' => self::textSpacingOf((int) $user->id),
                'data-transparency' => self::transparencyOf((int) $user->id),
            ];
            $font = $user === null ? '' : self::fontOf((int) $user->id);
            if ($font !== '') {
                $values['data-font'] = $font;
            }
        } catch (\Throwable $e) {
            $values = $site;
        }
        $attributes = '';
        foreach ($values as $name => $value) {
            $attributes .= ' ' . $name . '="' . escape_html($value) . '"';
        }
        return $attributes . SettingsController::loaderHtmlAttributes();
    }

    /**
     * La fuente guardada de un usuario, o vacío si no eligió o guardó una que ya no está en FONTS: sin `data-font`.
     *
     * @param int $userID
     * @return string Una de FONTS o ''
     */
    public static function fontOf(int $userID): string
    {
        $value = UsersModel::metaValue($userID, self::FONT_META);
        return is_string($value) && in_array($value, self::FONTS, true) ? $value : '';
    }

    /**
     * El contraste guardado de un usuario; sin guardar o con un valor que ya no vale, el del sitio.
     *
     * @param int $userID
     * @return string Uno de CONTRASTS
     */
    public static function contrastOf(int $userID): string
    {
        $value = UsersModel::metaValue($userID, self::CONTRAST_META);
        return is_string($value) && in_array($value, self::CONTRASTS, true) ? $value : SettingsController::accessibilityContrast();
    }

    /**
     * El movimiento guardado de un usuario; sin guardar o con un valor que ya no vale, el del sitio.
     *
     * @param int $userID
     * @return string Uno de MOTIONS
     */
    public static function motionOf(int $userID): string
    {
        $value = UsersModel::metaValue($userID, self::MOTION_META);
        return is_string($value) && in_array($value, self::MOTIONS, true) ? $value : SettingsController::accessibilityMotion();
    }

    /**
     * El foco guardado de un usuario; sin guardar o con un valor que ya no vale, el del sitio.
     *
     * @param int $userID
     * @return string Uno de FOCUSES
     */
    public static function focusOf(int $userID): string
    {
        $value = UsersModel::metaValue($userID, self::FOCUS_META);
        return is_string($value) && in_array($value, self::FOCUSES, true) ? $value : SettingsController::accessibilityFocus();
    }

    /**
     * El espaciado del texto guardado de un usuario; sin guardar o con un valor que ya no vale, el del sitio.
     *
     * @param int $userID
     * @return string Uno de TEXT_SPACINGS
     */
    public static function textSpacingOf(int $userID): string
    {
        $value = UsersModel::metaValue($userID, self::TEXT_SPACING_META);
        return is_string($value) && in_array($value, self::TEXT_SPACINGS, true) ? $value : SettingsController::accessibilityTextSpacing();
    }

    /**
     * Las transparencias guardadas de un usuario; sin guardar o con un valor que ya no vale, las del sitio.
     *
     * @param int $userID
     * @return string Uno de TRANSPARENCIES
     */
    public static function transparencyOf(int $userID): string
    {
        $value = UsersModel::metaValue($userID, self::TRANSPARENCY_META);
        return is_string($value) && in_array($value, self::TRANSPARENCIES, true) ? $value : SettingsController::accessibilityTransparency();
    }

    /**
     * @param string $level Uno de TEXT_SIZES; otro cuenta como normal
     * @return int El tamaño base de «Tipografía y forma» más el paso del nivel, en píxeles
     */
    public static function textSizePixels(string $level): int
    {
        return SettingsController::themeFontSize() + (self::TEXT_SIZE_STEPS[$level] ?? 0);
    }

    //Medidas en la cabecera de cada archivo de statics/plugins/: al actualizar una librería, se actualiza aquí.
    const ABOUT_JS_LIBRARIES = [
        'Apache ECharts Ver. 5.5.1 Licencia Apache 2.0',
        'ApexCharts Ver. 3.50.0 Licencia MIT',
        'CKEditor Ver. 27.1.0',
        'Cropper Ver. 1.6.2 Licencia MIT',
        'DataTables Ver. 3.1.4 Licencia MIT',
        'DataTables Buttons Ver. 4.0.0 Licencia MIT',
        'DataTables ColReorder Ver. 3.1.2 Licencia MIT',
        'DataTables Responsive Ver. 4.1.1 Licencia MIT',
        'DataTables RowReorder Ver. 2.1.1 Licencia MIT',
        'elFinder Ver. 2.1.70 Licencia BSD-3-Clause',
        'Fomantic UI Ver. 2.9.4 Licencia MIT',
        'jQuery Ver. 3.7.0',
        'jQuery UI Ver. 1.12.1',
        'Mapbox GL JS Ver. 3.19.0 Licencia Mapbox Terms of Service',
        'Mapbox GL Geocoder Ver. 2.3.0',
        'QRCode',
        'SweetAlert2',
    ];

    /**
     * Acerca de
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function aboutFramework(Request $req, Response $res)
    {

        add_global_asset(self::staticRoute('css/about-framework.css'), 'css');

        set_title(__(AdminPanelController::ADMIN_LANG_GROUP, 'Acerca de'));

        $publicationsListLink = \Publications\PublicationsRoutes::ENABLE ? PublicationsController::routeName('list') : '';

        //Las de PHP salen de lo instalado; Ver. y Licencia se dejan sin traducir, como el resto de la lista.
        $describe = fn(array $package): string => InstalledPackages::displayName($package['name'])
            . ($package['installed'] ? ' Ver. ' . $package['version'] : '')
            . ($package['license'] !== '' ? ' Licencia ' . $package['license'] : '');
        $ownPackages = [];
        $thirdPackages = [];
        foreach (InstalledPackages::required() as $package) {
            if ($package['own']) {
                $ownPackages[] = $describe($package);
            } else {
                $thirdPackages[] = $describe($package);
            }
        }

        $data = [];
        $data['publicationsListLink'] = $publicationsListLink;
        $data['ownPackages'] = $ownPackages;
        $data['thirdPackages'] = $thirdPackages;
        $data['jsLibraries'] = self::ABOUT_JS_LIBRARIES;
        $data['years'] = (new \DateTime('2018-01-01'))->diff(new \DateTime())->y;
        $data['breadcrumbs'] = [
            __(self::ADMIN_LANG_GROUP, 'Inicio') => [
                'url' => self::routeName(''),
            ],
            __(self::ADMIN_LANG_GROUP, 'Acerca de'),
        ];
        //Las piezas del panel se piden a un ayudante con la carpeta de vistas global: `moduleViews` mira la del módulo.
        $data['helpController'] = new HelperController($this->user, $this->getGlobalVariables());

        $this->render('panel/layout/header');
        $this->moduleViews->render('panel/pages/about-framework', $data);
        $this->render('panel/layout/footer');

        return $res;
    }

    /**
     * La hoja de diseño: cada componente del panel con su ejemplo vivo y su código (Views/panel/pages/design-sheet/).
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function designSheet(Request $req, Response $res)
    {

        add_global_asset(self::staticRoute('css/design-sheet.css'), 'css');
        add_global_asset('statics/core/css/graphs-and-statistics.css', 'css');
        set_custom_assets([
            self::staticRoute('js/design-sheet/sheet.js'),
            self::staticRoute('js/design-sheet/formularios-desplegable.js'),
            self::staticRoute('js/design-sheet/formularios-casillas.js'),
            self::staticRoute('js/design-sheet/formularios-pasos.js'),
            self::staticRoute('js/design-sheet/formularios-imagen.js'),
            self::staticRoute('js/design-sheet/contenido-tabla.js'),
            self::staticRoute('js/design-sheet/contenido-acciones-fila.js'),
            self::staticRoute('js/design-sheet/contenido-pestanas.js'),
            self::staticRoute('js/design-sheet/mensajes-emergentes.js'),
            self::staticRoute('js/design-sheet/mensajes-confirmacion.js'),
            self::staticRoute('js/design-sheet/mensajes-carga.js'),
            'statics/core/js/statistics-chart-legend.js',
            self::staticRoute('js/design-sheet/estadisticas-grafico.js'),
            self::staticRoute('js/design-sheet/estadisticas-tendencia.js'),
            self::staticRoute('js/design-sheet/estadisticas-progreso.js'),
        ], 'js');
        //Los gráficos los dibuja Apache ECharts.
        import_echarts();
        //El editor de la tarjeta de imagen recorta con Cropper.
        import_cropper();

        $title = __(self::ADMIN_LANG_GROUP, 'Hoja de diseño');
        set_title($title);

        //Cada ejemplo corre con un `$this` que tiene `helpController`, como la vista de un módulo: su código se copia tal cual.
        $helpController = new HelperController($this->user, $this->getGlobalVariables());
        $exampleContext = new class ($helpController) {
            public function __construct(public HelperController $helpController)
            {
            }
        };
        $runExample = \Closure::bind(function (string $file, string $langGroup): void {
            include $file;
        }, $exampleContext, null);

        $data = [];
        $data['langGroup'] = self::ADMIN_LANG_GROUP;
        $data['title'] = $title;
        $data['runExample'] = $runExample;
        $data['helpController'] = $helpController;
        //El panel lleva <base href>: un «#seccion» suelto saltaría a la portada.
        $data['sheetLink'] = self::routeName('design-sheet');
        $data['breadcrumbs'] = [
            __(self::ADMIN_LANG_GROUP, 'Inicio') => [
                'url' => self::routeName(''),
            ],
            $title,
        ];

        $this->render('panel/layout/header');
        $this->moduleViews->render('panel/pages/design-sheet/index', $data);
        $this->render('panel/layout/footer');

        return $res;
    }

    /**
     * Las páginas que la hoja de diseño enseña en un marco: la plantilla de correo y el correo por secciones.
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function designSheetResources(Request $req, Response $res)
    {
        $source = $req->getAttribute('source', null);
        $source = is_string($source) ? $source : '';
        $refererURL = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : null;
        $refererURL = is_string($refererURL) && mb_strlen($refererURL) > 0 ? $refererURL : null;

        if ($source == 'mail-users-template') {
            //La muestra llama a `$this->helpController`, como la vista de un módulo: el mismo contexto que los ejemplos de designSheet().
            $sampleContext = new class (new HelperController($this->user, $this->getGlobalVariables())) {
                public function __construct(public HelperController $helpController)
                {
                }
            };
            $renderSample = \Closure::bind(function (string $file, ?string $refererURL): void {
                include $file;
            }, $sampleContext, null);
            $renderSample(__DIR__ . '/../Views/panel/pages/design-sheet/resources/mail-sample.php', $refererURL);
        } elseif ($source == 'mail-generic-dynamic-message') {
            //El ejemplo de la hoja se incluye a sí mismo aquí, con $inResource: el correo, en su propia petición.
            $sampleContext = new class (new HelperController($this->user, $this->getGlobalVariables())) {
                public function __construct(public HelperController $helpController)
                {
                }
            };
            $renderExample = \Closure::bind(function (string $file, string $langGroup): void {
                $inResource = true;
                include $file;
            }, $sampleContext, null);
            $renderExample(__DIR__ . '/../Views/panel/pages/design-sheet/examples/correo-mensaje.php', self::ADMIN_LANG_GROUP);
        } else {
            throw new \PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException($req, $res);
        }

        return $res;
    }

    /**
     * Prueba del adaptador de CropperJS
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function cropperAdapterTestingView(Request $req, Response $res)
    {
        import_cropper();
        set_custom_assets([self::staticRoute('js/test-cropper.js')], 'js');
        set_title(__(self::ADMIN_LANG_GROUP, 'Prueba del recortador'));

        $data = [];
        $data['langGroup'] = self::ADMIN_LANG_GROUP;
        $data['helpController'] = new HelperController($this->user, $this->getGlobalVariables());

        $this->render('panel/layout/header');
        $this->moduleViews->render('panel/pages/test-cropper', $data);
        $this->render('panel/layout/footer');

        return $res;
    }

    /**
     * Enviar mensaje al soporte
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function sendTicket(Request $req, Response $res)
    {
        $operation_name = __(self::ADMIN_LANG_GROUP, 'Crear ticket de soporte');
        $result = new ResultOperations([
            new Operation($operation_name),
        ], $operation_name);

        $message_create = __(self::ADMIN_LANG_GROUP, 'Ticket de soporte creado.');
        $message_unknow_error = __(self::ADMIN_LANG_GROUP, 'Ha ocurrido un error inesperado.');
        $message_unexpected_or_missing_params = __(self::ADMIN_LANG_GROUP, 'Información faltante o inesperada.');
        $message_without_recipients = __(self::ADMIN_LANG_GROUP, 'El soporte por correo no está configurado.');

        //Quién escribe sale de la sesión, nunca del cuerpo: un nombre o un correo enviados se pueden forjar.
        $user = getLoggedFrameworkUser();
        $subject = $req->getParsedBodyParam('subject', null);
        $comments = $req->getParsedBodyParam('comments', null);
        $subject = is_string($subject) ? trim($subject) : '';
        $comments = is_string($comments) ? trim($comments) : '';
        $email = $user !== null ? trim((string) $user->email) : '';
        $name = $user !== null ? trim((string) $user->fullName) : '';
        $recipients = self::supportFormRecipients();

        if ($subject === '' || $comments === '' || filter_var($email, \FILTER_VALIDATE_EMAIL) === false) {
            $result->setMessage($message_unexpected_or_missing_params);
        } elseif ($recipients === []) {
            $result->setMessage($message_without_recipients);
        } else {
            //El asunto y el cuerpo, con su definición del catálogo de correos: la misma que pinta la vista previa.
            $mailDefinition = new SupportTicketMail();
            $mailData = ['subject' => $subject, 'comments' => $comments];
            $fullSubject = $mailDefinition->subject($mailData);

            $mail = new Mailer();
            $mailConfig = new MailConfig;
            //user() y name() también escriben, y devuelven MailConfig: sin texto, el remitente queda vacío y el envío falla.
            $fromAddress = $mailConfig->user();
            $fromName = $mailConfig->name();
            $mail->setFrom(is_string($fromAddress) ? $fromAddress : '', is_string($fromName) ? $fromName : '');
            $mail->addReplyTo($email, $name);
            foreach ($recipients as $recipient) {
                $mail->addAddress($recipient);
            }
            $mail->isHTML(true);
            $mail->Subject = $fullSubject;
            $mail->Body = $mailDefinition->render($mailData);
            $mail->AltBody = $comments;
            if (!$mail->checkSettedSMTP()) {
                $mail->asSystemMailer();
            }
            $success = $mail->send();

            $logRequest = new TicketsLogModel();
            $logRequest->created = new \DateTime();
            $logRequest->name = $name;
            $logRequest->email = $email;
            $logRequest->message = $comments;
            $logRequest->information = [
                'subject' => $fullSubject,
                'email_sended' => $success,
                'ip' => \PiecesPHP\Core\VisitorIP::get(),
            ];
            $logRequest->type = (string) __(self::ADMIN_LANG_GROUP, 'Ticket de soporte del panel (correo).');
            $logRequest->save();

            if ($success) {
                $result->setValue('reload', true);
                $result->setMessage($message_create);
                //La operación se creó con este nombre en el constructor: si faltara, es un fallo de verdad.
                ($result->operation($operation_name) ?? throw new \LogicException('La operación del resultado no existe.'))->setSuccess(true);
            } else {
                $result->setMessage($message_unknow_error);
            }
        }

        return $res->withJson($result);
    }

    /**
     * Destinatarios del formulario de soporte del panel, leídos de la configuración.
     *
     * Falla cerrado: si `support_form_recipients` no es una lista no vacía de direcciones válidas, devuelve una lista vacía.
     *
     * @return string[]
     */
    public static function supportFormRecipients(): array
    {
        $configured = get_config('support_form_recipients');
        if (!is_array($configured) || count($configured) === 0) {
            return [];
        }
        $recipients = [];
        foreach ($configured as $recipient) {
            $recipient = is_string($recipient) ? trim($recipient) : '';
            //filter_var y no Validator::isEmail(): ese consulta el DNS en cada llamada.
            if (filter_var($recipient, \FILTER_VALIDATE_EMAIL) === false) {
                return [];
            }
            $recipients[] = $recipient;
        }
        return $recipients;
    }

    /**
     * @param string $segment
     * @return string
     */
    public static function staticRoute(string $segment = '')
    {
        return get_router()->getContainer()->get('staticRouteModulesResolver')(self::class, $segment, dirname(__DIR__) . '/Statics', true);
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $groupSegmentURL = $group->getGroupSegment();
        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = $lastIsBar ? '' : '/';
        $allRoles = UserTypes::codes();

        //──── GET ─────────────────────────────────────────────────────────────────────────

        //Generales
        $group->register([
            new Route(
                $lastIsBar ? '' : '[/]',
                self::class . ':indexView',
                'admin',
                'GET',
                true
            ),
            new Route(
                "{$startRoute}dashboard/card-collapsed[/]",
                self::class . ':dashboardCardCollapsed',
                'admin-dashboard-card-collapsed',
                'POST',
                true,
                null,
                $allRoles
            ),
            new Route(
                "{$startRoute}theme-mode[/]",
                self::class . ':themeMode',
                'admin-theme-mode',
                'POST',
                true,
                null,
                $allRoles
            ),
            new Route(
                "{$startRoute}text-size[/]",
                self::class . ':textSize',
                'admin-text-size',
                'POST',
                true,
                null,
                $allRoles
            ),
            new Route(
                "{$startRoute}accessibility-preference[/]",
                self::class . ':accessibilityPreference',
                'admin-accessibility-preference',
                'POST',
                true,
                null,
                $allRoles
            ),
            new Route(
                "{$startRoute}about[/]",
                self::class . ':aboutFramework',
                'admin-about-framework',
                'GET',
                true,
                null,
                $allRoles
            ),
            new Route(
                "{$startRoute}design-sheet[/]",
                self::class . ':designSheet',
                'admin-design-sheet',
                'GET',
                true,
                null,
                [
                    UsersModel::TYPE_USER_ROOT,
                ]
            ),
            new Route(
                "{$startRoute}design-sheet/resources/{source}[/]",
                self::class . ':designSheetResources',
                'admin-design-sheet-resources',
                'GET',
                true,
                null,
                [
                    UsersModel::TYPE_USER_ROOT,
                ]
            ),
            new Route(
                "{$startRoute}cropper-testing[/]",
                self::class . ':cropperAdapterTestingView',
                'admin-cropper-testing',
                'GET',
                true,
                null,
                [
                    UsersModel::TYPE_USER_ROOT,
                ]
            ),
        ]);

        //Variables css globales
        $cssGlobalVariables = function (Request $request, Response $response) {
            $css = CSSVariables::instance('global');
            return $css->toResponse($request, $response, false);
        };

        //Los estáticos del módulo (Statics/): de momento, los de la hoja de diseño.
        $callableHandler = function (Request $request, Response $response, array $args) {
            $server = new ServerStatics();
            return $server->serve($request, $response, $args, dirname(__DIR__) . '/Statics');
        };

        $routeStatics = [
            new Route(
                "{$startRoute}/global-variables/variables.css[/]",
                $cssGlobalVariables,
                'admin-global-variables-css',
                'GET'
            ),
            new Route(
                "{$startRoute}statics/[{params:.*}]",
                $callableHandler,
                self::class,
                'GET'
            ),
        ];
        $group->register($routeStatics);

        //──── POST ─────────────────────────────────────────────────────────────────────────

        return $group;
    }

    /**
     * @param RouteGroup $groupAdministration Las rutas de usuarios con sesión (P51).
     * @param RouteGroup $groupPublic Las de acceso, recuperación y bloqueo.
     * @return RouteGroup[] Con los índices groupAdministration y groupPublic
     */
    public static function usersRoutes(RouteGroup $groupAdministration, RouteGroup $groupPublic)
    {
        //Los campos de contraseña: una existente se compara tal cual; una nueva tiene que ser texto legible.
        Utf8InputMiddleware::passwordFields('users-login-request', ['password']);
        Utf8InputMiddleware::passwordFields('users-register-request', [], ['password', 'password2']);
        Utf8InputMiddleware::passwordFields('users-edit-request', ['current-password'], ['password', 'password2']);
        Utf8InputMiddleware::passwordFields('users-new-password-create-code', [], ['password', 'repassword']);
        return UsersController::routes($groupAdministration, $groupPublic);
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function ticketsRoutes(RouteGroup $group)
    {
        //El ticket de soporte, en el catálogo de correos (es del núcleo).
        MailCatalog::register(new SupportTicketMail());
        $groupSegmentURL = $group->getGroupSegment();
        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = $lastIsBar ? '' : '/';
        $classname = self::class;
        /**
         * @var int[]
         */
        $all_roles = UserTypes::codes();

        //──── GET ─────────────────────────────────────────────────────────────────────────

        //──── POST ─────────────────────────────────────────────────────────────────────────

        $group->register([
            new Route(
                "{$startRoute}create[/]",
                $classname . ':sendTicket',
                'admin-tickets-create',
                'POST',
                true,
                null,
                $all_roles
            ),
        ]);

        return $group;
    }

    /**
     * @return void
     */
    protected function init()
    {
        $api_url = get_config('osTicketAPI');
        $api_key = get_config('osTicketAPIKey');

        OsTicketAPI::setBaseURL(is_string($api_url) ? $api_url : '');
        OsTicketAPI::setBaseAPIKey(is_string($api_key) ? $api_key : '');

        $view_data = [];

        $currentUser = getLoggedFrameworkUser();
        if ($currentUser !== null) {
            $this->user = $currentUser->userStdClass;
        }

        if ($this->user instanceof \stdClass) {
            //La vista recibe una copia: el usuario de la petición es compartido y otros controladores lo leen después.
            $viewUser = clone $this->user;
            $viewUser->avatar = AvatarModel::getAvatar($this->user->id);
            $viewUser->hasAvatar = !is_null($viewUser->avatar);
            unset($viewUser->password, $viewUser->meta, $viewUser->failedAttempts, $viewUser->sessionsValidFrom);
            $view_data['user'] = $viewUser;
        }

        $this->setVariables($view_data);

        /* JQuery */
        import_jquery();
        /* Semantic */
        import_fomantic();
        /* DataTables */
        import_datatables();
        /* Cropper */
        import_cropper();
        /* Módulo de noticias */
        if (NEWS_MODULE) {
            add_global_asset(NewsController::pathFrontNewsAdapter(), 'js');
        }
        /* La campana de notificaciones de la barra (ADR 0073) */
        if (NotificationsRoutes::ENABLE) {
            add_global_asset(NotificationsRoutes::staticRoute('js/notifications-list.js'), 'js');
        }
        /* Librerías de la aplicación */
        import_app_libraries([
            'adminStyle',
            'attachmentPlaceholder',
        ]);
        add_global_asset(base_url(ADMIN_AREA_PATH_JS . '/main.js'), 'js');

        if (LOCATIONS_ENABLED) {
            import_locations([], true, true);
        }
    }

    /**
     * @return void
     */
    private function showPermissionsRoles()
    {
        $routes = get_routes();
        $total_routes = count($routes);
        $result = [];
        $typesUsers = UsersModel::getTypesUser();

        foreach ($typesUsers as $code => $name) {
            if (!isset($result[$name])) {
                $result[$name] = [
                    'total_routes' => $total_routes,
                    'total_allowed' => 0,
                    'total_restricted' => 0,
                    'allowed' => [],
                    'restricted' => [],
                ];
            }
            foreach (get_routes() as $route_info) {
                $route_name = $route_info['name'];
                $allowed = Roles::hasPermissions($route_name, (int) $code);
                if ($allowed) {
                    $result[$name]['allowed'][] = $route_name;
                } else {
                    $result[$name]['restricted'][] = $route_name;
                }
            }
            $result[$name]['total_allowed'] = count($result[$name]['allowed']);
            $result[$name]['total_restricted'] = count($result[$name]['restricted']);
        }
        header('content-type:application/json');
        echo json_encode($result);
        die;
    }
}
