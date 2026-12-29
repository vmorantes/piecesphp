<?php

/**
 * SiteProjectFiles.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;
use Terminal\Distribution;

/**
 * SiteProjectFiles - Los tres archivos con los que cada proyecto trabaja su diseño (ADR 0099 §7): dos guiones cortos que
 * llaman a bin/cli y la guía files/design/LEEME.md. Salen de project-files/ con el nombre del sitio puesto, y nada propio
 * de una máquina: se commitean, y en otra darían un cambio falso.
 *
 * Cada uno lleva su huella: así se distingue el que dejó una versión anterior (se rehace) del cambiado a mano (no se pisa).
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteProjectFiles
{

    const COMPILE_SCRIPT = 'bin/public-site-compile';
    const PACKAGE_SCRIPT = 'bin/public-site-package';
    const GUIDE_FILE = SiteExporter::DESIGN_DIRECTORY . '/LEEME.md';

    const COMPILE_USAGE = self::COMPILE_SCRIPT . ' <zip o carpeta> [check=yes] [remove-pages=yes]';
    const PACKAGE_USAGE = self::PACKAGE_SCRIPT . ' [destination=<carpeta nueva, fuera del proyecto>] [force=yes]';

    /** La pone cada guion con su nombre: así la orden sabe quién la lanzó y enseña el uso de lo que la persona escribió. */
    const SCRIPT_ENVIRONMENT = 'PCSPHP_PUBLIC_SITE_SCRIPT';

    const STATUS_OK = 'ok';
    const STATUS_MISSING = 'missing';
    const STATUS_OUTDATED = 'outdated';
    const STATUS_EDITED = 'edited';

    /** Fuera de kit/, que es lo que recibe el diseñador. */
    const TEMPLATES_DIRECTORY = __DIR__ . '/project-files';

    const SCRIPT_TEMPLATES = [
        self::COMPILE_SCRIPT => 'public-site-compile.tpl',
        self::PACKAGE_SCRIPT => 'public-site-package.tpl',
    ];
    const GUIDE_TEMPLATE = 'guide.tpl';
    const GUIDE_OWN_TEMPLATE = 'guide-own.tpl';

    //No cambies la forma de la huella ni de las marcas: lo que dejó una versión anterior pasaría por cambiado a mano.
    const FINGERPRINT_PATTERN = '/^# Huella: ([0-9a-f]{64})$/m';
    const GUIDE_BEGIN_PATTERN = '/^(?:\xEF\xBB\xBF)?<!-- guia-generada:inicio · PiecesPHP \S+ · huella ([0-9a-f]{64}) -->[ \t]*(\r?)\n/m';
    const GUIDE_END_PATTERN = '/^<!-- guia-generada:fin -->[ \t]*\r?$/m';
    const GUIDE_ANY_BEGIN_PATTERN = '/guia-generada:inicio/';
    const GUIDE_ANY_END_PATTERN = '/guia-generada:fin/';

    /**
     * Si esa raíz es el repositorio del framework, que no lleva estos archivos: los genera cada proyecto en el suyo.
     *
     * @param string $root
     * @return bool
     */
    public static function isFramework(string $root): bool
    {
        return !Distribution::isDistribution(rtrim($root, '/'));
    }

    /**
     * El sitio del proyecto cuando nadie lo nombra: el activo o, si no hay, el del pcs.json de files/design/adaptado/.
     *
     * @param string $root
     * @param string|null $activeSite PublicSite::activeSite() de esa instalación
     * @return string|null
     */
    public static function resolveSite(string $root, ?string $activeSite): ?string
    {
        return $activeSite ?? self::adaptedSite($root);
    }

    /**
     * Si el proyecto tiene ese sitio: importado o en files/design/adaptado/.
     *
     * @param string $root
     * @param string $site
     * @return bool
     */
    public static function siteExists(string $root, string $site): bool
    {
        return PublicSite::isValidName($site) && (is_file(rtrim($root, '/') . "/src/app/view/{$site}/" . PublicSite::MANIFEST) || self::adaptedSite($root) === $site);
    }

    /**
     * La orden de recibir, para pegarla en una terminal: el guion del proyecto si lo tiene, que es lo que enseña su guía.
     *
     * @param string $root
     * @param string $package
     * @return string
     */
    public static function receiveCommand(string $root, string $package): string
    {
        $argument = preg_match('#^[\w./-]+$#D', $package) === 1 ? $package : escapeshellarg($package);
        return is_file(rtrim($root, '/') . '/' . self::COMPILE_SCRIPT) ? self::COMPILE_SCRIPT . " {$argument}" : "bin/cli public-site-update package={$argument}";
    }

    /**
     * Si la orden en marcha la lanzó ese guion del proyecto.
     *
     * @param string $script
     * @return bool
     */
    public static function isLaunchedBy(string $script): bool
    {
        return getenv(self::SCRIPT_ENVIRONMENT) === $script;
    }

    /**
     * Cómo está cada archivo: `ok`, `missing` (no está), `outdated` (lo dejó otra versión del framework u otro sitio, o no se
     * puede ejecutar: la orden lo rehace) o `edited` (cambiado a mano, con las marcas rotas o detrás de un
     * enlace: la orden se para).
     *
     * @param string $root La raíz del repositorio
     * @param string|null $site null, el del proyecto; si no se sabe cuál es, un archivo intacto cuenta como `ok`
     * @return array<string,string> Ruta relativa => estado
     */
    public static function status(string $root, ?string $site = null): array
    {
        $isThisProject = realpath($root) !== false && realpath($root) === realpath(Distribution::root());
        $site ??= self::resolveSite($root, $isThisProject ? PublicSite::activeSite() : null);
        return array_map(fn (array $plan): string => $plan['status'], self::plan($root, $site));
    }

    /**
     * Escribe los que faltan o quedaron viejos: todos o ninguno. Si alguno está cambiado a mano, no escribe nada.
     *
     * @param string $root
     * @param string $site
     * @param (callable(string,string):bool)|null $rename Para las pruebas: cómo se pone cada archivo en su sitio
     * @return array{ok:bool,written:string[],problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>}
     */
    public static function write(string $root, string $site, ?callable $rename = null): array
    {
        $root = rtrim($root, '/');
        if (!PublicSite::isValidName($site)) {
            return self::failed('', "El nombre del sitio «{$site}» no vale.", 'Usa solo minúsculas, números y guiones, por ejemplo site=mi-sitio.');
        }
        $plans = self::plan($root, $site);
        $problems = [];
        foreach ($plans as $file => $plan) {
            if ($plan['problem'] !== '') {
                //Los dos guiones detrás del mismo enlace son un solo problema.
                $where = self::linkedDirectory($root, $file) ?? $file;
                $problems[$where] = self::problem($where, $plan['problem'], $plan['fix']);
            }
        }
        $problems = array_values($problems);
        if ($problems !== []) {
            return ['ok' => false, 'written' => [], 'problems' => $problems];
        }
        $pending = array_filter($plans, fn (array $plan): bool => $plan['status'] !== self::STATUS_OK);
        try {
            self::replaceAll($root, array_map(fn (array $plan): string => $plan['content'], $pending), $rename ?? 'rename');
        } catch (\Throwable $e) {
            return self::failed('', 'No se pudieron escribir los archivos: ' . $e->getMessage() . '.', 'Revisa los permisos de bin/ y ' . SiteExporter::DESIGN_DIRECTORY . '/, y repite la orden.');
        }
        return ['ok' => true, 'written' => array_keys($pending), 'problems' => []];
    }

    /**
     * El nombre del sitio de files/design/adaptado/; null si no hay o no vale.
     *
     * @param string $root
     * @return string|null
     */
    private static function adaptedSite(string $root): ?string
    {
        $file = rtrim($root, '/') . '/' . SiteExporter::DESIGN_DIRECTORY . '/adaptado/' . PublicSite::MANIFEST;
        $manifest = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $name = is_array($manifest) ? ($manifest['name'] ?? null) : null;
        return is_string($name) && PublicSite::isValidName($name) ? $name : null;
    }

    /**
     * @param string $root
     * @param string|null $site
     * @return array<string,array{status:string,content:string,problem:string,fix:string}>
     */
    private static function plan(string $root, ?string $site): array
    {
        $root = rtrim($root, '/');
        $plans = [];
        foreach ([...array_keys(self::SCRIPT_TEMPLATES), self::GUIDE_FILE] as $file) {
            $path = "{$root}/{$file}";
            $linked = self::linkedDirectory($root, $file);
            if ($linked !== null) {
                $plans[$file] = ['status' => self::STATUS_EDITED, 'content' => '', 'problem' => 'Es un enlace a otra carpeta, y se escribiría fuera de su sitio.', 'fix' => "No se ha escrito ninguno de los tres. Pon una carpeta normal en lugar del enlace {$linked} y repite la orden."];
                continue;
            }
            if (is_link($path) || (file_exists($path) && !is_file($path))) {
                $plans[$file] = self::edited('Ahí hay un enlace o una carpeta, no un archivo.', $file);
                continue;
            }
            $current = is_file($path) ? file_get_contents($path) : null;
            if ($current === false) {
                $plans[$file] = self::edited('No se puede leer.', $file);
                continue;
            }
            $plans[$file] = $file === self::GUIDE_FILE ? self::planGuide($current, $site) : self::planScript($file, $current, $site, is_executable($path));
        }
        return $plans;
    }

    /**
     * La carpeta que lleva a ese archivo y es un enlace, relativa a la raíz; null si ninguna lo es. La raíz sí puede serlo.
     *
     * @param string $root
     * @param string $file
     * @return string|null Con su barra final
     */
    private static function linkedDirectory(string $root, string $file): ?string
    {
        for ($directory = dirname($file); $directory !== '.'; $directory = dirname($directory)) {
            if (is_link("{$root}/{$directory}")) {
                return "{$directory}/";
            }
        }
        return null;
    }

    /**
     * @param string $file
     * @param string|null $current
     * @param string|null $site
     * @param bool $executable
     * @return array{status:string,content:string,problem:string,fix:string}
     */
    private static function planScript(string $file, ?string $current, ?string $site, bool $executable): array
    {
        $template = self::template(self::SCRIPT_TEMPLATES[$file], $site ?? '');
        $content = str_replace('{{fingerprint}}', self::scriptFingerprint(str_replace('{{fingerprint}}', '', $template)), $template);
        if ($current === null) {
            return self::ready(self::STATUS_MISSING, $content);
        }
        //Solo los saltos de línea cambiados (un clon que los convierte) no es una edición: se rehace.
        $text = str_replace("\r\n", "\n", $current);
        if (preg_match_all(self::FINGERPRINT_PATTERN, $text, $matches) !== 1 || $matches[1][0] !== self::scriptFingerprint($text)) {
            return self::edited('El guion se cambió a mano, o no lo escribió esta orden.', $file);
        }
        $isCurrent = $site === null || ($current === $content && $executable);
        return self::ready($isCurrent ? self::STATUS_OK : self::STATUS_OUTDATED, $content);
    }

    /**
     * La guía: lo de dentro de las marcas es de la orden; lo de fuera, del proyecto, y no cambia ni un byte.
     *
     * @param string|null $current
     * @param string|null $site
     * @return array{status:string,content:string,problem:string,fix:string}
     */
    private static function planGuide(?string $current, ?string $site): array
    {
        $body = self::template(self::GUIDE_TEMPLATE, $site ?? '');
        $begin = '<!-- guia-generada:inicio · PiecesPHP ' . APP_VERSION . ' · huella ' . hash('sha256', $body) . ' -->';
        if ($current === null) {
            return self::ready(self::STATUS_MISSING, "{$begin}\n{$body}<!-- guia-generada:fin -->\n" . self::template(self::GUIDE_OWN_TEMPLATE, $site ?? ''));
        }
        $wellFormed = preg_match_all(self::GUIDE_ANY_BEGIN_PATTERN, $current) === 1 && preg_match_all(self::GUIDE_ANY_END_PATTERN, $current) === 1
            && preg_match(self::GUIDE_BEGIN_PATTERN, $current, $start, \PREG_OFFSET_CAPTURE) === 1
            && preg_match(self::GUIDE_END_PATTERN, $current, $end, \PREG_OFFSET_CAPTURE) === 1
            && $end[0][1] >= $start[0][1] + strlen($start[0][0]);
        if (!$wellFormed) {
            return self::edited('Las marcas de la parte generada (guia-generada:inicio y guia-generada:fin) faltan, se repiten o están rotas.', self::GUIDE_FILE);
        }
        $bodyStart = $start[0][1] + strlen($start[0][0]);
        $currentBody = str_replace("\r\n", "\n", substr($current, $bodyStart, $end[0][1] - $bodyStart));
        if (hash('sha256', $currentBody) !== $start[1][0]) {
            return self::edited('La parte generada, la que va entre las dos marcas, se cambió a mano.', self::GUIDE_FILE);
        }
        //Si el texto es el mismo, la versión de la marca no cuenta: cada versión del framework daría un cambio sin nada nuevo.
        if ($site === null || $currentBody === $body) {
            return self::ready(self::STATUS_OK, $current);
        }
        $generated = "{$begin}\n{$body}";
        $before = substr($current, 0, $start[0][1]) . (str_starts_with($start[0][0], "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '');
        return self::ready(self::STATUS_OUTDATED, $before . ($start[2][0] === "\r" ? str_replace("\n", "\r\n", $generated) : $generated) . substr($current, $end[0][1]));
    }

    /**
     * Pone los archivos en su sitio, por nombre; si uno falla, los ya puestos vuelven a como estaban.
     *
     * @param string $root
     * @param array<string,string> $contents Ruta relativa => contenido
     * @param callable(string,string):bool $rename
     * @return void
     * @throws \RuntimeException
     */
    private static function replaceAll(string $root, array $contents, callable $rename): void
    {
        $temporaries = [];
        $new = [];
        $previous = [];
        $created = [];
        $done = [];
        try {
            foreach ($contents as $file => $content) {
                $path = "{$root}/{$file}";
                for ($directory = dirname($path); !is_dir($directory); $directory = dirname($directory)) {
                    $created[] = $directory;
                }
                if (!InheritedDirectory::create(dirname($path))) {
                    throw new \RuntimeException('no se pudo crear ' . dirname($file));
                }
                $exists = is_file($path);
                $mode = $exists ? (int) fileperms($path) & 0777 : 0666 & ~umask();
                $mode |= isset(self::SCRIPT_TEMPLATES[$file]) ? 0111 : 0;
                //La copia de lo anterior se hace antes de tocar nada: deshacer es solo cambiar nombres.
                if ($exists) {
                    $previous[$path] = self::temporary($path, (string) file_get_contents($path), (int) fileperms($path) & 0777, $temporaries);
                }
                $new[$path] = self::temporary($path, $content, $mode, $temporaries);
            }
            foreach ($new as $path => $temporary) {
                if (!$rename($temporary, $path)) {
                    throw new \RuntimeException("no se pudo escribir {$path}");
                }
                $done[] = $path;
            }
        } catch (\Throwable $e) {
            foreach ($done as $path) {
                //RETORNO-IGNORADO: el fallo ya se dice; lo que no vuelva lo enseña git.
                isset($previous[$path]) ? @rename($previous[$path], $path) : @unlink($path);
            }
            throw $e;
        } finally {
            foreach ($temporaries as $temporary) {
                if (is_file($temporary)) {
                    @unlink($temporary); //RETORNO-IGNORADO: un temporal que quede no cambia el resultado
                }
            }
            if (count($done) < count($contents)) {
                foreach ($created as $directory) {
                    @rmdir($directory); //RETORNO-IGNORADO: solo sale si quedó vacía
                }
            }
        }
    }

    /**
     * @param string $path
     * @param string $content
     * @param int $mode
     * @param string[] $temporaries Se apunta antes de escribir, para que un fallo a mitad también lo borre
     * @return string
     * @throws \RuntimeException
     */
    private static function temporary(string $path, string $content, int $mode, array &$temporaries): string
    {
        $temporary = dirname($path) . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $temporaries[] = $temporary;
        if (@file_put_contents($temporary, $content) !== strlen($content) || !chmod($temporary, $mode)) {
            throw new \RuntimeException('no se puede escribir en ' . dirname($path));
        }
        return $temporary;
    }

    /**
     * La huella de un guion: la de su texto sin la línea que la lleva.
     *
     * @param string $text
     * @return string
     */
    private static function scriptFingerprint(string $text): string
    {
        return hash('sha256', (string) preg_replace('/^# Huella: .*$/m', '', $text));
    }

    /**
     * @param string $name
     * @param string $site
     * @return string
     * @throws \RuntimeException
     */
    private static function template(string $name, string $site): string
    {
        $content = file_get_contents(self::TEMPLATES_DIRECTORY . "/{$name}");
        if ($content === false) {
            throw new \RuntimeException("no se pudo leer la plantilla {$name}");
        }
        return str_replace(["\r\n", '{{site}}'], ["\n", $site], $content);
    }

    /**
     * @param string $status
     * @param string $content
     * @return array{status:string,content:string,problem:string,fix:string}
     */
    private static function ready(string $status, string $content): array
    {
        return ['status' => $status, 'content' => $content, 'problem' => '', 'fix' => ''];
    }

    /**
     * @param string $problem
     * @param string $file
     * @return array{status:string,content:string,problem:string,fix:string}
     */
    private static function edited(string $problem, string $file): array
    {
        $fix = "No se ha escrito ninguno de los tres. Cambia el nombre de {$file} para guardarlo y repite la orden: lo escribirá nuevo.";
        $fix .= $file === self::GUIDE_FILE ? ' Después, copia lo tuyo debajo de la última marca.' : '';
        return ['status' => self::STATUS_EDITED, 'content' => '', 'problem' => $problem, 'fix' => $fix];
    }

    /**
     * @param string $file
     * @param string $message
     * @param string $fix
     * @return array{level:string,file:string,line:int,message:string,fix:string}
     */
    private static function problem(string $file, string $message, string $fix): array
    {
        return ['level' => 'error', 'file' => $file, 'line' => 0, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
    }

    /**
     * @param string $file
     * @param string $message
     * @param string $fix
     * @return array{ok:false,written:string[],problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>}
     */
    private static function failed(string $file, string $message, string $fix): array
    {
        return ['ok' => false, 'written' => [], 'problems' => [self::problem($file, $message, $fix)]];
    }
}
