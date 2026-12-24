<?php

/**
 * TerminalUser.php
 */

namespace PiecesPHP\Core;

/**
 * TerminalUser - Con qué usuario trabaja una orden de la terminal (ADR 0104 §4).
 *
 * Lanzada como root, trabaja como el dueño de la carpeta de la aplicación: lo que cree es del sitio y la web lo puede leer.
 * Si no puede saberlo o no puede cambiar, se para antes de escribir nada. Evita accidentes, no protege de un sitio
 * comprometido: root ya está ejecutando un código que ese usuario puede cambiar.
 *
 * El arranque la carga a mano, antes que los autoloads y que el manejador de errores: aquí no se usa nada del framework.
 *
 * @package     PiecesPHP\Core
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class TerminalUser
{
    /** Con ella, una orden lanzada como root sigue como root. */
    const OPTION = '--as-root';

    const KEEP = 'keep';
    const STAY_ROOT = 'stay-root';
    const SWITCH_TO_OWNER = 'switch';
    const STOP_NO_POSIX = 'stop-no-posix';
    const STOP_OWNER_UNKNOWN = 'stop-owner-unknown';
    const STOP_OWNER_ROOT = 'stop-owner-root';
    const STOP_OWNER_WITHOUT_ACCOUNT = 'stop-owner-without-account';

    const POSIX_FUNCTIONS = ['posix_getuid', 'posix_geteuid', 'posix_getgid', 'posix_getegid', 'posix_getpwuid', 'posix_initgroups', 'posix_setgid', 'posix_setuid'];

    /**
     * Qué hacer, sin mirar ni cambiar nada: todo entra por argumento.
     *
     * @param int|null $effectiveUid null: no se sabe (un sistema sin posix ni /proc); no hay root del que bajar
     * @param bool $asRoot Si vino --as-root
     * @param bool $hasPosix
     * @param int|null $owner El dueño de la carpeta de la aplicación; null si no se pudo leer
     * @param bool $ownerHasAccount
     * @return string KEEP, STAY_ROOT, SWITCH_TO_OWNER o STOP_*
     */
    public static function decide(?int $effectiveUid, bool $asRoot, bool $hasPosix, ?int $owner, bool $ownerHasAccount): string
    {
        if ($effectiveUid !== 0) {
            return self::KEEP;
        }
        if ($asRoot) {
            return self::STAY_ROOT;
        }
        if ($owner === null) {
            return self::STOP_OWNER_UNKNOWN;
        }
        if ($owner === 0) {
            return self::STOP_OWNER_ROOT;
        }
        if (!$hasPosix) {
            return self::STOP_NO_POSIX;
        }
        return $ownerHasAccount ? self::SWITCH_TO_OWNER : self::STOP_OWNER_WITHOUT_ACCOUNT;
    }

    /**
     * Lo que se dice por la salida de error; null si no se dice nada: un cron de root corre cada minuto, y cada línea es un
     * correo.
     *
     * @param string $decision
     * @param string $appDirectory
     * @param int|null $owner
     * @return string|null
     */
    public static function message(string $decision, string $appDirectory, ?int $owner): ?string
    {
        if ($decision === self::STAY_ROOT) {
            return 'AVISO: con ' . self::OPTION . ', esta orden sigue como root: lo que cree quedará de root y el sitio puede no poder leerlo ni cambiarlo.';
        }
        $reasons = [
            self::STOP_OWNER_UNKNOWN => 'no se pudo leer de quién es',
            self::STOP_OWNER_ROOT => 'es de root',
            self::STOP_OWNER_WITHOUT_ACCOUNT => "es del uid {$owner}, que no tiene cuenta en este sistema",
        ];
        if ($decision !== self::STOP_NO_POSIX && !isset($reasons[$decision])) {
            return null;
        }
        $start = "PARA: lanzada como root, una orden trabaja como el dueño de {$appDirectory}, y ";
        $again = 'repita la orden con ' . self::OPTION . ': seguirá como root, y lo que cree el sitio puede no poder leerlo. No se ha hecho nada.';
        return $decision === self::STOP_NO_POSIX
            ? $start . "a este PHP le faltan las funciones posix para cambiar de usuario (la extensión, o desactivadas con disable_functions). Actívelas, o lance la orden como ese usuario, o {$again}"
            : $start . "{$reasons[$decision]}. Ponga de dueño al usuario del sitio con el guion de permisos, o {$again}";
    }

    /**
     * Decide y cambia. Si no se puede, sale con 1 sin haber escrito nada.
     *
     * @param string $appDirectory La que contiene index.php
     * @param bool $asRoot
     * @return void
     */
    public static function applyAtBoot(string $appDirectory, bool $asRoot): void
    {
        if (!(new self())->apply($appDirectory, $asRoot)) {
            exit(1);
        }
    }

    /**
     * @param string $appDirectory
     * @param bool $asRoot
     * @return bool Si la orden sigue; false, tiene que parar
     */
    protected function apply(string $appDirectory, bool $asRoot): bool
    {
        $effectiveUid = $this->effectiveUid();
        if ($effectiveUid !== 0) {
            return true;
        }
        $owner = $this->ownerOf($appDirectory);
        $hasPosix = $this->hasPosix();
        $account = $hasPosix && $owner !== null ? $this->accountOf($owner) : null;
        $decision = self::decide($effectiveUid, $asRoot, $hasPosix, $owner, $account !== null);
        $message = self::message($decision, $appDirectory, $owner);
        if ($message !== null) {
            $this->say($message);
        }
        if ($decision === self::STAY_ROOT) {
            return true;
        }
        if ($decision !== self::SWITCH_TO_OWNER || $account === null) {
            return false;
        }
        $failed = $this->become($account['name'], $account['uid'], $account['gid']);
        if ($failed !== null) {
            $this->say("PARA: no se pudo pasar de root al usuario {$account['name']} ({$failed}). No se ha hecho nada.");
            return false;
        }
        $this->setEnvironment(['HOME' => $account['dir'], 'USER' => $account['name'], 'LOGNAME' => $account['name']]);
        return true;
    }

    /**
     * @param array<string,string> $values
     * @return void
     */
    protected function setEnvironment(array $values): void
    {
        foreach ($values as $name => $value) {
            //RETORNO-IGNORADO: si no cambia, una orden hija leería la configuración de root y no podría; no se escribe nada con ella.
            putenv("{$name}={$value}");
            $_SERVER[$name] = $value;
            if (isset($_ENV[$name])) {
                $_ENV[$name] = $value;
            }
        }
    }

    /**
     * Pasa a esa cuenta: los grupos y el grupo antes que el usuario, porque sin root ya no se pueden cambiar.
     *
     * @param string $name
     * @param int $uid
     * @param int $gid
     * @return string|null El paso que falló; null si quedó entero
     */
    protected function become(string $name, int $uid, int $gid): ?string
    {
        if (!$this->initGroups($name, $gid)) {
            return 'posix_initgroups';
        }
        if (!$this->setGroup($gid)) {
            return 'posix_setgid';
        }
        if (!$this->setUser($uid)) {
            return 'posix_setuid';
        }
        return $this->currentIds() === [$uid, $uid, $gid, $gid] ? null : 'los identificadores no son los pedidos';
    }

    /**
     * @param string $name
     * @param int $gid
     * @return bool
     */
    protected function initGroups(string $name, int $gid): bool
    {
        return posix_initgroups($name, $gid);
    }

    /**
     * @param int $gid
     * @return bool
     */
    protected function setGroup(int $gid): bool
    {
        return posix_setgid($gid);
    }

    /**
     * @param int $uid
     * @return bool
     */
    protected function setUser(int $uid): bool
    {
        return posix_setuid($uid);
    }

    /**
     * @return int[] El uid real y el efectivo, y el gid real y el efectivo
     */
    protected function currentIds(): array
    {
        return [posix_getuid(), posix_geteuid(), posix_getgid(), posix_getegid()];
    }

    /**
     * El uid efectivo; sin posix, el dueño de /proc/self (Linux); null si tampoco.
     *
     * @return int|null
     */
    protected function effectiveUid(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        return $this->ownerOf('/proc/self');
    }

    /**
     * @param string $path
     * @return int|null
     */
    protected function ownerOf(string $path): ?int
    {
        $owner = @fileowner($path);
        return $owner !== false ? $owner : null;
    }

    /**
     * @return bool
     */
    protected function hasPosix(): bool
    {
        return array_filter(self::POSIX_FUNCTIONS, fn(string $name): bool => !function_exists($name)) === [];
    }

    /**
     * @param int $uid
     * @return array{name:string,uid:int,gid:int,dir:string}|null
     */
    protected function accountOf(int $uid): ?array
    {
        $account = posix_getpwuid($uid);
        return $account !== false ? ['name' => $account['name'], 'uid' => $account['uid'], 'gid' => $account['gid'], 'dir' => $account['dir']] : null;
    }

    /**
     * @param string $line
     * @return void
     */
    protected function say(string $line): void
    {
        if (defined('STDERR')) {
            //RETORNO-IGNORADO: si la salida de error está cerrada no hay dónde decirlo; el código de salida lo dice igual.
            @fwrite(STDERR, $line . "\n");
        }
    }
}
