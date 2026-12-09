<?php

/**
 * @pcsphp-config framework
 * Qué conviene editar aquí: nada: carga las traducciones dinámicas.
 */

use PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper;
use PiecesPHP\Core\BaseEventDispatcher;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Helpers\Directories\DirectoryObject;
use PiecesPHP\LocalizationSystem\Util\DynamicTranslationsHelper;
use PiecesPHP\LocalizationSystem\Util\ProjectTranslations;

$addDynamicTranslationsLogicFunction = function () {

    /* Variables de configuración */
    $DYNAMIC_TRANSLATIONS_CONFIG = get_config('DYNAMIC_TRANSLATIONS');
    $baseFolderName = $DYNAMIC_TRANSLATIONS_CONFIG['folderName'];
    $filePrefix = $DYNAMIC_TRANSLATIONS_CONFIG['filePrefix'];
    $dataConfigName = $DYNAMIC_TRANSLATIONS_CONFIG['dataConfigName'];
    $lastDateConfigName = $DYNAMIC_TRANSLATIONS_CONFIG['lastDateConfigName'];

    /* Las traducciones de proyecto en PHP: app/lang/project-translations/, que la web no escribe (ADR 0094) */
    ProjectTranslations::load();
    //La carpeta de siempre: de ella solo se lee y escribe el JSON; un .php que quede aquí no se carga.
    $langDynamicTranslationsDirectory = new DirectoryObject(basepath("app/lang/{$baseFolderName}/"));

    /* Lectura de traducciones dinámicas presentes en base de datos */

    //Registros en base de datos de traducciones dinámicas
    $currentJSONTranslationsPackage = DynamicTranslationsHelper::getCurrentDynamicTranslationsJSON();
    $currentJSONTranslationsData = $currentJSONTranslationsPackage->getData();
    $currentDatabaseData = GenericContentPseudoMapper::getContentData($dataConfigName);
    $currentDatabaseLastDate = GenericContentPseudoMapper::getContentData($lastDateConfigName);
    $currentDatabaseLastDate = $currentDatabaseLastDate instanceof \DateTime ? $currentDatabaseLastDate : null;

    /* Actualizar traducciones locales del JSON con las de la base de datos, si es necesario */
    if ($currentDatabaseLastDate !== null && $currentDatabaseLastDate >= $currentJSONTranslationsPackage->getUpdated()) {

        //Revisar si hay traducciones en la base de datos que no estén en el JSON
        foreach ($currentDatabaseData as $lang => $groupedTranslations) {
            //Crear el idioma si no existe
            if (!isset($currentJSONTranslationsData[$lang])) {
                $currentJSONTranslationsData[$lang] = [];
            }
            foreach ($groupedTranslations as $group => $translations) {
                //Crear el grupo si no existe
                if (!isset($currentJSONTranslationsData[$lang][$group])) {
                    $currentJSONTranslationsData[$lang][$group] = [];
                }
                //Añadir las traducciones del grupo
                foreach ($translations as $key => $value) {
                    $currentJSONTranslationsData[$lang][$group][$key] = $value;
                }
            }
        }

        //Guardar los datos en el JSON; la base solo se vacía si quedaron escritos, o se perderían.
        $currentJSONTranslationsPackage->setData($currentJSONTranslationsData);
        if (DynamicTranslationsHelper::saveCurrentDynamicTranslationsJSON($currentJSONTranslationsPackage)) {

            //Limpiar base de datos
            GenericContentPseudoMapper::setContentData($dataConfigName, []);
            GenericContentPseudoMapper::setContentData($lastDateConfigName, new \DateTime('1990-01-01 00:00:00'));

            //Agregar log de actualización
            $fileByUpdateDate = append_to_path_system($langDynamicTranslationsDirectory->getPath(), $filePrefix . date('Y-m-d H:i:s') . '.json');
            if (!DynamicTranslationsHelper::writeJSONFile($fileByUpdateDate, $currentJSONTranslationsPackage)) {
                log_exception(new \RuntimeException("Traducciones dinámicas: no se pudo escribir la copia {$fileByUpdateDate}; el JSON actual sí está escrito."));
            }

            //Cada volcado deja una copia: se conservan las 20 más recientes. Solo los nombres <prefijo><fecha>.json, que
            //ordenan por fecha; current-translations.json y los temporales no casan.
            $datedCopyPattern = '/^' . preg_quote($filePrefix, '/') . '\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.json$/';
            $folderEntries = scandir($langDynamicTranslationsDirectory->getPath());
            $datedCopies = [];
            foreach (is_array($folderEntries) ? $folderEntries : [] as $folderEntry) {
                if (preg_match($datedCopyPattern, $folderEntry) === 1) {
                    $datedCopies[] = $folderEntry;
                }
            }
            sort($datedCopies, \SORT_STRING);
            foreach (array_slice($datedCopies, 0, max(0, count($datedCopies) - 20)) as $oldCopy) {
                $oldCopyPath = append_to_path_system($langDynamicTranslationsDirectory->getPath(), $oldCopy);
                if (is_file($oldCopyPath)) {
                    //RETORNO-IGNORADO: una copia antigua que no se pudo borrar se reintenta en el volcado siguiente.
                    unlink($oldCopyPath);
                }
            }

        } else {
            log_exception(new \RuntimeException('Traducciones dinámicas: no se pudo escribir current-translations.json; las pendientes siguen en la base.'));
        }

    }

    /* Inyectar traducciones del JSON en el sistema */
    $currentJSONTranslationsData = $currentJSONTranslationsPackage->getData();
    foreach ($currentJSONTranslationsData as $lang => $langTranslations) {
        foreach ($langTranslations as $group => $groupTranslations) {
            foreach ($groupTranslations as $key => $value) {
                Config::addLangMessage($lang, $group, $key, $value);
            }
        }
    }

    /**
     * @category GlobalMethodDispatch
     */
    BaseEventDispatcher::defaultDispatch(BaseEventDispatcher::EVENT_ADD_DYNAMIC_TRANSLATIONS_NAME, null);

};

($addDynamicTranslationsLogicFunction)();
set_config('add_dynamic_translations', $addDynamicTranslationsLogicFunction);
