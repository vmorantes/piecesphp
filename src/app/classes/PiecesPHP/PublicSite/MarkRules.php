<?php

/**
 * MarkRules.php
 */

namespace PiecesPHP\PublicSite;

/**
 * MarkRules - Las reglas de las marcas: las de kit/pcs/rules.json unidas a las que el proyecto registra con su marca
 * (MarkRegistry::register). La exportación las escribe en site/.pcs/rules.json, así que el comprobador del navegador
 * (CHECK.html), la importación y el compilador usan las mismas. Una marca registrada sin regla la conoce solo el registro.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class MarkRules
{

    const RULES_FILE = __DIR__ . '/kit/pcs/rules.json';

    /** El atributo de una lista por atributo (rules.json, lists.attributes): data-pcs-list="<recurso>". */
    const LIST_ATTRIBUTE = 'data-pcs-list';

    /** En un «Cargar más» que ocultó el motor, y no el diseñador: pcs-lists.js solo enseña los que lo llevan (rules.json, engine). */
    const HIDDEN_ATTRIBUTE = 'data-pcs-hidden';

    /** Lo que se añade a su style: un display de la hoja del diseño puede más que hidden. El mismo texto en pcs.js y pcs-lists.js. */
    const HIDDEN_STYLE = ';display:none!important';

    /** La ficha de un recurso: la página lo declara con <meta name="pcs-record" content="<recurso>"> en su <head>. */
    const RECORD_META = 'pcs-record';

    /** Dónde pinta esa página el registro: data-pcs-record="<recurso>", con su <template> hija directa. */
    const RECORD_ATTRIBUTE = 'data-pcs-record';

    /** La sección de una página: <meta name="pcs-parent" content="<página>">; el menú marca el enlace a esa página. */
    const PARENT_META = 'pcs-parent';

    /** Dónde van, dentro de site/.pcs/, los scripts de vista previa de las marcas del proyecto. */
    const PREVIEW_DIRECTORY = 'project';

    const CONTENT_EMPTY = 'empty';
    const CONTENT_TEXT = 'text';
    const CONTENT_INLINE = 'inline';
    const CONTENT_TEMPLATE = 'template';
    const CONTENT_ANY = 'any';

    /** Qué escribir cuando un valor no casa con su «pattern»; el mismo sentido que PATTERN_FIX de check.js. */
    const PATTERN_HINTS = [
        'name' => 'solo minúsculas, números y guiones (por ejemplo «main-menu»)',
        'page' => 'el nombre de la página: solo minúsculas, números y guiones; si está en una carpeta de site/pages/, con ella delante (por ejemplo «servicios/riego»), hasta cuatro tramos',
        'fragment' => 'el id de la sección, sin «#»: letras, números, «-», «_», «:» o «.», empezando por una letra (por ejemplo «equipo»)',
        'classList' => 'uno o más nombres de clase separados por espacios (por ejemplo «w--current»)',
        'sizes' => 'medidas como «(max-width: 600px) 100vw, 50vw», sin comillas ni < >',
    ];

    /**
     * @var array<string,mixed>|null
     */
    private static $rules = null;

    /** Lo que el servidor podría ejecutar o leer como configuración. */
    const EXECUTABLE_FILES_FLOOR = '\\.(php\\d*|phtml|phtm|phar|pht|phps|cgi|fcgi|pl|py|sh|bat|ps1|asp|aspx|jsp|shtml?)(\\.|$)|(^|/)(\\.htaccess|\\.user\\.ini|web\\.config)$';

    /**
     * Lo que statics/.htaccess niega sin que se ejecute: importado, daría 403 y no se vería. Los mapas de fuentes de CSS y JS
     * sí se sirven. Sin mirar hacia atrás («(?<!…)»): es el mismo patrón de rules.json, y un navegador viejo no lo entiende.
     */
    const UNSERVED_FILES_FLOOR = '\\.(var|asis)(\\.|$)|\\.map\\.|^(?![\\s\\S]*\\.(css|js)\\.map$)[\\s\\S]*\\.map$|\\.(php_|php~|php-dist|inc)$|(^|/)php\\.ini$';

    /**
     * El suelo de lo que un sitio no puede llevar: vale si rules.json pierde o estropea sus patrones. La guarda no puede
     * fallar abierta.
     */
    const FORBIDDEN_FILES_FLOOR = self::EXECUTABLE_FILES_FLOOR . '|' . self::UNSERVED_FILES_FLOOR;

    /** Los textos de un archivo prohibido; los mismos en check.js. */
    const EXECUTABLE_FILE_PROBLEM = ['message' => 'Este tipo de archivo no se admite en un sitio: el servidor podría ejecutarlo.', 'fix' => 'Quítalo; el sitio solo lleva HTML, CSS, JavaScript, imágenes, fuentes y documentos.'];
    const UNSERVED_FILE_PROBLEM = ['message' => 'Este archivo no se admite en un sitio: por su nombre, el servidor no lo serviría y no se vería.', 'fix' => 'Si el sitio lo usa, cámbiale el nombre (por ejemplo, «Inter.var.woff2» por «Inter-var.woff2») y corrige sus enlaces; si no, quítalo.'];

    /** Lo que puede ocupar una página o una parte si rules.json no trae pageMaxBytes: 2 MB. */
    const PAGE_MAX_BYTES = 2097152;

    /**
     * El patrón de archivos prohibidos: los de las reglas que sean una cadena que compila, siempre con el suelo unido, para
     * que una edición del kit no pueda dejar pasar lo ejecutable.
     *
     * @param array<string,mixed>|null $rules null, rules()
     * @return string Sin delimitadores; se usa con «~» y la bandera i
     */
    public static function forbiddenFilesPattern(?array $rules = null): string
    {
        $rules ??= self::rules();
        $patterns = [];
        foreach (['forbiddenFilesPattern', 'unservedFilesPattern'] as $key) {
            $pattern = self::validPattern($rules[$key] ?? null);
            if ($pattern !== null) {
                $patterns[] = "(?:{$pattern})";
            }
        }
        return $patterns === [] ? self::FORBIDDEN_FILES_FLOOR : implode('|', $patterns) . '|(?:' . self::FORBIDDEN_FILES_FLOOR . ')';
    }

    /**
     * Un patrón de las reglas si es una cadena que compila; si no, null.
     *
     * @param mixed $pattern
     * @return string|null
     */
    private static function validPattern(mixed $pattern): ?string
    {
        //Sin verbos de PCRE («(*COMMIT)», «(*SKIP)»…): pueden cortar la unión y que el suelo no llegue a mirarse.
        return is_string($pattern) && $pattern !== '' && !str_contains($pattern, '(*') && @preg_match(self::delimited($pattern), '') !== false ? $pattern : null;
    }

    /**
     * @param string $pattern
     * @return string
     */
    private static function delimited(string $pattern): string
    {
        return '~' . str_replace('~', '\\~', $pattern) . '~i';
    }

    /**
     * Si una ruta de un sitio es de las que el servidor ejecutaría, leería como configuración o no serviría. El suelo se
     * mira en su propia expresión (no puede romperlo la de las reglas) y una regla que no se puede evaluar cuenta como
     * prohibido: la guarda falla cerrada.
     *
     * @param string $path
     * @param array<string,mixed>|null $rules null, rules()
     * @return bool
     */
    public static function isForbiddenPath(string $path, ?array $rules = null): bool
    {
        if (preg_match(self::delimited(self::FORBIDDEN_FILES_FLOOR), $path) === 1) {
            return true;
        }
        return @preg_match(self::delimited(self::forbiddenFilesPattern($rules)), $path) !== 0;
    }

    /**
     * Lo que se dice de una ruta prohibida, o null si se admite. Lo que además se ejecutaría se dice como ejecutable.
     *
     * @param string $path
     * @param array<string,mixed>|null $rules null, rules()
     * @return array{message:string,fix:string}|null
     */
    public static function forbiddenFileProblem(string $path, ?array $rules = null): ?array
    {
        $rules ??= self::rules();
        if (!self::isForbiddenPath($path, $rules)) {
            return null;
        }
        $executable = self::validPattern($rules['forbiddenFilesPattern'] ?? null);
        if (preg_match(self::delimited(self::EXECUTABLE_FILES_FLOOR), $path) === 1 || ($executable !== null && @preg_match(self::delimited($executable), $path) !== 0)) {
            return self::EXECUTABLE_FILE_PROBLEM;
        }
        return self::UNSERVED_FILE_PROBLEM;
    }

    /**
     * Las páginas y las partes que ocupan más de lo que se admite (rules.json, pageMaxBytes), en cualquier carpeta de site/.
     * Se mira por el tamaño del archivo, antes de leer ninguna: analizar una enorme es justo lo que hay que evitar.
     *
     * @param array<string,int> $sizes Ruta relativa a site/ => bytes; lo que no es .html ni .htm no cuenta, ni lo oculto
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    public static function oversizedPages(array $sizes): array
    {
        $limit = self::rules()['pageMaxBytes'] ?? null;
        $limit = is_int($limit) && $limit > 0 ? $limit : self::PAGE_MAX_BYTES;
        ksort($sizes, \SORT_STRING);
        $problems = [];
        foreach ($sizes as $path => $size) {
            $path = (string) $path;
            if ($size > $limit && preg_match('/\.html?$/iD', $path) === 1 && preg_match(DesignerKit::HIDDEN_PATTERN, $path) !== 1) {
                $problems[] = ['level' => 'error', 'file' => DesignerKit::SITE_DIRECTORY . "/{$path}", 'line' => 0, 'message' => 'Esta página pasa de ' . round($limit / 1048576, 1) . ' MB.', 'fix' => 'Saca de ella lo que va en site/assets/: imágenes, estilos o scripts escritos dentro del HTML.'];
            }
        }
        return $problems;
    }

    /**
     * Si una página o una parte está en UTF-16 o UTF-32, con marca de orden de bytes o sin ella: el sitio la lee como UTF-8 y no
     * vería ni sus etiquetas. Lo delata una etiqueta, o las dos primeras letras, con un byte cero entre cada una. Como isWide()
     * de check.js.
     *
     * @param string $html
     * @return bool
     */
    public static function isWideEncoded(string $html): bool
    {
        if (str_starts_with($html, "\xFF\xFE") || str_starts_with($html, "\xFE\xFF")) {
            return true;
        }
        return str_contains($html, "\0") && preg_match('~<\0(?:\0\0|[a-z/!]\0)|\0<\0[a-z/!]|\0\0\0<|^(?:[^\0]\0){2}|^(?:\0[^\0]){2}|^[^\0]\0\0\0|^\0\0~i', $html) === 1;
    }

    /**
     * El error de una página o una parte que isWideEncoded().
     *
     * @param bool $isPart
     * @return array{message:string,fix:string}
     */
    public static function wideEncodedProblem(bool $isPart): array
    {
        return ['message' => ($isPart ? 'Esta parte' : 'Esta página') . ' está guardada en UTF-16 o UTF-32, y el sitio solo lee UTF-8: no se vería.', 'fix' => 'Guárdala como UTF-8 (en tu editor, «Guardar con codificación»).'];
    }

    /**
     * Las reglas que valen: las del kit (rules.json) unidas a las de las marcas que el proyecto registró con regla, más
     * `previews` (marca => su script, relativo a site/.pcs/) si alguna lleva vista previa y `contract` (SiteContract) si
     * el proyecto exige algo a las páginas. Se calcula en cada llamada,
     * porque las marcas se registran durante el arranque. Sin nada del proyecto, son las del kit tal cual.
     *
     * @return array<string,mixed>
     * @throws \RuntimeException Si el archivo falta o no es el JSON esperado: sin reglas no se compila ni se importa nada
     */
    public static function rules(): array
    {
        $rules = self::kitRules();
        foreach (MarkRegistry::rules() as $mark => $rule) {
            $rules['marks'][$mark] = $rule;
        }
        $previews = [];
        foreach (array_keys(MarkRegistry::previewScripts()) as $mark) {
            $previews[$mark] = self::PREVIEW_DIRECTORY . "/{$mark}.js";
        }
        if ($previews !== []) {
            $rules['previews'] = $previews;
        }
        $contract = SiteContract::all();
        if ($contract !== []) {
            $rules['contract'] = $contract;
        }
        $handled = SiteContract::handledAttributes();
        if ($handled !== []) {
            $rules['handledAttributes'] = $handled;
        }
        return $rules;
    }

    /**
     * Las reglas del kit, solo las de rules.json; se leen una vez.
     *
     * @return array<string,mixed>
     * @throws \RuntimeException Si el archivo falta o no es el JSON esperado
     */
    public static function kitRules(): array
    {
        if (self::$rules === null) {
            $raw = is_file(self::RULES_FILE) ? file_get_contents(self::RULES_FILE) : false;
            $rules = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($rules) || !is_int($rules['formatVersion'] ?? null) || !is_array($rules['marks'] ?? null) || !is_string($rules['namePattern'] ?? null) || !is_string($rules['fieldPattern'] ?? null)) {
                throw new \RuntimeException('Las reglas de las marcas (' . self::RULES_FILE . ') faltan o no tienen la forma esperada.');
            }
            self::$rules = $rules;
        }
        return self::$rules;
    }

    /**
     * La huella de las reglas que valen (las del kit y las del proyecto): entra en la de cada vista compilada.
     *
     * @return string
     */
    public static function fingerprint(): string
    {
        return (string) sha1(json_encode(self::rules()) ?: '');
    }

    /**
     * Los servicios de fuera que un sitio puede nombrar con una dirección absoluta (rules.json, knownHosts): fuentes, vídeo
     * y mapas. La misma lista que lee CHECK.html.
     *
     * @return string[] Hosts en minúsculas
     */
    public static function knownHosts(): array
    {
        $hosts = [];
        foreach ((array) (self::rules()['knownHosts'] ?? []) as $group) {
            foreach (is_array($group) ? $group : [] as $host) {
                $hosts[] = strtolower((string) $host);
            }
        }
        return $hosts;
    }

    /**
     * @return int
     */
    public static function formatVersion(): int
    {
        return (int) self::rules()['formatVersion'];
    }

    /**
     * La expresión, sin delimitadores, de un nombre de sitio, página, parte o recurso.
     *
     * @return string
     */
    public static function namePattern(): string
    {
        return (string) self::rules()['namePattern'];
    }

    /**
     * La expresión, sin delimitadores, de un {{campo}}.
     *
     * @return string
     */
    public static function fieldPattern(): string
    {
        return (string) self::rules()['fieldPattern'];
    }

    /**
     * @return string[]
     */
    public static function markNames(): array
    {
        return array_values(array_filter(array_keys(self::rules()['marks']), 'is_string'));
    }

    /**
     * @param string $mark
     * @return bool
     */
    public static function isKnown(string $mark): bool
    {
        return array_key_exists($mark, self::rules()['marks']);
    }

    /**
     * El tipo de contenido de una marca de las reglas; las del proyecto sin regla, `any`.
     *
     * @param string $mark
     * @return string
     */
    public static function content(string $mark): string
    {
        $content = self::rules()['marks'][$mark]['content'] ?? self::CONTENT_ANY;
        return is_string($content) ? $content : self::CONTENT_ANY;
    }

    /**
     * Lo que falla en los atributos de una marca de las reglas, en español; vacío si está bien o si no es de las reglas.
     *
     * @param string $mark
     * @param array<string,string> $attributes
     * @return string[]
     */
    public static function attributeProblems(string $mark, array $attributes): array
    {
        $definition = self::rules()['marks'][$mark]['attributes'] ?? null;
        if (!is_array($definition)) {
            return [];
        }
        $problems = [];
        foreach ($definition as $name => $rule) {
            $rule = is_array($rule) ? $rule : [];
            $value = $attributes[$name] ?? null;
            if ($value === null || trim($value) === '') {
                if (($rule['required'] ?? false) === true) {
                    $problems[] = "a <{$mark}> le falta el atributo «{$name}»";
                }
                continue;
            }
            $problems = array_merge($problems, self::valueProblems($mark, (string) $name, $rule, $value));
        }
        foreach (array_keys($attributes) as $name) {
            if (!array_key_exists($name, $definition) && !self::isGlobalAttribute((string) $name)) {
                $problems[] = '<' . self::printable($mark) . '> no admite el atributo «' . self::printable((string) $name) . '» (admite: ' . implode(', ', array_merge(array_keys($definition), self::globalAttributes())) . ')';
            }
        }
        return $problems;
    }

    /**
     * Si un valor casa con un «pattern» de las reglas: la clave «<pattern>Pattern» de rules.json o, si no existe, el
     * propio texto como expresión (como check.js y pcs.js).
     *
     * @param string $pattern
     * @param string $value
     * @return bool
     */
    public static function matchesPattern(string $pattern, string $value): bool
    {
        $source = self::rules()[$pattern . 'Pattern'] ?? $pattern;
        return is_string($source) && preg_match('~' . str_replace('~', '\\~', $source) . '~D', $value) === 1;
    }

    /**
     * Si un atributo opcional de una marca trae un valor que sus reglas aceptan; vacío o ausente, false. Lo usan los
     * pintores: la vista compilada no se vuelve a validar.
     *
     * @param string $mark
     * @param string $name
     * @param string|null $value
     * @return bool
     */
    public static function acceptsValue(string $mark, string $name, ?string $value): bool
    {
        $rule = self::rules()['marks'][$mark]['attributes'][$name] ?? null;
        return is_array($rule) && $value !== null && trim($value) !== '' && self::valueProblems($mark, $name, $rule, $value) === [];
    }

    /**
     * Lo que falla en un valor no vacío según su regla: «pattern», «values» e «integer».
     *
     * @param string $mark
     * @param string $name
     * @param array<mixed> $rule
     * @param string $value
     * @return string[]
     */
    private static function valueProblems(string $mark, string $name, array $rule, string $value): array
    {
        $problems = [];
        $raw = $value;
        $value = self::printable($value);
        if (is_string($rule['pattern'] ?? null) && !self::matchesPattern($rule['pattern'], $raw)) {
            $problems[] = "el atributo «{$name}» de <{$mark}> vale «{$value}»: " . (self::PATTERN_HINTS[$rule['pattern']] ?? 'no tiene la forma que piden las reglas');
        }
        if (is_array($rule['values'] ?? null) && !in_array($raw, $rule['values'], true)) {
            $problems[] = "el atributo «{$name}» de <{$mark}> vale «{$value}»: tiene que ser uno de " . implode(', ', $rule['values']);
        }
        if (is_array($rule['integer'] ?? null)) {
            $min = (int) ($rule['integer']['min'] ?? \PHP_INT_MIN);
            $max = (int) ($rule['integer']['max'] ?? \PHP_INT_MAX);
            if (preg_match('/^\d+$/D', $raw) !== 1 || (int) $raw < $min || (int) $raw > $max) {
                $problems[] = "el atributo «{$name}» de <{$mark}> vale «{$value}»: tiene que ser un número entero entre {$min} y {$max}";
            }
        }
        return $problems;
    }

    /**
     * Un texto del diseñador listo para un mensaje: sin C0, DEL ni C1 (U+0080-U+009F), que en una terminal son órdenes.
     *
     * @param string $text
     * @return string
     */
    public static function printable(string $text): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', '', $text);
    }

    /**
     * Cuántos elementos pinta un pcs-list sin count: «default» de su atributo count, el mismo que usa la vista previa.
     *
     * @return int
     * @throws \RuntimeException Si falta o no es un entero dentro de sus límites
     */
    public static function defaultListCount(): int
    {
        $rule = self::rules()['marks']['pcs-list']['attributes']['count'] ?? null;
        $default = is_array($rule) ? ($rule['default'] ?? null) : null;
        $limits = is_array($rule) && is_array($rule['integer'] ?? null) ? $rule['integer'] : [];
        if (!is_int($default) || $default < (int) ($limits['min'] ?? 1) || $default > (int) ($limits['max'] ?? \PHP_INT_MAX)) {
            throw new \RuntimeException('Las reglas de las marcas (' . self::RULES_FILE . ') no dan un «default» entero válido al count de pcs-list.');
        }
        return $default;
    }

    /**
     * Los atributos que vale cualquier marca de las reglas (`globalAttributes`; «data-*» vale por prefijo).
     *
     * @return string[]
     */
    public static function globalAttributes(): array
    {
        $global = self::rules()['globalAttributes'] ?? [];
        return is_array($global) ? array_values(array_filter($global, 'is_string')) : [];
    }

    /**
     * @param string $name
     * @return bool
     */
    public static function isGlobalAttribute(string $name): bool
    {
        foreach (self::globalAttributes() as $allowed) {
            if (str_ends_with($allowed, '*') ? str_starts_with($name, substr($allowed, 0, -1)) : $name === $allowed) {
                return true;
            }
        }
        return false;
    }

    /**
     * La sección `lists` de las reglas: los atributos de una lista por atributo (data-pcs-list y los suyos) y los nombres
     * de lo que la acompaña (filas, vacío, antes de buscar, «Cargar más», espera, fallo, búsqueda, filtros, opciones y dirección).
     *
     * @return array{attributes:array<string,array<string,mixed>>,item:string,empty:string,initial:string,more:string,loading:string,error:string,search:string,searchInput:string,filter:string,options:string,url:string,maxLimit:int}
     * @throws \RuntimeException Si falta o no tiene la forma esperada
     */
    public static function listRules(): array
    {
        $lists = self::rules()['lists'] ?? null;
        $names = ['item', 'empty', 'initial', 'more', 'loading', 'error', 'search', 'searchInput', 'filter', 'options', 'url'];
        if (!is_array($lists) || !is_array($lists['attributes'] ?? null) || !is_int($lists['maxLimit'] ?? null) || array_filter($names, fn (string $name): bool => !is_string($lists[$name] ?? null)) !== []) {
            throw new \RuntimeException('Las reglas de las marcas (' . self::RULES_FILE . ') no traen la sección «lists» con la forma esperada.');
        }
        /** @var array{attributes:array<string,array<string,mixed>>,item:string,empty:string,initial:string,more:string,loading:string,error:string,search:string,searchInput:string,filter:string,options:string,url:string,maxLimit:int} $lists */
        return $lists;
    }

    /**
     * Lo que falla en los atributos de una lista por atributo (los que declara `lists.attributes`), en español.
     *
     * @param array<string,string> $attributes Los del elemento
     * @return string[]
     */
    public static function listAttributeProblems(array $attributes): array
    {
        $problems = [];
        foreach (self::listRules()['attributes'] as $name => $rule) {
            $value = $attributes[$name] ?? null;
            if ($value === null) {
                if (($rule['required'] ?? false) === true) {
                    $problems[] = "a la lista le falta el atributo «{$name}»";
                }
                continue;
            }
            if ($value === '' && ($rule['required'] ?? false) === true) {
                $problems[] = "el atributo «{$name}» de la lista está vacío";
                continue;
            }
            if ($value !== '' || !is_array($rule['values'] ?? null)) {
                foreach (self::valueProblems('lista', $name, $rule, $value) as $problem) {
                    $problems[] = $problem;
                }
            }
        }
        return $problems;
    }

    /**
     * Cuántas filas pide una lista por atributo y cuántas salta, con sus límites ya aplicados.
     *
     * @param array<string,string> $attributes
     * @return array{count:int,skip:int,excludeCurrent:bool,fromURL:bool}
     */
    public static function listSettings(array $attributes): array
    {
        $max = self::listRules()['maxLimit'];
        $count = $attributes['data-pcs-count'] ?? '';
        $skip = $attributes['data-pcs-skip'] ?? '';
        return [
            'count' => ctype_digit($count) ? max(1, min($max, (int) $count)) : min($max, self::defaultListCount()),
            'skip' => ctype_digit($skip) ? max(0, min($max, (int) $skip)) : 0,
            'excludeCurrent' => array_key_exists('data-pcs-exclude-current', $attributes),
            'fromURL' => array_key_exists(self::listRules()['url'], $attributes),
        ];
    }

    /**
     * La sección `attributeMarks` de las reglas: dónde no llega una marca que vale en cualquier elemento (lo que no tiene
     * contenido propio), qué atributos del elemento pone la marca en su lugar y los data-pcs-* que escribe el motor.
     *
     * @return array{notOn:string[],replaces:array<string,string[]>,engine:string[]}
     * @throws \RuntimeException Si falta o no tiene la forma esperada
     */
    public static function attributeMarkRules(): array
    {
        $section = self::kitRules()['attributeMarks'] ?? null;
        if (!is_array($section) || !is_array($section['notOn'] ?? null) || !is_array($section['replaces'] ?? null) || !is_array($section['engine'] ?? null)) {
            throw new \RuntimeException('Las reglas de las marcas (' . self::RULES_FILE . ') no traen la sección «attributeMarks» con la forma esperada.');
        }
        /** @var array{notOn:string[],replaces:array<string,string[]>,engine:string[]} $section */
        return $section;
    }

    /**
     * Las marcas que pueden ir como atributo («attribute» en su regla), por el atributo que las pone, y en el orden de las
     * reglas: el mismo en check.js y pcs.js, que decide qué marca va dentro de cuál si un elemento lleva dos.
     *
     * @return array<string,array{mark:string,on:string[]|null,value:string,keep:bool,others:array<string,string>}> on, null si
     *         vale en cualquiera; others, data-pcs-<atributo> => atributo de la marca
     */
    public static function attributeMarks(): array
    {
        $marks = [];
        //data-pcs-loading es la espera de una lista, no el loading de la imagen, que ya va en la <img>.
        $reserved = self::reservedAttributes();
        foreach (self::rules()['marks'] as $mark => $rule) {
            $attribute = is_array($rule) ? ($rule['attribute'] ?? null) : null;
            if (!is_array($attribute)) {
                continue;
            }
            $value = (string) ($attribute['value'] ?? '');
            $others = [];
            foreach (array_keys((array) ($rule['attributes'] ?? [])) as $name) {
                if ((string) $name !== $value && !in_array("data-pcs-{$name}", $reserved, true)) {
                    $others["data-pcs-{$name}"] = (string) $name;
                }
            }
            $on = is_array($attribute['on'] ?? null) ? array_values(array_filter($attribute['on'], 'is_string')) : null;
            $marks["data-{$mark}"] = ['mark' => (string) $mark, 'on' => $on, 'value' => $value, 'keep' => ($attribute['keep'] ?? false) === true, 'others' => $others];
        }
        return $marks;
    }

    /**
     * El problema de una marca por atributo en una etiqueta que no es de las suyas, o null; el mismo texto en check.js.
     *
     * @param string $attribute Una clave de attributeMarks()
     * @param array{mark:string,on:string[]|null,value:string,keep:bool,others:array<string,string>} $mark
     * @param string $tag En minúsculas
     * @return array{message:string,fix:string}|null
     */
    public static function attributeMarkProblem(string $attribute, array $mark, string $tag): ?array
    {
        if ($mark['on'] !== null ? in_array($tag, $mark['on'], true) : !str_starts_with($tag, 'pcs-') && !in_array($tag, self::attributeMarkRules()['notOn'], true)) {
            return null;
        }
        $where = $mark['on'] !== null ? 'Va en ' . implode(' o ', array_map(fn (string $on): string => "<{$on}>", $mark['on'])) : 'Va en un elemento con contenido propio';
        return ['message' => "{$attribute} no puede ir en <{$tag}>.", 'fix' => "{$where}; donde no lo hay, usa <{$mark['mark']}>."];
    }

    /**
     * Los atributos del elemento que no cuentan porque los pone la marca que lleva como atributo (el href de un enlace con
     * data-pcs-link, por ejemplo); vacío si no lleva ninguna que lo sustituya.
     *
     * @param string $tag En minúsculas
     * @param string[] $names Los atributos del elemento
     * @param array<string,array{mark:string,on:string[]|null,value:string,keep:bool,others:array<string,string>}> $marks attributeMarks()
     * @return string[]
     */
    public static function replacedAttributes(string $tag, array $names, array $marks): array
    {
        foreach ($marks as $attribute => $mark) {
            if (!$mark['keep'] && in_array($attribute, $names, true) && self::attributeMarkProblem($attribute, $mark, $tag) === null) {
                return array_values(array_diff(self::attributeMarkRules()['replaces'][$tag] ?? [], $mark['others']));
            }
        }
        return [];
    }

    /**
     * Los atributos data-pcs-* que no son de ninguna marca: los de las listas, el de la ficha y los del motor.
     *
     * @return string[]
     */
    public static function reservedAttributes(): array
    {
        $lists = self::listRules();
        return array_merge(array_keys($lists['attributes']), [$lists['item'], $lists['empty'], $lists['initial'], $lists['more'], $lists['loading'], $lists['error'], $lists['search'], $lists['filter'], $lists['options'], $lists['url'], self::RECORD_ATTRIBUTE], self::attributeMarkRules()['engine']);
    }

    /**
     * Los atributos data-pcs-* que existen: reservedAttributes(), los que una marca declara con ese nombre y los de las marcas
     * que pueden ir como atributo.
     *
     * @return array<string,string[]> Nombre => los atributos junto a los que hace algo; vacío si vale por sí solo
     */
    public static function knownAttributes(): array
    {
        $companions = [];
        foreach (self::attributeMarks() as $attribute => $mark) {
            foreach (array_keys($mark['others']) as $written) {
                $companions[$written][] = $attribute;
            }
        }
        $alone = array_merge(self::reservedAttributes(), array_keys(self::attributeMarks()));
        foreach (self::rules()['marks'] as $rule) {
            foreach (array_keys(is_array($rule) ? (array) ($rule['attributes'] ?? []) : []) as $name) {
                if (str_starts_with((string) $name, 'data-pcs-')) {
                    $alone[] = (string) $name;
                }
            }
        }
        return array_fill_keys($alone, []) + $companions;
    }

    /**
     * El problema de un elemento que es una lista o una ficha y además lleva una marca que lo sustituye, o null; el mismo
     * texto en check.js y pcs.js.
     *
     * @param string $attribute El de la marca
     * @param string[] $names Los atributos del elemento
     * @return array{message:string,fix:string}|null
     */
    public static function attributeMarkClash(string $attribute, array $names): ?array
    {
        foreach ([self::LIST_ATTRIBUTE => 'la lista', self::RECORD_ATTRIBUTE => 'la ficha'] as $container => $what) {
            if (in_array($container, $names, true)) {
                return ['message' => "Un elemento no puede llevar {$attribute} y {$container} a la vez.", 'fix' => "Pon {$what} en un elemento de dentro o de fuera."];
            }
        }
        return null;
    }

    /**
     * Solo para las pruebas: vuelve a leer el archivo del kit.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$rules = null;
    }
}
