<?php

/**
 * ProtectFileMiddleware.php
 */

namespace PiecesPHP\Core\Statics;

use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\SystemStatus\ServerDelegatedLinks;

/**
 * ProtectFileMiddleware - Middleware/Helper para proteger directorios de archivos estáticos.
 *
 * Permite crear archivos .htaccess para redirigir peticiones a index.php y
 * gestionar la entrega de archivos protegidos mediante PHP.
 *
 * @package     PiecesPHP\Core\Statics
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class ProtectFileMiddleware
{
    const POLICY_SESSION = 'session';
    const POLICY_VALIDATOR = 'validator';
    const POLICY_PUBLIC = 'public';

    /**
     * La huella de las carpetas protegidas en la última revisión de los enlaces de server-delegated.
     */
    const LINKS_MARKER = 'app/cache/protected-directories.txt';

    /**
     * @var array<string, callable> Directorios protegidos y sus validadores
     */
    private static array $protectedDirectories = [];

    /**
     * @var array<string, string> Directorios protegidos y su política (POLICY_*)
     */
    private static array $policies = [];

    /**
     * Registra un directorio protegido y su validador. Lo privado de la carpeta lleva el sufijo en disco (ProtectedUploads).
     *
     * @param string $directory Ruta absoluta del directorio a proteger
     * @param callable|null $validator Función de validación. Recibe (Request $request, string $filePath) y debe devolver bool. Sin ella, nadie entra.
     * @param string|null $indexFile Sin uso: se conserva la firma. El .htaccess de la vuelta atrás lo da rewriteHtaccessContent()
     * @param string $policy POLICY_SESSION o POLICY_VALIDATOR: la política que ve quien lee la configuración
     * @return void
     */
    public static function protect(string $directory, ?callable $validator = null, ?string $indexFile = null, string $policy = self::POLICY_VALIDATOR): void
    {
        //UNA CARPETA QUE NO SE PUEDE PROTEGER NO SE DEJA SERVIBLE: si falta se crea, y si no se puede
        //crear o resolver, se lanza en vez de salir callado.
        if (!InheritedDirectory::create($directory)) {
            throw new \RuntimeException("No se pudo crear la carpeta protegida {$directory}.");
        }
        $realDirectory = realpath($directory);
        if ($realDirectory === false || !is_dir($realDirectory)) {
            throw new \RuntimeException("No se pudo resolver la carpeta protegida {$directory}.");
        }

        //Aquí NO se escribe .htaccess: protege el sufijo, y el siguiente arranque repondría los que retira statics-protect-migrate.
        //SIN VALIDADOR, FALLA CERRADO: una carpeta registrada sin decir quién entra no se sirve a nadie.
        self::$protectedDirectories[$realDirectory] = $validator ?: static function (Request $request, string $filePath): bool {
            return false;
        };
        self::$policies[$realDirectory] = $policy;
    }

    /**
     * Verifica si un archivo está en un directorio protegido y ejecuta el validador.
     *
     * @param string $filePath Ruta absoluta del archivo
     * @param Request $request Objeto de solicitud
     * @return bool|null True si es válido, False si es protegido pero inválido, Null si no es protegido.
     */
    public static function validateAccess(string $filePath, Request $request): ?bool
    {
        $realFilePath = realpath($filePath);
        if ($realFilePath === false) {
            return null;
        }

        foreach (self::$protectedDirectories as $dir => $validator) {
            if (self::isInside($realFilePath, $dir)) {
                return (bool) call_user_func($validator, $request, $realFilePath);
            }
        }

        return null;
    }

    /**
     * Verifica si una ruta absoluta está bajo algún directorio protegido.
     *
     * @param string $filePath Ruta del archivo
     * @return bool
     */
    public static function isProtected(string $filePath): bool
    {
        $realFilePath = realpath($filePath);
        if ($realFilePath === false) {
            //Si el archivo no existe, pero queremos saber si su RUTA teórica sería protegida
            //Usamos la ruta tal cual, normalizando separadores
            $path = str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $filePath);
            foreach (self::$protectedDirectories as $dir => $validator) {
                if (self::isInside($path, $dir)) {
                    return true;
                }
            }
            return false;
        }

        foreach (self::$protectedDirectories as $dir => $validator) {
            if (self::isInside($realFilePath, $dir)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Si la ruta es la carpeta o está dentro de ella.
     *
     * @param string $path
     * @param string $directory
     * @return bool
     */
    private static function isInside(string $path, string $directory): bool
    {
        //EL SEPARADOR ES OBLIGATORIO: sin él, `…/uno` cubriría también `…/uno-dos`.
        $directory = rtrim($directory, \DIRECTORY_SEPARATOR);
        return $path === $directory || mb_strpos($path, $directory . \DIRECTORY_SEPARATOR) === 0;
    }

    /**
     * Obtiene los directorios protegidos.
     *
     * @return array<string, callable>
     */
    public static function getProtectedDirectories(): array
    {
        return self::$protectedDirectories;
    }

    /**
     * El .htaccess de «reescribir todo» que protect() escribía en cada carpeta. Solo lo usa la vuelta atrás de
     * statics-protect-migrate, para reponerlo tal cual era.
     *
     * @param string $realDirectory
     * @param string|null $indexFile Ruta absoluta de index.php; por defecto, la del framework
     * @return string
     */
    public static function rewriteHtaccessContent(string $realDirectory, ?string $indexFile = null): string
    {
        $indexFileRelative = getRelativePath($realDirectory, $indexFile ?: basepath('index.php'));
        return "RewriteEngine On\nRewriteRule ^(.*)$ {$indexFileRelative} [L]\n";
    }

    /**
     * Protege un directorio con la política de sesión: se sirve a quien tenga una sesión activa.
     *
     * @param string $directory Ruta absoluta del directorio a proteger
     * @return void
     */
    public static function protectWithSession(string $directory): void
    {
        self::protect($directory, static function (Request $request, string $filePath): bool {
            //Con la sesión, no solo la firma (ADR 0061 §12), y con la regla de estado del panel (P320): una sesión cerrada,
            //un usuario inactivo, de una organización sin sesión o restringido a lo suyo no abren archivos.
            return \PiecesPHP\UserSystem\Authentication\UserSessions::jwtOpensProtectedFiles((string) SessionToken::getJWTReceived());
        }, null, self::POLICY_SESSION);
    }

    /**
     * La política de la carpeta protegida que contiene la ruta, o POLICY_PUBLIC si ninguna la contiene.
     *
     * @param string $filePath
     * @return string
     */
    public static function policyFor(string $filePath): string
    {
        $path = realpath($filePath);
        $path = $path !== false ? $path : str_replace(['/', '\\'], \DIRECTORY_SEPARATOR, $filePath);
        foreach (self::$policies as $directory => $policy) {
            if (self::isInside($path, $directory)) {
                return $policy;
            }
        }
        return self::POLICY_PUBLIC;
    }

    /**
     * @return array<string, string> Directorios protegidos y su política
     */
    public static function getPolicies(): array
    {
        return self::$policies;
    }

    /**
     * Lo que identifica al conjunto de carpetas protegidas, sin nombrarlas ni depender del orden en que se registran.
     *
     * @return string
     */
    public static function directoriesFingerprint(): string
    {
        $directories = array_keys(self::$protectedDirectories);
        sort($directories);
        return sha1(implode("\n", $directories));
    }

    /**
     * Si las carpetas protegidas no son las de la última vez, retira los enlaces de server-delegated que apuntan a ellas.
     * La llama el arranque con todas las extensiones ya cargadas; sin cambios solo lee la marca.
     *
     * @param string|null $markerPath Otra marca que la de src/app/cache: solo para las suites.
     * @param string $sapi
     * @return array{deleted:string[],failed:int,unreadable:int}|null Null: no tocaba, o no se pudo tomar la marca
     */
    public static function retireDelegatedLinksOnChange(?string $markerPath = null, string $sapi = \PHP_SAPI): ?array
    {
        //La terminal no: corre con otro usuario, y daría por revisado lo que ella no puede borrar.
        if (in_array($sapi, ['cli', 'cli-server'], true)) {
            return null;
        }
        $markerPath ??= basepath(self::LINKS_MARKER);
        $fingerprint = self::directoriesFingerprint();
        if (@file_get_contents($markerPath) === $fingerprint) {
            return null;
        }
        //SIN PODER ANOTARLO NO SE RECORRE: se repetiría en cada petición. La Salud de la instalación avisa de los que haya.
        $marker = @fopen($markerPath, 'c+');
        if ($marker === false) {
            self::logMarkerUnusable();
            return null;
        }
        try {
            //Uno solo a la vez; si este proceso muere a medias, la marca sigue sin poner y lo termina la petición siguiente.
            if (!flock($marker, \LOCK_EX | \LOCK_NB) || stream_get_contents($marker) === $fingerprint) {
                return null;
            }
            try {
                $result = ServerDelegatedLinks::deleteProtected();
            } catch (\Throwable $e) {
                log_exception($e);
                $result = ['deleted' => [], 'failed' => 0, 'unreadable' => 1];
            }
            if ($result['failed'] > 0 || $result['unreadable'] > 0) {
                log_soft_error("Enlaces de statics/server-delegated hacia carpetas protegidas: {$result['failed']} sin permiso para borrarse; {$result['unreadable']} carpeta(s) sin poder revisarse.");
            }
            //Con fallos también se anota: reintentar en cada petición no da el permiso que falta.
            //Se escribe encima y se recorta después: quien lea a la vez no se encuentra la marca vacía.
            if (rewind($marker) && @fwrite($marker, $fingerprint) === strlen($fingerprint)) {
                //RETORNO-IGNORADO: si sobrara algo, la petición siguiente vuelve a revisarlo.
                ftruncate($marker, strlen($fingerprint));
            }
            return $result;
        } finally {
            //RETORNO-IGNORADO: cerrar solo suelta el turno; lo escrito ya está.
            fclose($marker);
        }
    }

    /**
     * Anota que la marca no se puede escribir, una vez al día. log_soft_error() agrupa, pero suma cada repetición, y esto se
     * repite en cada petición: si ya está anotado hoy, o no se puede dejar constancia de que lo está, no se escribe nada.
     *
     * @param string|null $logsDirectory Otra carpeta que la de los registros: solo para las suites.
     * @return void
     */
    private static function logMarkerUnusable(?string $logsDirectory = null): void
    {
        $logsDirectory ??= defined('LOG_ERRORS_PATH') ? (string) LOG_ERRORS_PATH : app_basepath('logs');
        $exception = new \ErrorException('No se puede escribir ' . self::LINKS_MARKER . ': al cambiar las carpetas protegidas no se retiran sus accesos directos.', 0, \E_USER_NOTICE, __FILE__, __LINE__);
        $run = GenericHandler::testRun();
        $softKey = date('Ymd') . '/' . hash('sha256', 'log_soft_error|' . $exception->getFile() . '|' . $exception->getLine() . ($run !== null ? "|{$run}" : ''));
        if (GenericHandler::softCounter($logsDirectory, $softKey) !== null) {
            return;
        }
        //SIN CONTADOR NO SE AGRUPA: saldría una entrada por visita. La Salud ya avisa de que app/logs no se puede escribir.
        $dayDirectory = $logsDirectory . '/' . GenericHandler::DIRECTORY_SOFT . '/' . date('Ymd');
        if (is_link(dirname($dayDirectory)) || is_link($dayDirectory) || !InheritedDirectory::create($dayDirectory) || !is_writable($dayDirectory)) {
            return;
        }
        //RETORNO-IGNORADO: si no se puede anotar, no hay otro sitio donde decirlo.
        GenericHandler::logSoft($exception, 'log_soft_error', [], $logsDirectory);
    }
}
