<?php

/**
 * ManualScreensTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Terminal\ManualScreens;
use Terminal\Shell;

/**
 * ManualScreensTask.
 *
 * Las pantallas del manual de usuario que cambiaron después de quedar al día con su capítulo, y cómo se ponen al día. Sin
 * argumentos solo lista: nada se da por bueno sin nombrarlo.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class ManualScreensTask extends TerminalTaskAbstract
{

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }

        $this->description = new StringArray([
            "Lista las pantallas del manual que cambiaron después de quedar al día con su capítulo. Sin argumentos no escribe.\r\n",
            "\tParámetros:\r\n",
            "\t  json=yes                          la lista, en una línea de JSON\r\n",
            "\t  files=<ruta>                      qué archivos mira la huella de esa pantalla (files=all, los de todas)\r\n",
            "\t  captured=<nombre>,<nombre>        apunta al día las pantallas de esas capturas\r\n",
            "\t  no-change=<ruta>,<ruta> reason=\"<motivo>\"\r\n",
            "\t                                    apunta al día esas pantallas: el cambio no se nota en el manual.\r\n",
            "\t                                    De una que el mapa ya no resuelve, borra su apunte\r\n",
            "\t  chapters=yes                      apunta las pantallas cuyo capítulo cambió de texto (bin/manual lo hace solo)\r\n",
            "\t  first=yes                         apunta todas como están hoy; solo mientras el archivo no esté en git\r\n",
        ]);
        $this->route = "{$startRoute}/manual-screens[/]";
        $this->controller = self::class . '::main';
        $this->name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'manual-screens';
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray([UsersModel::TYPE_USER_ROOT]);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {
        $modes = array_values(array_filter(['captured', 'no-change', 'chapters', 'first'], fn(string $name): bool => self::argument($name) !== null));
        if (count($modes) > 1) {
            self::stop('una sola cosa por orden: ' . implode(', ', $modes) . ' no van juntas.');
        }
        $json = self::argument('json') === 'yes';
        if ($json && $modes !== []) {
            self::stop('json=yes solo lista: no va con ' . $modes[0] . '.');
        }
        $broken = ManualScreens::broken();
        if ($broken !== null) {
            self::stop($broken);
        }
        $measured = ManualScreens::measure();
        $state = ManualScreens::state($measured['screens']);
        $status = ManualScreens::compare($measured['screens'], $state);
        $lost = ManualScreens::lost($measured['unwatched'], $state);
        $captures = ManualScreens::captures();

        $asked = self::argument('files');
        if ($asked !== null) {
            if ($asked !== 'all' && !isset($measured['screens'][$asked])) {
                self::stop("«{$asked}» no es una pantalla vigilada (" . ($measured['unwatched'][$asked] ?? 'ningún capítulo la cita') . ').');
            }
            foreach ($asked === 'all' ? $measured['screens'] : [$asked => $measured['screens'][$asked]] as $route => $screen) {
                echoTerminal($route);
                echoTerminal('    ' . implode("\n    ", [...$screen['files'], ...array_map(fn(string $site): string => "sin resolver: {$site}", $screen['unresolved'])]));
            }
            exit(0);
        }

        if ($modes === []) {
            $json ? self::printJson($measured, $status['pending'], $lost, $captures) : self::printList($measured, $status, $lost, $state, $captures);
            exit(0);
        }
        $problem = match ($modes[0]) {
            'captured' => self::captured($measured['screens'], $captures, self::names((string) self::argument('captured')), $status['pending']),
            'no-change' => self::noChange($measured, $status['pending'], $lost, self::names((string) self::argument('no-change')), (string) self::argument('reason')),
            'chapters' => self::chapters($measured['screens'], $status['unrecorded'], $state),
            default => self::first($measured['screens']),
        };
        if ($problem !== null) {
            self::stop($problem);
        }
        exit(0);
    }

    /**
     * @param string $name
     * @return string|null null si no se dio.
     */
    private static function argument(string $name): ?string
    {
        $value = TerminalData::instance()->getArgument($name);
        return is_string($value) ? trim($value) : ($value === null ? null : '');
    }

    /**
     * @param string $value Nombres separados por comas.
     * @return string[]
     */
    private static function names(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), fn(string $item): bool => $item !== '')));
    }

    /**
     * @param array<string,array<string,mixed>> $screens
     * @param array<string,string[]> $captures
     * @param string[] $names
     * @param string[] $pending
     * @return string|null Por qué se niega; null, hecho.
     */
    private static function captured(array $screens, array $captures, array $names, array $pending): ?string
    {
        if ($names === []) {
            return 'captured= no nombra ninguna captura.';
        }
        $routes = [];
        foreach ($names as $name) {
            $of = array_keys(array_filter($captures, fn(array $of): bool => in_array($name, $of, true)));
            if ($of === []) {
                return "«{$name}» no está en las recetas de las capturas; no se apunta ninguna.";
            }
            $routes[] = (string) $of[0];
        }
        $ready = [];
        foreach (array_unique($routes) as $route) {
            $others = array_diff($captures[$route], $names);
            if (!isset($screens[$route])) {
                echoTerminal("\e[33mAVISO:\e[39m «{$route}» no es una pantalla vigilada: no hay nada que apuntar.");
            } elseif (in_array($route, $pending, true) && $others !== []) {
                echoTerminal("\e[33mAVISO:\e[39m «{$route}» sigue pendiente: faltan sus capturas " . implode(', ', $others)
                    . '. Vale con todas en la misma orden (' . implode(',', $captures[$route]) . ') o, si el cambio no se nota, con no-change=.');
            } else {
                $ready[] = $route;
            }
        }
        return self::save($screens, $ready, ManualScreens::BY_CAPTURE);
    }

    /**
     * @param array{screens:array<string,array<string,mixed>>,unwatched:array<string,string>} $measured
     * @param string[] $pending
     * @param string[] $lost
     * @param string[] $routes
     * @param string $reason
     * @return string|null Por qué se niega; null, hecho.
     */
    private static function noChange(array $measured, array $pending, array $lost, array $routes, string $reason): ?string
    {
        if ($routes === []) {
            return 'no-change= no nombra ninguna ruta.';
        }
        if ($reason === '') {
            return 'falta reason="<motivo>": por qué el cambio no se nota en el manual.';
        }
        foreach ($routes as $route) {
            if (!isset($measured['screens'][$route]) && !in_array($route, $lost, true)) {
                return "«{$route}» no es una pantalla vigilada (" . ($measured['unwatched'][$route] ?? 'ningún capítulo la cita') . '); no se apunta ninguna.';
            }
        }
        $forget = array_values(array_intersect($routes, $lost));
        $ready = array_values(array_intersect($routes, $pending));
        foreach (array_diff($routes, $forget, $ready) as $route) {
            echoTerminal("\e[33mAVISO:\e[39m «{$route}» no estaba pendiente: se queda como estaba.");
        }
        if ($forget !== []) {
            if (!ManualScreens::forget($forget, $reason)) {
                return 'no se pudo escribir ' . ManualScreens::ownFile() . '; lo guardado queda como estaba.';
            }
            echoTerminal(count($forget) . ' pantalla(s) que YA NO SE VIGILAN, sin apunte: ' . implode(', ', $forget) . '. Si cambian, nadie avisará.');
        }
        return $ready === [] && $forget !== [] ? null : self::save($measured['screens'], $ready, ManualScreens::BY_NO_CHANGE, $reason);
    }

    /**
     * @param array<string,array<string,mixed>> $screens
     * @param string[] $unrecorded
     * @param array<string,array<string,string>> $state
     * @return string|null Por qué se niega; null, hecho.
     */
    private static function chapters(array $screens, array $unrecorded, array $state): ?string
    {
        if ($state === [] && !ManualScreens::isProject()) {
            return 'todavía no hay nada guardado en ' . ManualScreens::FRAMEWORK_FILE . ': la primera vez es con first=yes.';
        }
        $problem = self::save($screens, $unrecorded, ManualScreens::BY_CHAPTER);
        $changed = array_filter($unrecorded, fn(string $route): bool => isset($state[$route]) && ($state[$route]['screen'] ?? '') !== $screens[$route]['screen']);
        if ($problem === null && $changed !== []) {
            echoTerminal("\e[33mAVISO:\e[39m de ellas, estas habían cambiado y quedan al día por su capítulo: " . implode(', ', $changed) . '. Si lo que tocaste no habla de alguna, mírala.');
        }
        return $problem;
    }

    /**
     * La primera vez. Con el archivo ya en un commit, o si git no puede decirlo, se niega: daría por buenas las pendientes sin
     * mirarlas.
     *
     * @param array<string,array<string,mixed>> $screens
     * @return string|null Por qué se niega; null, hecho.
     */
    private static function first(array $screens): ?string
    {
        $file = ManualScreens::FRAMEWORK_FILE;
        $committed = self::committed($file);
        if (ManualScreens::isProject() || $committed === true) {
            return "{$file} ya está en git: first=yes es solo para la primera vez. Una pantalla pendiente se pone al día así: " . ManualScreens::WAYS_OUT . '.';
        }
        if ($committed === null && file_exists(ManualScreens::root() . '/' . $file)) {
            return "{$file} existe y git no puede decir si ya está en un commit: first=yes se niega ante la duda.";
        }
        return self::save($screens, array_map('strval', array_keys($screens)), ManualScreens::BY_FIRST);
    }

    /**
     * Si un archivo está en HEAD; null si git no lo puede decir.
     *
     * @param string $file Relativo a la raíz.
     * @return bool|null
     */
    private static function committed(string $file): ?bool
    {
        if (!Shell::available()) {
            return null;
        }
        //ls-tree sale con 0 y sin nada si no está; cat-file falla igual por eso que por cualquier otra causa.
        $line = exec('git -C ' . escapeshellarg(ManualScreens::root()) . ' ls-tree --name-only HEAD -- ' . escapeshellarg($file) . ' 2>/dev/null', $output, $status);
        return $line === false || $status !== 0 ? null : $line !== '';
    }

    /**
     * @param array<string,array<string,mixed>> $screens
     * @param string[] $routes
     * @param string $by
     * @param string|null $reason
     * @return string|null Por qué no se guardó; null, hecho.
     */
    private static function save(array $screens, array $routes, string $by, ?string $reason = null): ?string
    {
        //Sin la huella del texto, el próximo cambio del capítulo no se vería.
        if (array_filter($routes, fn(string $route): bool => $screens[$route]['text'] === '') !== []) {
            return 'el índice del manual es de antes de llevar la huella del texto: corre bin/manual y repite. No se apunta nada.';
        }
        if ($routes !== [] && !ManualScreens::record($screens, $routes, $by, $reason)) {
            return 'no se pudo escribir ' . ManualScreens::ownFile() . '; lo guardado queda como estaba.';
        }
        echoTerminal($routes === [] ? 'Nada que apuntar.' : count($routes) . " pantalla(s) al día («{$by}») en " . ManualScreens::ownFile() . ': ' . implode(', ', $routes) . '.');
        return null;
    }

    /**
     * @param array{screens:array<string,array<string,mixed>>,unwatched:array<string,string>} $measured
     * @param string[] $pending
     * @param string[] $lost
     * @param array<string,string[]> $captures
     * @return void
     */
    private static function printJson(array $measured, array $pending, array $lost, array $captures): void
    {
        //Una fila por captura: una ruta con dos sale dos veces; sin ninguna, una con `capture` nula.
        $rows = [];
        foreach ($pending as $route) {
            foreach ($captures[$route] ?? [null] as $capture) {
                $rows[] = ['route' => $route, 'chapter' => $measured['screens'][$route]['chapter'], 'capture' => $capture];
            }
        }
        //Las que dejaron de vigilarse también están pendientes; su captura no las pone al día, así que no se nombra.
        $cited = ManualScreens::chapters();
        foreach ($lost as $route) {
            $rows[] = ['route' => $route, 'chapter' => $cited[$route]['slug'] ?? '', 'capture' => null, 'lost' => $measured['unwatched'][$route]];
        }
        $unwatched = array_map(fn(string $route, string $reason): array => ['route' => $route, 'reason' => $reason], array_keys($measured['unwatched']), $measured['unwatched']);
        echoTerminal((string) json_encode(['pending' => $rows, 'watched' => count($measured['screens']), 'unwatched' => $unwatched], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array{screens:array<string,array<string,mixed>>,unwatched:array<string,string>} $measured
     * @param array{pending:string[],unrecorded:string[]} $status
     * @param string[] $lost
     * @param array<string,array<string,string>> $state
     * @param array<string,string[]> $captures
     * @return void
     */
    private static function printList(array $measured, array $status, array $lost, array $state, array $captures): void
    {
        foreach ($status['pending'] as $route) {
            echoTerminal("  {$route}  ·  capítulo {$measured['screens'][$route]['chapter']}  ·  captura " . (implode(', ', $captures[$route] ?? []) ?: 'ninguna'));
        }
        if ($status['unrecorded'] !== []) {
            echoTerminal("\e[33mAVISO:\e[39m " . count($status['unrecorded']) . ' sin apuntar, porque su capítulo cambió de texto o porque son nuevas (bin/cli manual-screens chapters=yes): ' . implode(', ', $status['unrecorded']) . '.');
        }
        foreach ($lost as $route) {
            echoTerminal("  {$route}  ·  DEJÓ DE VIGILARSE: {$measured['unwatched'][$route]}");
        }
        $partial = array_keys(array_filter($measured['screens'], fn(array $screen): bool => $screen['unresolved'] !== []));
        if ($partial !== []) {
            echoTerminal('  vigiladas a medias, con alguna vista que el mapa no resuelve: ' . count($partial) . ' (files=<ruta> dice cuál): ' . implode(', ', $partial));
        }
        $off = array_keys(array_intersect_key(array_filter($measured['unwatched'], fn(string $reason): bool => $reason === ManualScreens::NOT_REGISTERED), $state));
        if ($off !== []) {
            echoTerminal('  guardadas y sin registrar aquí, no se miran: ' . implode(', ', $off));
        }
        foreach (array_diff_key($measured['unwatched'], array_fill_keys($lost, true)) as $route => $reason) {
            echoTerminal("  sin vigilar: {$route}, {$reason}");
        }
        echoTerminal(count($status['pending']) . ' pantalla(s) pendiente(s) de ' . count($measured['screens']) . ' vigilada(s), ' . count($partial) . ' de ellas a medias; ' . count($lost) . ' que dejaron de vigilarse; ' . count($measured['unwatched']) . ' sin vigilar.');
        if ($status['pending'] !== []) {
            echoTerminal('Cómo se ponen al día: ' . ManualScreens::WAYS_OUT . '.');
        }
        if ($lost !== []) {
            echoTerminal('Las que dejaron de vigilarse: ' . ManualScreens::LOST_WAY_OUT . '.');
        }
    }

    /**
     * @param string $message
     * @return never
     */
    private static function stop(string $message): never
    {
        echoTerminal("\e[31mERROR:\e[39m {$message}");
        exit(1);
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new ManualScreensTask($startRoute, $namePrefix);
        return new Route(
            $instance->route,
            $instance->controller,
            $instance->name,
            $instance->method,
            $instance->requireLogin,
            null,
            [UsersModel::TYPE_USER_ROOT],
            $instance->defaultParamsValues,
            $instance->middlewares
        );
    }

}
