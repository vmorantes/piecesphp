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

    /** La ficha de un recurso: la página lo declara con <meta name="pcs-record" content="<recurso>"> en su <head>. */
    const RECORD_META = 'pcs-record';

    /** Dónde pinta esa página el registro: data-pcs-record="<recurso>", con su <template> hija directa. */
    const RECORD_ATTRIBUTE = 'data-pcs-record';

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
        'fragment' => 'el id de la sección, sin «#»: letras, números, «-», «_», «:» o «.», empezando por una letra (por ejemplo «equipo»)',
        'classList' => 'uno o más nombres de clase separados por espacios (por ejemplo «w--current»)',
        'sizes' => 'medidas como «(max-width: 600px) 100vw, 50vw», sin comillas ni < >',
    ];

    /**
     * @var array<string,mixed>|null
     */
    private static $rules = null;

    /**
     * El suelo de lo que un sitio no puede llevar (lo que el servidor ejecutaría o leería como configuración): vale si
     * rules.json pierde o estropea forbiddenFilesPattern. La guarda no puede fallar abierta.
     */
    const FORBIDDEN_FILES_FLOOR = '\\.(php\\d?|phtml|phar|pht|phps|cgi|pl|py|sh|bat|ps1|asp|aspx|jsp|shtml?)(\\.|$)|(^|/)(\\.htaccess|\\.user\\.ini|web\\.config)$';

    /**
     * El patrón de archivos prohibidos: el de las reglas si es una cadena que compila; si no, el suelo. Siempre con el
     * suelo unido, para que una edición del kit no pueda dejar pasar lo ejecutable.
     *
     * @param array<string,mixed>|null $rules null, rules()
     * @return string Sin delimitadores; se usa con «~» y la bandera i
     */
    public static function forbiddenFilesPattern(?array $rules = null): string
    {
        $pattern = ($rules ?? self::rules())['forbiddenFilesPattern'] ?? null;
        //Sin verbos de PCRE («(*COMMIT)», «(*SKIP)»…): pueden cortar la unión y que el suelo no llegue a mirarse.
        $valid = is_string($pattern) && $pattern !== '' && !str_contains($pattern, '(*') && @preg_match('~' . str_replace('~', '\\~', $pattern) . '~i', '') !== false;
        return $valid ? '(?:' . $pattern . ')|(?:' . self::FORBIDDEN_FILES_FLOOR . ')' : self::FORBIDDEN_FILES_FLOOR;
    }

    /**
     * Si una ruta de un sitio es de las que el servidor ejecutaría o leería como configuración. El suelo se mira en su
     * propia expresión (no puede romperlo la de las reglas) y una regla que no se puede evaluar cuenta como prohibido: la
     * guarda falla cerrada.
     *
     * @param string $path
     * @param array<string,mixed>|null $rules null, rules()
     * @return bool
     */
    public static function isForbiddenPath(string $path, ?array $rules = null): bool
    {
        if (preg_match('~' . self::FORBIDDEN_FILES_FLOOR . '~i', $path) === 1) {
            return true;
        }
        $result = @preg_match('~' . str_replace('~', '\\~', self::forbiddenFilesPattern($rules)) . '~i', $path);
        return $result !== 0;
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
     * de lo que la acompaña (filas, vacío, «Cargar más», búsqueda).
     *
     * @return array{attributes:array<string,array<string,mixed>>,item:string,empty:string,more:string,loading:string,search:string,searchInput:string,maxLimit:int}
     * @throws \RuntimeException Si falta o no tiene la forma esperada
     */
    public static function listRules(): array
    {
        $lists = self::rules()['lists'] ?? null;
        $names = ['item', 'empty', 'more', 'loading', 'search', 'searchInput'];
        if (!is_array($lists) || !is_array($lists['attributes'] ?? null) || !is_int($lists['maxLimit'] ?? null) || array_filter($names, fn (string $name): bool => !is_string($lists[$name] ?? null)) !== []) {
            throw new \RuntimeException('Las reglas de las marcas (' . self::RULES_FILE . ') no traen la sección «lists» con la forma esperada.');
        }
        /** @var array{attributes:array<string,array<string,mixed>>,item:string,empty:string,more:string,loading:string,search:string,searchInput:string,maxLimit:int} $lists */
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
     * @return array{count:int,skip:int,excludeCurrent:bool}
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
        ];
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
