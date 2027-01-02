<?php

/**
 * SiteContract.php
 */

namespace PiecesPHP\PublicSite;

/**
 * SiteContract - Lo que el proyecto exige a las páginas, las partes y los archivos del sitio del diseñador: un elemento
 * (con un selector compuesto pequeño), un texto que tiene que estar o que no puede estar, y un archivo. Se registra desde
 * el routes() de un módulo, viaja en las reglas (`contract` de site/.pcs/rules.json) y lo comprueban igual CHECK.html
 * (check.js) y la importación (SiteImporter::check()), como error.
 *
 * El destino (`$target`): «*» (todas las páginas), el nombre de una página, «parts/<nombre>» o, solo para los textos, la
 * ruta de un archivo del sitio relativa a site/ (por ejemplo «assets/js/site.js»).
 *
 * El selector: tag, #id, .clase, [attr] y [attr="valor"], juntos y sin espacios («script[src="assets/js/x.js"]»). Se
 * guarda ya descompuesto (`match`), así el comprobador del navegador no tiene que entenderlo. Los elementos se leen con el
 * mismo lector que check.js (startTags()): las etiquetas de inicio, sin comentarios ni el texto de script, style, textarea
 * y title. Un selector que nombra una marca (pcs-form[action="contact"]) cuenta también su forma por atributo, y una ruta
 * del selector (script[src="assets/x.js"]) se escribe desde site/: vale igual en una página de site/pages/.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteContract
{

    const TYPE_ELEMENT = 'element';
    const TYPE_TEXT = 'text';
    const TYPE_FORBID_TEXT = 'forbidText';
    const TYPE_FILE = 'file';

    /** Todas las páginas. */
    const ALL_PAGES = '*';

    /** Lo que se añade a cada problema: el diseñador sabe de quién es la exigencia. El mismo texto que check.js. */
    const FIX_SUFFIX = 'Lo pide el proyecto, no el kit: si crees que sobra, habla con su equipo.';

    /** Las mismas expresiones que parseHtml() de check.js. */
    const TAG_PATTERN = '/\G<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)((?:\s+[^\s"\'>\/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*(\/?)>/';
    const ATTRIBUTE_PATTERN = '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/';
    const VOID_TAGS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
    const RAW_TAGS = ['script', 'style', 'textarea', 'title'];

    /** Lo oculto, como HIDDEN de check.js: no cuenta como página ni como archivo. */
    const HIDDEN_PATTERN = '#(^|/)(\.|__MACOSX(/|$)|Thumbs\.db$|desktop\.ini$)#i';

    /**
     * @var array<int,array<string,mixed>>
     */
    private static $requirements = [];

    /**
     * @var string[]
     */
    private static $handled = [];

    /**
     * Los archivos DEL PROYECTO (requireFile con $source): ruta relativa a site/ => su origen en el proyecto (absoluto).
     * La exportación los copia al paquete y van protegidos; la importación rechaza uno que no sea idéntico. El origen no
     * viaja en las reglas: es una ruta del servidor.
     *
     * @var array<string,string>
     */
    private static $projectFiles = [];

    /**
     * Las piezas de partida (starterFile): ruta relativa a site/ => su origen. La exportación las pone en el paquete solo si
     * no vienen; después son del diseñador.
     *
     * @var array<string,string>
     */
    private static $starterFiles = [];

    /**
     * Quién declaró cada cosa del contrato: su clave (declarationKey) => los archivos. Va aparte de los registros y no se
     * vacía con ellos: declaringFiles() solo mira las claves de lo registrado, así que tras un swap…ForTesting() cuadra solo.
     *
     * @var array<string,array<string,true>>
     */
    private static $declaredBy = [];

    /**
     * Un elemento que tiene que estar entre $min y $max veces (sin $max, al menos $min).
     *
     * @param string $target
     * @param string $selector
     * @param int $min
     * @param int|null $max
     * @param string $message Para el diseñador, en español
     * @return void
     * @throws \InvalidArgumentException Si el destino, el selector o los límites no valen
     */
    public static function requireElement(string $target, string $selector, int $min = 1, ?int $max = null, string $message = ''): void
    {
        self::requireMatches($target, $selector, ['match' => self::parseSelector($selector)], $min, $max, $message);
    }

    /**
     * Una lista de un recurso, en cualquiera de sus formas ([data-pcs-list] o <pcs-list>, contadas juntas), entre $min y
     * $max veces (sin $max, al menos $min).
     *
     * @param string $target
     * @param string $resource
     * @param int $min
     * @param int|null $max
     * @param string $message Para el diseñador, en español
     * @return void
     * @throws \InvalidArgumentException Si el destino, el recurso o los límites no valen
     */
    public static function requireList(string $target, string $resource, int $min = 1, ?int $max = null, string $message = ''): void
    {
        if (!PublicSite::isValidName($resource)) {
            throw new \InvalidArgumentException("El recurso «{$resource}» no vale: solo minúsculas, números y guiones.");
        }
        $attribute = '[' . MarkRules::LIST_ATTRIBUTE . "=\"{$resource}\"]";
        $mark = "pcs-list[resource=\"{$resource}\"]";
        self::requireMatches($target, "{$attribute} o {$mark}", ['matches' => [self::parseSelector($attribute), self::parseSelector($mark)]], $min, $max, $message);
    }

    /**
     * @param string $target
     * @param string $selector Lo que se le dice al diseñador
     * @param array{match:array<string,mixed>}|array{matches:array<int,array<string,mixed>>} $wanted Una coincidencia o varias: con
     *        varias basta una, y un elemento cuenta una vez
     * @param int $min
     * @param int|null $max
     * @param string $message
     * @return void
     * @throws \InvalidArgumentException
     */
    private static function requireMatches(string $target, string $selector, array $wanted, int $min, ?int $max, string $message): void
    {
        self::checkTarget($target, false);
        if ($min < 0 || ($max !== null && $max < $min)) {
            throw new \InvalidArgumentException("Los límites de «{$selector}» no valen: min {$min}, max " . ($max ?? 'sin límite') . '.');
        }
        $requirement = ['type' => self::TYPE_ELEMENT, 'target' => $target, 'selector' => $selector] + $wanted + ['min' => $min];
        if ($max !== null) {
            $requirement['max'] = $max;
        }
        self::addRequirement($requirement + ['message' => $message]);
    }

    /**
     * Un texto que tiene que estar, tal cual, en el destino.
     *
     * @param string $target
     * @param string $text
     * @param string $message
     * @param bool $warningOnly Aviso y no error: para lo que el proyecto no puede dictar al pie de la letra (depende del
     *                          código del diseñador). Se publica igual.
     * @return void
     * @throws \InvalidArgumentException
     */
    public static function requireText(string $target, string $text, string $message = '', bool $warningOnly = false): void
    {
        self::checkTarget($target, true);
        self::checkText($text);
        $requirement = ['type' => self::TYPE_TEXT, 'target' => $target, 'text' => $text, 'message' => $message];
        if ($warningOnly) {
            $requirement['level'] = 'aviso';
        }
        self::addRequirement($requirement);
    }

    /**
     * Un texto que no puede estar en el destino.
     *
     * @param string $target
     * @param string $text
     * @param string $message
     * @return void
     * @throws \InvalidArgumentException
     */
    public static function forbidText(string $target, string $text, string $message = ''): void
    {
        self::checkTarget($target, true);
        self::checkText($text);
        self::addRequirement(['type' => self::TYPE_FORBID_TEXT, 'target' => $target, 'text' => $text, 'message' => $message]);
    }

    /**
     * Un archivo del sitio que tiene que existir, relativo a site/.
     *
     * Con `$source`, el archivo es DEL PROYECTO (su integración: un script, una hoja de estilos, un documento): viaja en el
     * paquete del diseñador, también en el de partida, protegido, y nadie más lo cambia. Sin `$source`, lo trae el
     * diseñador.
     *
     * @param string $path
     * @param string $message
     * @param string|null $source La ruta absoluta del archivo en el proyecto
     * @return void
     * @throws \InvalidArgumentException
     */
    public static function requireFile(string $path, string $message = '', ?string $source = null): void
    {
        if (!self::isFilePath($path)) {
            throw new \InvalidArgumentException("La ruta «{$path}» no vale: relativa a site/, sin «..», sin «\\» y sin empezar por «/».");
        }
        if ($source !== null && (!is_file($source) || is_link($source))) {
            throw new \InvalidArgumentException("El origen de «{$path}» no es un archivo normal del proyecto.");
        }
        self::addRequirement(['type' => self::TYPE_FILE, 'target' => $path, 'message' => $message]);
        if ($source !== null) {
            self::$projectFiles[$path] = $source;
            self::noteCaller(self::declarationKey('project', [$path, $source]));
        }
    }

    /**
     * Una pieza de partida (por ejemplo una parte que el contrato exige con unos id): la exportación la pone en el paquete
     * solo si no viene, y desde ahí es del diseñador (su aspecto es suyo).
     *
     * @param string $path Relativa a site/
     * @param string $source La ruta absoluta en el proyecto
     * @return void
     * @throws \InvalidArgumentException
     */
    public static function starterFile(string $path, string $source): void
    {
        if (!self::isFilePath($path)) {
            throw new \InvalidArgumentException("La ruta «{$path}» no vale: relativa a site/, sin «..», sin «\\» y sin empezar por «/».");
        }
        if (!is_file($source) || is_link($source)) {
            throw new \InvalidArgumentException("El origen de «{$path}» no es un archivo normal del proyecto.");
        }
        self::$starterFiles[$path] = $source;
        self::noteCaller(self::declarationKey('starter', [$path, $source]));
    }

    /**
     * @return array<string,string> Ruta relativa a site/ => origen absoluto
     */
    public static function projectFiles(): array
    {
        return self::$projectFiles;
    }

    /**
     * @return array<string,string> Ruta relativa a site/ => origen absoluto
     */
    public static function starterFiles(): array
    {
        return self::$starterFiles;
    }

    /**
     * Los archivos del proyecto que llegan distintos (o que faltan) en un sitio: el veredicto de la importación.
     *
     * @param string $siteRoot La carpeta site/
     * @param array<string,string> $replaced Los que no se colocan como llegan, sino como están en el proyecto (SiteImporter)
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    public static function projectFileProblems(string $siteRoot, array $replaced = []): array
    {
        $problems = [];
        foreach (array_diff_key(self::$projectFiles, $replaced) as $path => $source) {
            $incoming = "{$siteRoot}/{$path}";
            if (!is_file($incoming) || is_link($incoming)) {
                continue; //Que falte lo dice requireFile, con su mensaje.
            }
            if (hash_file('sha256', $incoming) !== hash_file('sha256', $source)) {
                $problems[] = ['level' => 'error', 'file' => 'site/' . $path, 'line' => 0, 'message' => 'Este archivo es del proyecto y llegó cambiado.', 'fix' => 'Si lo cambió el diseñador, que lo deje como venía en su paquete; si necesita ese cambio, que lo pida. Si no lo tocó, su paquete es viejo: dale uno nuevo.'];
            }
        }
        return $problems;
    }

    /**
     * Prefijos de atributo que maneja el JavaScript del proyecto (por ejemplo «data-mi-proyecto-»): lo que los lleva no «finge»
     * en el comprobador (SiteLint, lintFakes de check.js), como lo que lleva data-pcs-. Van en las reglas
     * (`handledAttributes`).
     *
     * @param string ...$prefixes Con forma «data-…-»
     * @return void
     * @throws \InvalidArgumentException Si uno no tiene esa forma
     */
    public static function handleAttributes(string ...$prefixes): void
    {
        foreach ($prefixes as $prefix) {
            if (preg_match('/^data-[a-z0-9]+(-[a-z0-9]+)*-$/D', $prefix) !== 1) {
                throw new \InvalidArgumentException("El prefijo «{$prefix}» no vale: «data-», minúsculas, números y guiones, y un guion al final.");
            }
            if (!in_array($prefix, self::$handled, true)) {
                self::$handled[] = $prefix;
            }
            self::noteCaller(self::declarationKey('handled', $prefix));
        }
    }

    /**
     * @return string[] En el orden en que se registraron
     */
    public static function handledAttributes(): array
    {
        return self::$handled;
    }

    /**
     * Las exigencias, en el orden en que se registraron, listas para las reglas (`contract`).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function all(): array
    {
        return self::$requirements;
    }

    /**
     * Los archivos que declaran el contrato registrado ahora mismo: el código del proyecto que llamó a cada método.
     *
     * @return string[] Rutas absolutas, en orden
     */
    public static function declaringFiles(): array
    {
        $keys = array_map(fn (array $requirement): string => self::declarationKey('requirement', $requirement), self::$requirements);
        foreach (['project' => self::$projectFiles, 'starter' => self::$starterFiles] as $kind => $sources) {
            foreach ($sources as $path => $source) {
                $keys[] = self::declarationKey($kind, [(string) $path, $source]);
            }
        }
        foreach (self::$handled as $prefix) {
            $keys[] = self::declarationKey('handled', $prefix);
        }
        $files = [];
        foreach ($keys as $key) {
            $files += self::$declaredBy[$key] ?? [];
        }
        $files = array_keys($files);
        sort($files, \SORT_STRING);
        return $files;
    }

    /**
     * @param array<string,mixed> $requirement
     * @return void
     */
    private static function addRequirement(array $requirement): void
    {
        self::$requirements[] = $requirement;
        self::noteCaller(self::declarationKey('requirement', $requirement));
    }

    /**
     * @param string $kind
     * @param mixed $declaration
     * @return string
     */
    private static function declarationKey(string $kind, mixed $declaration): string
    {
        return $kind . "\0" . serialize($declaration);
    }

    /**
     * Anota el archivo que llamó: el primero de la pila que no es de esta carpeta. Un marco sin archivo (una función de PHP que
     * llama por su cuenta, como array_map) se salta.
     *
     * @param string $key
     * @return void
     */
    private static function noteCaller(string $key): void
    {
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? null;
            if (is_string($file) && dirname($file) !== __DIR__) {
                self::$declaredBy[$key][$file] = true;
                return;
            }
        }
    }

    /**
     * Para las pruebas: cambia el registro entero y devuelve el anterior. Con null, lo vacía.
     *
     * @param array<int,array<string,mixed>>|null $restore
     * @return array<int,array<string,mixed>>
     */
    public static function swapForTesting(?array $restore = null): array
    {
        $previous = self::$requirements;
        self::$requirements = $restore ?? [];
        return $previous;
    }

    /**
     * Para las pruebas: cambia los archivos del proyecto y las piezas de partida, y devuelve los anteriores.
     *
     * @param array{project:array<string,string>,starter:array<string,string>}|null $restore
     * @return array{project:array<string,string>,starter:array<string,string>}
     */
    public static function swapFilesForTesting(?array $restore = null): array
    {
        $previous = ['project' => self::$projectFiles, 'starter' => self::$starterFiles];
        self::$projectFiles = $restore['project'] ?? [];
        self::$starterFiles = $restore['starter'] ?? [];
        return $previous;
    }

    /**
     * Para las pruebas: cambia los prefijos manejados y devuelve los anteriores. Con null, los vacía.
     *
     * @param string[]|null $restore
     * @return string[]
     */
    public static function swapHandledForTesting(?array $restore = null): array
    {
        $previous = self::$handled;
        self::$handled = $restore ?? [];
        return $previous;
    }

    /**
     * Lo que falla del contrato en un sitio: el mismo veredicto, con los mismos textos, que checkContract() de check.js.
     *
     * @param array<string,string|null> $files Ruta relativa a site/ => su texto (null si no es de texto)
     * @param array<int,array<string,mixed>>|null $requirements null, las registradas
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    public static function problems(array $files, ?array $requirements = null): array
    {
        $visible = [];
        foreach ($files as $path => $text) {
            if (preg_match(self::HIDDEN_PATTERN, (string) $path) !== 1) {
                $visible[(string) $path] = $text;
            }
        }
        $pages = [];
        foreach (array_keys($visible) as $path) {
            if (preg_match('#^(?:[^/]+|' . PublicSite::PAGES_DIRECTORY . '/[^/]+/.+)\.html$#i', $path) === 1) {
                $pages[] = substr($path, 0, -5);
            }
        }
        sort($pages, \SORT_STRING);
        $problems = [];
        $attributeMarks = MarkRules::attributeMarks();
        foreach ($requirements ?? self::$requirements as $requirement) {
            $level = ($requirement['level'] ?? 'error') === 'aviso' ? 'aviso' : 'error';
            $type = (string) ($requirement['type'] ?? '');
            $target = (string) ($requirement['target'] ?? '');
            $message = (string) ($requirement['message'] ?? '');
            if ($type === self::TYPE_FILE) {
                if (!array_key_exists($target, $visible)) {
                    $problems[] = self::problem($level, $target, $message !== '' ? $message : 'Falta este archivo.', 'El proyecto lo necesita en esta ruta.');
                }
                continue;
            }
            $paths = $target === self::ALL_PAGES ? array_map(fn (string $page): string => "{$page}.html", $pages) : [self::targetPath($target)];
            foreach ($paths as $path) {
                if (!array_key_exists($path, $visible)) {
                    $problems[] = self::problem($level, $path, $message !== '' ? $message : 'Falta este archivo.', 'El proyecto necesita que exista y lo mira.');
                    continue;
                }
                $text = (string) ($visible[$path] ?? '');
                if ($type === self::TYPE_TEXT && !str_contains($text, (string) $requirement['text'])) {
                    $problems[] = self::problem($level, $path, $message !== '' ? $message : 'Falta un texto que el proyecto necesita.', 'Tiene que estar, tal cual: «' . $requirement['text'] . '».');
                } elseif ($type === self::TYPE_FORBID_TEXT && str_contains($text, (string) $requirement['text'])) {
                    $problems[] = self::problem($level, $path, $message !== '' ? $message : 'Hay un texto que el proyecto no admite.', 'Quita «' . $requirement['text'] . '».');
                } elseif ($type === self::TYPE_ELEMENT) {
                    $count = 0;
                    $matches = is_array($requirement['matches'] ?? null) ? $requirement['matches'] : [$requirement['match'] ?? []];
                    $base = str_starts_with($path, PublicSite::PAGES_DIRECTORY . '/') ? dirname($path) . '/' : '';
                    foreach (self::startTags($text) as $tag) {
                        foreach ($matches as $match) {
                            $match = (array) $match;
                            $asMark = self::asMark($tag, (string) ($match['tag'] ?? ''), $attributeMarks);
                            if (self::matches($tag, $match, $base) || ($asMark !== null && self::matches($asMark, $match, $base))) {
                                $count++;
                                break;
                            }
                        }
                    }
                    $min = (int) $requirement['min'];
                    $max = isset($requirement['max']) ? (int) $requirement['max'] : null;
                    if ($count < $min || ($max !== null && $count > $max)) {
                        $range = $max === null ? "al menos {$min}" : ($min === $max ? "exactamente {$min}" : "entre {$min} y {$max}");
                        $problems[] = self::problem($level, $path, $message !== '' ? $message : 'No está lo que el proyecto necesita.', 'Hay ' . $count . ' «' . $requirement['selector'] . '» y tiene que haber ' . $range . '.');
                    }
                }
            }
        }
        return $problems;
    }

    /**
     * Un problema del contrato, con el «qué hacer» que dice de quién es la exigencia.
     *
     * @param string $level
     * @param string $path Relativa a site/
     * @param string $message
     * @param string $fix
     * @return array{level:string,file:string,line:int,message:string,fix:string}
     */
    private static function problem(string $level, string $path, string $message, string $fix): array
    {
        return ['level' => $level, 'file' => DesignerKit::SITE_DIRECTORY . '/' . $path, 'line' => 0, 'message' => $message, 'fix' => $fix . ' ' . self::FIX_SUFFIX];
    }

    /**
     * El selector compuesto, descompuesto: tag, id, clases y atributos (con su valor, o null si basta con que esté).
     *
     * @param string $selector
     * @return array{tag?:string,id?:string,classes?:string[],attributes?:array<int,array{0:string,1:string|null}>}
     * @throws \InvalidArgumentException Si no es del subconjunto
     */
    public static function parseSelector(string $selector): array
    {
        $pattern = '/\G(?:(?<tag>[a-zA-Z][a-zA-Z0-9-]*)|#(?<id>[A-Za-z][-A-Za-z0-9_:.]*)|\.(?<class>-?[_a-zA-Z][-_a-zA-Z0-9]*)|\[(?<attr>[a-zA-Z_:][-a-zA-Z0-9_:.]*)(?:="(?<value>[^"]*)")?\])/';
        $tag = null;
        $id = null;
        $classes = [];
        $attributes = [];
        $offset = 0;
        while ($offset < strlen($selector) && preg_match($pattern, $selector, $found, \PREG_UNMATCHED_AS_NULL, $offset) === 1) {
            if ($found['tag'] !== null) {
                if ($offset !== 0) {
                    break;
                }
                $tag = strtolower($found['tag']);
            } elseif ($found['id'] !== null) {
                $id = $found['id'];
            } elseif ($found['class'] !== null) {
                $classes[] = $found['class'];
            } else {
                $attributes[] = [strtolower((string) $found['attr']), $found['value']];
            }
            $offset += strlen($found[0]);
        }
        $match = [];
        if ($tag !== null) {
            $match['tag'] = $tag;
        }
        if ($id !== null) {
            $match['id'] = $id;
        }
        if ($classes !== []) {
            $match['classes'] = $classes;
        }
        if ($attributes !== []) {
            $match['attributes'] = $attributes;
        }
        if ($selector === '' || $offset !== strlen($selector) || $match === []) {
            throw new \InvalidArgumentException("El selector «{$selector}» no vale: solo tag, #id, .clase, [attr] y [attr=\"valor\"], juntos y sin espacios.");
        }
        return $match;
    }

    /**
     * Las etiquetas de inicio de un HTML, con sus atributos: el mismo recorrido que parseHtml() de check.js.
     *
     * @param string $text
     * @return array<int,array{tag:string,attrs:array<string,string>}>
     */
    public static function startTags(string $text): array
    {
        $tags = [];
        $length = strlen($text);
        $position = 0;
        while ($position < $length) {
            $lt = strpos($text, '<', $position);
            if ($lt === false) {
                break;
            }
            if (substr_compare($text, '<!--', $lt, 4) === 0) {
                $end = strpos($text, '-->', $lt + 4);
                $position = $end === false ? $length : $end + 3;
                continue;
            }
            if (substr_compare($text, '<!', $lt, 2) === 0 || substr_compare($text, '<?', $lt, 2) === 0) {
                $end = strpos($text, '>', $lt);
                $position = $end === false ? $length : $end + 1;
                continue;
            }
            if (preg_match(self::TAG_PATTERN, $text, $match, 0, $lt) !== 1) {
                $position = $lt + 1;
                continue;
            }
            $position = $lt + strlen($match[0]);
            if ($match[1] === '/') {
                continue;
            }
            $tag = strtolower($match[2]);
            $attrs = [];
            if (preg_match_all(self::ATTRIBUTE_PATTERN, $match[3], $found, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL) === false) {
                $found = [];
            }
            foreach ($found as $attribute) {
                $name = strtolower((string) $attribute[1]);
                if (!array_key_exists($name, $attrs)) {
                    $attrs[$name] = self::decodeEntities((string) ($attribute[2] ?? $attribute[3] ?? $attribute[4] ?? ''));
                }
            }
            $tags[] = ['tag' => $tag, 'attrs' => $attrs];
            if (in_array($tag, self::VOID_TAGS, true) || ($match[4] === '/' && !str_contains($tag, '-'))) {
                continue;
            }
            if (in_array($tag, self::RAW_TAGS, true)) {
                $endRaw = stripos($text, '</' . $tag, $position);
                $closeEnd = $endRaw === false ? false : strpos($text, '>', $endRaw);
                $position = $endRaw === false || $closeEnd === false ? $length : $closeEnd + 1;
            }
        }
        return $tags;
    }

    /**
     * El elemento que lleva esa marca como atributo, como se leería con la etiqueta de la marca: los atributos de la marca, y los
     * suyos que no quita. Null si no la lleva o si está mal puesta y el sitio no la resolvería. Como contractAsMark() de check.js.
     *
     * @param array{tag:string,attrs:array<string,string>} $element
     * @param string $mark La etiqueta que pide el selector
     * @param array<string,array{mark:string,on:string[]|null,value:string,keep:bool,others:array<string,string>}> $attributeMarks MarkRules::attributeMarks()
     * @return array{tag:string,attrs:array<string,string>}|null
     */
    private static function asMark(array $element, string $mark, array $attributeMarks): ?array
    {
        $attribute = "data-{$mark}";
        $rule = $attributeMarks[$attribute] ?? null;
        $attrs = $element['attrs'];
        if ($rule === null || !array_key_exists($attribute, $attrs) || MarkRules::attributeMarkProblem($attribute, $rule, $element['tag']) !== null) {
            return null;
        }
        $names = array_map(strval(...), array_keys($attrs));
        $removed = [$attribute, ...array_keys($rule['others'])];
        if (!$rule['keep']) {
            if (MarkRules::attributeMarkClash($attribute, $names) !== null) {
                return null;
            }
            //De dos marcas que sustituyen al elemento solo se resuelve la primera.
            foreach ($attributeMarks as $other => $otherRule) {
                if ($other === $attribute) {
                    break;
                }
                if (!$otherRule['keep'] && array_key_exists($other, $attrs) && MarkRules::attributeMarkProblem($other, $otherRule, $element['tag']) === null) {
                    return null;
                }
            }
            $removed = array_merge($removed, MarkRules::replacedAttributes($element['tag'], $names, $attributeMarks));
        }
        $own = [$rule['value'] => $attrs[$attribute]];
        foreach ($rule['others'] as $written => $name) {
            if (array_key_exists($written, $attrs)) {
                $own[$name] = $attrs[$written];
            }
        }
        return ['tag' => $mark, 'attrs' => $own + array_diff_key($attrs, array_flip($removed))];
    }

    /**
     * Una dirección, o la lista de un srcset, como se escribiría desde site/; de una lista, cada dirección por su lado, con su
     * descriptor. Null si no es una ruta relativa o sale de site/. Como contractFromSite() de check.js.
     *
     * @param string $name
     * @param string $value
     * @param string $base Carpeta de la página relativa a site/, con barra final, o vacía
     * @return string|null
     */
    private static function fromSite(string $name, string $value, string $base): ?string
    {
        if (!str_contains($name, 'srcset')) {
            return SiteLint::fromSite($base, $value);
        }
        $list = [];
        foreach (explode(',', $value) as $candidate) {
            $candidate = trim($candidate, SiteLint::BLANKS);
            $end = strcspn($candidate, SiteLint::BLANKS);
            $url = substr($candidate, 0, $end);
            $list[] = rtrim((SiteLint::fromSite($base, $url) ?? $url) . ' ' . trim(substr($candidate, $end), SiteLint::BLANKS), SiteLint::BLANKS);
        }
        return implode(', ', $list);
    }

    /**
     * @param array{tag:string,attrs:array<string,string>} $element
     * @param array<string,mixed> $match
     * @param string $base Carpeta de la página relativa a site/, con barra final; vacía en la raíz y en las partes
     * @return bool
     */
    private static function matches(array $element, array $match, string $base): bool
    {
        if (isset($match['tag']) && $element['tag'] !== $match['tag']) {
            return false;
        }
        if (isset($match['id']) && ($element['attrs']['id'] ?? null) !== $match['id']) {
            return false;
        }
        $classes = preg_split('/[ \t\n\f\r]+/', trim($element['attrs']['class'] ?? '', " \t\n\f\r")) ?: [];
        foreach ((array) ($match['classes'] ?? []) as $class) {
            if (!in_array($class, $classes, true)) {
                return false;
            }
        }
        foreach ((array) ($match['attributes'] ?? []) as [$name, $value]) {
            if (!array_key_exists($name, $element['attrs'])) {
                return false;
            }
            $written = $element['attrs'][$name];
            if ($value === null || $written === $value) {
                continue;
            }
            $resolved = $base !== '' && in_array($name, Compiler::URL_ATTRIBUTES, true) ? self::fromSite($name, $written, $base) : null;
            if ($resolved === null || $resolved !== (self::fromSite($name, $value, '') ?? $value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Como decodeEntities() de check.js: solo las cinco de siempre.
     *
     * @param string $value
     * @return string
     */
    private static function decodeEntities(string $value): string
    {
        return (string) preg_replace_callback('/&(amp|lt|gt|quot|#39|apos);/', fn (array $m): string => ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', '#39' => "'", 'apos' => "'"][$m[1]], $value);
    }

    /**
     * La ruta relativa a site/ de un destino que no es «*».
     *
     * @param string $target
     * @return string
     */
    private static function targetPath(string $target): string
    {
        //«parts/<nombre>» es siempre la parte: ninguna página puede empezar por ahí (PublicSite::NESTED_RESERVED).
        if (str_starts_with($target, 'parts/') && PublicSite::isValidName(substr($target, 6))) {
            return "{$target}.html";
        }
        return PublicSite::isValidPageName($target) ? PublicSite::pagePath($target) : $target;
    }

    /**
     * @param string $target
     * @param bool $fileAllowed Si vale la ruta de un archivo (solo en los textos)
     * @return void
     * @throws \InvalidArgumentException
     */
    private static function checkTarget(string $target, bool $fileAllowed): void
    {
        $isPage = $target === self::ALL_PAGES || (str_starts_with($target, 'parts/') ? PublicSite::isValidName(substr($target, 6)) : PublicSite::isValidPageName($target));
        if (!$isPage && !($fileAllowed && self::isFilePath($target) && str_contains($target, '.'))) {
            throw new \InvalidArgumentException("El destino «{$target}» no vale: «*», el nombre de una página (con su carpeta, «servicios/riego»), «parts/<nombre>»" . ($fileAllowed ? ' o la ruta de un archivo del sitio' : '') . '.');
        }
    }

    /**
     * @param string $text
     * @return void
     * @throws \InvalidArgumentException
     */
    private static function checkText(string $text): void
    {
        if ($text === '') {
            throw new \InvalidArgumentException('El texto de una exigencia no puede estar vacío.');
        }
    }

    /**
     * @param string $path
     * @return bool
     */
    private static function isFilePath(string $path): bool
    {
        $segments = explode('/', $path);
        return $path !== '' && !str_starts_with($path, '/') && !str_contains($path, '\\') && !str_contains($path, "\0") && !in_array('..', $segments, true) && !in_array('.', $segments, true) && !in_array('', $segments, true) && preg_match(self::HIDDEN_PATTERN, $path) !== 1;
    }
}
