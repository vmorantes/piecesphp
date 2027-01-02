<?php

/**
 * SiteSearch.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Config;
use Publications\PublicationsRoutes;

/**
 * SiteSearch - El buscador de todo el sitio público (ADR 0109): el recurso de lista `search`, que busca a la vez en varias
 * fuentes. De fábrica, las páginas del diseño (`pages`) y las publicaciones; un proyecto añade las suyas desde el routes() de
 * su módulo:
 *
 *     SiteSearch::addResource('documents', fn (): string => __('documents-lang', 'Documento'));
 *
 * Primero salen las páginas, después lo fechado, de nuevo a viejo, y al final lo que no lleva fecha. A cada fuente se le
 * piden siempre WINDOW filas, para que «Cargar más» no repita ni salte.
 *
 * SEGURIDAD: la ruta es pública y anónima. Qué ve el público lo decide cada fuente; aquí no se comprueba.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteSearch
{

    const RESOURCE = 'search';

    /** El filtro por fuente: vale su clave, la misma en todos los idiomas. */
    const FILTER = 'kind';

    const SOURCE_PAGES = 'pages';
    const SOURCE_PUBLICATIONS = 'publications';

    /** Las filas que se piden a cada fuente, sea cual sea la página que se pide. */
    const WINDOW = 100;

    /** Lo que una fuente da de cada fila; `kind` y `source` los pone el buscador. */
    const SOURCE_FIELDS = ['title', 'excerpt', 'url', 'date', 'dateISO'];

    /**
     * @var array<int|string,array{label:string|callable,resource:string,fields:array<string,string>,filters:array<string,string>,reader:callable|null,examples:array<int,array<string,scalar>>,isPages:bool}>
     */
    private static $sources = [];

    /**
     * @var bool
     */
    private static $defaultsLoaded = false;

    /**
     * @var array<int,\Closure(string,MarkContext):bool>
     */
    private static $hiders = [];

    /**
     * @var ResourceContract|null
     */
    private static $contract = null;

    /**
     * @var array{site:string|null,cache:string|null}
     */
    private static $directories = ['site' => null, 'cache' => null];

    /**
     * El índice con los archivos que ya leyó isListed(), para la búsqueda de esa misma petición.
     *
     * @var \WeakMap<MarkContext,SiteSearchIndex>|null
     */
    private static $opened = null;

    /**
     * Añade un recurso de lista al buscador: con su paginador, así que con su criterio y su visibilidad. Se mira al buscar, no
     * aquí: da igual qué módulo cargue antes. Si entonces no existe, no se puede paginar o no declara un filtro de $filters, se
     * salta y se anota una vez.
     *
     * @param string $resource
     * @param string|callable():string $label El texto de la clase («Documento»); una función, para que salga en el idioma de quien busca
     * @param array<string,string> $fields Campo del buscador (SOURCE_FIELDS) => campo del recurso. Por omisión, el del mismo
     *        nombre, y para `date`, `dateLong` si el recurso lo tiene
     * @param array<string,string> $filters Los filtros del recurso con los que se le pide, nombre => valor
     * @param string|null $key El valor de `kind`; null, el nombre del recurso. Con otra, un recurso da dos clases
     * @return void
     * @throws \InvalidArgumentException Si la clave no tiene forma de nombre o ya está, o si el recurso o un campo no valen
     */
    public static function addResource(string $resource, string|callable $label, array $fields = [], array $filters = [], ?string $key = null): void
    {
        if (!PublicSite::isValidName($resource) || $resource === self::RESOURCE) {
            throw new \InvalidArgumentException("El recurso «{$resource}» no puede ser una fuente del buscador: " . ($resource === self::RESOURCE ? 'es el propio buscador.' : 'su nombre no es válido.'));
        }
        foreach ($fields as $field => $from) {
            if (!in_array($field, self::SOURCE_FIELDS, true) || !is_string($from)) {
                throw new \InvalidArgumentException("El campo «{$field}» de la fuente «{$resource}» no es del buscador: " . implode(', ', self::SOURCE_FIELDS) . '.');
            }
        }
        foreach ($filters as $filter => $value) {
            if (!is_string($filter) || !is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException("El filtro «{$filter}» de la fuente «{$resource}» necesita un nombre y un valor: vacío sería «sin filtro».");
            }
        }
        self::add($key ?? $resource, ['label' => $label, 'resource' => $resource, 'fields' => $fields, 'filters' => $filters, 'reader' => null, 'examples' => [], 'isPages' => false]);
    }

    /**
     * Añade una fuente con su propio lector, para lo que no es un recurso de lista.
     *
     * @param string $key El valor de `kind`
     * @param string|callable():string $label
     * @param callable(string,int,MarkContext):array<int,array<string,scalar|null>> $reader Hasta $limit filas (SOURCE_FIELDS) de
     *        las que casan con el texto (matches()): filtra ella por permisos y visibilidad. El texto llega como lo escribió el
     *        visitante; a una consulta va por marcador
     * @param array<int,array<string,scalar>> $examples Filas para la vista previa
     * @return void
     * @throws \InvalidArgumentException Si la clave no tiene forma de nombre o ya está
     */
    public static function addSource(string $key, string|callable $label, callable $reader, array $examples = []): void
    {
        self::add($key, ['label' => $label, 'resource' => '', 'fields' => [], 'filters' => [], 'reader' => $reader, 'examples' => $examples, 'isPages' => false]);
    }

    /**
     * @param string $key
     * @return bool Si existía
     */
    public static function remove(string $key): bool
    {
        self::loadDefaults();
        $existed = array_key_exists($key, self::$sources);
        unset(self::$sources[$key]);
        return $existed;
    }

    /**
     * Páginas del diseño que el buscador no enseña: las que el proyecto no deja ver. Con varias llamadas, basta que una lo diga.
     * Solo un false exacto la enseña: si devuelve null u otra cosa, o si lanza, la página no sale.
     *
     * @param callable(string,MarkContext):bool $isHidden Recibe el nombre de la página
     * @return void
     */
    public static function hidePages(callable $isHidden): void
    {
        self::$hiders[] = \Closure::fromCallable($isHidden);
    }

    /**
     * Si TODAS las palabras buscadas aparecen en esos textos, sin mayúsculas ni tildes: la regla del buscador, para los lectores
     * de un proyecto. Sin palabras, false.
     *
     * @param string $query
     * @param string ...$texts
     * @return bool
     */
    public static function matches(string $query, string ...$texts): bool
    {
        $words = SiteSearchIndex::words($query);
        $text = SiteSearchIndex::fold(mb_scrub(implode("\n", $texts), 'UTF-8'));
        return $words !== [] && array_filter($words, fn (string $word): bool => !str_contains($text, $word)) === [];
    }

    /**
     * Si ese recurso es este buscador: sus filas llevan a páginas y a registros de otros, así que no tiene ficha. Un «search»
     * del proyecto que da filas sin texto es un recurso como los demás. Como isSearcher() de check.js.
     *
     * @param string $resource
     * @return bool
     */
    public static function isSearcher(string $resource): bool
    {
        return $resource === self::RESOURCE && ResourceRegistry::get($resource)?->requiresText() === true;
    }

    /**
     * El recurso `search`, el mismo objeto siempre. Crearlo no lee nada: todo pasa al buscar o al pintar su filtro.
     *
     * @return ResourceContract
     */
    public static function contract(): ResourceContract
    {
        return self::$contract ??= self::contractWith([], []);
    }

    /**
     * Si el sitio tiene buscador: alguna página o parte lista `search`. Sin él, su ruta de datos responde como si el recurso no
     * existiera (SiteLists::data()): nadie puede buscar en un sitio que no lo ofrece.
     *
     * @param MarkContext $context El de la petición; con él se busca después
     * @return bool
     */
    public static function isListed(MarkContext $context): bool
    {
        if (!PublicSite::isValidName($context->site)) {
            return false;
        }
        self::$opened ??= new \WeakMap();
        self::$opened[$context] = $index = SiteSearchIndex::ofSite($context->site, self::$directories['site'], self::$directories['cache']);
        return $index->isListed();
    }

    /**
     * El data/search.js de un paquete: sus páginas, con su dirección desde site/, y los ejemplos de cada fuente. En el idioma por
     * defecto: el archivo no puede cambiar según quién lo genere.
     *
     * @param string|null $pagesDirectory null, sin páginas
     * @param string $partsDirectory
     * @param bool $packaged Si $pagesDirectory es site/ de un paquete (PublicSite::pageFiles())
     * @return string
     */
    public static function exampleScript(?string $pagesDirectory = null, string $partsDirectory = '', bool $packaged = true): string
    {
        $lang = Config::get_lang();
        $appLang = get_config('app_lang');
        Config::set_lang(Config::get_default_lang());
        set_config('app_lang', Config::get_default_lang());
        try {
            return self::exampleContract($pagesDirectory, $partsDirectory, $packaged)->exampleScript();
        } finally {
            Config::set_lang($lang);
            set_config('app_lang', $appLang);
        }
    }

    /**
     * @param string|null $pagesDirectory
     * @param string $partsDirectory
     * @param bool $packaged
     * @return ResourceContract
     */
    private static function exampleContract(?string $pagesDirectory, string $partsDirectory, bool $packaged): ResourceContract
    {
        self::loadDefaults();
        $context = new MarkContext(PublicSite::activeSite() ?? '', self::RESOURCE);
        $records = $pagesDirectory !== null ? SiteImporter::recordPages($pagesDirectory) : [];
        $groups = [];
        foreach (self::$sources as $key => $source) {
            $key = (string) $key;
            if ($source['resource'] !== '') {
                $contract = self::contractOf($key, $source);
                $rows = $contract !== null ? self::resourceExamples($contract, $source, $records[$contract->name] ?? null) : [];
            } elseif (!$source['isPages']) {
                $rows = $source['examples'];
            } else {
                $index = $pagesDirectory !== null ? new SiteSearchIndex($pagesDirectory, $partsDirectory, $packaged, $records) : null;
                $rows = array_map(fn (array $page): array => ['url' => PublicSite::pagePath($page['page'])] + $page, $index?->examples(self::hiddenPages($index->pageNames(), $context)) ?? []);
            }
            $groups[] = ['isPages' => $source['isPages'], 'rows' => self::rowsOf($key, $source, $rows)];
        }
        return self::contractWith(self::ordered($groups), self::labels());
    }

    /**
     * Para las pruebas: cambia las fuentes y lo que esconde páginas, y devuelve lo anterior. Con null, las de fábrica. Las
     * carpetas, como las de SiteRenderer: la del sitio (pages/ y parts/) y la de la caché.
     *
     * @param array{sources:array<mixed>,hiders:array<mixed>,directories:array{site:string|null,cache:string|null}}|null $restore
     * @param string|null $siteDirectory
     * @param string|null $cacheDirectory
     * @return array{sources:array<mixed>,hiders:array<mixed>,directories:array{site:string|null,cache:string|null}}
     */
    public static function swapForTesting(?array $restore = null, ?string $siteDirectory = null, ?string $cacheDirectory = null): array
    {
        self::loadDefaults();
        $previous = ['sources' => self::$sources, 'hiders' => self::$hiders, 'directories' => self::$directories];
        if ($restore === null) {
            self::$sources = [];
            self::$hiders = [];
            self::$directories = ['site' => $siteDirectory, 'cache' => $cacheDirectory];
            self::$defaultsLoaded = false;
            self::loadDefaults();
        } else {
            /** @var array<int|string,array{label:string|callable,resource:string,fields:array<string,string>,filters:array<string,string>,reader:callable|null,examples:array<int,array<string,scalar>>,isPages:bool}> $sources */
            $sources = $restore['sources'];
            /** @var array<int,\Closure(string,MarkContext):bool> $hiders */
            $hiders = $restore['hiders'];
            self::$sources = $sources;
            self::$hiders = $hiders;
            self::$directories = $restore['directories'];
        }
        return $previous;
    }

    /**
     * @param array<int,array<string,string>> $examples
     * @param array<int|string,string> $kinds Clave => texto, para la vista previa
     * @return ResourceContract
     */
    private static function contractWith(array $examples, array $kinds): ResourceContract
    {
        $fields = [
            'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Talleres del primer semestre'],
            'excerpt' => ['type' => ResourceContract::TYPE_TEXT, 'example' => '…el trozo de la página donde aparece lo que se busca…'],
            'url' => ['type' => ResourceContract::TYPE_URL, 'example' => 'index.html'],
            'kind' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Página'],
            'source' => ['type' => ResourceContract::TYPE_TEXT, 'example' => self::SOURCE_PAGES],
            'date' => ['type' => ResourceContract::TYPE_DATE, 'example' => '20 de noviembre de 2026'],
            'dateISO' => ['type' => ResourceContract::TYPE_DATE, 'example' => '2026-11-20'],
        ];
        return new ResourceContract(
            self::RESOURCE,
            $fields,
            fn (): array => [],
            $examples !== [] ? $examples : [array_map(fn (array $field): string => $field['example'], $fields)],
            fn (int $offset, int $limit, string $query, MarkContext $context, array $filters = []): array => array_slice(self::rows($query, $context, $filters[self::FILTER] ?? null), $offset, $limit),
            [self::FILTER => ['field' => 'source', 'options' => fn (): array => self::labels(), 'examples' => $kinds]],
            ['fields' => ['title', 'excerpt'], 'required' => true],
        );
    }

    /**
     * @param string $key
     * @param array{label:string|callable,resource:string,fields:array<string,string>,filters:array<string,string>,reader:callable|null,examples:array<int,array<string,scalar>>,isPages:bool} $source
     * @return void
     * @throws \InvalidArgumentException
     */
    private static function add(string $key, array $source): void
    {
        self::loadDefaults();
        if (!PublicSite::isValidName($key)) {
            throw new \InvalidArgumentException("La clave «{$key}» de una fuente del buscador no es válida: solo minúsculas, números y guiones.");
        }
        if (array_key_exists($key, self::$sources)) {
            throw new \InvalidArgumentException("El buscador ya tiene una fuente «{$key}»: usa otra clave, o quita antes esa con remove().");
        }
        self::$sources[$key] = $source;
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
        self::$sources[self::SOURCE_PAGES] = ['label' => fn (): string => __(LANG_GROUP, 'Página'), 'resource' => '', 'fields' => [], 'filters' => [], 'reader' => self::pages(...), 'examples' => [], 'isPages' => true];
        if (class_exists(PublicationsRoutes::class) && PublicationsRoutes::ENABLE) {
            self::addResource(self::SOURCE_PUBLICATIONS, fn (): string => __(LANG_GROUP, 'Publicación'));
        }
    }

    /**
     * Todas las filas de una búsqueda, en su orden: el mismo para cualquier página que se pida.
     *
     * @param string $query
     * @param MarkContext $context
     * @param mixed $kind La clave de una fuente; null, todas
     * @return array<int,array<string,string>>
     */
    private static function rows(string $query, MarkContext $context, mixed $kind): array
    {
        self::loadDefaults();
        if (SiteSearchIndex::words($query) === []) {
            return [];
        }
        $groups = [];
        foreach (self::$sources as $key => $source) {
            $key = (string) $key;
            if ($kind === null || $kind === $key) {
                $groups[] = ['isPages' => $source['isPages'], 'rows' => self::rowsOf($key, $source, array_slice(self::read($key, $source, $query, $context), 0, self::WINDOW))];
            }
        }
        $rows = [];
        foreach (self::ordered($groups) as $row) {
            $address = self::addressOf($row['url']);
            if ($address !== '') {
                $rows[$address] ??= $row;
            }
        }
        return array_values($rows);
    }

    /**
     * Las filas de una fuente. Si falla se anota (una propia, una sola vez: la ruta es anónima) y no da ninguna, también en local: las demás tienen que salir.
     *
     * @param string $key
     * @param array{label:string|callable,resource:string,fields:array<string,string>,filters:array<string,string>,reader:callable|null,examples:array<int,array<string,scalar>>,isPages:bool} $source
     * @param string $query
     * @param MarkContext $context
     * @return array<mixed>
     */
    private static function read(string $key, array $source, string $query, MarkContext $context): array
    {
        $contract = $source['resource'] !== '' ? self::contractOf($key, $source) : null;
        try {
            if ($contract !== null) {
                return self::mapped($contract, $source['fields'], $contract->page(0, self::WINDOW, $query, $context, $source['filters'])['rows']);
            }
            $rows = $source['reader'] !== null ? ($source['reader'])($query, self::WINDOW, $context) : []; //@pcsphp-llama \PiecesPHP\PublicSite\SiteSearch::pages
            return is_array($rows) ? $rows : [];
        } catch (\Throwable $e) {
            //El fallo de un recurso ya lo anotó él (ResourceContract::readerFailed()), que en local además lo relanza.
            if ($contract === null) {
                self::logFailure("La fuente «{$key}» del buscador del sitio público falló", $e);
            }
            return [];
        }
    }

    /**
     * Anota una vez el fallo de código del proyecto. Sin su texto, que puede cambiar en cada petición (lo buscado, unos
     * milisegundos): la ruta es anónima y el registro crecería sin límite. Dice dónde está.
     *
     * @param string $what
     * @param \Throwable $e
     * @return void
     */
    private static function logFailure(string $what, \Throwable $e): void
    {
        PublicSite::logUnique(new \RuntimeException("{$what}: " . get_debug_type($e) . ' en ' . basename($e->getFile()) . ':' . $e->getLine(), 0, $e));
    }

    /**
     * El recurso de una fuente, o null si no se puede buscar en él.
     *
     * @param string $key
     * @param array{label:string|callable,resource:string,fields:array<string,string>,filters:array<string,string>,reader:callable|null,examples:array<int,array<string,scalar>>,isPages:bool} $source
     * @return ResourceContract|null
     */
    private static function contractOf(string $key, array $source): ?ResourceContract
    {
        $contract = ResourceRegistry::get($source['resource']);
        //Sin título o sin dirección ninguna fila serviría: también se exigen cuando $fields no los nombra.
        $missing = $contract !== null ? array_diff($source['fields'] + ['title' => 'title', 'url' => 'url'], self::listedFields($contract)) : [];
        $problem = match (true) {
            $contract === null => 'no está registrado',
            !$contract->hasPaginator() => 'no tiene paginador',
            //Un filtro que el paginador no conoce daría todas las filas con el nombre de esta clase.
            array_diff_key($source['filters'], $contract->filters) !== [] => 'no declara el filtro «' . implode('», «', array_keys(array_diff_key($source['filters'], $contract->filters))) . '»',
            $missing !== [] => 'no tiene el campo «' . implode('», «', $missing) . '», o es de tipo html. Di en $fields qué campo suyo vale para «' . implode('», «', array_keys($missing)) . '»',
            default => '',
        };
        if ($problem !== '') {
            PublicSite::logUnique(new \RuntimeException("El buscador del sitio público se salta la fuente «{$key}»: el recurso «{$source['resource']}» {$problem}."));
            return null;
        }
        return $contract;
    }

    /**
     * Los campos de un recurso que llegan a sus listas: todos menos los html.
     *
     * @param ResourceContract $contract
     * @return string[]
     */
    private static function listedFields(ResourceContract $contract): array
    {
        return array_keys(array_filter($contract->fields, fn (array $definition): bool => $definition['type'] !== ResourceContract::TYPE_HTML));
    }

    /**
     * Las páginas del diseño que casan, con su dirección.
     *
     * @param string $query
     * @param int $limit
     * @param MarkContext $context
     * @return array<int,array<string,string>>
     */
    private static function pages(string $query, int $limit, MarkContext $context): array
    {
        if (!PublicSite::isValidName($context->site)) {
            return [];
        }
        $index = self::$opened[$context] ?? SiteSearchIndex::ofSite($context->site, self::$directories['site'], self::$directories['cache']);
        $names = $index->pageNames();
        $hidden = self::hiddenPages($names, $context);
        $addresses = [];
        foreach ($names as $name) {
            $addresses[$name] = PublicSite::pageURL($name);
            //Sin dirección no la ve nadie, y sus enlaces tampoco; una ficha no la tiene, pero la sirve su módulo.
            if ($addresses[$name] === '' && !in_array($name, $index->recordPages(), true)) {
                $hidden[$name] = true;
            }
        }
        $rows = [];
        foreach ($index->search(SiteSearchIndex::words($query), self::messages($context->langGroup()), $hidden) as $page) {
            $url = $addresses[$page['page']] ?? '';
            if ($url !== '' && count($rows) < $limit) {
                $rows[] = ['title' => $page['title'], 'excerpt' => $page['excerpt'], 'url' => $url];
            }
        }
        return $rows;
    }

    /**
     * Las traducciones de un grupo como las busca __(): el idioma actual y, detrás, el de reserva. De una vez, porque en local
     * cada __() sin traducción escribe un archivo, y aquí se piden las de todas las páginas.
     *
     * @param string $group
     * @return array<mixed>
     */
    private static function messages(string $group): array
    {
        $all = Config::get_translations();
        $messages = [];
        foreach ([(string) get_config('app_lang'), 'default'] as $lang) {
            $found = $all[$lang][$group] ?? null;
            $messages += is_array($found) ? $found : [];
        }
        return $messages;
    }

    /**
     * Las páginas que esconde alguna función de hidePages().
     *
     * @param string[] $pages
     * @param MarkContext $context
     * @return array<int|string,true>
     */
    private static function hiddenPages(array $pages, MarkContext $context): array
    {
        $hidden = [];
        /** @var \Closure $isHidden */
        foreach (self::$hiders as $isHidden) {
            foreach ($pages as $page) {
                try {
                    if (!isset($hidden[$page]) && $isHidden->__invoke($page, $context) !== false) {
                        $hidden[$page] = true;
                    }
                } catch (\Throwable $e) {
                    //Sin respuesta, no se enseña.
                    self::logFailure('Una función de SiteSearch::hidePages() falla, y las páginas por las que pregunta no salen en el buscador', $e);
                    $hidden[$page] = true;
                }
            }
        }
        return $hidden;
    }

    /**
     * Las filas de un recurso con los nombres del buscador.
     *
     * @param ResourceContract $contract
     * @param array<string,string> $fields
     * @param array<int,array<string,scalar>> $rows
     * @return array<int,array<string,scalar>>
     */
    private static function mapped(ResourceContract $contract, array $fields, array $rows): array
    {
        $fields += (isset($contract->fields['dateLong']) ? ['date' => 'dateLong'] : []) + array_combine(self::SOURCE_FIELDS, self::SOURCE_FIELDS);
        $listed = self::listedFields($contract);
        return array_map(fn (array $row): array => array_map(fn (string $from): string => in_array($from, $listed, true) ? (string) ($row[$from] ?? '') : '', $fields), $rows);
    }

    /**
     * Los ejemplos de un recurso: los que pasan sus filtros, y con ficha en el paquete, a su ficha.
     *
     * @param ResourceContract $contract
     * @param array{label:string|callable,resource:string,fields:array<string,string>,filters:array<string,string>,reader:callable|null,examples:array<int,array<string,scalar>>,isPages:bool} $source
     * @param string|null $recordPage
     * @return array<int,array<string,scalar>>
     */
    private static function resourceExamples(ResourceContract $contract, array $source, ?string $recordPage): array
    {
        $rows = $contract->exampleRows();
        $mapped = self::mapped($contract, $source['fields'], $rows);
        foreach ($rows as $position => $row) {
            if ($recordPage !== null) {
                $mapped[$position]['url'] = PublicSite::pagePath($recordPage) . "?pcs-item={$position}";
            }
            foreach ($source['filters'] as $filter => $value) {
                $definition = $contract->filters[$filter] ?? ['field' => ''];
                $actual = (string) ($row[$definition['field']] ?? '');
                $passes = ($definition['match'] ?? ResourceContract::MATCH_EQUALS) === ResourceContract::MATCH_CONTAINS ? str_contains($actual, $value) : $actual === $value;
                if (!$passes) {
                    unset($mapped[$position]);
                }
            }
        }
        return array_values($mapped);
    }

    /**
     * Las filas de una fuente, con los campos del recurso `search` y como texto.
     *
     * @param string $key
     * @param array{label:string|callable,resource:string,fields:array<string,string>,filters:array<string,string>,reader:callable|null,examples:array<int,array<string,scalar>>,isPages:bool} $source
     * @param array<mixed> $rows
     * @return array<int,array<string,string>>
     */
    private static function rowsOf(string $key, array $source, array $rows): array
    {
        $label = $rows !== [] ? self::labelOf($key, $source['label']) : '';
        $clean = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $values = array_map(fn (string $field): string => is_scalar($row[$field] ?? null) ? mb_scrub((string) $row[$field], 'UTF-8') : '', array_combine(self::SOURCE_FIELDS, self::SOURCE_FIELDS));
            $clean[] = ['title' => $values['title'], 'excerpt' => $values['excerpt'], 'url' => $values['url'], 'kind' => $label, 'source' => $key, 'date' => $values['date'], 'dateISO' => $values['dateISO']];
        }
        return $clean;
    }

    /**
     * Las páginas, lo fechado de nuevo a viejo y lo que no lleva fecha; a igualdad, como llegaron.
     *
     * @param array<int,array{isPages:bool,rows:array<int,array<string,string>>}> $groups
     * @return array<int,array<string,string>>
     */
    private static function ordered(array $groups): array
    {
        $pages = $dated = $undated = [];
        foreach ($groups as $group) {
            foreach ($group['rows'] as $row) {
                if ($group['isPages']) {
                    $pages[] = $row;
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2}/', $row['dateISO']) === 1) {
                    $dated[] = $row;
                } else {
                    $undated[] = $row;
                }
            }
        }
        usort($dated, fn (array $a, array $b): int => strcmp($b['dateISO'], $a['dateISO']));
        return array_merge($pages, $dated, $undated);
    }

    /**
     * Con qué se compara una dirección para que salga una vez: su camino (MarkContext::pathOf()) y su consulta, y el servidor
     * si es de otro sitio. Vacía si no hay adónde ir.
     *
     * @param string $url
     * @return string
     */
    private static function addressOf(string $url): string
    {
        $url = trim(MarkRegistry::safeUrl($url));
        if ($url === '' || $url[0] === '#' || parse_url($url) === false) {
            return '';
        }
        $host = strtolower((string) parse_url($url, \PHP_URL_HOST));
        $isOwn = $host === '' || $host === strtolower((string) parse_url(baseurl(), \PHP_URL_HOST));
        return ($isOwn ? '' : $host) . MarkContext::pathOf($url) . '?' . (string) parse_url($url, \PHP_URL_QUERY);
    }

    /**
     * Las fuentes que hay, clave => texto: las opciones del filtro.
     *
     * @return array<int|string,string>
     */
    private static function labels(): array
    {
        self::loadDefaults();
        $labels = [];
        foreach (self::$sources as $key => $source) {
            if ($source['resource'] === '' || self::contractOf((string) $key, $source) !== null) {
                $labels[$key] = self::labelOf((string) $key, $source['label']);
            }
        }
        return $labels;
    }

    /**
     * El texto de una fuente; si su función falla, la clave.
     *
     * @param string $key
     * @param string|callable $label Un texto es un texto, aunque se llame como una función de PHP
     * @return string
     */
    private static function labelOf(string $key, string|callable $label): string
    {
        if (is_string($label)) {
            return $label;
        }
        try {
            $text = $label(); //@pcsphp-llama \__
        } catch (\Throwable $e) {
            self::logFailure("El texto de la fuente «{$key}» del buscador del sitio público falla", $e);
            return $key;
        }
        return is_scalar($text) && (string) $text !== '' ? mb_scrub((string) $text, 'UTF-8') : $key;
    }
}
