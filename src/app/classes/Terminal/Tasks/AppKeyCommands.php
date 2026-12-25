<?php

/**
 * AppKeyCommands.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Crypto\AppKeyring;
use PiecesPHP\Core\Crypto\KeyRotation;
use PiecesPHP\Core\Crypto\WebProcessMark;
use Terminal\InstallationCommands;

/**
 * AppKeyCommands - Lo que hacen generate-app-key, store-app-key, rotate-app-key, retire-app-key, seal-legacy-data
 * (ADR 0061 §5, §7 y §11) y app-key-status (ADR 0104 §5).
 *
 * Aparte de las tareas para que las pruebas lo ejerzan sobre un llavero temporal. NUNCA imprime una clave: solo su
 * huella.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class AppKeyCommands
{
    const STATUS_CONFIRMED = 'CONFIRMADA';
    const STATUS_DIFFERENT = 'DISTINTA O ILEGIBLE';
    const STATUS_UNCONFIRMED = 'SIN CONFIRMAR';
    const STATUS_PLACEHOLDER = 'CLAVE DE RELLENO';
    const STATUS_TERMINAL_UNREADABLE = 'LA TERMINAL NO LEE EL LLAVERO';

    /**
     * Crea el llavero con una clave nueva. Solo si no hay llavero: con uno, se rota. La clave de ahora (la de config.php
     * o la de relleno) queda como anterior, así lo cifrado con ella se sigue leyendo.
     *
     * Si el llavero lo acaba de crear el arranque de este mismo proceso (bin/cli genera al arrancar con la de relleno), no
     * es un error: está hecho, y se dice con su huella (H454).
     *
     * @param string $keyringPath
     * @param AppKeyring $current
     * @param string|null $generatedThisBoot La huella que generó este arranque (Config::app_key_generated_this_boot())
     * @return string[] Las líneas que se imprimen
     * @throws \RuntimeException
     */
    public static function generate(string $keyringPath, AppKeyring $current, ?string $generatedThisBoot = null): array
    {
        if (is_file($keyringPath)) {
            $stored = AppKeyring::fromFile($keyringPath);
            if ($generatedThisBoot !== null && $stored !== null && $stored->currentFingerprint() === $generatedThisBoot) {
                return [
                    'La clave ya se generó en este arranque (huella ' . $generatedThisBoot . '), en ' . $keyringPath . ': no hay nada más que hacer.',
                    'Para cambiarla más adelante: ' . InstallationCommands::action('rotate-app-key') . '.',
                    self::checkWeb(),
                ];
            }
            throw new \RuntimeException('Ya hay un llavero en ' . $keyringPath . '. Para cambiar la clave: ' . InstallationCommands::action('rotate-app-key') . '.');
        }
        $keyring = $current->rotatedTo(AppKeyring::generateKey());
        if (!$keyring->save($keyringPath)) {
            throw new \RuntimeException('No se pudo escribir ' . $keyringPath . '.');
        }
        AppKeyring::set($keyring);
        //Con la clave ya guardada: ninguna sesión de app sigue renovándose (ADR 0092 §5).
        try {
            $closedApp = \PiecesPHP\UserSystem\Authentication\UserSessions::closeAllApp(\PiecesPHP\UserSystem\Authentication\UserSessions::REASON_APP_KEY_ROTATED);
        } catch (\Throwable $e) {
            throw new \RuntimeException('La clave nueva quedó guardada, pero no se cerraron las sesiones de app: ciérralas con ' . InstallationCommands::action('sessions-revoke-all confirm=yes') . ' (cierra también las de la web).', 0, $e);
        }
        return [
            'Sesiones de app cerradas: ' . $closedApp . '.',
            'Clave nueva guardada en ' . $keyringPath . ' (huella ' . $keyring->currentFingerprint() . ').',
            'La anterior (huella ' . $current->currentFingerprint() . ') queda en el llavero: lo cifrado con ella se sigue leyendo.',
            'Las sesiones y los tokens emitidos con la anterior dejan de valer. Si estaba en config.php, quítela de allí.',
            self::checkWeb(),
        ];
    }

    /**
     * Mueve la clave de config.php al llavero, SIN cambiarla.
     *
     * @param string $keyringPath
     * @param AppKeyring $current
     * @return string[]
     * @throws \RuntimeException
     */
    public static function store(string $keyringPath, AppKeyring $current): array
    {
        if (is_file($keyringPath)) {
            throw new \RuntimeException('Ya hay un llavero en ' . $keyringPath . ': no hay nada que mover.');
        }
        if (Config::app_key_is_placeholder($current->current())) {
            throw new \RuntimeException('La clave actual es la de relleno: no se guarda. Genere una con ' . InstallationCommands::action('generate-app-key') . '.');
        }
        $keyring = new AppKeyring($current->current(), [], AppKeyring::SOURCE_KEYRING);
        if (!$keyring->save($keyringPath)) {
            throw new \RuntimeException('No se pudo escribir ' . $keyringPath . '.');
        }
        AppKeyring::set($keyring);
        return [
            'Clave guardada en ' . $keyringPath . ' (huella ' . $keyring->currentFingerprint() . '), la misma de antes.',
            'Quítela ya de config.php: ese archivo se versiona.',
            self::checkWeb(),
        ];
    }

    /**
     * Rota: clave nueva, todo lo declarado vuelto a cifrar con ella, la vieja al llavero. Sin respaldo hecho no rota.
     *
     * @param string $keyringPath
     * @param AppKeyring $current
     * @param \PDO $database
     * @param callable():(string|null) $backup Hace el respaldo y devuelve su archivo, o null si falló
     * @return string[]
     * @throws \Throwable Si algo falla: nada cambia
     */
    public static function rotate(string $keyringPath, AppKeyring $current, \PDO $database, callable $backup): array
    {
        $backupFile = $backup();
        if (!is_string($backupFile) || $backupFile === '') {
            throw new \RuntimeException('El respaldo de la base falló: no se rota.');
        }
        $next = $current->rotatedTo(AppKeyring::generateKey());
        $report = (new KeyRotation($database))->rotate($current, $next, $keyringPath);
        AppKeyring::set($next);
        $lines = [
            'Respaldo: ' . $backupFile,
            'Clave nueva (huella ' . $next->currentFingerprint() . '); la anterior (huella ' . $current->currentFingerprint() . ') queda en el llavero.',
        ];
        foreach ($report as $site => $counts) {
            $lines[] = "  {$site}: " . ($counts['note'] !== '' ? $counts['note'] : "{$counts['resealed']} de {$counts['rows']} vueltos a cifrar" . ($counts['unreadable'] > 0 ? ", {$counts['unreadable']} ilegibles (se dejan como estaban)" : ''));
        }
        $lines[] = 'Las sesiones y los tokens emitidos con la anterior dejan de valer.';
        $lines[] = self::checkWeb();
        return $lines;
    }

    /**
     * Vuelve a cifrar con la clave actual lo que quedó en un formato de antes de la 9 (o con una clave anterior), SIN
     * cambiar la clave ni cerrar sesiones. Sin respaldo hecho no escribe.
     *
     * @param AppKeyring $current
     * @param \PDO $database
     * @param callable():(string|null) $backup Hace el respaldo y devuelve su archivo, o null si falló
     * @return string[]
     * @throws \Throwable Si algo falla: nada cambia
     */
    public static function sealLegacy(AppKeyring $current, \PDO $database, callable $backup): array
    {
        $backupFile = $backup();
        if (!is_string($backupFile) || $backupFile === '') {
            throw new \RuntimeException('El respaldo de la base falló: no se escribe nada.');
        }
        $report = (new KeyRotation($database))->sealLegacy($current);
        $lines = [
            'Respaldo: ' . $backupFile,
            'Clave actual (huella ' . $current->currentFingerprint() . '), sin cambiarla.',
        ];
        foreach ($report as $site => $counts) {
            $lines[] = "  {$site}: " . ($counts['note'] !== '' ? $counts['note'] : "{$counts['resealed']} de {$counts['rows']} pendientes vueltos a cifrar" . ($counts['unreadable'] > 0 ? ", {$counts['unreadable']} ilegibles (se dejan como estaban)" : ''));
        }
        return $lines;
    }

    /**
     * @param string $keyringPath
     * @param AppKeyring $current
     * @param \PDO $database
     * @param string $fingerprint
     * @return string[]
     * @throws \RuntimeException Si no se puede retirar
     */
    public static function retire(string $keyringPath, AppKeyring $current, \PDO $database, string $fingerprint): array
    {
        $why = (new KeyRotation($database))->retire($current, $fingerprint, $keyringPath);
        if ($why !== '') {
            throw new \RuntimeException($why);
        }
        AppKeyring::set($current->withoutPrevious($fingerprint));
        return ['Clave anterior ' . $fingerprint . ' retirada del llavero.'];
    }

    /**
     * La última línea de lo que crea o cambia la clave: que la terminal la guarde no dice que la web la lea.
     *
     * @param string|null $appDirectory Otra carpeta de la aplicación: solo para las suites.
     * @return string
     */
    public static function checkWeb(?string $appDirectory = null): string
    {
        return 'Compruebe que la web la lee: abra el sitio en el navegador y ejecute ' . InstallationCommands::action('app-key-status', $appDirectory) . '.';
    }

    /**
     * Si la web usa la misma clave que la terminal, según la marca que deja la web (ADR 0104 §5). Solo lee.
     *
     * @param string|null $keyringPath null: no hay carpeta de claves
     * @param AppKeyring $terminal El que usa la terminal
     * @param bool $terminalUnreadable Config::app_keyring_unreadable()
     * @param string $markPath La marca de la web
     * @param int $now
     * @param string|null $appDirectory Otra carpeta de la aplicación: solo para las suites.
     * @param int|null $keyringTime Solo para las suites.
     * @return array{status:string,exitCode:int,lines:string[]}
     */
    public static function status(?string $keyringPath, AppKeyring $terminal, bool $terminalUnreadable, string $markPath, int $now, ?string $appDirectory = null, ?int $keyringTime = null): array
    {
        $sources = [
            AppKeyring::SOURCE_KEYRING => 'del llavero',
            AppKeyring::SOURCE_CONFIG => 'de config.php',
            AppKeyring::SOURCE_DEFAULT => 'de relleno, la de omisión',
        ];
        $mark = WebProcessMark::read($markPath);
        $lines = ['Terminal: usa la clave ' . $sources[$terminal->source()] . ' (huella ' . $terminal->currentFingerprint() . ').'];
        if ($mark !== null) {
            $lines[] = 'Web: usuario ' . self::nameOrId($mark['user'], $mark['uid']) . ', grupo ' . self::nameOrId($mark['group'], $mark['gid']) . '; usa la clave '
                . $sources[$mark['source']] . ($mark['placeholder'] && $mark['source'] !== AppKeyring::SOURCE_DEFAULT ? ', que es la de relleno: es pública' : '') . ' (huella ' . $mark['fingerprint'] . '). Vista por última vez: ' . $mark['writtenAt'] . '.';
        }

        //Sin «x» en la carpeta, is_file() da falso y el llavero parece no existir.
        $closedFolder = $keyringPath !== null && !is_executable(dirname($keyringPath));
        if ($keyringPath !== null && ($terminalUnreadable || $closedFolder)) {
            $user = function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
            $group = function_exists('posix_getegid') && function_exists('posix_getgrgid') ? posix_getgrgid(posix_getegid()) : false;
            return self::statusResult(
                $lines,
                self::STATUS_TERMINAL_UNREADABLE,
                1,
                $closedFolder ? 'Este usuario de la terminal no puede entrar en ' . dirname($keyringPath) . '.' : "Este usuario de la terminal no puede leer {$keyringPath}, o el archivo está mal formado.",
                'El problema es de la terminal, no de la web: así no se puede comparar. ' . self::accessFix('La terminal', $user !== false ? $user['name'] : null, $group !== false ? $group['name'] : null, $keyringPath, 'repita esta orden', $appDirectory)
            );
        }
        if (Config::app_key_is_placeholder($terminal->current())) {
            return self::statusResult($lines, self::STATUS_PLACEHOLDER, 1, 'La clave en uso es la de relleno, que es pública. No se arregla con permisos de lectura: genere una con ' . InstallationCommands::action('generate-app-key', $appDirectory) . '.');
        }

        $cannotWrite = ' Si sigue igual, la web no puede escribir en ' . dirname($markPath) . ': revise los permisos de esa carpeta.';
        $openSite = 'Abra el sitio en el navegador y repita esta orden.';
        if ($mark === null) {
            return self::statusResult($lines, self::STATUS_UNCONFIRMED, 2, (is_file($markPath) ? 'La marca de la web no se entiende.' : 'La web todavía no ha dejado su marca.') . ' ' . $openSite);
        }
        switch (WebProcessMark::staleReason($mark['time'], WebProcessMark::keyringTime($keyringPath, $keyringTime), WebProcessMark::TRUST_SECONDS, $now)) {
            case WebProcessMark::STALE_FUTURE:
                return self::statusResult($lines, self::STATUS_UNCONFIRMED, 2, 'La marca de la web tiene una fecha futura. ' . $openSite);
            case WebProcessMark::STALE_BEFORE_KEYRING:
                return self::statusResult($lines, self::STATUS_UNCONFIRMED, 2, 'La marca de la web es anterior al llavero. Espere un minuto, abra el sitio en el navegador y repita esta orden.' . $cannotWrite);
            case WebProcessMark::STALE_OLD:
                return self::statusResult($lines, self::STATUS_UNCONFIRMED, 2, 'La marca de la web tiene más de 48 horas. ' . $openSite . $cannotWrite);
        }

        $fix = $terminal->source() === AppKeyring::SOURCE_KEYRING && $keyringPath !== null
            ? [self::accessFix('El servidor web', $mark['user'], $mark['group'], $keyringPath, 'abra el sitio en el navegador y repita esta orden', $appDirectory)]
            : [];
        if ($terminal->source() === AppKeyring::SOURCE_KEYRING && !$mark['keyringReadable']) {
            return self::statusResult($lines, self::STATUS_DIFFERENT, 1, $mark['keyringExists']
                ? 'ILEGIBLE: la web ve el llavero y no lo puede leer.'
                : 'ILEGIBLE: la web no ve el llavero: no puede entrar en su carpeta, o sirve otra instalación.', ...$fix);
        }
        if ($mark['fingerprint'] !== $terminal->currentFingerprint()) {
            return self::statusResult($lines, self::STATUS_DIFFERENT, 1, 'DISTINTA: la web usa otra clave (huella ' . $mark['fingerprint'] . ') que la terminal (huella ' . $terminal->currentFingerprint() . ').', ...[...$fix, ($fix !== [] ? 'Si sigue igual, la web lee otro llavero: compruebe' : 'Compruebe') . ' que el sitio sirve esta instalación.']);
        }
        if ($terminal->source() !== AppKeyring::SOURCE_KEYRING) {
            return self::statusResult($lines, self::STATUS_CONFIRMED, 0, 'La web usa la misma clave que la terminal.', 'AVISO: está en config.php, que se versiona. Muévala con ' . InstallationCommands::action('store-app-key', $appDirectory) . '.');
        }
        return self::statusResult($lines, self::STATUS_CONFIRMED, 0, 'La web lee el llavero y usa la misma clave que la terminal.');
    }

    /**
     * @param string[] $lines Lo que ya se sabe de la terminal y de la web
     * @param string $status STATUS_*
     * @param int $exitCode
     * @param string ...$more Por qué y qué hacer
     * @return array{status:string,exitCode:int,lines:string[]}
     */
    private static function statusResult(array $lines, string $status, int $exitCode, string ...$more): array
    {
        return ['status' => $status, 'exitCode' => $exitCode, 'lines' => [...$lines, "Resultado: {$status}.", ...array_values($more)]];
    }

    /**
     * Qué tiene que cumplirse para que ese proceso lea el llavero: el guion que lo deja así, si lo hay; si no, las rutas y los
     * permisos. No se da por hecho si el acceso le llega como dueño o por el grupo: cambia de un servidor a otro.
     *
     * @param string $who
     * @param string|null $user
     * @param string|null $group
     * @param string $keyringPath
     * @param string $then Qué hacer después
     * @param string|null $appDirectory
     * @return string
     */
    private static function accessFix(string $who, ?string $user, ?string $group, string $keyringPath, string $then, ?string $appDirectory): string
    {
        $folder = dirname($keyringPath);
        $script = InstallationCommands::keysPermissionsScript($folder, $appDirectory);
        if ($script !== null) {
            return InstallationCommands::permissionsNeedRoot($appDirectory)
                ? "Descomprima el paquete de la versión fuera del sitio y ejecute, como root, su guion de permisos (<carpeta> es donde lo descomprimió): {$script}. No use el del sitio ni una copia suya: quien controle el sitio pudo cambiarlo. Después, {$then}."
                : "Ejecute el guion de permisos, con la cuenta dueña del sitio y no como root: {$script}. Después, {$then}.";
        }
        $who .= $user !== null && $group !== null ? " (usuario {$user}, grupo {$group})" : '';
        return "{$who} tiene que poder entrar en {$folder} y leer {$keyringPath}: siendo su dueño, o por el grupo, con la carpeta en 2770 y el archivo en 0640."
            . " Ajústelo quien administra el servidor; después {$then}.";
    }

    /**
     * @param string|null $name
     * @param int|null $id
     * @return string
     */
    private static function nameOrId(?string $name, ?int $id): string
    {
        return $name ?? ($id !== null ? "n.º {$id}" : 'desconocido');
    }

    /**
     * La ruta del llavero de la instalación, o una excepción que dice qué falta.
     *
     * @return string
     * @throws \RuntimeException
     */
    public static function installationPath(): string
    {
        $path = AppKeyring::defaultPath();
        if ($path === null) {
            throw new \RuntimeException('No hay carpeta de claves que la aplicación vea (secure-keys/ al lado de la de la aplicación, ni private/secure-keys/). Si ya existe, open_basedir no la incluye. Si no, la crea el guion de permisos'
                . (InstallationCommands::permissionsNeedRoot() ? ', que se lanza como root desde el paquete de la versión, no desde el sitio: ' : ', con la cuenta dueña del sitio y no como root: ') . InstallationCommands::permissions());
        }
        return $path;
    }

    /**
     * La conexión de la aplicación, o una excepción.
     *
     * @return \PDO
     * @throws \RuntimeException
     */
    public static function database(): \PDO
    {
        $database = (new BaseModel())->getDatabase();
        if (!$database instanceof \PDO) {
            throw new \RuntimeException('No hay conexión a la base de datos.');
        }
        return $database;
    }
}
