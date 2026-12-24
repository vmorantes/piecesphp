<?php

/**
 * CleanLogsTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Email\MailDelivery;
use PiecesPHP\Core\Logs\ExpiredSessionsLog;
use PiecesPHP\Core\Logs\LogFile;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * CleanLogsTask.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 * @see https://misc.flogisoft.com/bash/tip_colors_and_formatting Colores para texto de terminal
 */
class CleanLogsTask extends TerminalTaskAbstract
{

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        //Procesar entrada
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'clean-logs';

        //Permisos
        $permissions = [
            UsersModel::TYPE_USER_ROOT,
        ];
        //Establecer propiedades
        $this->description = new StringArray([
            "Limpia los archivos de logs.\r\n",
            "\tParámetros:\r\n",
            "\t  N/A",
        ]);
        $this->route = "{$startRoute}/clean-logs[/]";
        $this->controller = self::class . '::main';
        $this->name = $name;
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray($permissions);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    /**
     * Borra los `.eml` del buzón en disco (`MailDelivery::outboxDirectory()`) y dice cuántos. Solo los que guarda
     * `Mailer::saveToOutbox()`, por su nombre: el directorio y lo demás que tenga se quedan. Con `$directory`, el de una prueba.
     *
     * @param string|null $directory
     * @param int $foreign Se le suma lo que hay y no es del buzón
     * @return int
     */
    public static function emptyOutbox(?string $directory = null, int &$foreign = 0): int
    {
        return LogFile::clearFolder($directory ?? MailDelivery::outboxDirectory(), '[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}_[0-9a-f]{8}\.eml', $foreign);
    }

    /**
     * Si la carpeta está y es de verdad. Una enlazada es de otro sitio: no se vacía, y se dice.
     *
     * @param string $directory
     * @param string[] $message
     * @return bool
     */
    private static function isOwnFolder(string $directory, array &$message): bool
    {
        if (is_link($directory)) {
            $message[] = "\e[33m{$directory} es un enlace a otra carpeta: NO se vacía.\e[39m";
            return false;
        }
        return is_dir($directory);
    }

    /**
     * Borra las anotaciones de traducciones faltantes y las carpetas que se queden vacías. En un enlace no se entra ni se borra.
     *
     * @param string $directory Con carpetas <grupo>/<idioma>/
     * @param int $foreign Se le suma lo que hay y no es una anotación, también los enlaces
     * @return int Las anotaciones borradas
     */
    private static function emptyMissingLang(string $directory, int &$foreign): int
    {
        $deleted = 0;
        foreach (glob($directory . '/*', \GLOB_ONLYDIR) ?: [] as $group) {
            if (is_link($group)) {
                $foreign++;
                continue;
            }
            foreach (glob($group . '/*', \GLOB_ONLYDIR) ?: [] as $lang) {
                if (is_link($lang)) {
                    $foreign++;
                    continue;
                }
                $deleted += LogFile::clearFolder($lang, '[^\/]+\.to-translate', $foreign);
                //RETORNO-IGNORADO: una carpeta que aún tiene algo se queda; lo que se informa son las anotaciones.
                @rmdir($lang);
            }
            //RETORNO-IGNORADO: una carpeta que aún tiene algo se queda; lo que se informa son las anotaciones.
            @rmdir($group);
        }
        return $deleted;
    }

    /**
     * Vacía un registro. Si no se pudo, se dice: antes se anunciaba «vaciado» igual.
     *
     * @param string $file
     * @param string $name
     * @param string $content
     * @return string Lo que pasó, para la terminal
     */
    private static function emptyFile(string $file, string $name, string $content = ''): string
    {
        if (LogFile::replace($file, $content)) {
            return "\e[34m{$name} vaciado.\e[39m";
        }
        return "\e[31m{$name} NO se pudo vaciar" . (is_link($file) ? ': es un enlace, y no se escribe a través de él' : '') . ".\e[39m";
    }

    /**
     * @param int $foreign
     * @param string $where
     * @param string[] $message
     * @return void
     */
    private static function sayForeign(int $foreign, string $where, array &$message): void
    {
        if ($foreign > 0) {
            $message[] = "\e[33m{$foreign} archivo(s) ajenos en {$where}, no se tocan.\e[39m";
        }
    }

    /**
     * Limpia los registros de esas carpetas. Aparte de main() para que una prueba lo haga sobre las suyas.
     *
     * @param string $logs La carpeta de registros
     * @param string $missingLang La de anotaciones de traducciones faltantes
     * @return string[] Lo que se hizo, para la terminal
     */
    public static function cleanDirectory(string $logs, string $missingLang): array
    {
        $message = [];

        //Log de errores: el formato viejo (ya no se escribe) y el nuevo, con sus trazas y contadores.
        if (is_file("{$logs}/error.log.json")) {
            $message[] = self::emptyFile("{$logs}/error.log.json", 'error.log.json', '[]');
        }
        $message[] = self::emptyFile("{$logs}/" . GenericHandler::FILE_ENTRIES, GenericHandler::FILE_ENTRIES);
        foreach ([GenericHandler::DIRECTORY_TRACES, GenericHandler::DIRECTORY_SOFT] as $folder) {
            //RETORNO-IGNORADO: clearStorage() no entra en una enlazada; aquí solo se dice.
            self::isOwnFolder("{$logs}/{$folder}", $message);
        }
        $foreign = 0;
        $removed = GenericHandler::clearStorage($logs, $foreign);
        $message[] = "\e[34m{$removed} trazas y contadores retirados.\e[39m";
        self::sayForeign($foreign, GenericHandler::DIRECTORY_TRACES . '/ y ' . GenericHandler::DIRECTORY_SOFT . '/', $message);

        //Log de errores plano
        $message[] = self::emptyFile("{$logs}/" . GenericHandler::FILE_PLAIN, GenericHandler::FILE_PLAIN);
        //Sin esta limpieza el log de deprecaciones crece sin límite en producción.
        $message[] = self::emptyFile("{$logs}/deprecations.log", 'deprecations.log');

        //Anotaciones de traducciones faltantes. Su consumidor es `scan-missing-lang`,
        //y sin limpieza el directorio crece sin fin: llegó a 1.586 archivos.
        if (self::isOwnFolder($missingLang, $message)) {
            $foreign = 0;
            $deletedLang = self::emptyMissingLang($missingLang, $foreign);
            $message[] = "\e[34mmissing-lang-messages vaciado ({$deletedLang} anotaciones).\e[39m";
            self::sayForeign($foreign, 'missing-lang-messages/', $message);
        }

        //El buzón en disco del correo retenido: cada .eml lleva el cuerpo EN CLARO, con sus adjuntos.
        $outbox = MailDelivery::outboxDirectory($logs);
        if (self::isOwnFolder($outbox, $message) || !is_link($outbox)) {
            $foreign = 0;
            $deletedMail = self::emptyOutbox($outbox, $foreign);
            $message[] = "\e[34mmail-outbox vaciado ({$deletedMail} .eml).\e[39m";
            self::sayForeign($foreign, 'mail-outbox/', $message);
        }

        //Histórico de logs de errores
        if (self::isOwnFolder("{$logs}/" . GenericHandler::DIRECTORY_ROTATED, $message)) {
            $foreign = 0;
            $deletedOlds = LogFile::clearFolder("{$logs}/" . GenericHandler::DIRECTORY_ROTATED, GenericHandler::FORM_ROTATED, $foreign);
            $message[] = "\e[34mLogs de errores antiguos vaciado ({$deletedOlds}).\e[39m";
            self::sayForeign($foreign, GenericHandler::DIRECTORY_ROTATED . '/', $message);
        }

        //Sesiones caducadas: el registro nuevo se vacía como los demás.
        $expiredSessionsLogFile = ExpiredSessionsLog::path($logs);
        if (is_file($expiredSessionsLogFile)) {
            $message[] = self::emptyFile($expiredSessionsLogFile, ExpiredSessionsLog::FILE_NAME);
        }
        $expiredSessionsRotated = ExpiredSessionsLog::rotatedPath($logs);
        if (is_file($expiredSessionsRotated) && @unlink($expiredSessionsRotated)) {
            $message[] = "\e[34m" . ExpiredSessionsLog::ROTATED_FILE_NAME . " retirado.\e[39m";
        }

        //La carpeta del formato viejo: sus `.json` llevan un token y NO se borran aquí
        //(ADR 0039 §4). Solo se retira la carpeta si ya está vacía.
        $expiredSessions = ExpiredSessionsLog::legacyFolder($logs);
        if (self::isOwnFolder($expiredSessions, $message)) {
            $left = array_diff(scandir($expiredSessions) ?: [], ['.', '..', '.keep']);
            if (count($left) === 0) {
                $message[] = @rmdir($expiredSessions)
                    ? "\e[34mexpired-sessions/ estaba vacía y se retiró.\e[39m"
                    : "\e[33mexpired-sessions/ está vacía pero no se pudo retirar.\e[39m";
            } else {
                $message[] = "\e[33mexpired-sessions/ conserva " . count($left) . " archivo(s) del formato viejo: llevan un token y NO se borran desde aquí. Revísela y vacíela a mano.\e[39m";
            }
        }
        return $message;
    }

    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {

        //Mensaje de respuesta
        $titleTask = "Eliminando archivos de logs";
        $message = [
            "\e[32m*** {$titleTask} ***\e[39m",
        ];

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            $baseLogsDirectory = basepath('app/logs');
            if (file_exists($baseLogsDirectory)) {
                $message = [...$message, ...self::cleanDirectory($baseLogsDirectory, app_basepath('lang/missing-lang-messages'))];
            }

        } catch (\Exception $e) {

            $message[] = "\e[31mHa ocurrido un error: {$e->getMessage()}\e[39m";
            log_exception($e);

        }

        $message[] = "\e[32m*** {$titleTask}, tarea finalizada ***\e[39m";
        if (count($message) > 1) {
            echoTerminal(implode("\r\n", $message));
        }
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new CleanLogsTask($startRoute, $namePrefix);
        $route = new Route(
            $instance->route,
            $instance->controller,
            $instance->name,
            $instance->method,
            $instance->requireLogin,
            null,
            $instance->rolesAllowed->getArrayCopy(),
            $instance->defaultParamsValues,
            $instance->middlewares
        );
        return $route;
    }

}
