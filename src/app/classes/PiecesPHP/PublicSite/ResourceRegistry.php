<?php

/**
 * ResourceRegistry.php
 */

namespace PiecesPHP\PublicSite;

use Publications\Controllers\PublicationsController;
use Publications\Controllers\PublicationsPublicController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsRoutes;

/**
 * ResourceRegistry - Los recursos que puede pedir <pcs-list>. El framework registra `publications` (las visibles al
 * público, si el módulo está encendido); un proyecto añade, quita o sustituye desde el routes() de su módulo.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ResourceRegistry
{

    /**
     * @var array<string,ResourceContract>
     */
    private static $resources = [];

    /**
     * @var bool
     */
    private static $defaultsLoaded = false;

    /**
     * @param ResourceContract $contract
     * @return void
     * @throws \InvalidArgumentException Si ya hay un recurso con ese nombre: usa replace()
     */
    public static function register(ResourceContract $contract): void
    {
        self::loadDefaults();
        if (array_key_exists($contract->name, self::$resources)) {
            throw new \InvalidArgumentException("El recurso «{$contract->name}» ya está registrado: usa replace() para cambiarlo.");
        }
        self::$resources[$contract->name] = $contract;
    }

    /**
     * @param ResourceContract $contract
     * @return void
     * @throws \InvalidArgumentException Si no hay ningún recurso con ese nombre
     */
    public static function replace(ResourceContract $contract): void
    {
        self::loadDefaults();
        if (!array_key_exists($contract->name, self::$resources)) {
            throw new \InvalidArgumentException("No hay ningún recurso «{$contract->name}» que sustituir.");
        }
        self::$resources[$contract->name] = $contract;
    }

    /**
     * @param string $name
     * @return bool Si existía
     */
    public static function remove(string $name): bool
    {
        self::loadDefaults();
        $existed = array_key_exists($name, self::$resources);
        unset(self::$resources[$name]);
        return $existed;
    }

    /**
     * @param string $name
     * @return ResourceContract|null
     */
    public static function get(string $name): ?ResourceContract
    {
        self::loadDefaults();
        return self::$resources[$name] ?? null;
    }

    /**
     * @return array<string,ResourceContract>
     */
    public static function all(): array
    {
        self::loadDefaults();
        ksort(self::$resources, \SORT_STRING);
        return self::$resources;
    }

    /**
     * Para las pruebas: cambia el registro entero y devuelve el anterior. Con null, vuelve a los de fábrica.
     *
     * @param array<string,ResourceContract>|null $restore
     * @return array<string,ResourceContract>
     */
    public static function swapForTesting(?array $restore = null): array
    {
        self::loadDefaults();
        $previous = self::$resources;
        if ($restore === null) {
            self::$resources = [];
            self::$defaultsLoaded = false;
            self::loadDefaults();
        } else {
            self::$resources = $restore;
        }
        return $previous;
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
        if (class_exists(PublicationsRoutes::class) && PublicationsRoutes::ENABLE) {
            self::$resources['publications'] = self::publications();
        }
    }

    /**
     * Las publicaciones que ve el público, en el idioma actual: el listado público de siempre (_all), que ya filtra
     * estado, fechas, aprobación e idioma. Con paginador: «Cargar más» y la búsqueda por título de las listas por atributo
     * piden a la misma consulta, así que dan los mismos resultados que publications/all/ para el visitante.
     *
     * @return ResourceContract
     */
    private static function publications(): ResourceContract
    {
        return new ResourceContract(
            'publications',
            [
                'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Título de la publicación'],
                'excerpt' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Un resumen corto de la publicación, de unas dos líneas.'],
                'url' => ['type' => ResourceContract::TYPE_URL, 'example' => 'index.html'],
                'image' => ['type' => ResourceContract::TYPE_IMAGE, 'example' => '.pcs/example.svg'],
                'mainImage' => ['type' => ResourceContract::TYPE_IMAGE, 'example' => '.pcs/example.svg'],
                'date' => ['type' => ResourceContract::TYPE_DATE, 'example' => '20/11/2026'],
                'category' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Noticias'],
                'content' => ['type' => ResourceContract::TYPE_HTML, 'example' => '<p>El texto de la publicación, con <strong>negritas</strong> y <a href="index.html">enlaces</a>.</p>'],
                'author' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Ana Pérez'],
            ],
            fn (int $count): array => self::publicationsPage(1, max(1, $count), null),
            [],
            //Las filas [offset, offset + limit) de la misma consulta, por páginas del tamaño del límite: si el desplazamiento
            //cae a mitad de una, se juntan esa y la siguiente (nunca más de 2 × limit filas).
            function (int $offset, int $limit, string $query): array {
                $title = $query !== '' ? $query : null;
                $first = intdiv($offset, $limit) + 1;
                $rows = self::publicationsPage($first, $limit, $title);
                $from = $offset - ($first - 1) * $limit;
                if ($from > 0 && count($rows) === $limit) {
                    $rows = array_merge($rows, self::publicationsPage($first + 1, $limit, $title));
                }
                return array_slice($rows, $from, $limit);
            },
        );
    }

    /**
     * Una página del listado público de publicaciones como filas del recurso; $title null, sin buscar. Cada fila sale del
     * elemento que ya devuelve _all(): ni una consulta por fila (las listas son una ruta pública anónima).
     *
     * @param int $page Desde 1
     * @param int $perPage
     * @param string|null $title
     * @return array<int,array<string,string>>
     */
    private static function publicationsPage(int $page, int $perPage, ?string $title): array
    {
        $rows = [];
        foreach (PublicationsController::_all($page, $perPage, null, null, null, $title)->elements() as $element) {
            if ($element instanceof \stdClass) {
                $rows[] = self::publicationRow($element);
            }
        }
        return $rows;
    }

    /**
     * La fila del recurso `publications`, la de las listas y la de la ficha (publications-single): lee la forma de un
     * elemento de _all() (o publicationItem()), así que el {{url}} de una fila es la dirección de su ficha.
     *
     * @param \stdClass $element
     * @return array<string,string>
     */
    public static function publicationRow(\stdClass $element): array
    {
        $mainImage = self::publicationImage($element->mainImage ?? '');
        $thumbImage = self::publicationImage($element->thumbImage ?? '');
        return [
            'title' => (string) ($element->title ?? ''),
            'excerpt' => (string) ($element->excerptAlt ?? ''),
            'url' => (string) ($element->link ?? ''),
            'image' => $thumbImage !== '' ? $thumbImage : $mainImage,
            'mainImage' => $mainImage,
            'date' => (string) ($element->publicDateFormat ?? ''),
            'category' => (string) ($element->categoryName ?? ''),
            //Sin escapar al pintarse solo en la ficha, con la misma confianza que public/single.
            'content' => (string) ($element->content ?? ''),
            'author' => (string) ($element->authorName ?? ''),
        ];
    }

    /**
     * La publicación de la ficha con la forma de un elemento de _all() (las propiedades que lee publicationRow()), sin
     * consultar: el autor ya lo cargó la ficha para sus datos estructurados. No comprueba visibilidad.
     *
     * @param PublicationMapper $element
     * @return \stdClass
     */
    public static function publicationItem(PublicationMapper $element): \stdClass
    {
        $excerptAlt = $element->excerpt(102);
        $category = $element->category;
        if (!$category instanceof PublicationCategoryMapper && is_numeric($category)) {
            $category = new PublicationCategoryMapper((int) $category);
        }
        return (object) [
            'title' => (string) $element->currentLangData('title'),
            'content' => (string) $element->currentLangData('content'),
            'mainImage' => (string) $element->currentLangData('mainImage'),
            'thumbImage' => (string) $element->currentLangData('thumbImage'),
            //Como el $each de _all(): sin páginas públicas (public_area 'headless' o false) el enlace es vacío (P399).
            'link' => PublicationsPublicController::routeName('single', ['slug' => $element->getSlug()], true),
            'excerptAlt' => mb_strpos($excerptAlt, '...') ? $excerptAlt : $excerptAlt . '...',
            'publicDateFormat' => $element->publicDateFormat(),
            'categoryName' => $category instanceof PublicationCategoryMapper && $category->id !== null ? (string) $category->currentLangData('name') : '',
            'authorName' => $element->authorFullName(),
        ];
    }

    /**
     * @param mixed $image
     * @return string
     */
    private static function publicationImage(mixed $image): string
    {
        $image = is_string($image) ? $image : '';
        return $image !== '' && !str_contains($image, '://') ? baseurl(ltrim($image, '/')) : $image;
    }
}
