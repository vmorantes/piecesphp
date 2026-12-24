<?php

//Con qué usuario trabaja una orden de la terminal (ADR 0104 §4): la decisión entera, el orden del cambio y sus paradas. Ser
//root de verdad no se prueba aquí: la suite corre como un usuario normal.
//@areas nucleo

use PiecesPHP\Core\TerminalUser;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/terminal-user', function ($args) {

    echoTerminal("\e[33m[TEST:TerminalUser] Una orden lanzada como root trabaja como el dueño de la aplicación\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
    };

    try {
        echoTerminal('[a] La decisión');
        $cases = [
            ['a1 un usuario normal: nada cambia', [1000, false, true, 1000, true], TerminalUser::KEEP],
            ['a2 un usuario normal con --as-root: se ignora', [1000, true, true, 0, false], TerminalUser::KEEP],
            ['a3 sin saber quién es (sin posix ni /proc): nada cambia', [null, false, false, 1000, false], TerminalUser::KEEP],
            ['a4 root: pasa al dueño de la carpeta', [0, false, true, 1000, true], TerminalUser::SWITCH_TO_OWNER],
            ['a5 root con --as-root: sigue como root', [0, true, true, 1000, true], TerminalUser::STAY_ROOT],
            ['a6 root con --as-root, también donde si no se pararía', [0, true, false, 0, false], TerminalUser::STAY_ROOT],
            ['a7 root, y la carpeta es de root: se para', [0, false, true, 0, true], TerminalUser::STOP_OWNER_ROOT],
            ['a8 root, y el dueño no tiene cuenta: se para', [0, false, true, 4242, false], TerminalUser::STOP_OWNER_WITHOUT_ACCOUNT],
            ['a9 root sin posix: se para', [0, false, false, 1000, false], TerminalUser::STOP_NO_POSIX],
            ['a10 root, y no se puede leer el dueño: se para', [0, false, true, null, false], TerminalUser::STOP_OWNER_UNKNOWN],
        ];
        foreach ($cases as [$name, $arguments, $expected]) {
            $decision = TerminalUser::decide(...$arguments);
            $check($decision === $expected, $name, $decision);
        }
        echoTerminal(' ');

        echoTerminal('[b] Lo que se dice');
        $check(TerminalUser::message(TerminalUser::KEEP, '/zz', 1000) === null && TerminalUser::message(TerminalUser::SWITCH_TO_OWNER, '/zz', 1000) === null, 'b1 cuando va bien, nada: cada línea de un cron es un correo');
        $check(str_starts_with((string) TerminalUser::message(TerminalUser::STAY_ROOT, '/zz', 1000), 'AVISO: con --as-root'), 'b2 con --as-root, un aviso');
        foreach ([TerminalUser::STOP_OWNER_ROOT => 'es de root', TerminalUser::STOP_OWNER_WITHOUT_ACCOUNT => 'uid 4242', TerminalUser::STOP_NO_POSIX => 'funciones posix', TerminalUser::STOP_OWNER_UNKNOWN => 'no se pudo leer'] as $stop => $reason) {
            $text = (string) TerminalUser::message($stop, '/zz/sitio', 4242);
            echoTerminal("      | {$text}");
            $check(str_starts_with($text, 'PARA: ') && str_contains($text, '/zz/sitio') && str_contains($text, $reason) && str_contains($text, '--as-root') && str_contains($text, 'No se ha hecho nada.'), "b3 {$stop}: el motivo, la carpeta y qué hacer");
        }
        echoTerminal(' ');

        echoTerminal('[c] El cambio, con las llamadas al sistema de mentira');
        $change = function (?string $failing, array $ids = [33, 33, 44, 44]): array {
            $user = new class($failing, $ids) extends TerminalUser {
                /** @var string[] */
                public array $calls = [];

                /**
                 * @param string|null $failing
                 * @param int[] $ids
                 */
                public function __construct(private ?string $failing, private array $ids)
                {
                }

                public function run(): ?string
                {
                    return $this->become('zz', 33, 44);
                }

                protected function initGroups(string $name, int $gid): bool
                {
                    $this->calls[] = "grupos {$name} {$gid}";
                    return $this->failing !== 'grupos';
                }

                protected function setGroup(int $gid): bool
                {
                    $this->calls[] = "grupo {$gid}";
                    return $this->failing !== 'grupo';
                }

                protected function setUser(int $uid): bool
                {
                    $this->calls[] = "usuario {$uid}";
                    return $this->failing !== 'usuario';
                }

                protected function currentIds(): array
                {
                    return $this->ids;
                }
            };
            return [$user->run(), $user->calls];
        };
        $whole = ['grupos zz 44', 'grupo 44', 'usuario 33'];
        $check($change(null) === [null, $whole], 'c1 los grupos, el grupo y, al final, el usuario');
        $check($change('grupos') === ['posix_initgroups', [$whole[0]]], 'c2 si fallan los grupos, no sigue');
        $check($change('grupo') === ['posix_setgid', array_slice($whole, 0, 2)], 'c3 si falla el grupo, no sigue');
        $check($change('usuario') === ['posix_setuid', $whole], 'c4 si falla el usuario, lo dice');
        foreach ([[0, 33, 44, 44], [33, 0, 44, 44], [33, 33, 0, 44], [33, 33, 44, 0]] as $i => $ids) {
            $check($change(null, $ids)[0] !== null, 'c5.' . ($i + 1) . ' si todo dice que sí pero un identificador sigue siendo de root, falla');
        }
        echoTerminal(' ');

        echoTerminal('[d] Lo que hace el arranque: seguir o parar, como root de mentira');
        $boot = function (bool $asRoot, ?int $uid = 0, ?int $owner = 33, bool $posix = true, bool $account = true, bool $fails = false): array {
            $user = new class($uid, $owner, $posix, $account, $fails) extends TerminalUser {
                /**
                 * @param array<string,string> $environment
                 */
                public function __construct(private ?int $uid, private ?int $owner, private bool $posix, private bool $account, private bool $fails, public string $said = '', public array $environment = [])
                {
                }

                public function run(bool $asRoot): bool
                {
                    return $this->apply('/zz', $asRoot);
                }

                protected function effectiveUid(): ?int
                {
                    return $this->uid;
                }

                protected function ownerOf(string $path): ?int
                {
                    return $this->owner;
                }

                protected function hasPosix(): bool
                {
                    return $this->posix;
                }

                protected function accountOf(int $uid): ?array
                {
                    return $this->account ? ['name' => 'zz', 'uid' => $uid, 'gid' => 44, 'dir' => '/home/zz'] : null;
                }

                protected function become(string $name, int $uid, int $gid): ?string
                {
                    $this->said .= "[cambia a {$name} {$uid} {$gid}]";
                    return $this->fails ? 'posix_setuid' : null;
                }

                protected function setEnvironment(array $values): void
                {
                    $this->environment = $values;
                }

                protected function say(string $line): void
                {
                    $this->said .= $line;
                }
            };
            return [$user->run($asRoot), $user->said, $user->environment];
        };
        $check($boot(false) === [true, '[cambia a zz 33 44]', ['HOME' => '/home/zz', 'USER' => 'zz', 'LOGNAME' => 'zz']], 'd1 root: cambia, sin decir nada, con el HOME, el USER y el LOGNAME de la cuenta');
        [$continues, $said, $environment] = $boot(true);
        $check($continues && str_starts_with($said, 'AVISO: ') && !str_contains($said, '[cambia') && $environment === [], 'd2 root con --as-root: sigue sin cambiar y avisa', $said);
        $check($boot(true, uid: 1000) === [true, '', []], 'd3 un usuario normal: sigue, sin decir nada');
        [$continues, $said, $environment] = $boot(false, fails: true);
        $check(!$continues && str_contains($said, 'PARA: no se pudo pasar de root al usuario zz (posix_setuid)') && $environment === [], 'd4 si el cambio falla, PARA: nunca sigue a medias', $said);
        foreach (['es de root' => $boot(false, owner: 0), 'sin cuenta' => $boot(false, account: false), 'sin posix' => $boot(false, posix: false), 'sin poder leer el dueño' => $boot(false, owner: null)] as $name => [$continues, $said]) {
            $check(!$continues && str_starts_with($said, 'PARA: '), "d5 {$name}: PARA y no cambia", $said);
        }
        echoTerminal(' ');

        echoTerminal('[e] De verdad, como usuario normal');
        $run = function (string $arguments): array {
            $output = [];
            $code = 1;
            //RETORNO-IGNORADO: `exec()` devuelve la última línea; lo que se lee es $output entero.
            exec(escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg(basepath('index.php')) . " cli --local {$arguments} 2>&1", $output, $code);
            return [$code, implode("\n", $output)];
        };
        [$plainCode, $plain] = $run('_list-actions');
        [$code, $withOption] = $run('--as-root _list-actions');
        [$lastCode, $optionLast] = $run('_list-actions --as-root');
        $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
        if ($isRoot) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m e1: esta suite corre como root.");
        } else {
            $check($plainCode === 0 && $plain !== '' && $code === 0 && $withOption === $plain && $lastCode === 0 && $optionLast === $plain, 'e1 --as-root, delante o detrás de la acción, no cambia la salida ni el código, ni avisa', mb_substr($withOption, 0, 200));
        }
        $source = (string) file_get_contents(basepath('app/core/bootstrap.php'));
        $applied = strpos($source, 'TerminalUser::applyAtBoot(');
        $read = strpos($source, 'getArgumentValue(\PiecesPHP\Core\TerminalUser::OPTION)');
        $removed = strpos($source, 'removeArgument(\PiecesPHP\Core\TerminalUser::OPTION)');
        $check($applied !== false && $read !== false && $removed !== false && $read < $removed && $removed < $applied && $applied < strpos($source, 'set_error_handler(') && $applied < strpos($source, 'GenericHandler.php'), 'e2 el arranque lee la opción, la retira y cambia de usuario antes del manejador de errores');
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Una orden de la terminal lanzada como root trabaja como el dueño de la carpeta de la aplicación: la decisión entera, los textos, el orden del cambio de usuario y sus paradas a medias. Como usuario normal nada cambia.')->setEffects([CliActions::EFFECT_NONE])->register();
