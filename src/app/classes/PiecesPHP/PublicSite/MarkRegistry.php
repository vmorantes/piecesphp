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
 * suya, o sustituye o quita una, desde el routes() de su módulo. La vista compilada solo llama a render().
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

    /**
     * @var array<string,callable(array<string,string>,string,MarkContext):string>
     */
    private static $marks = [];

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
     * @param string $name El nombre del elemento, con el prefijo «pcs-»
     * @param callable(array<string,string>,string,MarkContext):string $renderer
     * @param array<string,mixed>|null $rule La regla de la marca, con la forma de una entrada de «marks» en rules.json
     *                                       (attributes y content). Con null, como antes: contenido any, cualquier
     *                                       atributo, y el comprobador del diseñador no la conoce.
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
     * La primera página de una lista por atributo (data-pcs-list): las filas reales con su molde (el compilador ya puso
     * data-pcs-item en sus elementos de primer nivel); sin filas, el contenido de su <template data-pcs-empty>. Los datos
     * solo se escapan y se pegan: nada vuelve a leer ni a serializar el HTML ya relleno. Salta data-pcs-skip filas y, con
     * data-pcs-exclude-current, la de la página que se sirve. Lo que deja en listState() lo pinta el compilador en la
     * <template> para que el JavaScript de las listas siga desde ahí.
     *
     * @param string $resource
     * @param array<string,string> $attributes Los del contenedor
     * @param string $template El molde, ya compilado ({{campo}} y {{@campo}})
     * @param string $empty Lo que se pinta sin filas
     * @param string $key El de la lista en esta vista
     * @param MarkContext $context
     * @return string
     */
    public static function renderAttributeList(string $resource, array $attributes, string $template, string $empty, string $key, MarkContext $context): string
    {
        self::$listStates[$key] = ['next' => 0, 'final' => true];
        $contract = ResourceRegistry::get($resource);
        if ($contract === null) {
            self::report($context, "la lista data-pcs-list=\"{$resource}\" pide un recurso que no está registrado");
            return $empty;
        }
        $settings = MarkRules::listSettings($attributes);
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
            self::report($context, "la ficha data-pcs-record=\"{$resource}\" se pinta sin registro: se queda vacía");
            return '';
        }
        if ($record['resource'] !== $resource) {
            self::report($context, "la ficha data-pcs-record=\"{$resource}\" recibe un registro de «{$record['resource']}»: se queda vacía");
            return '';
        }
        $contract = ResourceRegistry::get($resource);
        if ($contract === null) {
            self::report($context, "la ficha data-pcs-record=\"{$resource}\" pide un recurso que no está registrado");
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
            self::report($context, "la marca <{$name}> no está registrada: se pinta vacía");
            return '';
        }
        try {
            $html = (self::$marks[$name])($attributes, $content, $context);
            return is_string($html) ? $html : '';
        } catch (\Throwable $e) {
            log_exception($e);
            return '';
        }
    }

    /**
     * Anota en el registro de errores un problema de una marca del sitio.
     *
     * @param MarkContext $context
     * @param string $problem
     * @return void
     */
    public static function report(MarkContext $context, string $problem): void
    {
        log_exception(new \RuntimeException(MarkRules::printable("Sitio público «{$context->site}», página «{$context->page}»: {$problem}.")));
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
            if (!is_array($attributes) || !in_array($content, $contents, true) || array_diff(array_keys($rule), ['attributes', 'content', 'passesGlobalAttributes']) !== []) {
                throw new \InvalidArgumentException("La regla de «{$name}» no tiene la forma de rules.json: attributes (objeto) y content (" . implode(', ', $contents) . ').');
            }
            foreach ($attributes as $attribute => $spec) {
                if (!is_string($attribute) || !self::isSafeAttributeName($attribute) || !is_array($spec)) {
                    throw new \InvalidArgumentException("La regla de «{$name}» declara mal el atributo «{$attribute}».");
                }
            }
        }
        if ($previewScript !== null && (!str_starts_with($previewScript, '/') || !str_ends_with($previewScript, '.js') || !is_file($previewScript))) {
            throw new \InvalidArgumentException("El script de vista previa de «{$name}» tiene que ser la ruta absoluta de un .js que exista: {$previewScript}");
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
            self::$rules[$name] = ['attributes' => $rule['attributes'] ?? [], 'content' => $rule['content'] ?? MarkRules::CONTENT_ANY] + (array_key_exists('passesGlobalAttributes', $rule) ? ['passesGlobalAttributes' => $rule['passesGlobalAttributes']] : []);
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

        self::$marks['pcs-part'] = fn (array $attributes, string $content, MarkContext $context): string => $context->part($attributes['name'] ?? '');

        self::$marks['pcs-link'] = function (array $attributes, string $content, MarkContext $context): string {
            $page = $attributes['page'] ?? '';
            $url = PublicSite::pageURL($page);
            if ($url === '') {
                self::report($context, "<pcs-link page=\"{$page}\"> apunta a una página que no existe");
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
                self::report($context, "<pcs-image brand=\"{$brand}\"> no es una imagen de marca (" . implode(', ', self::brandNames()) . ')');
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
                self::report($context, '<pcs-list resource="' . ($attributes['resource'] ?? '') . '"> pide un recurso que no está registrado');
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
                self::report($context, '<pcs-form action="' . ($attributes['action'] ?? '') . '"> pide una acción que no está registrada');
                return '';
            }
            $extra = '';
            foreach ($action['attributes'] as $name => $value) {
                $extra .= ' ' . escape_html($name) . ($value !== '' ? '="' . escape_html($value) . '"' : '');
            }
            return '<form method="POST" action="' . escape_html($action['url']) . '"' . $extra . self::passThroughAttributes($attributes, array_merge(['action', 'method'], array_keys($action['attributes'])))
                . '><input type="hidden" name="from" value="' . escape_html(get_current_url()) . '">' . $content . '</form>';
        };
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
