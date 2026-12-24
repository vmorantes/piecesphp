<?php

/**
 * ResourceContract.php
 */

namespace PiecesPHP\PublicSite;

/**
 * ResourceContract - Un recurso de <pcs-list> y de las listas por atributo (data-pcs-list): su nombre, sus campos (tipo y
 * ejemplo), la función que da los datos reales al que pide y, si el recurso se puede paginar y buscar («Cargar más» y la
 * búsqueda de las listas), su paginador. De los campos salen los data/<recurso>.js de la vista previa; un campo que no
 * declara no existe.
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

    /**
     * @var callable(int,MarkContext):array<int,array<string,scalar|null>>
     */
    private $provider;

    /**
     * @var bool
     */
    private $estimated = false;

    /**
     * @var (callable(int,int,string,MarkContext):array<int,array<string,scalar|null>>)|null
     */
    private $paginator;

    /**
     * @param string $name Con forma de nombre (minúsculas, números y guiones)
     * @param array<string,array{type:string,example:scalar}> $fields
     * @param callable(int,MarkContext):array<int,array<string,scalar|null>> $provider Hasta $count filas para quien pide:
     *        filtra ella por permisos y visibilidad, porque la marca pinta lo que reciba
     * @param array<int,array<string,scalar>> $examples Las filas de ejemplo; vacío, tres hechas con los ejemplos de los campos
     * @param (callable(int,int,string,MarkContext):array<int,array<string,scalar|null>>)|null $paginator Opcional: hasta
     *        $limit filas desde la $offset (desde 0), en el mismo orden que $provider, de las que casan con el texto buscado
     *        ('' = todas); filtra ella por permisos y visibilidad. Sin paginador, la lista no admite «Cargar más» ni búsqueda
     * @throws \InvalidArgumentException Si el nombre, un campo o un tipo no tienen la forma permitida
     */
    public function __construct(
        public readonly string $name,
        public readonly array $fields,
        callable $provider,
        public readonly array $examples = [],
        ?callable $paginator = null,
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
        $this->provider = $provider;
        $this->paginator = $paginator;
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
     * @return array{rows:array<int,array<string,string>>,isFinal:bool}
     */
    public function page(int $offset, int $limit, string $query, MarkContext $context): array
    {
        if ($this->paginator === null) {
            return ['rows' => [], 'isFinal' => true];
        }
        $offset = max(0, $offset);
        $limit = max(1, $limit);
        try {
            $rows = ($this->paginator)($offset, $limit + 1, $query, $context);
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
     * @return self
     * @throws \InvalidArgumentException Si el nombre, un campo o un tipo no tienen la forma permitida
     */
    public static function estimated(string $name, array $fields, array $examples): self
    {
        $contract = new self($name, $fields, fn (): array => [], $examples);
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
     * Las filas reales, solo con los campos declarados. Si la función lanza, readerFailed().
     *
     * @param int $count
     * @param MarkContext $context
     * @return array<int,array<string,string>>
     */
    public function rows(int $count, MarkContext $context): array
    {
        try {
            $rows = ($this->provider)($count, $context);
        } catch (\Throwable $e) {
            $this->readerFailed($e);
            return [];
        }
        return $this->clean(is_array($rows) ? $rows : [], $count, false);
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
        $named = new \RuntimeException("El lector del recurso «{$this->name}» del sitio público falló: {$e->getMessage()}", 0, $e);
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
        $flags = \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_HEX_TAG | \JSON_THROW_ON_ERROR;
        return "window.PCS_DATA = window.PCS_DATA || {};\nwindow.PCS_DATA[" . json_encode($this->name, $flags) . '] = ' . json_encode($data, $flags) . ";\n";
    }
}
