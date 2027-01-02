<?php

/**
 * MarkRegistry.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Utilities\Helpers\MetaTags;
use PiecesPHP\Core\Utilities\Helpers\StructuredData;
use PiecesPHP\Settings\Controllers\SettingsController;

/**
 * MarkRegistry - Qué pinta cada marca en el proyecto. Las siete del ADR 0084 vienen de fábrica; un proyecto añade una
 * suya, o sustituye o quita una, desde el routes() de su módulo. CompiledView las pinta con render(),
 * y sus listas, fichas y opciones de filtro, con renderAttributeList(), renderRecord() y renderFilterOptions().
 *
 * Un pintor recibe los atributos de la marca, su contenido ya pintado (pcs-text: su texto; pcs-list: su <template>) y el
 * contexto, y devuelve HTML que él mismo escapa.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class MarkRegistry
{

    /** Un nombre de atributo que se puede pintar; los on* se quitan aparte. */
    const ATTRIBUTE_NAME_PATTERN = '/^[a-zA-Z_:][-a-zA-Z0-9_:.]*$/D';

    /** Lo que se anota en el registro de errores en una petición: más allá, un aviso que lo dice y nada más. */
    const MAX_REPORTS = 50;

    /** Lo que se anota de un nombre que viene de una vista. */
    const REPORTED_NAME_LENGTH = 80;

    /** Lo que el control de una lista traía del diseño, cuando el servidor pinta en él lo que pide la dirección (rules.json, engine). */
    const DEFAULT_ATTRIBUTE = 'data-pcs-default';

    /**
     * @var array<string,callable(array<string,string>,string,MarkContext):string>
     */
    private static $marks = [];

    /**
     * Las de fábrica: se crean una vez, para saber cuáles cambió el proyecto (changed()).
     *
     * @var array<string,callable(array<string,string>,string,MarkContext):string>
     */
    private static $factory = [];

    /**
     * @var bool
     */
    private static $defaultsLoaded = false;

    /**
     * Las reglas y los scripts de vista previa de las marcas del proyecto que los declaran (marca => valor).
     *
     * @var array<string,array<string,mixed>>
     */
    private static $rules = [];

    /**
     * @var array<string,string>
     */
    private static $previewScripts = [];

    /**
     * Dónde sigue cada lista por atributo pintada en esta petición (la fila siguiente del recurso) y si ya no hay más.
     *
     * @var array<string,array{next:int,final:bool}>
     */
    private static $listStates = [];

    /**
     * @var int
     */
    private static $reports = 0;

    /**
     * Los atributos que recibe el pintor pueden no venir de la importación: los valida como cualquier entrada, y escapa lo que pinta.
     *
     * @param string $name El nombre del elemento, con el prefijo «pcs-»
     * @param callable(array<string,string>,string,MarkContext):string $renderer
     * @param array<string,mixed>|null $rule La regla de la marca, con la forma de una entrada de «marks» en rules.json
     *                                       (attributes, content y attribute, si puede ir como atributo). Con null,
     *                                       como antes: contenido any, cualquier atributo, y el comprobador del diseñador
     *                                       no la conoce.
     * @param string|null $previewScript Ruta absoluta a un .js del proyecto que define su vista previa con
     *                                   PCSPreview.define(); viaja al paquete en site/.pcs/project/<marca>.js
     * @return void
     * @throws \InvalidArgumentException Si el nombre no empieza por «pcs-», ya existe (usa replace()), la regla no tiene
     *                                   la forma esperada o el script no es un .js que exista
     */
    public static function register(string $name, callable $renderer, ?array $rule = null, ?string $previewScript = null): void
    {
        self::loadDefaults();
        if (preg_match('/^pcs-[a-z0-9]+(-[a-z0-9]+)*$/D', $name) !== 1) {
            throw new \InvalidArgumentException("El nombre de la marca «{$name}» no es válido: «pcs-» seguido de minúsculas, números y guiones.");
        }
        if (array_key_exists($name, self::$marks)) {
            throw new \InvalidArgumentException("La marca «{$name}» ya está registrada: usa replace() para cambiarla.");
        }
        self::validateExtras($name, $rule, $previewScript);
        self::$marks[$name] = $renderer;
        self::storeExtras($name, $rule, $previewScript);
    }

    /**
     * @param string $name
     * @param callable(array<string,string>,string,MarkContext):string $renderer
     * @param array<string,mixed>|null $rule Como en register()
     * @param string|null $previewScript Como en register()
     * @return void
     * @throws \InvalidArgumentException Si no existe, o si la regla o el script no valen
     */
    public static function replace(string $name, callable $renderer, ?array $rule = null, ?string $previewScript = null): void
    {
        self::loadDefaults();
        if (!array_key_exists($name, self::$marks)) {
            throw new \InvalidArgumentException("No hay ninguna marca «{$name}» que sustituir.");
        }
        self::validateExtras($name, $rule, $previewScript);
        self::$marks[$name] = $renderer;
        self::storeExtras($name, $rule, $previewScript);
    }

    /**
     * Las reglas de las marcas del proyecto que las declaran; las une MarkRules::rules() con las del kit.
     *
     * @return array<string,array<string,mixed>> Ordenadas por nombre
     */
    public static function rules(): array
    {
        //Solo las de marcas que están: swapForTesting() cambia las marcas y, al devolverlas, vuelven con su regla.
        self::loadDefaults();
        $rules = array_intersect_key(self::$rules, self::$marks);
        ksort($rules, \SORT_STRING);
        return $rules;
    }

    /**
     * Los scripts de vista previa de las marcas del proyecto.
     *
     * @return array<string,string> Marca => ruta absoluta, ordenadas por nombre
     */
    public static function previewScripts(): array
    {
        self::loadDefaults();
        $scripts = array_intersect_key(self::$previewScripts, self::$marks);
        ksort($scripts, \SORT_STRING);
        return $scripts;
    }

    /**
     * @param string $name
     * @return bool Si existía
     */
    public static function remove(string $name): bool
    {
        self::loadDefaults();
        $existed = array_key_exists($name, self::$marks);
        unset(self::$marks[$name], self::$rules[$name], self::$previewScripts[$name]);
        return $existed;
    }

    /**
     * @param string $name
     * @return bool
     */
    public static function has(string $name): bool
    {
        self::loadDefaults();
        return array_key_exists($name, self::$marks);
    }

    /**
     * @return string[] Ordenados
     */
    public static function names(): array
    {
        self::loadDefaults();
        $names = array_keys(self::$marks);
        sort($names);
        return $names;
    }

    /**
     * Las marcas de fábrica que el proyecto sustituyó o quitó: qué enseñan, y a quién, solo lo sabe él.
     *
     * @return string[] Ordenadas
     */
    public static function changed(): array
    {
        self::loadDefaults();
        $changed = array_keys(array_filter(self::$factory, fn (callable $renderer, string $name): bool => (self::$marks[$name] ?? null) !== $renderer, \ARRAY_FILTER_USE_BOTH));
        sort($changed);
        return $changed;
    }

    /**
     * La primera página de una lista por atributo (data-pcs-list): las filas reales con su molde (el compilador ya puso
     * data-pcs-item en sus elementos de primer nivel); sin filas, el contenido de su <template data-pcs-empty>. Los datos
     * solo se escapan y se pegan: nada vuelve a leer ni a serializar el HTML ya relleno. Salta data-pcs-skip filas y, con
     * data-pcs-exclude-current, la de la página que se sirve. Con data-pcs-url, y si la dirección trae texto o filtros, la
     * página es la que daría la ruta de datos (SiteLists::data()), sin el salto. Un recurso que necesita un texto y no lo
     * tiene pinta $initial, nunca $empty: nadie ha buscado todavía. Lo que deja en listState() lo pinta el compilador en la
     * <template> para que el JavaScript de las listas siga desde ahí.
     *
     * @param string $resource
     * @param array<string,string> $attributes Los del contenedor
     * @param string $template El molde, ya compilado ({{campo}} y {{@campo}})
     * @param string $empty Lo que se pinta sin filas
     * @param string $initial Lo que se pinta antes de buscar (<template data-pcs-initial>); vacío si no lo hay
     * @param string $key El de la lista en esta vista
     * @param MarkContext $context
     * @return string
     */
    public static function renderAttributeList(string $resource, array $attributes, string $template, string $empty, string $initial, string $key, MarkContext $context): string
    {
        self::$listStates[$key] = ['next' => 0, 'final' => true];
        $contract = ResourceRegistry::get($resource);
        if ($contract === null) {
            self::report($context, 'la lista data-pcs-list="' . self::reportedName($resource) . "\" pide un recurso que no está registrado");
            return $empty;
        }
        $settings = MarkRules::listSettings($attributes);
        $query = $settings['fromURL'] ? array_intersect_key($context->urlParameters(), array_flip(SiteLists::addressParameters($resource))) : [];
        $criteria = $query !== [] ? SiteLists::criteria($contract, $query) : ['text' => '', 'filters' => []];
        if ($contract->requiresText() && $criteria !== null && mb_trim($criteria['text']) === '') {
            return $initial;
        }
        if ($criteria !== ['text' => '', 'filters' => []]) {
            $page = SiteLists::data($resource, ['offset' => 0, 'limit' => $settings['count'], 'exclude' => $settings['excludeCurrent'] ? $context->currentPath() : ''] + $query, $context)['body'];
            self::$listStates[$key] = ['next' => $page['next'] ?? 0, 'final' => $page['isFinal']];
            return $page['items'] === [] ? $empty : implode('', array_map(fn (array $row): string => self::fillRow($template, $row, $contract), $page['items']));
        }
        $wanted = $settings['skip'] + $settings['count'];
        //Una fila de más, que no se pinta, para saber si hay siguiente (H771); y otra por la ficha excluida.
        $asked = $wanted + 1 + ($settings['excludeCurrent'] ? 1 : 0);
        $rows = $contract->rows($asked, $context);
        $here = $settings['excludeCurrent'] ? $context->currentPath() : '';
        $kept = [];
        $consumed = 0;
        foreach ($rows as $row) {
            if (count($kept) >= $wanted) {
                break;
            }
            $consumed++;
            if ($here !== '' && MarkContext::pathOf($row['url'] ?? '') === $here) {
                continue;
            }
            $kept[] = $row;
        }
        $shown = array_slice($kept, $settings['skip']);
        //La fila de más cuenta después de excluir: si lo que sobra es solo la ficha actual, no hay siguiente.
        $pending = array_filter(array_slice($rows, $consumed), fn (array $row): bool => $here === '' || MarkContext::pathOf($row['url'] ?? '') !== $here);
        self::$listStates[$key] = ['next' => $consumed, 'final' => count($rows) < $asked && $pending === []];
        if ($shown === []) {
            return $empty;
        }
        $html = '';
        foreach ($shown as $row) {
            $html .= self::fillRow($template, $row, $contract);
        }
        return $html;
    }

    /**
     * Las <option> de un <select data-pcs-options>: las del filtro del recurso para quien pide, escapadas.
     *
     * @param string $resource
     * @param string $filter
     * @param MarkContext $context
     * @param string[]|null $written En una lista con data-pcs-url, los valores que ya escribió el diseñador: si la dirección pide
     *                               otro, su opción sale elegida. null, ninguna
     * @return string
     */
    public static function renderFilterOptions(string $resource, string $filter, MarkContext $context, ?array $written = null): string
    {
        $chosen = $written !== null ? SiteLists::addressValue($resource, $filter, $context) : '';
        $chosen = !in_array($chosen, $written ?? [], true) ? $chosen : '';
        $html = '';
        foreach (ResourceRegistry::get($resource)?->filterOptions($filter, $context) ?? [] as $value => $label) {
            $html .= '<option value="' . escape_html((string) $value) . '"' . ($chosen !== '' && (string) $value === $chosen ? ' selected="" ' . self::DEFAULT_ATTRIBUTE . '="0"' : '') . '>' . escape_html($label) . '</option>';
        }
        return $html;
    }

    /**
     * El atributo value de un campo de una lista con data-pcs-url: lo que pide la dirección o, sin nada, lo escrito. El del
     * diseño se guarda en DEFAULT_ATTRIBUTE, para que el JavaScript de las listas lo reponga como valor de fábrica.
     *
     * @param string $resource
     * @param string $name El parámetro: q o un filtro
     * @param string $written « value="…"» ya escapado, o vacío
     * @param MarkContext $context
     * @return string
     */
    public static function renderAddressValue(string $resource, string $name, string $written, MarkContext $context): string
    {
        $value = SiteLists::addressValue($resource, $name, $context);
        if ($value === '') {
            return $written;
        }
        //La llave, también: una marca del proyecto que rellene los {{campos}} de su contenido rellenaría los del visitante.
        return ' value="' . str_replace('{', '&#123;', escape_html($value)) . '" ' . self::DEFAULT_ATTRIBUTE . '="' . (explode('"', $written)[1] ?? '') . '"';
    }

    /**
     * El atributo con el que un control de un filtro (una opción, una casilla, un botón) dice que está elegido, según la
     * dirección. Si lo que pide no lo tiene ninguno de su grupo, lo escrito.
     *
     * @param string $resource
     * @param string $filter
     * @param string $attribute Uno de CompiledView::CHOICE_ATTRIBUTES
     * @param string $value El suyo; vacío si no lo puede elegir la dirección
     * @param string $written El atributo entero como lo escribió el diseñador, o vacío
     * @param string[] $others Los valores de los demás de su grupo; solo en el que viene elegido
     * @param bool $hasOptions Si a su <select> se le añaden las opciones del recurso
     * @param MarkContext $context
     * @return string
     */
    public static function renderAddressChoice(string $resource, string $filter, string $attribute, string $value, string $written, array $others, bool $hasOptions, MarkContext $context): string
    {
        $wanted = SiteLists::addressValue($resource, $filter, $context);
        $isButton = $attribute === 'aria-pressed';
        $wasOn = $isButton ? $written === ' aria-pressed="true"' : $written !== '';
        $isOn = $wanted !== '' && $wanted === $value;
        if ($wanted === '' || $isOn === $wasOn) {
            return $written;
        }
        if (!$isOn && !in_array($wanted, $others, true) && !($hasOptions && array_key_exists($wanted, ResourceRegistry::get($resource)?->filterOptions($filter, $context) ?? []))) {
            return $written;
        }
        $html = $isButton ? ' aria-pressed="' . ($isOn ? 'true' : 'false') . '"' : ($isOn ? " {$attribute}=\"\"" : '');
        return $html . ' ' . self::DEFAULT_ATTRIBUTE . '="' . ($wasOn ? '1' : '0') . '"';
    }

    /**
     * Dónde sigue una lista ya pintada en esta petición: la fila siguiente del recurso y si no hay más.
     *
     * @param string $key
     * @return array{next:int,final:bool}
     */
    public static function listState(string $key): array
    {
        return self::$listStates[$key] ?? ['next' => 0, 'final' => true];
    }

    /**
     * Un molde con los datos de una fila: cada {{campo}} escapado y, si es URL o imagen o va en un atributo de URL
     * ({{@campo}}), pasado antes por safeUrl(). El mismo relleno que pcs-list. Un {{!campo}} también sale escapado: en
     * una lista nunca sale HTML sin escapar.
     *
     * @param string $template
     * @param array<string,string> $row
     * @param ResourceContract $contract
     * @return string
     */
    public static function fillRow(string $template, array $row, ResourceContract $contract): string
    {
        return self::fill($template, $row, $contract, false);
    }

    /**
     * La ficha de un registro (data-pcs-record): el molde con la fila que el módulo dejó en el contexto, rellena como
     * fillRow() salvo {{!campo}}, que sale sin escapar si el campo es de tipo html. Sin registro, con el de otro recurso o
     * con un recurso que no está registrado, vacía y una entrada en el registro de errores.
     *
     * @param string $resource
     * @param string $template El molde, ya compilado ({{campo}}, {{@campo}} y {{!campo}})
     * @param MarkContext $context
     * @return string
     */
    public static function renderRecord(string $resource, string $template, MarkContext $context): string
    {
        $record = $context->record;
        if ($record === null) {
            self::report($context, 'la ficha data-pcs-record="' . self::reportedName($resource) . "\" se pinta sin registro: se queda vacía");
            return '';
        }
        if ($record['resource'] !== $resource) {
            self::report($context, 'la ficha data-pcs-record="' . self::reportedName($resource) . "\" recibe un registro de «{$record['resource']}»: se queda vacía");
            return '';
        }
        $contract = ResourceRegistry::get($resource);
        if ($contract === null) {
            self::report($context, 'la ficha data-pcs-record="' . self::reportedName($resource) . "\" pide un recurso que no está registrado");
            return '';
        }
        return self::fill($template, $record['row'], $contract, true);
    }

    /**
     * @param string $template
     * @param array<string,string> $row
     * @param ResourceContract $contract
     * @param bool $allowHtml Si {{!campo}} de tipo html sale sin escapar (solo la ficha)
     * @return string
     */
    private static function fill(string $template, array $row, ResourceContract $contract, bool $allowHtml): string
    {
        return (string) preg_replace_callback('/\{\{\s*+([@!]?)(' . trim(MarkRules::fieldPattern(), '^$') . ')\s*+\}\}/', function (array $match) use ($row, $contract, $allowHtml): string {
            $type = $contract->fields[$match[2]]['type'] ?? null;
            if ($type === null) {
                return '';
            }
            $value = (string) ($row[$match[2]] ?? '');
            if ($allowHtml && $match[1] === '!' && $type === ResourceContract::TYPE_HTML) {
                return $value;
            }
            return self::fieldValue($value, $type, $match[1] === '@');
        }, $template);
    }

    /**
     * Pinta una marca. Si no existe o su pintor lanza, vacía y una entrada en el registro de errores: nunca tumba la página.
     *
     * @param string $name
     * @param array<string,string> $attributes
     * @param string $content
     * @param MarkContext $context
     * @return string
     */
    public static function render(string $name, array $attributes, string $content, MarkContext $context): string
    {
        self::loadDefaults();
        if (!array_key_exists($name, self::$marks)) {
            self::report($context, 'la marca <' . self::reportedName($name) . '> no está registrada: se pinta vacía');
            return '';
        }
        $level = ob_get_level();
        //Uno propio: si el pintor cierra uno de más, cierra este y no el de la página.
        ob_start();
        $html = '';
        try {
            $result = (self::$marks[$name])($attributes, $content, $context);
            $html = is_string($result) ? $result : '';
        } catch (\Throwable $e) {
            if (ob_get_level() < $level) {
                throw $e;
            }
            self::log($context, $e);
        }
        if (ob_get_level() < $level) {
            throw new \UnexpectedValueException(MarkRules::printable("Sitio público «{$context->site}», página «{$context->page}»: la marca <{$name}> cierra búferes de salida que no son suyos: no se pinta."));
        }
        if (ob_get_level() === $level) {
            self::report($context, "la marca <{$name}> cierra un búfer de salida que no abrió");
            return $html;
        }
        if (ob_get_level() > $level + 1) {
            self::report($context, "la marca <{$name}> deja abierto un búfer de salida: lo que tenía se pierde");
            while (ob_get_level() > $level + 1) {
                ob_end_clean();
            }
        }
        //Lo que el pintor imprime en vez de devolver va delante, como siempre.
        return ob_get_clean() . $html;
    }

    /**
     * Anota en el registro de errores un problema de una marca del sitio.
     *
     * @param MarkContext $context
     * @param string $problem
     * @param bool $isCounted Si cuenta para MAX_REPORTS. Lo que solo se dice una vez, no: el tope se lo tragaría para siempre
     * @return void
     */
    public static function report(MarkContext $context, string $problem, bool $isCounted = true): void
    {
        $e = new \RuntimeException(MarkRules::printable("Sitio público «{$context->site}», página «{$context->page}»: {$problem}."));
        if ($isCounted) {
            self::log($context, $e);
        } else {
            log_exception($e);
        }
    }

    /**
     * El tope de MAX_REPORTS vuelve a empezar: lo pide cada SiteRenderer, uno por petición.
     *
     * @return void
     */
    public static function resetReports(): void
    {
        self::$reports = 0;
    }

    /**
     * Un nombre de una vista, recortado para el registro.
     *
     * @param string $name
     * @return string
     */
    public static function reportedName(string $name): string
    {
        return mb_strlen($name) > self::REPORTED_NAME_LENGTH ? mb_substr($name, 0, self::REPORTED_NAME_LENGTH) . '…' : $name;
    }

    /**
     * Anota en el registro de errores, hasta MAX_REPORTS por petición.
     *
     * @param MarkContext $context
     * @param \Throwable $e
     * @return void
     */
    public static function log(MarkContext $context, \Throwable $e): void
    {
        self::$reports++;
        if (self::$reports <= self::MAX_REPORTS) {
            log_exception($e);
        } elseif (self::$reports === self::MAX_REPORTS + 1) {
            log_exception(new \RuntimeException(MarkRules::printable("Sitio público «{$context->site}», página «{$context->page}»: hay más de " . self::MAX_REPORTS . ' avisos en esta petición: los demás no se anotan.')));
        }
    }

    /**
     * Para las pruebas: cambia el registro entero y devuelve el anterior. Con null, vuelve a los de fábrica.
     *
     * @param array<string,callable(array<string,string>,string,MarkContext):string>|null $restore
     * @return array<string,callable(array<string,string>,string,MarkContext):string>
     */
    public static function swapForTesting(?array $restore = null): array
    {
        self::loadDefaults();
        $previous = self::$marks;
        if ($restore === null) {
            self::$marks = [];
            self::$defaultsLoaded = false;
            self::loadDefaults();
        } else {
            self::$marks = $restore;
        }
        return $previous;
    }

    /**
     * Los atributos de la marca que pasan tal cual al elemento que pinta, escapados; sin los que la marca consume.
     *
     * @param array<string,string> $attributes
     * @param string[] $consumed
     * @return string Con espacio inicial si hay alguno
     */
    public static function passThroughAttributes(array $attributes, array $consumed): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            if (in_array($name, $consumed, true) || !self::isSafeAttributeName((string) $name)) {
                continue;
            }
            $html .= ' ' . $name . '="' . escape_html($value) . '"';
        }
        return $html;
    }

    /**
     * Si un nombre de atributo se puede pintar: con forma de nombre y nunca un manejador de eventos (on*).
     *
     * @param string $name
     * @return bool
     */
    public static function isSafeAttributeName(string $name): bool
    {
        return preg_match(self::ATTRIBUTE_NAME_PATTERN, $name) === 1 && stripos($name, 'on') !== 0;
    }

    /**
     * Una URL que se puede pintar, por lista blanca: http(s)://, mailto:, tel:, /, ./, ../, #, ? o sin «:» antes de «/»;
     * si no, vacía. Antes, lo que el navegador quita: los C0 y espacios del principio, y tabuladores y saltos de todo.
     *
     * @param string $value
     * @return string Sin escapar
     */
    public static function safeUrl(string $value): string
    {
        $clean = (string) preg_replace('/[\t\r\n]/', '', ltrim($value, "\x00..\x20"));
        if (preg_match('#^(https?://|mailto:|tel:|/|\./|\.\./|\#|\?)#i', $clean) === 1) {
            return $clean;
        }
        $colon = strpos($clean, ':');
        $slash = strpos($clean, '/');
        return $colon === false || ($slash !== false && $slash < $colon) ? $clean : '';
    }

    /**
     * Un valor de un campo de recurso listo para el HTML: escapado y, si es url o image o va en un atributo de URL
     * ($asUrl), pasado antes por safeUrl().
     *
     * @param string $value
     * @param string $type
     * @param bool $asUrl
     * @return string
     */
    public static function fieldValue(string $value, string $type, bool $asUrl = false): string
    {
        if ($asUrl || in_array($type, [ResourceContract::TYPE_URL, ResourceContract::TYPE_IMAGE], true)) {
            $value = self::safeUrl($value);
        }
        return escape_html($value);
    }

    /**
     * @param string $name
     * @param array<string,mixed>|null $rule
     * @param string|null $previewScript
     * @return void
     * @throws \InvalidArgumentException
     */
    private static function validateExtras(string $name, ?array $rule, ?string $previewScript): void
    {
        if ($rule !== null) {
            if (array_key_exists($name, MarkRules::kitRules()['marks'])) {
                throw new \InvalidArgumentException("La marca «{$name}» es del kit: su regla está en rules.json y no se cambia desde el proyecto.");
            }
            $attributes = $rule['attributes'] ?? [];
            $content = $rule['content'] ?? MarkRules::CONTENT_ANY;
            $contents = [MarkRules::CONTENT_EMPTY, MarkRules::CONTENT_TEXT, MarkRules::CONTENT_INLINE, MarkRules::CONTENT_TEMPLATE, MarkRules::CONTENT_ANY];
            if (!is_array($attributes) || !in_array($content, $contents, true) || array_diff(array_keys($rule), ['attributes', 'content', 'passesGlobalAttributes', 'attribute']) !== []) {
                throw new \InvalidArgumentException("La regla de «{$name}» no tiene la forma de rules.json: attributes (objeto) y content (" . implode(', ', $contents) . ').');
            }
            foreach ($attributes as $attribute => $spec) {
                if (!is_string($attribute) || !self::isSafeAttributeName($attribute) || !is_array($spec)) {
                    throw new \InvalidArgumentException("La regla de «{$name}» declara mal el atributo «{$attribute}».");
                }
            }
            if (array_key_exists('attribute', $rule)) {
                self::validateAttributeForm($name, $attributes, $rule['attribute']);
            }
        }
        if ($previewScript !== null && (!str_starts_with($previewScript, '/') || !str_ends_with($previewScript, '.js') || !is_file($previewScript))) {
            throw new \InvalidArgumentException("El script de vista previa de «{$name}» tiene que ser la ruta absoluta de un .js que exista: {$previewScript}");
        }
    }

    /**
     * La forma por atributo de una marca del proyecto. Ninguno de sus data-pcs-* puede ser de otra marca, de las listas, de
     * la ficha o del motor: el mismo atributo diría dos cosas.
     *
     * @param string $name
     * @param array<string,mixed> $attributes Los de su regla
     * @param mixed $form on, value y keep
     * @return void
     * @throws \InvalidArgumentException
     */
    private static function validateAttributeForm(string $name, array $attributes, mixed $form): void
    {
        $on = is_array($form) ? ($form['on'] ?? null) : null;
        $value = is_array($form) ? ($form['value'] ?? null) : null;
        $keep = is_array($form) ? ($form['keep'] ?? false) : null;
        $tags = is_array($on) && array_is_list($on) ? $on : [];
        //El HTML pasa los nombres de atributo a minúsculas: con una mayúscula, ninguno casaría.
        $areLowercase = array_filter(array_keys($attributes), fn (string $attribute): bool => $attribute !== mb_strtolower($attribute)) === [];
        $areTags = $tags !== [] && array_filter($tags, fn (mixed $tag): bool => !is_string($tag) || preg_match('/^(?!pcs-)[a-z][a-z0-9-]*$/D', $tag) !== 1) === [];
        if (!is_array($form) || array_diff(array_keys($form), ['on', 'value', 'keep']) !== [] || ($on !== '*' && !$areTags) || !is_string($value) || !array_key_exists($value, $attributes) || !$areLowercase || !is_bool($keep)) {
            throw new \InvalidArgumentException("La forma por atributo de «{$name}» no vale: on («*» o una lista de etiquetas en minúsculas), value (uno de sus atributos, todos en minúsculas) y keep (true o false).");
        }
        $forbidden = array_diff(MarkRules::attributeMarkRules()['notOn'], $keep ? [] : SiteLint::VOID);
        if (array_intersect($tags, $forbidden) !== []) {
            throw new \InvalidArgumentException("La forma por atributo de «{$name}» no puede ir en " . implode(', ', array_intersect($tags, $forbidden)) . '.');
        }
        $main = "data-{$name}";
        $others = array_map(fn (string $attribute): string => "data-pcs-{$attribute}", array_diff(array_keys($attributes), [$value]));
        //Dos marcas sí pueden tener un atributo que se llame igual («anchor»): cada una lee el suyo junto al que la pone.
        $reserved = MarkRules::reservedAttributes();
        $taken = array_intersect(array_merge([$main], $others), $reserved);
        $taken = array_merge($taken, array_intersect($others, [$main]));
        foreach (MarkRules::attributeMarks() as $attribute => $mark) {
            if ($mark['mark'] !== $name) {
                $taken = array_merge($taken, array_intersect($others, [$attribute]), array_intersect([$main], array_keys($mark['others'])));
            }
        }
        if ($taken !== []) {
            throw new \InvalidArgumentException("La forma por atributo de «{$name}» usaría un atributo que ya existe: " . implode(', ', $taken) . '.');
        }
    }

    /**
     * @param string $name
     * @param array<string,mixed>|null $rule
     * @param string|null $previewScript
     * @return void
     */
    private static function storeExtras(string $name, ?array $rule, ?string $previewScript): void
    {
        unset(self::$rules[$name], self::$previewScripts[$name]);
        if ($rule !== null) {
            self::$rules[$name] = ['attributes' => $rule['attributes'] ?? [], 'content' => $rule['content'] ?? MarkRules::CONTENT_ANY] + array_intersect_key($rule, ['passesGlobalAttributes' => true, 'attribute' => true]);
        }
        if ($previewScript !== null) {
            self::$previewScripts[$name] = $previewScript;
        }
    }

    /**
     * @return void
     */
    private static function loadDefaults(): void
    {
        if (self::$defaultsLoaded) {
            return;
        }
        self::$defaultsLoaded = true;
        if (self::$factory !== []) {
            self::$marks = self::$factory;
            return;
        }

        self::$marks['pcs-part'] = fn (array $attributes, string $content, MarkContext $context): string => $context->part($attributes['name'] ?? '');

        self::$marks['pcs-link'] = function (array $attributes, string $content, MarkContext $context): string {
            $page = $attributes['page'] ?? '';
            $url = PublicSite::pageURL($page);
            if ($url === '') {
                self::report($context, '<pcs-link page="' . self::reportedName($page) . '"> apunta a una página que no existe');
            }
            $anchor = $attributes['anchor'] ?? null;
            if ($url !== '' && MarkRules::acceptsValue('pcs-link', 'anchor', $anchor)) {
                $url .= '#' . $anchor;
            }
            $consumed = ['page', 'href', 'anchor', 'current-class'];
            $current = '';
            $currentClass = $attributes['current-class'] ?? null;
            $currentClass = MarkRules::acceptsValue('pcs-link', 'current-class', $currentClass) ? (string) $currentClass : '';
            //También desde una parte: el contexto es el de la página que la pide. La sección, solo en los enlaces que se marcan (con
            //current-class): el «Volver a las noticias» de una ficha no es el menú.
            $isPage = $page === $context->page;
            if ($isPage || ($currentClass !== '' && $page !== '' && $page === $context->parent)) {
                $classes = (string) ($attributes['class'] ?? '') . ' ' . $currentClass;
                $classes = array_values(array_unique(preg_split('/\s+/', trim($classes), -1, \PREG_SPLIT_NO_EMPTY) ?: []));
                $current = ($classes !== [] ? ' class="' . escape_html(implode(' ', $classes)) . '"' : '') . ' aria-current="' . ($isPage ? 'page' : 'true') . '"';
                $consumed = array_merge($consumed, ['class', 'aria-current']);
            }
            return '<a href="' . escape_html($url) . '"' . $current . self::passThroughAttributes($attributes, $consumed) . '>' . $content . '</a>';
        };

        self::$marks['pcs-meta'] = fn (array $attributes, string $content, MarkContext $context): string => MetaTags::getMetaTagsGeneric() . MetaTags::getMetaTagsOpenGraph()
            . (($attributes['structured-data'] ?? '') === 'off' ? '' : StructuredData::get());

        self::$marks['pcs-image'] = function (array $attributes, string $content, MarkContext $context): string {
            $brand = $attributes['brand'] ?? '';
            $configName = lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $brand))));
            if (!array_key_exists($configName, SettingsController::BRAND_IMAGES_DARK_MODE)) {
                self::report($context, '<pcs-image brand="' . self::reportedName($brand) . '"> no es una imagen de marca (' . implode(', ', self::brandNames()) . ')');
                return '';
            }
            $extra = '';
            foreach (self::imageAttributes() as $name) {
                if (MarkRules::acceptsValue('pcs-image', $name, $attributes[$name] ?? null)) {
                    $extra .= ' ' . $name . '="' . escape_html((string) $attributes[$name]) . '"';
                }
            }
            //brandImageTag() pinta una o dos <img> (la clara y la oscura): las dos llevan los mismos atributos.
            return str_replace('<img ', '<img' . $extra . ' ', SettingsController::brandImageTag($configName, $attributes['class'] ?? '', $attributes['alt'] ?? ''));
        };

        self::$marks['pcs-text'] = function (array $attributes, string $content, MarkContext $context): string {
            $key = $attributes['key'] ?? '';
            $translated = __($context->langGroup(), $key);
            return escape_html($translated !== $key ? $translated : $content);
        };

        self::$marks['pcs-list'] = function (array $attributes, string $content, MarkContext $context): string {
            $contract = ResourceRegistry::get($attributes['resource'] ?? '');
            if ($contract === null) {
                self::report($context, '<pcs-list resource="' . self::reportedName($attributes['resource'] ?? '') . '"> pide un recurso que no está registrado');
                return '';
            }
            $count = isset($attributes['count']) && ctype_digit($attributes['count']) ? max(1, min(100, (int) $attributes['count'])) : MarkRules::defaultListCount();
            $html = '';
            foreach ($contract->rows($count, $context) as $row) {
                //«{{@campo}}» lo escribe el compilador en los atributos de URL: va por safeUrl() sea cual sea el tipo.
                $html .= (string) preg_replace_callback('/\{\{\s*+(@?)(' . trim(MarkRules::fieldPattern(), '^$') . ')\s*+\}\}/', function (array $match) use ($row, $contract): string {
                    $type = $contract->fields[$match[2]]['type'] ?? null;
                    return $type !== null ? self::fieldValue($row[$match[2]] ?? '', $type, $match[1] === '@') : '';
                }, $content);
            }
            return $html;
        };

        self::$marks['pcs-form'] = function (array $attributes, string $content, MarkContext $context): string {
            $action = FormActionRegistry::resolve($attributes['action'] ?? '');
            if ($action === null) {
                self::report($context, '<pcs-form action="' . self::reportedName($attributes['action'] ?? '') . '"> pide una acción que no está registrada');
                return '';
            }
            $extra = '';
            foreach ($action['attributes'] as $name => $value) {
                $extra .= ' ' . escape_html($name) . ($value !== '' ? '="' . escape_html($value) . '"' : '');
            }
            return '<form method="POST" action="' . escape_html($action['url']) . '"' . $extra . self::passThroughAttributes($attributes, array_merge(['action', 'method'], array_keys($action['attributes'])))
                . '><input type="hidden" name="from" value="' . escape_html(get_current_url()) . '">' . $content . '</form>';
        };
        self::$factory = self::$marks;
    }

    /**
     * Los atributos de <pcs-image> que pasan a la <img> además de class y alt (que pinta brandImageTag()): los que declara
     * rules.json, sin brand. Los mismos que copia la vista previa; los comunes (id, style, data-*…) no llegan.
     *
     * @return string[]
     */
    public static function imageAttributes(): array
    {
        $declared = MarkRules::rules()['marks']['pcs-image']['attributes'] ?? [];
        return array_values(array_diff(array_keys(is_array($declared) ? $declared : []), ['brand', 'class', 'alt']));
    }

    /**
     * Los valores de brand de <pcs-image>: las imágenes de marca, en minúsculas con guiones.
     *
     * @return string[]
     */
    public static function brandNames(): array
    {
        return array_map(fn (string $key): string => mb_strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1-$2', $key)), array_keys(SettingsController::BRAND_IMAGES_DARK_MODE));
    }
}
