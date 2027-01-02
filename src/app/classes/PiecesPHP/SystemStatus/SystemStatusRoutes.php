<?php

/**
 * SystemStatusRoutes.php
 */

namespace PiecesPHP\SystemStatus;

use Directory\DirectoryRoutes;
use Organizations\OrganizationsRoutes;
use PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper;
use PiecesPHP\Core\AppEnvironment;
use PiecesPHP\Core\Backups\BackupPolicy;
use PiecesPHP\Core\Backups\BackupRotation;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\Crypto\AppKeyring;
use PiecesPHP\Core\Email\MailDelivery;
use PiecesPHP\Core\MaintenanceMode;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\InvalidRoutes;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Statics\ServerStatics;
use PiecesPHP\Geo\GeoRoutes;
use PiecesPHP\Mcp\Mappers\McpApiKeyMapper;
use PiecesPHP\Mcp\Mappers\McpApiKeyUsageMapper;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\Mcp\McpLang;
use PiecesPHP\Mcp\McpRoutes;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\SystemStatus\Controllers\SystemStatusController;
use PiecesPHP\SystemStatus\Mappers\MailLogMapper;
use PiecesPHP\Terminal\TaskRunMapper;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\ORM\UserTypeArchiveMapper;
use PiecesPHP\UserSystem\UserTypes;
use Terminal\InstallationCommands;

/**
 * SystemStatusRoutes - Avisos del sistema y mantenimiento: rutas, estáticos y los avisos que trae el núcleo.
 *
 * @package     PiecesPHP\SystemStatus
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class SystemStatusRoutes
{
    const ENABLE = true;

    /**
     * @var bool
     */
    private static $coreAlertsRegistered = false;

    /**
     * @var bool
     */
    private static $coreCleanTargetsRegistered = false;

    /**
     * @param RouteGroup $groupAdministration
     * @return RouteGroup
     */
    public static function routes(RouteGroup $groupAdministration)
    {
        //Las opciones que guarda (ADR 0055); fuera del if, porque las filas se leen aunque el módulo esté apagado.
        ConfigOptions::declare(MaintenanceMode::ENABLED_CONFIG, MaintenanceMode::class, ConfigOptions::SHAPE_BOOL);
        ConfigOptions::declare(MaintenanceMode::ALLOWED_ROLES_CONFIG, MaintenanceMode::class, ConfigOptions::SHAPE_JSON);
        ConfigOptions::declare(MaintenanceMode::RETRY_AFTER_CONFIG, MaintenanceMode::class, ConfigOptions::SHAPE_INTEGER);
        ConfigOptions::declare(SystemAlertRegistry::HIDDEN_CONFIG, SystemAlertRegistry::class, ConfigOptions::SHAPE_JSON);
        ConfigOptions::declare(PrivateFilesProbe::RESULT_CONFIG, PrivateFilesProbe::class, ConfigOptions::SHAPE_JSON);
        if (self::ENABLE) {
            //Antes de registrar los avisos: sus rótulos se traducen al registrarse.
            SystemStatusLang::injectLang();
            self::registerCoreAlerts();
            self::registerCoreCleanTargets();
            $groupAdministration = SystemStatusController::routes($groupAdministration);
            SystemStatusController::registerLogTab();
            self::staticResolver($groupAdministration);
        }
        return $groupAdministration;
    }

    /**
     * Las limpiezas del núcleo de «Estado y cachés». Un módulo con caché propia registra la suya igual, desde su Routes
     * (Publications, los listados guardados). `position` ordena los botones y la de `withRow()`, las filas.
     *
     * @return void
     */
    public static function registerCoreCleanTargets(): void
    {
        if (self::$coreCleanTargetsRegistered) {
            return;
        }
        self::$coreCleanTargetsRegistered = true;
        $lang = SystemStatusController::LANG_GROUP;

        CleanTargetRegistry::register((new CleanTarget(
            'statics-stamp',
            fn (): string => __($lang, 'Forzar que todos descarguen de nuevo los archivos estáticos'),
            fn (): string => __($lang, '¿Seguro? Todos los visitantes volverán a descargar los estilos, los scripts y las imágenes de las páginas.'),
            [SystemStatusController::class, 'cleanStaticsStamp'],
            10
        ))->withRow(
            40,
            fn (): string => __($lang, 'Versión de los archivos estáticos'),
            CleanTarget::UNIT_STAMP,
            ['staticsStamp'],
            fn (): array => ['staticsStamp' => (string) static_files_cache_stamp()],
            fn (): string => __($lang, 'Estilos, scripts e imágenes de las páginas (no las imágenes que cargan las hojas de estilo, las que pone el JavaScript ni las del correo)'),
            'sync'
        ));

        CleanTargetRegistry::register((new CleanTarget(
            'webp-cache',
            fn (): string => __($lang, 'Borrar imágenes optimizadas'),
            fn (): string => __($lang, '¿Borrar las imágenes optimizadas? Se vuelven a crear la primera vez que se pida cada una.'),
            fn (): array => SystemStatusController::cleanCacheDirectory(
                basepath(ServerStatics::WEBP_CACHE_DIRECTORY),
                __($lang, 'No se pudieron borrar las imágenes optimizadas: el sistema no tiene permiso sobre su carpeta.'),
                __($lang, 'Imágenes optimizadas borradas. Se vuelven a crear al pedirse.')
            ),
            20
        ))->withRow(
            20,
            fn (): string => __($lang, 'Imágenes optimizadas'),
            CleanTarget::UNIT_BYTES,
            ['webpCacheBytes'],
            fn (): array => ['webpCacheBytes' => ServerDelegatedLinks::directorySize(basepath(ServerStatics::WEBP_CACHE_DIRECTORY))],
            icon: 'images'
        ));

        CleanTargetRegistry::register((new CleanTarget(
            'server-delegated-links',
            fn (): string => __($lang, 'Borrar todos los accesos directos'),
            fn (): string => __($lang, '¿Borrar todos los accesos directos, no solo los rotos? Se vuelven a crear al pedirse cada archivo.'),
            [SystemStatusController::class, 'cleanServerDelegatedLinks'],
            40
        ))->withRow(
            10,
            fn (): string => __($lang, 'Todos los accesos directos'),
            CleanTarget::UNIT_NUMBER,
            //Los rotos tienen su fila fija en la vista (maintenance.php), con su ruta y su respuesta.
            ['linksTotal'],
            [SystemStatusController::class, 'linksStatus'],
            icon: 'linkify'
        ));
    }

    /**
     * Los avisos del núcleo. Un módulo registra los suyos igual, desde su propio Routes.
     *
     * @return void
     */
    public static function registerCoreAlerts(): void
    {
        if (self::$coreAlertsRegistered) {
            return;
        }
        self::$coreAlertsRegistered = true;

        //La marca vieja (casilla de «Seguridad e IA») se sigue respetando, y «Mostrar» la desmarca.
        SystemAlertRegistry::register(
            new SystemAlert(
                'app-key-placeholder',
                SystemAlert::SEVERITY_DANGER,
                fn() => sprintf(__(SystemStatusController::LANG_GROUP, 'La app_key es la de relleno: las sesiones y los tokens se firman con una clave conocida. %s'), self::appKeyPlaceholderCauseForViewer()),
                fn() => Config::app_key_is_placeholder(),
                true,
                [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL],
                true,
                'configurations-system-security',
                __(SystemStatusController::LANG_GROUP, 'Seguridad')
            ),
            fn() => get_config('hide_app_key_warning') === true,
            function (): void {
                SettingsModel::setConfigValue('hide_app_key_warning', false);
                set_config('hide_app_key_warning', false);
            }
        );

        //El arranque acaba de generar la clave (ADR 0061 §9): que root guarde una copia antes de que haga falta.
        SystemAlertRegistry::register(new SystemAlert(
            'app-key-generated',
            SystemAlert::SEVERITY_INFO,
            fn(): string => __(SystemStatusController::LANG_GROUP, 'El arranque acaba de generar la clave de la aplicación. Guarda una copia de secure-keys/app-key.json fuera del servidor: sin ella no se puede leer lo cifrado si se pierde el servidor.'),
            fn(): bool => Config::app_key_generated_notice() !== null,
            true,
            [UsersModel::TYPE_USER_ROOT],
            true,
            null,
            null,
            [],
            fn(): string => md5((string) (Config::app_key_generated_notice()['generatedAt'] ?? ''))
        ));

        //El llavero existe y este proceso no lo lee (permisos): firmaría y cifraría con otra clave que la de verdad.
        SystemAlertRegistry::register(new SystemAlert(
            'app-keyring-unreadable',
            SystemAlert::SEVERITY_DANGER,
            fn(): string => __(SystemStatusController::LANG_GROUP, 'El llavero secure-keys/app-key.json existe pero el servidor no lo puede leer: se está usando otra clave. Revise sus permisos (lo tienen que poder leer el servidor web y la terminal).'),
            fn(): bool => Config::app_keyring_unreadable(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //La clave en config.php, que se versiona (ADR 0061 §5): se lee de respaldo, y esto pide moverla al llavero.
        SystemAlertRegistry::register(new SystemAlert(
            'app-key-in-config',
            SystemAlert::SEVERITY_DANGER,
            fn(): string => sprintf(__(SystemStatusController::LANG_GROUP, 'La app_key está en config.php, que se versiona: un clon que la suba a su repositorio la publica. Muévala con %s (no la cambia) y quítela de config.php.'), InstallationCommands::action('store-app-key')),
            fn(): bool => AppKeyring::get()->source() === AppKeyring::SOURCE_CONFIG && !Config::app_key_is_placeholder(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //La carpeta de extensiones del clon cambió de nombre: la vieja se sigue cargando, y esto pide moverla.
        SystemAlertRegistry::register(new SystemAlert(
            'legacy-extensions-folder',
            SystemAlert::SEVERITY_WARNING,
            fn() => __(SystemStatusController::LANG_GROUP, 'La carpeta app/config/final-configurations-includes cambió de nombre: muévela a app/config/extensions. Mientras tanto se sigue cargando.'),
            fn() => is_dir(basepath('app/config/final-configurations-includes')),
            false,
            [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL],
            true
        ));

        //El respaldo que se dejó de hacer. Mira el nombre del archivo más reciente, no su fecha
        //en disco, que cambia al copiar la carpeta (ADR 0038 §2).
        SystemAlertRegistry::register(new SystemAlert(
            'backup-overdue',
            SystemAlert::SEVERITY_WARNING,
            fn() => __(SystemStatusController::LANG_GROUP, 'No hay un respaldo reciente de la base de datos: el último es más viejo que dos veces el intervalo configurado, o no hay ninguno. Revise que las tareas programadas del sistema se estén ejecutando.'),
            fn() => self::backupOverdue(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            true,
            'configurations-system-backups',
            __(SystemStatusController::LANG_GROUP, 'Respaldos')
        ));

        //Recorre un árbol: no va como aviso flotante, solo se evalúa en la página de avisos.
        SystemAlertRegistry::register(new SystemAlert(
            'server-delegated-broken-links',
            SystemAlert::SEVERITY_WARNING,
            fn() => sprintf(__(SystemStatusController::LANG_GROUP, 'Hay %d acceso(s) directo(s) roto(s).'), count(ServerDelegatedLinks::scan()['broken'])),
            fn() => count(ServerDelegatedLinks::scan()['broken']) > 0,
            false,
            [UsersModel::TYPE_USER_ROOT],
            false,
            'system-status-maintenance',
            __(SystemStatusController::LANG_GROUP, 'Estado y cachés')
        ));

        //Lo mismo: recorre un árbol, y solo se evalúa en la página de avisos.
        SystemAlertRegistry::register(new SystemAlert(
            'server-delegated-protected-links',
            SystemAlert::SEVERITY_DANGER,
            function (): string {
                $status = ServerDelegatedLinks::protectedStatus();
                $messages = [];
                if ($status['links'] !== []) {
                    $messages[] = sprintf(__(SystemStatusController::LANG_GROUP, 'Hay %d acceso(s) directo(s) hacia carpetas protegidas, de antes de protegerlas. Bórralos con «Borrar todos los accesos directos».'), count($status['links']));
                }
                if ($status['unreadable'] > 0) {
                    $messages[] = __(SystemStatusController::LANG_GROUP, 'No se pudo revisar si hay accesos directos hacia carpetas protegidas: el servidor web no puede leer statics/server-delegated o alguna de sus carpetas. Corrige sus permisos.');
                }
                return implode(' ', $messages);
            },
            fn() => ServerDelegatedLinks::protectedStatus() !== ['links' => [], 'unreadable' => 0],
            false,
            [UsersModel::TYPE_USER_ROOT],
            false,
            'system-status-maintenance',
            __(SystemStatusController::LANG_GROUP, 'Estado y cachés')
        ));

        //Recorre un árbol: no va flotante, pero también lo evalúan la tarjeta «Errores y avisos» del inicio de root y la tarea de avisos.
        /** @var array{exposed:int,legacy:int,incomplete:bool,failed:bool,skipped:int}|null $unmigrated La cuenta de la comprobación, para no repetirla en el texto */
        $unmigrated = null;
        SystemAlertRegistry::register(new SystemAlert(
            'security-unmigrated-private-files',
            SystemAlert::SEVERITY_DANGER,
            function () use (&$unmigrated): string {
                $status = $unmigrated ?? SystemHealth::unmigratedPrivateFilesStatus();
                $counts = SystemHealth::unmigratedPrivateFilesCounts($status);
                $messages = [];
                if ($counts !== []) {
                    $messages[] = sprintf(
                        __(SystemStatusController::LANG_GROUP, 'Archivos privados sin migrar. Guarda una copia de statics/uploads, ejecuta el simulacro (%s) y después protégelos (%s). En la Salud de la instalación, «Exportar MD» explica cuándo es una falsa alarma.'),
                        InstallationCommands::action('statics-protect-migrate'),
                        InstallationCommands::action('statics-protect-migrate --run')
                    );
                    $messages[] = implode(' · ', $counts) . '.';
                }
                if ($status['incomplete']) {
                    $messages[] = __(SystemStatusController::LANG_GROUP, 'No se pudo revisar si quedan archivos privados sin migrar: la base de datos no responde, el servidor web no puede leer alguna carpeta protegida o dentro de una hay un enlace simbólico a otra carpeta.');
                }
                return implode(' ', $messages);
            },
            function () use (&$unmigrated): bool {
                $unmigrated = SystemHealth::unmigratedPrivateFilesStatus();
                return $unmigrated['exposed'] > 0 || $unmigrated['legacy'] > 0 || $unmigrated['incomplete'];
            },
            false,
            [UsersModel::TYPE_USER_ROOT],
            false,
            'system-status-health',
            __(SystemStatusController::LANG_GROUP, 'Salud de la instalación')
        ));

        //Solo lee el último resultado guardado: no comprueba nada, y por eso puede ir flotante. Lo apaga una comprobación buena.
        SystemAlertRegistry::register(new SystemAlert(
            SystemHealth::PRIVATE_FILES_PROBE,
            SystemAlert::SEVERITY_DANGER,
            function (): string {
                $result = PrivateFilesProbe::result();
                if ($result === null || $result['moved']) {
                    return $result === null ? '' : __(SystemStatusController::LANG_GROUP, 'Archivos privados desde la web') . ': ' . SystemHealth::privateFilesProbeMoved($result);
                }
                return sprintf(__(SystemStatusController::LANG_GROUP, 'El servidor web entrega archivos de las carpetas privadas a quien sepa su dirección: se descargan %s.'), PrivateFilesProbe::listText($result['exposed'])) . ' ' . SystemHealth::privateFilesProbeFix();
            },
            fn(): bool => (PrivateFilesProbe::result()['exposed'] ?? []) !== [],
            false,
            [UsersModel::TYPE_USER_ROOT],
            true,
            'system-status-health',
            __(SystemStatusController::LANG_GROUP, 'Salud de la instalación'),
            ['tab' => SystemHealth::GROUP_SECURITY],
            fn(): string => (string) (PrivateFilesProbe::result()['exposedAt'] ?? '')
        ));

        //El correo retenido: informativo en local, aviso fuera. Desde el 2026-10-03 lo decide `MailDelivery`
        //y no el antiguo «modo de pruebas» (ADR 0043 §1); el texto ya no nombra un modo que no decide.
        SystemAlertRegistry::register(new SystemAlert(
            'mail-test-mode',
            is_local() ? SystemAlert::SEVERITY_INFO : SystemAlert::SEVERITY_WARNING,
            function (): string {
                $mailConfig = new MailConfig();
                $host = $mailConfig->testHost();
                $port = $mailConfig->testPort();
                return sprintf(
                    __(SystemStatusController::LANG_GROUP, 'El correo está retenido: todo va a %s:%d y, si ahí no hay nada escuchando, al buzón en disco. Nada sale al exterior.'),
                    is_string($host) ? $host : '',
                    is_int($port) ? $port : 0
                );
            },
            fn() => (new MailConfig())->testModeActive(),
            false,
            //Solo el principal: la configuración del correo es suya, y el texto lleva el host del sumidero.
            [UsersModel::TYPE_USER_ROOT],
            false,
            'configurations-integrations-mail',
            __(SystemStatusController::LANG_GROUP, 'Servidor de correo')
        ));

        //Los tres desajustes del correo (ADR 0043 §2). NINGUNO bloquea: las tres situaciones son
        //legítimas en algún caso; lo que no es legítimo es que no se vean.
        SystemAlertRegistry::register(new SystemAlert(
            'mail-sin-declarar',
            SystemAlert::SEVERITY_DANGER,
            fn(): string => __(SystemStatusController::LANG_GROUP, 'Esta instalación no declara su entorno, así que el correo NO se envía: se retiene. Cree «app/config/environment.php» con «local» o «production», o declare la entrega en la pantalla de Correo.'),
            fn(): bool => !AppEnvironment::isConfigured(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            false,
            'configurations-integrations-mail',
            __(SystemStatusController::LANG_GROUP, 'Servidor de correo')
        ));

        SystemAlertRegistry::register(new SystemAlert(
            'mail-retenido-en-produccion',
            SystemAlert::SEVERITY_DANGER,
            fn(): string => __(SystemStatusController::LANG_GROUP, 'Esta instalación es de producción y el correo está RETENIDO: nadie recibe nada, ni la recuperación de contraseña ni los códigos de acceso. Ponga la entrega en «Real» en la pantalla de Correo.'),
            fn(): bool => AppEnvironment::isConfigured()
                && AppEnvironment::get() === AppEnvironment::PRODUCTION
                && MailDelivery::goesToSink(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            false,
            'configurations-integrations-mail',
            __(SystemStatusController::LANG_GROUP, 'Servidor de correo')
        ));

        //Mira el valor EFECTIVO, no solo el entorno (ADR 0045 §4): antes del 2026-10-03, con el antiguo
        //modo en «off» y máquina local, el correo salía de verdad y no avisaba nada.
        SystemAlertRegistry::register(new SystemAlert(
            'mail-real-en-local',
            SystemAlert::SEVERITY_DANGER,
            fn(): string => __(SystemStatusController::LANG_GROUP, 'Esta máquina es local y el correo SALE DE VERDAD por el SMTP configurado: un correo de prueba puede llegarle a una persona real. Ponga la entrega en «Retenido» en la pantalla de Correo.'),
            fn(): bool => AppEnvironment::isConfigured()
                && AppEnvironment::get() === AppEnvironment::LOCAL
                && !MailDelivery::goesToSink(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            false,
            'configurations-integrations-mail',
            __(SystemStatusController::LANG_GROUP, 'Servidor de correo')
        ));

        //Los dos van FLOTANTES, y cuestan una consulta por página: `nagsFor()` filtra por rol antes
        //de evaluar, y lo contado se guarda por petición (MailLogMapper::$recentMemo).
        SystemAlertRegistry::register(new SystemAlert(
            'mail-con-fallos',
            SystemAlert::SEVERITY_DANGER,
            function (): string {
                $cuentas = MailLogMapper::recentCounts();
                $ultimo = MailLogMapper::lastFailure();
                //El MOTIVO del último, porque «3 fallos» no dice qué arreglar y el motivo casi siempre sí.
                $motivo = $ultimo !== null && isset($ultimo->reason) && is_string($ultimo->reason) && $ultimo->reason !== ''
                    ? (string) $ultimo->reason
                    : __(SystemStatusController::LANG_GROUP, 'sin motivo anotado');
                return sprintf(
                    __(SystemStatusController::LANG_GROUP, '%d correo(s) NO llegaron a ningún sitio en las últimas %d horas. El último falló por: %s. Mire el registro de correos para ver cuáles, y compruebe el servidor de correo con «%s».'),
                    $cuentas['failed'],
                    MailLogMapper::ALERT_WINDOW_HOURS,
                    mb_substr($motivo, 0, 200),
                    InstallationCommands::action('mail-doctor')
                );
            },
            fn(): bool => MailLogMapper::recentCounts()['failed'] >= MailLogMapper::ALERT_FAILED_THRESHOLD,
            //NO se puede ocultar: se apaga solo cuando la ventana pasa, y un fallo de correo que se
            //puede silenciar es otra vez un fallo que nadie ve.
            false,
            [UsersModel::TYPE_USER_ROOT],
            true,
            'logs-admin-index',
            __(SystemStatusController::LANG_GROUP, 'Registro de correos'),
            ['tab' => SystemStatusController::MAIL_LOG_TAB]
        ));

        //Errores nuevos desde la última visita de root a Registros › Errores (ADR 0060 §4).
        \PiecesPHP\Logs\NewErrorsAlert::register();

        //La IA que no consigue anotar lo que gasta (P344 b): la marca va en un archivo, no en la base, y la función sigue.
        SystemAlertRegistry::register(new SystemAlert(
            'ai-usage-write-failed',
            SystemAlert::SEVERITY_WARNING,
            function (): string {
                \PiecesPHP\AI\AILang::injectLang();
                $failure = \PiecesPHP\AI\AIGateway::usageWriteFailure();
                return strReplaceTemplate(__(\PiecesPHP\AI\AILang::LANG_GROUP, 'La IA no pudo anotar lo que gastó %count% vez/veces (la última, %last%): esas peticiones no cuentan para las cuotas. Suele ser la base de datos sin espacio, en solo lectura o sin permiso de escritura. Mira el registro de errores.'), [
                    '%count%' => (string) ($failure['count'] ?? 0),
                    '%last%' => (string) ($failure['last'] ?? ''),
                ]);
            },
            fn(): bool => \PiecesPHP\AI\AIGateway::usageWriteFailure() !== null,
            true,
            [UsersModel::TYPE_USER_ROOT],
            true,
            'logs-admin-index',
            null,
            ['tab' => \PiecesPHP\Logs\Controllers\LogsController::ERRORS_TAB],
            fn(): string => (string) (\PiecesPHP\AI\AIGateway::usageWriteFailure()['last'] ?? '')
        ));

        //Sin la tabla, `record()` calla: «no hay fallos» y «no hay datos» se leerían igual. El aviso
        //nombra el archivo que falta aplicar porque es lo único que salva a un clon que no lo aplicó.
        SystemAlertRegistry::register(new SystemAlert(
            'mail-log-sin-tabla',
            SystemAlert::SEVERITY_DANGER,
            fn(): string => sprintf(
                __(SystemStatusController::LANG_GROUP, 'Falta la tabla del registro de correos, así que NO se está anotando ningún envío: ni los que fallan. Aplique «%s» en la base de datos de esta instalación.'),
                MailLogMapper::UPDATE_FILE
            ),
            fn(): bool => !MailLogMapper::tableExists(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //La tabla está pero sin la columna del cuerpo: las filas se guardan, el contenido no, y lo que
        //no se guarda hoy no se recupera (ADR 0048). No es `mail-log-sin-tabla`: eso diría algo falso.
        SystemAlertRegistry::register(new SystemAlert(
            'mail-log-sin-cuerpo',
            SystemAlert::SEVERITY_WARNING,
            fn(): string => sprintf(
                __(SystemStatusController::LANG_GROUP, 'El registro de correos anota cada envío, pero NO guarda lo que decía: a su tabla le falta la columna del cuerpo. Aplique «%s» en la base de datos de esta instalación.'),
                MailLogMapper::BODY_UPDATE_FILE
            ),
            fn(): bool => MailLogMapper::tableExists() && !MailLogMapper::bodyColumnExists(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //Sin el libro, las tareas corren igual pero nada anota cuándo corrieron ni si fallaron (G10).
        SystemAlertRegistry::register(new SystemAlert(
            'task-runs-missing',
            SystemAlert::SEVERITY_WARNING,
            fn(): string => sprintf(
                __(SystemStatusController::LANG_GROUP, 'Falta la tabla del libro de tareas programadas: las tareas se ejecutan, pero no se anota cuándo ni si fallaron. Aplique «%s» en la base de datos de esta instalación.'),
                TaskRunMapper::UPDATE_FILE
            ),
            fn(): bool => !TaskRunMapper::tableExists(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //Sin el archivo, todo cambio de tipo se rechaza con 503: root tiene que saberlo antes de intentarlo.
        SystemAlertRegistry::register(new SystemAlert(
            'user-type-archive-sin-tabla',
            SystemAlert::SEVERITY_WARNING,
            fn(): string => sprintf(
                __(SystemStatusController::LANG_GROUP, 'Falta la tabla del archivo de cambios de tipo: no se puede cambiar el tipo de un usuario. Aplique «%s» en la base de datos de esta instalación.'),
                UserTypeArchiveMapper::UPDATE_FILE
            ),
            //Solo si la base dice que falta: si no contesta, el error va al registro y el aviso no afirma lo que no sabe.
            fn(): bool => UserTypeArchiveMapper::tableState() === false,
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //Sin la tabla, la entrada externa del MCP niega toda clave igual que si fuera mala: nada lo distinguiría.
        SystemAlertRegistry::register(new SystemAlert(
            'mcp-api-keys-sin-tabla',
            SystemAlert::SEVERITY_WARNING,
            fn(): string => sprintf(
                __(McpLang::LANG_GROUP, 'Falta la tabla de las claves de API del MCP: ningún programa externo puede consultar la plataforma. Aplique «%s» en la base de datos de esta instalación.'),
                McpApiKeyMapper::UPDATE_FILE
            ),
            //Solo si la base dice que falta: si no contesta, el error va al registro y el aviso no afirma lo que no sabe.
            fn(): bool => McpRoutes::ENABLE && McpApiKeys::tableState(McpApiKeys::TABLE) === false,
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //Sin la tabla del uso, la entrada externa no puede contar los topes de las claves y no sirve nada.
        SystemAlertRegistry::register(new SystemAlert(
            'mcp-api-key-usage-sin-tabla',
            SystemAlert::SEVERITY_WARNING,
            fn(): string => sprintf(
                __(McpLang::LANG_GROUP, 'Falta la tabla del uso de las claves de API del MCP: la entrada para programas externos no puede contar sus topes y no sirve ninguna petición. Aplique «%s» en la base de datos de esta instalación.'),
                McpApiKeyUsageMapper::UPDATE_FILE
            ),
            fn(): bool => McpRoutes::ENABLE && McpApiKeys::tableState(McpApiKeys::USAGE_TABLE) === false,
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //Rutas descartadas por su patrón (P57): fuera de local no tumban la instalación, pero tampoco existen.
        SystemAlertRegistry::register(new SystemAlert(
            'invalid-route-pattern',
            SystemAlert::SEVERITY_DANGER,
            function (): string {
                $rutas = InvalidRoutes::all();
                $nombres = array_map(fn(array $r): string => (string) $r['name'], $rutas);
                $muestra = array_slice($nombres, 0, 5);
                $resto = count($nombres) - count($muestra);
                $lista = implode(', ', $muestra) . ($resto > 0 ? ' y ' . $resto . ' más' : '');
                return sprintf(__(SystemStatusController::LANG_GROUP, 'Se descartaron %d ruta(s) por tener un patrón que no se puede analizar: %s. Están en el log; corrija su patrón.'), count($rutas), $lista);
            },
            fn() => count(InvalidRoutes::all()) > 0,
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //Sin environment.php la instalación es producción aunque se sirva desde localhost (P58).
        SystemAlertRegistry::register(new SystemAlert(
            'environment-not-configured',
            SystemAlert::SEVERITY_INFO,
            fn() => __(SystemStatusController::LANG_GROUP, 'El entorno no está configurado: la instalación funciona como producción. Crea src/app/config/environment.php desde environment.example.php.'),
            fn() => !AppEnvironment::isConfigured(),
            false,
            [UsersModel::TYPE_USER_ROOT],
            false
        ));

        //El código no trae llaves de MapBox: sin la del entorno en la base, los mapas del panel no cargan.
        SystemAlertRegistry::register(new SystemAlert(
            'mapbox-key-missing',
            SystemAlert::SEVERITY_WARNING,
            fn() => __(SystemStatusController::LANG_GROUP, 'No hay llave de MapBox para este entorno: los mapas del panel no cargan. Configúrela en Configuración › Sistema › Llaves de Mapas.'),
            fn() => self::mapboxKeyNeeded(self::mapScreens(), GenericContentPseudoMapper::getContentData(GenericContentPseudoMapper::CONTENT_MAPBOX_KEYS), is_local()),
            true,
            [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL],
            true,
            'helpers-system-generic-content-admin-forms-mapbox-keys',
            __(SystemStatusController::LANG_GROUP, 'Llaves de Mapas')
        ));

        //De fábrica, el soporte envía a una dirección de ejemplo (P305): el botón se ve, pero nadie recibe nada.
        SystemAlertRegistry::register(new SystemAlert(
            'support-recipients-placeholder',
            SystemAlert::SEVERITY_WARNING,
            fn() => __(SystemStatusController::LANG_GROUP, 'El formulario de soporte envía a una dirección de ejemplo: nadie recibe esas solicitudes. Pon la dirección de tu mesa de ayuda en $config[\'support_form_recipients\'] (src/app/config/config.php), o déjala vacía para quitar el botón de soporte.'),
            fn() => self::supportRecipientsArePlaceholders(get_config('support_form_recipients')),
            true,
            //Solo root: el arreglo es config.php, que el administrador general no puede tocar.
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //Sin lista de dominios permitidos, la aplicación construye sus enlaces con el Host que mande el navegador (P310).
        SystemAlertRegistry::register(new SystemAlert(
            'allowed-hosts-empty',
            SystemAlert::SEVERITY_WARNING,
            fn() => __(SystemStatusController::LANG_GROUP, 'La lista de dominios de confianza está vacía: la aplicación confía en el dominio que llega en cada petición para armar sus enlaces. Pon los tuyos en $config[\'allowed_hosts\'] (src/app/config/config.php); en local, el dominio con el que entras (por ejemplo, localhost). Un dominio como example.org admite también www.example.org.'),
            fn() => self::allowedHostsMissing(get_config('allowed_hosts')),
            true,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));

        //Un recurso estimado (ADR 0087 §5) tiene lector vacío: servido, su lista sale vacía hasta que el módulo exista.
        SystemAlertRegistry::register(new SystemAlert(
            'public-site-estimated-resources',
            SystemAlert::SEVERITY_WARNING,
            fn(): string => sprintf(
                __(SystemStatusController::LANG_GROUP, 'El sitio público usa datos estimados: %s. En el sitio servido esas listas salen vacías hasta que el módulo registre su lector real.'),
                implode(', ', self::estimatedResourcesInUse(PublicSite::activeSite(), ResourceRegistry::all()))
            ),
            fn(): bool => self::estimatedResourcesInUse(PublicSite::activeSite(), ResourceRegistry::all()) !== [],
            true,
            [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL],
            true,
            null,
            null,
            [],
            //Un recurso estimado nuevo cambia la versión: el aviso flotante cerrado vuelve a salir (como new-errors).
            fn(): string => self::estimatedNagVersion(self::estimatedResourcesInUse(PublicSite::activeSite(), ResourceRegistry::all()))
        ));
    }

    /**
     * La versión del aviso de datos estimados: la huella de la lista ordenada de recursos. Pura.
     *
     * @param string[] $names
     * @return string
     */
    public static function estimatedNagVersion(array $names): string
    {
        sort($names, \SORT_STRING);
        return substr(sha1(implode(',', $names)), 0, 12);
    }

    /**
     * Los recursos estimados (lector vacío) que importan: ninguno si no hay sitio público activo. Puro.
     *
     * @param string|null $activeSite El de PublicSite::activeSite()
     * @param array<string,ResourceContract> $resources Los de ResourceRegistry::all()
     * @return string[]
     */
    public static function estimatedResourcesInUse(?string $activeSite, array $resources): array
    {
        if ($activeSite === null) {
            return [];
        }
        $names = [];
        foreach ($resources as $contract) {
            if ($contract->isEstimated()) {
                $names[] = $contract->name;
            }
        }
        sort($names, \SORT_STRING);
        return $names;
    }

    /**
     * La causa para quien mira el aviso: la entera (rutas del servidor y su usuario) solo para root, que es quien puede
     * arreglarla, y en la terminal; a la administración general, a quién pedírselo.
     *
     * @return string
     */
    public static function appKeyPlaceholderCauseForViewer(): string
    {
        $viewer = getLoggedFrameworkUser();
        if ($viewer !== null && (int) $viewer->type !== UsersModel::TYPE_USER_ROOT) {
            return __(SystemStatusController::LANG_GROUP, 'Pida al administrador principal que la genere: él ve en este aviso qué lo impide.');
        }
        return self::appKeyPlaceholderCause(AppKeyring::directory());
    }

    /**
     * Por qué el arranque no generó la clave y qué hacer, ya traducido, para el aviso app-key-placeholder (H454).
     *
     * @param string|null $directory La carpeta de claves (AppKeyring::directory()); null: no hay
     * @return string
     */
    public static function appKeyPlaceholderCause(?string $directory): string
    {
        //Un guion que no ajusta esa carpeta no se nombra: mandaría a cambiar permisos para nada.
        $order = InstallationCommands::keysPermissionsScript($directory);
        $script = $order === null ? null : sprintf(InstallationCommands::permissionsNeedRoot()
            ? __(SystemStatusController::LANG_GROUP, 'ejecute, como root, el guion de permisos del paquete de la versión, descomprimido fuera del sitio en /root/<carpeta> (no el del sitio, que pudo cambiar quien lo controle): %s')
            : __(SystemStatusController::LANG_GROUP, 'ejecute el guion de permisos, con la cuenta dueña del sitio y no como root: %s'), $order);
        $fix = $script !== null
            ? sprintf(__(SystemStatusController::LANG_GROUP, '%s. Con la carpeta a la vista y escribible, el próximo arranque genera la clave.'), $script)
            : __(SystemStatusController::LANG_GROUP, 'dele el grupo del servidor web, con setgid y escritura de grupo (chgrp <grupo> <carpeta> && chmod 2770 <carpeta>); el próximo arranque genera la clave.');
        if ($directory === null) {
            return sprintf(__(SystemStatusController::LANG_GROUP, 'No hay carpeta de claves que la aplicación vea (secure-keys/ al lado de la de la aplicación, ni private/secure-keys/). Si ya existe, open_basedir no la incluye: añádala a la configuración de PHP del sitio. Si no, %s'), $fix);
        }
        $keyring = $directory . '/' . AppKeyring::FILE_NAME;
        if (is_file($keyring)) {
            return sprintf(__(SystemStatusController::LANG_GROUP, 'El llavero %s existe pero este proceso no lo puede leer: %s.'), $keyring, $script ?? __(SystemStatusController::LANG_GROUP, 'lo tienen que poder leer el servidor web y la terminal'));
        }
        if (!is_writable($directory)) {
            $user = function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
            $who = $user !== '' ? sprintf(__(SystemStatusController::LANG_GROUP, ' (usuario %s)'), $user) : '';
            return sprintf(__(SystemStatusController::LANG_GROUP, 'La carpeta de claves %s no la puede escribir este proceso%s: %s'), $directory, $who, $fix);
        }
        return sprintf(__(SystemStatusController::LANG_GROUP, 'Genere una con %s (la guarda en %s).'), InstallationCommands::action('generate-app-key'), $keyring);
    }

    /**
     * Si falta la lista de dominios permitidos, también en local (P415): no es un array o no tiene ninguna cadena no
     * vacía. Puro.
     *
     * @param mixed $allowed Lo configurado en allowed_hosts
     * @return bool
     */
    public static function allowedHostsMissing(mixed $allowed): bool
    {
        if (!is_array($allowed)) {
            return true;
        }
        //Lo mismo que cuenta la lista: una entrada que se normaliza a vacío («.», «:80») no es un dominio.
        foreach ($allowed as $host) {
            if (is_string($host) && \PiecesPHP\Core\AllowedHosts::normalize($host) !== '') {
                return false;
            }
        }
        return true;
    }

    /**
     * Si alguna dirección de soporte es de un dominio de ejemplo (RFC 2606: example.org, .com o .net, sin mayúsculas).
     * Puro, para probarlo sin base.
     *
     * @param mixed $recipients Lo configurado en support_form_recipients
     * @return bool
     */
    public static function supportRecipientsArePlaceholders(mixed $recipients): bool
    {
        if (!is_array($recipients)) {
            return false;
        }
        foreach ($recipients as $recipient) {
            if (is_string($recipient) && preg_match('/@example\.(org|com|net)$/i', trim($recipient)) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Las pantallas encendidas del panel que pintan un mapa. Una nueva con mapa se añade aquí.
     *
     * @return string[]
     */
    public static function mapScreens(): array
    {
        $screens = [];
        if (GeoRoutes::ENABLE) {
            $screens[] = 'geo';
        }
        if (LOCATIONS_ENABLED) {
            $screens[] = 'locations';
        }
        if (OrganizationsRoutes::ENABLE) {
            $screens[] = 'organizations';
        }
        if (DirectoryRoutes::ENABLE) {
            $screens[] = 'directory';
        }
        //«Mi perfil» lleva su mapa siempre que algún tipo de usuario tenga perfil.
        if (UserTypes::profileTypes() !== []) {
            $screens[] = 'profile';
        }
        return $screens;
    }

    /**
     * Si el aviso de la llave de MapBox procede: falta y alguna pantalla encendida pinta un mapa. Puro.
     *
     * @param string[] $screens Las de mapScreens()
     * @param mixed $keys Lo guardado en CONTENT_MAPBOX_KEYS
     * @param bool $local
     * @return bool
     */
    public static function mapboxKeyNeeded(array $screens, mixed $keys, bool $local): bool
    {
        return $screens !== [] && self::mapboxKeyMissing($keys, $local);
    }

    /**
     * Si falta la llave de MapBox del entorno: `keyLocal` en local y `keyDomain` fuera. Puro, para probarlo sin base.
     *
     * @param mixed $keys Lo guardado en CONTENT_MAPBOX_KEYS
     * @param bool $local
     * @return bool
     */
    public static function mapboxKeyMissing(mixed $keys, bool $local): bool
    {
        if (!is_array($keys)) {
            return true;
        }
        $key = $keys[$local ? 'keyLocal' : 'keyDomain'] ?? null;
        return !is_string($key) || trim($key) === '';
    }

    /**
     * @param string $segment
     * @return string
     */
    public static function staticRoute(string $segment = '')
    {
        return get_router()->getContainer()->get('staticRouteModulesResolver')(self::class, $segment, __DIR__ . '/Statics', self::ENABLE);
    }

    /**
     * Si el respaldo de la base lleva demasiado sin hacerse: más de dos intervalos, o ninguno.
     *
     * Con la política apagada no hay nada que echar en falta. La edad sale del NOMBRE del
     * archivo más reciente, que no cambia al copiar la carpeta (ADR 0038 §2).
     *
     * @return bool
     */
    protected static function backupOverdue(): bool
    {
        $policy = BackupPolicy::current();
        if ($policy['enabled'] !== true) {
            return false;
        }
        $latest = BackupRotation::latestDate(BackupPolicy::dumpsDirectory());
        if ($latest === null) {
            return true;
        }
        $elapsedMinutes = (time() - $latest->getTimestamp()) / 60;
        return $elapsedMinutes > ($policy['interval_minutes'] * 2);
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    protected static function staticResolver(RouteGroup $group)
    {
        $callableHandler = function (Request $request, Response $response, array $args) {
            $server = new ServerStatics();
            return $server->serve($request, $response, $args, __DIR__ . '/Statics');
        };
        $group->register([
            new Route('system-status/statics/[{params:.*}]', $callableHandler, self::class),
        ]);
        return $group;
    }
}
