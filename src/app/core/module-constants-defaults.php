<?php
/**
 * module-constants-defaults.php
 */

//Carga DESPUÉS de config/constants.php: uno anterior a la 10.54.0 o a la 10.65.0, o de la 10.82.0 o anterior, no trae
//alguna de estas, y sin ella cae el sitio entero. Lo que el proyecto definió no se toca.
if (!defined('DIRECTORY_MODULE')) {
    define('DIRECTORY_MODULE', true);
}
if (!defined('GEO_MODULE')) {
    define('GEO_MODULE', true);
}
if (!defined('NOTIFICATIONS_MODULE')) {
    define('NOTIFICATIONS_MODULE', true);
}
if (!defined('MCP_MODULE')) {
    define('MCP_MODULE', true);
}
if (!defined('DATA_IMPORT_EXPORT_USERS')) {
    define('DATA_IMPORT_EXPORT_USERS', true);
}
//Hereda de la pantalla: quien apagó el gestor no lo encuentra abierto a todos al actualizar.
if (!defined('FILE_MANAGER_RICH_EDITOR_MODULE')) {
    if (FILE_MANAGER_MODULE) {
        define('FILE_MANAGER_RICH_EDITOR_MODULE', true);
    } else {
        define('FILE_MANAGER_RICH_EDITOR_MODULE', false);
    }
}
