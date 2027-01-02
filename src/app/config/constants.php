<?php

/**
 * @pcsphp-config ambos
 * Qué conviene editar aquí: qué módulos están activos (las constantes *_MODULE y *_ENABLE) y los datos de tu proyecto (prefijos telefónicos, nacionalidades, monedas). Las rutas, los grupos de idioma y las listas de IA son del framework.
 */

/**
 * constants.php
 */

/**
 * Constantes globales: aquí ya existen las funciones del framework, pero lo que se define no existe en config.php ni en
 * lang.php. Formato: source-docs/project/docs/piecesphp/content/configuration.md, «constants.php».
 */

//── Del framework: no lo edites ──
//Errores
if (!defined('LOG_ERRORS_PATH')) { //GenericHandler puede haberla definido antes, con un aviso temprano.
    define('LOG_ERRORS_PATH', app_basepath('logs'));
}
if (!defined('LOG_ERRORS_BACKUP_PATH')) {
    define('LOG_ERRORS_BACKUP_PATH', app_basepath('logs/olds'));
}

//Configuraciones
define('APP_CONFIGURATION_MODULE', true);
define('CONNECT_AS_ANOTHER_USER_ID_COOKIE_NAME', 'asUserID');
//Ya no activa nada (P204); se quita en la 10.
define('CONNECT_AS_ANOTHER_USER_ID_GET_PARAM_NAME', 'asUser');
define('ROOT_ORIGINAL_ID_CONFIG_NAME', 'RootOriginalID');
define('ROOT_ID_AS_CONNECT_CONFIG_NAME', 'RootIsLoggedAsUser');

//── Del clon ──
//Importación y exportación sobre DataTransfer (lote 8, ADR 0022)
define('DATA_IMPORT_EXPORT_MODULE', true);
//Los importadores y exportadores de usuarios del módulo; en false, sin rutas, sin enlace en Ajustes ni fila en el centro
define('DATA_IMPORT_EXPORT_USERS', true);

//Módulo de imágenes integrado
define('PIECES_PHP_DYNAMIC_IMAGES_ENABLE', true);

//Ubicaciones
define('LOCATIONS_ENABLED', true);
define('LOCATIONS_LANG_GROUP', 'locationBackend');

//Temporizadores
define('ACTIVE_TIMER', true);

//Gestor de archivos
define('FILE_MANAGER_MODULE', true);
//Gestor de archivos, capa del editor de textos (subir y explorar desde el editor)
define('FILE_MANAGER_RICH_EDITOR_MODULE', true);

//Publicaciones
define('PUBLICATIONS_MODULE', true);

//Directorio
define('DIRECTORY_MODULE', true);

//Datos geográficos (geovisor)
define('GEO_MODULE', true);

//Notificaciones
define('NOTIFICATIONS_MODULE', true);

//Servidor MCP y asistente del panel
define('MCP_MODULE', true);

//Noticias
define('NEWS_MODULE', true);

//Módulo de documentos
define('DOCUMENTS_MODULE_ENABLE', true);

//Formularios
define('FORMS_MODULE_ENABLE', true);
define('FORMS_MODULE_CATEGORIES_ENABLE', true);
define('FORMS_MODULE_DOCUMENTS_TYPES_ENABLE', true);

//Registro de eventos
define('EVENTS_LOG_MODULE', true);

//Contactos: quien escribe por el formulario de contacto o se suscribe
define('NEWSLETTER_MODULE', true);

//Traducciones por API
define('API_TRANSLATION_MODULE', true);
define('API_AI_TRANSLATIONS_ACTIVE', false);

//── Del framework: no lo edites ──
//Inteligencia artificial
define('AI_OPENAI', 'OpenAI');
define('AI_MISTRAL', 'Mistral');
define('TRANSLATION_AI_LIST', [
    AI_OPENAI => 'OpenAI',
    AI_MISTRAL => 'Mistral',
]);
define('AI_MODELS', [
    AI_OPENAI => [
        'gpt-3.5-turbo' => 'gpt-3.5-turbo',
        'gpt-3.5-turbo-instruct' => 'gpt-3.5-turbo-instruct',
        'gpt-4' => 'gpt-4',
        'gpt-4-turbo' => 'gpt-4-turbo',
        'gpt-4o' => 'gpt-4o',
        'gpt-3.5-turbo-0125' => 'gpt-3.5-turbo-0125',
    ],
    AI_MISTRAL => [
        'mistral-tiny' => 'mistral-tiny',
        'mistral-small' => 'mistral-small',
        'mistral-medium' => 'mistral-medium',
        'mistral-large' => 'mistral-large',
        'mixtral-8x7b' => 'mixtral-8x7b',
        'open-mixtral-8x22b' => 'open-mixtral-8x22b',
    ],
]);

//── Del clon ──
//API
define('API_MODULE', true);
define('API_CRONJOBS', true);
//La API de usuarios (core/api/users/…): perfil, foto, recuperar la contraseña con código y renovar la sesión de una app.
//En true solo si una app u otro cliente la usa: el panel y su inicio de sesión no la necesitan.
define('API_USERS', false);
//El alta de usuarios sin sesión por la API. Apagada, la ruta responde como una que no existe.
define('API_PUBLIC_SIGNUP', false);
define('API_REPORTS', true);

//Organizaciones
define('ORGANIZATIONS_MODULE', CRITICAL_CONSTANTS['ORGANIZATIONS_MODULE']);

//Aprobaciones
define('SYSTEM_APPROVALS_MODULE', true);

//Contenidos genéricos
define('HOME_IMAGE_BANNER', true);

//── Del framework: no lo edites ──
//Otras
define('ADMIN_AREA_PATH_JS', 'statics/admin-area/js');

//Traducciones
define('ADMIN_MENU_LANG_GROUP', 'sidebarAdminZone');
define('SUPPORT_FORM_ADMIN_LANG_GROUP', 'supportFormAdminZone');
define('CROPPER_ADAPTER_LANG_GROUP', 'cropper');
define('LOGIN_REPORT_LANG_GROUP', 'loginReport');
define('MAIL_TEMPLATES_LANG_GROUP', 'mailTemplates');
define('USER_LOGIN_LANG_GROUP', 'userLogin');
define('GENERAL_LANG_GROUP', 'general');
define('LANG_GROUP', 'public');
define('MAILING_GENERAL_LANG_GROUP', 'mailingGeneral');

//── Del clon ──
//Proyecto
define('GLOBAL_LANG_GROUP', 'global');

//Apagarlo se lleva por delante el enlace de baja de los correos.
define('PUBLIC_AREA_VIEWS', true);
define('PUBLIC_AREA_CONTACT_FORMS', true);
