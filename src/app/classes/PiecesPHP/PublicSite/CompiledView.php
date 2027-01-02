<?php

/**
 * CompiledView.php
 */

namespace PiecesPHP\PublicSite;

/**
 * CompiledView - Una vista compilada del sitio público (ADR 0108): una lista de piezas, y el único sitio que las pinta. Una
 * pieza es un texto, que sale tal cual, o [operación, …argumentos]; un argumento con texto y operaciones es otra lista de piezas.
 *
 * SEGURIDAD: viene de un archivo que escribe la web. De lo que trae, nada se usa como nombre de función, clase, método,
 * constante ni archivo: una operación que no está en OPERATIONS, o con argumentos que no son los suyos, no pinta la vista.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class CompiledView
{

    /** Las que dan un valor sin escapar: se escapa al imprimirlo. */
    const LANG = 'lang';
    const DEFAULT_LANG = 'default-lang';
    const BASE = 'base';
    const URL = 'url';
    const PAGE = 'page';
    const HERE = 'here';
    const LIST_NEXT = 'list-next';
    const LIST_FINAL = 'list-final';
    const LIST_SOURCE = 'list-source';
    const LIST_PARAMS = 'list-params';
    const LIST_TEXTS = 'list-texts';

    /** Las que dan HTML ya hecho. */
    const HTML_ATTRIBUTES = 'html-attributes';
    const DESIGNER_HEAD = 'designer-head';
    const HEAD = 'head';
    const BODY_START = 'body-start';
    const BODY_END = 'body-end';
    const CSS = 'css';
    const JS = 'js';
    const MARK = 'mark';
    const LISTING = 'list';
    const RECORD = 'record';
    const FILTER_OPTIONS = 'filter-options';
    const FILTER_OPTIONS_CHOSEN = 'filter-options-chosen';

    /** Las que dan un atributo entero, con su espacio delante, o nada: lo que la dirección de la página pide a una lista. */
    const LIST_VALUE = 'list-value';
    const LIST_CHOICE = 'list-choice';

    /** Un texto del diseñador que no es UTF-8 (una página en Latin-1), en base64: un JSON no lo puede llevar. */
    const BYTES = 'bytes';

    /** El contenido de una marca va entre las dos: lo que se imprime desde OPEN es el contenido que recibe CLOSE. */
    const OPEN = 'open';
    const CLOSE = 'close';

    /** El conjunto cerrado: operación => cuántos argumentos lleva. */
    const OPERATIONS = [
        self::LANG => 0,
        self::DEFAULT_LANG => 0,
        self::BASE => 0,
        self::URL => 1,
        self::PAGE => 2,
        self::HERE => 1,
        self::LIST_NEXT => 1,
        self::LIST_FINAL => 1,
        self::LIST_SOURCE => 1,
        self::LIST_PARAMS => 1,
        self::LIST_TEXTS => 1,
        self::HTML_ATTRIBUTES => 1,
        self::DESIGNER_HEAD => 3,
        self::HEAD => 1,
        self::BODY_START => 0,
        self::BODY_END => 0,
        self::CSS => 0,
        self::JS => 0,
        self::MARK => 4,
        self::LISTING => 6,
        self::RECORD => 2,
        self::FILTER_OPTIONS => 2,
        self::FILTER_OPTIONS_CHOSEN => 3,
        self::LIST_VALUE => 3,
        self::LIST_CHOICE => 7,
        self::BYTES => 1,
        self::OPEN => 0,
        self::CLOSE => 3,
    ];

    /** Con qué dice un control que está elegido: el argumento de LIST_CHOICE. */
    const CHOICE_ATTRIBUTES = ['selected', 'checked', 'aria-pressed'];

    /** De dónde salen las demás opciones de un <select>: las escritas por el diseñador, o también las del recurso. */
    const CHOICES_WRITTEN = '';
    const CHOICES_RESOURCE = 'options';

    /** El JSON de una vista no pasa de aquí, ni al guardarlo ni al leerlo: decodificado puede ocupar decenas de veces más, y un
     * archivo hecho a mano agotaría la memoria. */
    const MAX_BYTES = 16777216;
    const MAX_DEPTH = 16;

    /** Marcas abiertas una dentro de otra: cada una gasta unos 16 KB mientras se pinta. */
    const MAX_OPENED = 512;

    /**
     * @param array<mixed> $pieces
     * @param string $parent La página que es la sección de esta; vacía si no la dice
     */
    public function __construct(private readonly array $pieces, private readonly string $parent = '')
    {
    }

    /**
     * Lo guardado en el JSON de una vista, o null si no se puede leer o no trae sus piezas (el de un motor anterior): se recompila.
     *
     * @param string $file
     * @return array{pieces:array<mixed>,parent:string,meta:array<string,mixed>}|null
     */
    public static function read(string $file): ?array
    {
        $size = is_file($file) ? filesize($file) : false;
        $raw = is_int($size) && $size <= self::MAX_BYTES ? file_get_contents($file) : false;
        //Uno más que write(): json_decode() cuenta también los valores del último nivel.
        $data = is_string($raw) ? json_decode($raw, true, self::MAX_DEPTH + 1) : null;
        if (!is_array($data) || !is_array($data['pieces'] ?? null) || !is_string($data['parent'] ?? null)) {
            return null;
        }
        $pieces = $data['pieces'];
        $parent = $data['parent'];
        unset($data['pieces'], $data['parent']);
        return ['pieces' => $pieces, 'parent' => $parent, 'meta' => $data];
    }

    /**
     * El JSON que lee read().
     *
     * @param array<mixed> $pieces
     * @param string $parent
     * @param array<string,mixed> $meta
     * @return string
     * @throws \RuntimeException Si no cabe en MAX_BYTES
     * @throws \JsonException
     */
    public static function write(array $pieces, string $parent, array $meta): string
    {
        $json = json_encode($meta + ['parent' => $parent, 'pieces' => $pieces], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR, self::MAX_DEPTH);
        if (strlen($json) > self::MAX_BYTES) {
            throw new \RuntimeException('La vista compilada pasa de ' . self::MAX_BYTES . ' bytes: esa página o parte del sitio público es demasiado grande.');
        }
        return $json;
    }

    /**
     * Si es la vista de esas piezas y esa sección: compilarla otra vez no la cambiaría.
     *
     * @param array<mixed> $pieces
     * @param string $parent
     * @return bool
     */
    public function isMadeOf(array $pieces, string $parent): bool
    {
        return $this->pieces === $pieces && $this->parent === $parent;
    }

    /**
     * La vista pintada. Si algo lanza, o trae algo que no es una pieza, null y una entrada en el registro de errores.
     *
     * @param MarkContext $context
     * @param bool $isPart Una parte puede fallar muchas veces en una página: sus entradas cuentan para el tope del registro
     * @return string|null
     * @throws \Throwable Una parte que cierra los búferes de la página: lo ya pintado se perdió, y tiene que fallar entera
     */
    public function paint(MarkContext $context, bool $isPart = false): ?string
    {
        $level = ob_get_level();
        ob_start();
        try {
            self::output($this->pieces, $this->parent !== '' ? $context->withParent($this->parent) : $context);
            if (ob_get_level() !== $level + 1) {
                throw self::invalid($context, 'deja búferes de salida abiertos o cierra los que no son suyos');
            }
        } catch (\Throwable $e) {
            if ($isPart && ob_get_level() < $level) {
                throw $e;
            }
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            while (ob_get_level() < $level) {
                ob_start();
            }
            if ($isPart) {
                MarkRegistry::log($context, $e);
            } else {
                log_exception($e);
            }
            return null;
        }
        return (string) ob_get_clean();
    }

    /**
     * Unas piezas en una línea, para leerlas o buscar en ellas: el texto, tal cual; una operación, «url 'statics/x.png'».
     *
     * @param array<mixed> $pieces
     * @return string
     */
    public static function describe(array $pieces): string
    {
        $text = '';
        foreach ($pieces as $piece) {
            $text .= is_array($piece) ? '«' . trim((is_string($piece[0] ?? null) ? $piece[0] : '?') . ' ' . implode(', ', array_map(self::describeArgument(...), array_slice($piece, 1)))) . '»' : (is_string($piece) ? $piece : '?');
        }
        return $text;
    }

    /**
     * @param mixed $argument
     * @return string
     */
    private static function describeArgument(mixed $argument): string
    {
        if (!is_array($argument)) {
            return is_string($argument) ? "'{$argument}'" : '?';
        }
        if (array_is_list($argument)) {
            return '[' . self::describe($argument) . ']';
        }
        $pairs = [];
        foreach ($argument as $name => $value) {
            $pairs[] = "'{$name}' => " . self::describeArgument($value);
        }
        return '{' . implode(', ', $pairs) . '}';
    }

    /**
     * Imprime unas piezas, en orden: una lista tiene que haberse pintado antes de que se lea dónde sigue (LIST_NEXT).
     *
     * @param array<mixed> $pieces
     * @param MarkContext $context
     * @return void
     * @throws \UnexpectedValueException
     */
    private static function output(array $pieces, MarkContext $context): void
    {
        $opened = 0;
        foreach ($pieces as $piece) {
            if (is_string($piece)) {
                echo $piece;
                continue;
            }
            $operation = self::operation($piece, $context);
            /** @var non-empty-list<mixed> $piece */
            if ($operation === self::OPEN) {
                if ($opened >= self::MAX_OPENED) {
                    throw self::invalid($context, 'abre más de ' . self::MAX_OPENED . ' marcas una dentro de otra');
                }
                ob_start();
                $opened++;
                continue;
            }
            if ($operation === self::CLOSE) {
                if ($opened === 0) {
                    throw self::invalid($context, 'cierra una marca que no había abierto');
                }
                $opened--;
                $attributes = self::attributes($piece, 2, 3, $context);
                echo MarkRegistry::render(self::string($piece, 1, $context), $attributes, (string) ob_get_clean(), $context);
                continue;
            }
            $value = self::value($operation, $piece, $context);
            echo $value !== null ? escape_html($value) : self::html($operation, $piece, $context);
        }
        if ($opened !== 0) {
            throw self::invalid($context, 'abre una marca y no la cierra');
        }
    }

    /**
     * El nombre de una operación, comprobado: está en OPERATIONS y lleva cuantos argumentos le tocan.
     *
     * @param mixed $piece
     * @param MarkContext $context
     * @return string
     * @throws \UnexpectedValueException
     */
    private static function operation(mixed $piece, MarkContext $context): string
    {
        $operation = is_array($piece) && array_is_list($piece) ? ($piece[0] ?? null) : null;
        if (!is_array($piece) || !is_string($operation)) {
            throw self::invalid($context, 'trae algo que no es un texto ni una operación');
        }
        if (!array_key_exists($operation, self::OPERATIONS)) {
            throw self::invalid($context, 'pide «' . mb_substr($operation, 0, 40) . '», que no es una operación');
        }
        if (count($piece) !== self::OPERATIONS[$operation] + 1) {
            throw self::invalid($context, "lleva «{$operation}» con otro número de argumentos");
        }
        return $operation;
    }

    /**
     * El valor de una operación, sin escapar; null si es de las que dan HTML.
     *
     * @param string $operation
     * @param non-empty-list<mixed> $piece
     * @param MarkContext $context
     * @return string|null
     */
    private static function value(string $operation, array $piece, MarkContext $context): ?string
    {
        return match ($operation) {
            self::LANG => (string) get_config('app_lang'),
            self::DEFAULT_LANG => (string) get_config('default_lang'),
            self::BASE => baseurl(),
            self::URL => baseurl(self::string($piece, 1, $context)),
            self::PAGE => PublicSite::pageURL(self::page($piece, 1, $context)) . self::string($piece, 2, $context),
            self::HERE => $context->pageURL() . self::string($piece, 1, $context),
            self::LIST_NEXT => (string) MarkRegistry::listState(self::string($piece, 1, $context))['next'],
            self::LIST_FINAL => MarkRegistry::listState(self::string($piece, 1, $context))['final'] ? '1' : '0',
            self::LIST_SOURCE => PublicSite::listDataURL(self::string($piece, 1, $context)),
            self::LIST_PARAMS => implode(' ', SiteLists::addressParameters(self::string($piece, 1, $context))),
            self::LIST_TEXTS => SiteLists::announcements(self::string($piece, 1, $context)),
            default => null,
        };
    }

    /**
     * El HTML de una operación; CSS y JS lo imprimen ellas mismas.
     *
     * @param string $operation
     * @param non-empty-list<mixed> $piece
     * @param MarkContext $context
     * @return string
     */
    private static function html(string $operation, array $piece, MarkContext $context): string
    {
        switch ($operation) {
            case self::CSS:
                load_css();
                return '';
            case self::JS:
                load_js();
                return '';
        }
        return match ($operation) {
            self::BYTES => self::bytes($piece, 1, $context),
            self::HTML_ATTRIBUTES => SiteRenderer::htmlAttributes(self::map($piece, 1, $context)),
            self::DESIGNER_HEAD => SiteRenderer::designerHead(self::oneOf($piece, 1, SiteRenderer::DESIGNER_KINDS, $context), self::text($piece, 2, $context), self::oneOf($piece, 3, SiteRenderer::SEO_MODES, $context)),
            self::HEAD => SiteRenderer::headFragment($context, self::oneOf($piece, 1, SiteRenderer::SEO_MODES, $context)),
            self::BODY_START => SiteRenderer::bodyStartFragment($context),
            self::BODY_END => SiteRenderer::bodyEndFragment($context),
            self::MARK => MarkRegistry::render(self::string($piece, 1, $context), self::attributes($piece, 2, 3, $context), self::text($piece, 4, $context), $context),
            self::LISTING => MarkRegistry::renderAttributeList(self::string($piece, 1, $context), self::map($piece, 2, $context), self::text($piece, 3, $context), self::text($piece, 4, $context), self::text($piece, 5, $context), self::string($piece, 6, $context), $context),
            self::RECORD => MarkRegistry::renderRecord(self::string($piece, 1, $context), self::text($piece, 2, $context), $context),
            self::FILTER_OPTIONS => MarkRegistry::renderFilterOptions(self::string($piece, 1, $context), self::string($piece, 2, $context), $context),
            self::FILTER_OPTIONS_CHOSEN => MarkRegistry::renderFilterOptions(self::string($piece, 1, $context), self::string($piece, 2, $context), $context, self::strings($piece, 3, $context)),
            self::LIST_VALUE => MarkRegistry::renderAddressValue(self::string($piece, 1, $context), self::string($piece, 2, $context), self::written($piece, 3, 'value', $context), $context),
            self::LIST_CHOICE => self::choice($piece, $context),
            default => throw self::invalid($context, "lleva «{$operation}» donde no va"),
        };
    }

    /**
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param MarkContext $context
     * @return string
     */
    private static function string(array $piece, int $index, MarkContext $context): string
    {
        $argument = $piece[$index] ?? null;
        return is_string($argument) ? $argument : throw self::invalidArgument($piece, $context);
    }

    /**
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param string[] $allowed
     * @param MarkContext $context
     * @return string
     */
    private static function oneOf(array $piece, int $index, array $allowed, MarkContext $context): string
    {
        $argument = self::string($piece, $index, $context);
        return in_array($argument, $allowed, true) ? $argument : throw self::invalidArgument($piece, $context);
    }

    /**
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param MarkContext $context
     * @return list<string>
     */
    private static function strings(array $piece, int $index, MarkContext $context): array
    {
        $strings = [];
        foreach (self::pieces($piece, $index, $context) as $value) {
            $strings[] = is_string($value) ? $value : throw self::invalidArgument($piece, $context);
        }
        return $strings;
    }

    /**
     * Un atributo como lo serializó el compilador, « nombre="valor"», o vacío si el diseñador no lo escribió. Sale tal cual:
     * sin nada en la dirección, la página no cambia ni un byte.
     *
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param string $attribute
     * @param MarkContext $context
     * @return string
     */
    private static function written(array $piece, int $index, string $attribute, MarkContext $context): string
    {
        $written = self::string($piece, $index, $context);
        return $written === '' || preg_match('/^ ' . preg_quote($attribute, '/') . '="[^"]*"$/D', $written) === 1 ? $written : throw self::invalidArgument($piece, $context);
    }

    /**
     * @param non-empty-list<mixed> $piece
     * @param MarkContext $context
     * @return string
     */
    private static function choice(array $piece, MarkContext $context): string
    {
        $attribute = self::oneOf($piece, 3, self::CHOICE_ATTRIBUTES, $context);
        $hasOptions = self::oneOf($piece, 7, [self::CHOICES_WRITTEN, self::CHOICES_RESOURCE], $context) === self::CHOICES_RESOURCE;
        return MarkRegistry::renderAddressChoice(self::string($piece, 1, $context), self::string($piece, 2, $context), $attribute, self::string($piece, 4, $context), self::written($piece, 5, $attribute, $context), self::strings($piece, 6, $context), $hasOptions, $context);
    }

    /**
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param MarkContext $context
     * @return string
     */
    private static function page(array $piece, int $index, MarkContext $context): string
    {
        $argument = self::string($piece, $index, $context);
        return PublicSite::isValidPageName($argument) ? $argument : throw self::invalidArgument($piece, $context);
    }

    /**
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param MarkContext $context
     * @return string
     */
    private static function bytes(array $piece, int $index, MarkContext $context): string
    {
        $bytes = base64_decode(self::string($piece, $index, $context), true);
        return is_string($bytes) ? $bytes : throw self::invalidArgument($piece, $context);
    }

    /**
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param MarkContext $context
     * @return array<string,string>
     */
    private static function map(array $piece, int $index, MarkContext $context): array
    {
        $argument = $piece[$index] ?? null;
        if (!is_array($argument)) {
            throw self::invalidArgument($piece, $context);
        }
        $map = [];
        foreach ($argument as $name => $value) {
            if (!is_string($value)) {
                throw self::invalidArgument($piece, $context);
            }
            $map[(string) $name] = $value;
        }
        return $map;
    }

    /**
     * Los atributos de una marca; si su style lleva direcciones, va aparte, en piezas, y sin escapar: lo escapa el pintor.
     *
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param int $styleIndex Vacío, el style es el de los atributos
     * @param MarkContext $context
     * @return array<string,string>
     */
    private static function attributes(array $piece, int $index, int $styleIndex, MarkContext $context): array
    {
        $attributes = self::map($piece, $index, $context);
        $style = '';
        $parts = self::pieces($piece, $styleIndex, $context);
        foreach ($parts as $part) {
            if (is_string($part)) {
                $style .= $part;
                continue;
            }
            $operation = self::operation($part, $context);
            /** @var non-empty-list<mixed> $part */
            $style .= self::value($operation, $part, $context) ?? throw self::invalidArgument($piece, $context);
        }
        return $parts !== [] ? ['style' => $style] + $attributes : $attributes;
    }

    /**
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param MarkContext $context
     * @return list<mixed>
     */
    private static function pieces(array $piece, int $index, MarkContext $context): array
    {
        $argument = $piece[$index] ?? null;
        return is_array($argument) && array_is_list($argument) ? $argument : throw self::invalidArgument($piece, $context);
    }

    /**
     * Un argumento de piezas, pintado: un molde, el vacío de una lista, un elemento del <head> del diseñador.
     *
     * @param non-empty-list<mixed> $piece
     * @param int $index
     * @param MarkContext $context
     * @return string
     */
    private static function text(array $piece, int $index, MarkContext $context): string
    {
        $pieces = self::pieces($piece, $index, $context);
        if ($pieces === []) {
            return '';
        }
        ob_start();
        self::output($pieces, $context);
        return (string) ob_get_clean();
    }

    /**
     * @param non-empty-list<mixed> $piece
     * @param MarkContext $context
     * @return \UnexpectedValueException
     */
    private static function invalidArgument(array $piece, MarkContext $context): \UnexpectedValueException
    {
        return self::invalid($context, 'lleva «' . (is_string($piece[0]) ? $piece[0] : '?') . '» con argumentos que no son los suyos');
    }

    /**
     * @param MarkContext $context
     * @param string $problem
     * @return \UnexpectedValueException
     */
    private static function invalid(MarkContext $context, string $problem): \UnexpectedValueException
    {
        return new \UnexpectedValueException(MarkRules::printable("Sitio público «{$context->site}», página «{$context->page}»: la vista compilada {$problem}: no se pinta."));
    }
}
