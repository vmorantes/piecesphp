<?php

/**
 * ResourceContract.php
 */

namespace PiecesPHP\PublicSite;

/**
 * ResourceContract - Un recurso de <pcs-list> y de las listas por atributo (data-pcs-list): su nombre, sus campos (tipo y
 * ejemplo), la función que da los datos reales al que pide y, si el recurso se puede paginar y buscar («Cargar más», la
 * búsqueda y los filtros de las listas), su paginador y sus filtros. De los campos salen los data/<recurso>.js de la vista
 * previa; un campo o un filtro que no declara no existe.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ResourceContract
{

    const TYPE_TEXT = 'text';
    const TYPE_URL = 'url';
    const TYPE_IMAGE = 'image';
    const TYPE_DATE = 'date';
    const TYPE_NUMBER = 'number';
    /** HTML del módulo: solo sale sin escapar como {{!campo}} en la ficha de un registro (MarkRegistry::renderRecord()). */
    const TYPE_HTML = 'html';

    const TYPES = [self::TYPE_TEXT, self::TYPE_URL, self::TYPE_IMAGE, self::TYPE_DATE, self::TYPE_NUMBER, self::TYPE_HTML];

    const MATCH_EQUALS = 'equals';
    const MATCH_CONTAINS = 'contains';

    /** Lo que la dirección de una lista o de una página ya usa para otra cosa: ningún filtro puede llamarse así. */
    const RESERVED_FILTER_NAMES = ['q', 'offset', 'limit', 'exclude', 'i18n', 'pcs-item', 'pcs-vacio', 'pcs-form'];

    /**
     * @var callable(int,MarkContext):array<int,array<string,scalar|null>>
     */
    private $provider;

    /**
     * @var bool
     */
    private $estimated = false;

    /**
     * @var (callable(int,int,string,MarkContext,array<string,string>):array<int,array<string,scalar|null>>)|null
     */
    private $paginator;

    /**
     * Cómo se busca en el recurso, solo con lo que declara.
     *
     * @var array{fields?:list<string>,required?:true}
     */
    public readonly array $search;

    /**
     * @param string $name Con forma de nombre (minúsculas, números y guiones)
     * @param array<string,array{type:string,example:scalar}> $fields
     * @param callable(int,MarkContext):array<int,array<string,scalar|null>> $provider Hasta $count filas para quien pide:
     *        filtra ella por permisos y visibilidad, porque la marca pinta lo que reciba
     * @param array<int,array<string,scalar>> $examples Las filas de ejemplo; vacío, tres hechas con los ejemplos de los campos
     * @param (callable(int,int,string,MarkContext,array<string,string>):array<int,array<string,scalar|null>>)|null $paginator Opcional:
     *        hasta $limit filas desde la $offset (desde 0), en el mismo orden que $provider, de las que casan con el texto buscado
     *        ('' = todas) y con los filtros que recibe (nombre => valor, solo los declarados y con valor); filtra ella por permisos y
     *        visibilidad. Los valores llegan como los escribió el visitante: los valida contra su dominio (uno que no vale, sin filas
     *        y sin lanzar) y a una consulta van por marcador o como entero. Sin
     *        paginador, la lista no admite «Cargar más», búsqueda ni filtros. Uno de cuatro argumentos sigue valiendo
     * @param array<string,array{field:string,match?:string,options?:callable(MarkContext):array<int|string,string>,examples?:array<int|string,string>}> $filters
     *        Los filtros de la lista, por su nombre (el del parámetro en la dirección). `field`: el campo con el que compara la
     *        vista previa, según `match`. `options`: los valores que ofrece (valor => texto). `examples`: los de la vista
     *        previa; sin ellos, los valores distintos de ese campo en los ejemplos
     * @param array{fields?:array<int,string>,required?:bool} $search Cómo se busca. `fields`: los campos en los que busca la vista
     *        previa, que casa si TODAS las palabras aparecen en ellos (sin él, el texto entero en el título); el paginador tiene
     *        que hacer lo mismo. `required`: sin texto no hay filas, y la lista pinta su <template data-pcs-initial>
     * @throws \InvalidArgumentException Si el nombre, un campo, un tipo, un filtro o la búsqueda no tienen la forma permitida
     */
    public function __construct(
        public readonly string $name,
        public readonly array $fields,
        callable $provider,
        public readonly array $examples = [],
        ?callable $paginator = null,
        public readonly array $filters = [],
        array $search = [],
    ) {
        if (!PublicSite::isValidName($name)) {
            throw new \InvalidArgumentException("El nombre del recurso «{$name}» no es válido: solo minúsculas, números y guiones.");
        }
        foreach ($fields as $field => $definition) {
            if (!is_string($field) || preg_match('/' . MarkRules::fieldPattern() . '/D', $field) !== 1) {
                throw new \InvalidArgumentException("El campo «{$field}» del recurso «{$name}» no es válido: letra inicial y luego letras, números o _.");
            }
            if (!is_array($definition) || !in_array($definition['type'] ?? null, self::TYPES, true) || !array_key_exists('example', $definition)) {
                throw new \InvalidArgumentException("El campo «{$field}» del recurso «{$name}» necesita «type» (" . implode(', ', self::TYPES) . ') y «example».');
            }
        }
        foreach ($filters as $filter => $definition) {
            if (!is_string($filter) || !PublicSite::isValidName($filter) || in_array($filter, self::RESERVED_FILTER_NAMES, true)) {
                throw new \InvalidArgumentException("El filtro «{$filter}» del recurso «{$name}» no es válido: minúsculas, números y guiones, y ninguno de " . implode(', ', self::RESERVED_FILTER_NAMES) . '.');
            }
            if (!is_array($definition) || !is_string($definition['field'] ?? null) || !array_key_exists($definition['field'], $fields)) {
                throw new \InvalidArgumentException("El filtro «{$filter}» del recurso «{$name}» necesita «field» con uno de sus campos: " . implode(', ', array_keys($fields)) . '.');
            }
            if (!in_array($definition['match'] ?? self::MATCH_EQUALS, [self::MATCH_EQUALS, self::MATCH_CONTAINS], true)) {
                throw new \InvalidArgumentException("El «match» del filtro «{$filter}» del recurso «{$name}» no vale: " . self::MATCH_EQUALS . ' o ' . self::MATCH_CONTAINS . '.');
            }
            if ((isset($definition['options']) && !is_callable($definition['options'])) || !is_array($definition['examples'] ?? [])) {
                throw new \InvalidArgumentException("El filtro «{$filter}» del recurso «{$name}» necesita en «options» una función y en «examples», valor => texto.");
            }
        }
        $this->search = self::validSearch($name, $fields, $search);
        $this->provider = $provider;
        $this->paginator = $paginator;
    }

    /**
     * @param string $name
     * @param array<string,array{type:string,example:scalar}> $fields
     * @param array<mixed> $search
     * @return array{fields?:list<string>,required?:true}
     * @throws \InvalidArgumentException
     */
    private static function validSearch(string $name, array $fields, array $search): array
    {
        $searched = $search['fields'] ?? null;
        $isRequired = $search['required'] ?? false;
        if (array_diff(array_keys($search), ['fields', 'required']) !== [] || !is_bool($isRequired)) {
            throw new \InvalidArgumentException("La búsqueda del recurso «{$name}» solo admite «fields» (una lista de campos) y «required» (true o false).");
        }
        if ($searched !== null) {
            //Un campo html no llega a las listas: buscar en él diría que casa una fila por algo que no se ve.
            $valid = array_keys(array_filter($fields, fn (array $definition): bool => $definition['type'] !== self::TYPE_HTML));
            if (!is_array($searched) || $searched === [] || array_filter($searched, fn (mixed $field): bool => !is_string($field) || !in_array($field, $valid, true)) !== []) {
                throw new \InvalidArgumentException("La búsqueda del recurso «{$name}» necesita en «fields» uno o varios de sus campos: " . implode(', ', $valid) . '.');
            }
        }
        return ($searched !== null ? ['fields' => array_values($searched)] : []) + ($isRequired ? ['required' => true] : []);
    }

    /**
     * Si sin texto buscado no hay filas.
     *
     * @return bool
     */
    public function requiresText(): bool
    {
        return isset($this->search['required']);
    }

    /**
     * Si el recurso se puede paginar y buscar.
     *
     * @return bool
     */
    public function hasPaginator(): bool
    {
        return $this->paginator !== null;
    }

    /**
     * Una página de filas reales, solo con los campos declarados, y si es la última. Pide una fila de más para saberlo.
     * Sin paginador, o si lanza (queda en el registro), vacía y final.
     *
     * @param int $offset Desde 0
     * @param int $limit Al menos 1
     * @param string $query
     * @param MarkContext $context
     * @param array<string,string> $filters Los declarados que traen valor (SiteLists::criteria()): llegan tal cual al paginador
     * @return array{rows:array<int,array<string,string>>,isFinal:bool}
     */
    public function page(int $offset, int $limit, string $query, MarkContext $context, array $filters = []): array
    {
        if ($this->paginator === null || ($this->requiresText() && mb_trim($query) === '')) {
            return ['rows' => [], 'isFinal' => true];
        }
        $offset = max(0, $offset);
        $limit = max(1, $limit);
        try {
            $rows = ($this->paginator)($offset, $limit + 1, $query, $context, $filters);
        } catch (\Throwable $e) {
            $this->readerFailed($e);
            return ['rows' => [], 'isFinal' => true];
        }
        $clean = $this->clean(is_array($rows) ? $rows : [], $limit + 1, false);
        return ['rows' => array_slice($clean, 0, $limit), 'isFinal' => count($clean) <= $limit];
    }

    /**
     * Para adaptar un diseño antes de que exista el módulo que da los datos: lector vacío, servido la lista sale vacía.
     *
     * @param string $name
     * @param array<string,array{type:string,example:scalar}> $fields
     * @param array<int,array<string,scalar>> $examples
     * @param array<string,array{field:string,match?:string,options?:callable(MarkContext):array<int|string,string>,examples?:array<int|string,string>}> $filters
     * @return self
     * @throws \InvalidArgumentException Si el nombre, un campo, un tipo o un filtro no tienen la forma permitida
     */
    public static function estimated(string $name, array $fields, array $examples, array $filters = []): self
    {
        $contract = new self($name, $fields, fn (): array => [], $examples, null, $filters);
        $contract->estimated = true;
        return $contract;
    }

    /**
     * @return bool
     */
    public function isEstimated(): bool
    {
        return $this->estimated;
    }

    /**
     * Las filas reales, solo con los campos declarados; ninguna si el recurso necesita un texto (aquí no hay búsqueda). Si la
     * función lanza, readerFailed().
     *
     * @param int $count
     * @param MarkContext $context
     * @return array<int,array<string,string>>
     */
    public function rows(int $count, MarkContext $context): array
    {
        if ($this->requiresText()) {
            return [];
        }
        try {
            $rows = ($this->provider)($count, $context);
        } catch (\Throwable $e) {
            $this->readerFailed($e);
            return [];
        }
        return $this->clean(is_array($rows) ? $rows : [], $count, false);
    }

    /**
     * Si un filtro da opciones para su <select data-pcs-options>: las declara, o el recurso es estimado (las de ejemplo).
     *
     * @param string $name
     * @return bool
     */
    public function hasFilterOptions(string $name): bool
    {
        return isset($this->filters[$name]) && (isset($this->filters[$name]['options']) || $this->estimated);
    }

    /**
     * Las opciones de un filtro para quien pide (valor => texto), sin escapar. Sin ellas, o si su función lanza
     * (readerFailed()), vacío.
     *
     * @param string $name
     * @param MarkContext $context
     * @return array<string,string> PHP devuelve como entero la clave que es un número: quien la use, con (string)
     */
    public function filterOptions(string $name, MarkContext $context): array
    {
        $reader = $this->filters[$name]['options'] ?? null;
        if (!is_callable($reader)) {
            return [];
        }
        try {
            $options = $reader($context); //@pcsphp-llama \PiecesPHP\PublicSite\ResourceRegistry::publicationCategories
        } catch (\Throwable $e) {
            $this->readerFailed($e);
            return [];
        }
        return self::cleanOptions($options);
    }

    /**
     * @param mixed $options
     * @return array<string,string>
     */
    private static function cleanOptions(mixed $options): array
    {
        $clean = [];
        foreach (is_array($options) ? $options : [] as $value => $label) {
            $clean[(string) $value] = is_scalar($label) ? (string) $label : '';
        }
        return $clean;
    }

    /**
     * Un fallo con qué se estaba haciendo delante de su causa, para el registro. Sin el sufijo al azar de un temporal: con él,
     * el mismo fallo se anotaría cada vez como otro.
     *
     * @param string $what
     * @param \Throwable $e
     * @return \RuntimeException
     */
    public static function failure(string $what, \Throwable $e): \RuntimeException
    {
        return new \RuntimeException("{$what}: " . preg_replace('/\.tmp-[0-9a-f]{8}\b/', '', $e->getMessage()), 0, $e);
    }

    /**
     * El fallo de un lector no es «sin resultados»: se registra siempre, con el recurso nombrado, y en local se relanza para
     * que se vea; fuera de local la lista sale vacía, pero queda en el registro.
     *
     * @param \Throwable $e
     * @return void
     * @throws \RuntimeException En local
     */
    private function readerFailed(\Throwable $e): void
    {
        $named = self::failure("El lector del recurso «{$this->name}» del sitio público falló", $e);
        log_exception($named);
        if (is_local()) {
            throw $named;
        }
    }

    /**
     * Una fila, la de la ficha de un registro, solo con los campos declarados y como texto (lo que falta, vacío).
     *
     * @param array<mixed> $row
     * @return array<string,string>
     */
    public function cleanRow(array $row): array
    {
        return $this->clean([$row], 1, true)[0] ?? array_fill_keys(array_keys($this->fields), '');
    }

    /**
     * Las primeras $count filas, solo con los campos declarados y como texto. Los campos html, solo en la ficha: una
     * lista no puede pintarlos y la ruta anónima de las listas serviría el HTML entero de cada fila.
     *
     * @param array<mixed> $rows
     * @param int $count
     * @param bool $withHtml
     * @return array<int,array<string,string>>
     */
    private function clean(array $rows, int $count, bool $withHtml): array
    {
        $clean = [];
        foreach (array_slice(array_values($rows), 0, $count) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $item = [];
            foreach ($this->fields as $field => $definition) {
                if (!$withHtml && $definition['type'] === self::TYPE_HTML) {
                    continue;
                }
                $value = $row[$field] ?? '';
                $item[$field] = is_scalar($value) ? (string) $value : '';
            }
            $clean[] = $item;
        }
        return $clean;
    }

    /**
     * Las filas de ejemplo de data/<recurso>.js.
     *
     * @return array<int,array<string,scalar>>
     */
    public function exampleRows(): array
    {
        if ($this->examples !== []) {
            return array_values($this->examples);
        }
        $rows = [];
        for ($i = 1; $i <= 3; $i++) {
            $row = [];
            foreach ($this->fields as $field => $definition) {
                $example = $definition['example'];
                $row[$field] = $definition['type'] === self::TYPE_TEXT && is_string($example) ? "{$example} {$i}" : $example;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Los filtros para la vista previa y CHECK.html; `options` solo si el filtro da opciones, para que las dos puertas
     * digan lo mismo de un data-pcs-options.
     *
     * @return array<string,array{field:string,match:string,options?:array<int,array{value:string,label:string}>}>
     */
    private function exampleFilters(): array
    {
        $filters = [];
        foreach ($this->filters as $name => $definition) {
            $filters[$name] = ['field' => $definition['field'], 'match' => $definition['match'] ?? self::MATCH_EQUALS];
            if (!$this->hasFilterOptions($name)) {
                continue;
            }
            $options = self::cleanOptions($definition['examples'] ?? []);
            if ($options === []) {
                foreach ($this->exampleRows() as $row) {
                    $value = (string) ($row[$definition['field']] ?? '');
                    $options += $value !== '' ? [$value => $value] : [];
                }
            }
            $filters[$name]['options'] = array_map(fn (int|string $value, string $label): array => ['value' => (string) $value, 'label' => $label], array_keys($options), array_values($options));
        }
        return $filters;
    }

    /**
     * El data/<recurso>.js que lee la vista previa (contrato con el kit del diseñador).
     *
     * @return string
     */
    public function exampleScript(): string
    {
        $data = [
            'fields' => $this->fields,
            'items' => $this->exampleRows(),
        ];
        //Si el recurso admite «Cargar más» y búsqueda: CHECK.html avisa si una lista los lleva sin poder usarlos.
        if ($this->hasPaginator()) {
            $data['paginated'] = true;
        }
        if ($this->filters !== []) {
            $data['filters'] = $this->exampleFilters();
        }
        if ($this->search !== []) {
            $data['search'] = $this->search;
        }
        $flags = \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_HEX_TAG | \JSON_THROW_ON_ERROR;
        return "window.PCS_DATA = window.PCS_DATA || {};\nwindow.PCS_DATA[" . json_encode($this->name, $flags) . '] = ' . json_encode($data, $flags) . ";\n";
    }
}
