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
            self::publicationExamples(),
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
     * Las filas de ejemplo de `publications`. Viajan en todos los paquetes y en la distribución: nada de nombres reales, y
     * cada imagen tiene que ser un archivo de kit/pcs/, lo único que llega a todos.
     *
     * @return array<int,array<string,string>>
     */
    private static function publicationExamples(): array
    {
        return [
            [
                'title' => 'Abrimos las inscripciones a los talleres del primer semestre',
                'excerpt' => 'Doce talleres gratuitos, en horario de mañana y de tarde. Las plazas se asignan por orden de inscripción.',
                'url' => 'index.html',
                'image' => '.pcs/example-desk.svg',
                'mainImage' => '.pcs/example-desk.svg',
                'date' => '18/12/2026',
                'category' => 'Convocatorias',
                'content' => '<p>Desde hoy es posible inscribirse en los <strong>doce talleres</strong> del primer semestre. Todos son gratuitos y no piden conocimientos previos.</p><h2>Cómo inscribirse</h2><ul><li>Elige un taller y un horario, de mañana o de tarde.</li><li>Entrega el formulario en la recepción.</li><li>Espera la confirmación de tu plaza.</li></ul><p>Las plazas se asignan por orden de inscripción.</p>',
                'author' => 'Ana Pérez',
            ],
            [
                'title' => 'La biblioteca amplía su horario los sábados',
                'excerpt' => 'A partir de enero, la sala de lectura y el préstamo estarán disponibles también los sábados por la tarde.',
                'url' => 'index.html',
                'image' => '.pcs/example-books.svg',
                'mainImage' => '.pcs/example-books.svg',
                'date' => '11/12/2026',
                'category' => 'Servicios',
                'content' => '<p>A partir de enero, la biblioteca abrirá los sábados <strong>de 9:00 a 18:00</strong>. Hasta ahora cerraba al mediodía.</p><p>El nuevo horario incluye la sala de lectura, el préstamo y la devolución de libros. De lunes a viernes no hay cambios.</p>',
                'author' => 'Luis Gómez',
            ],
            [
                'title' => 'Así fue la jornada de puertas abiertas',
                'excerpt' => 'Vecinos de todas las edades recorrieron las instalaciones y conversaron con los equipos de trabajo.',
                'url' => 'index.html',
                'image' => '.pcs/example-people.svg',
                'mainImage' => '.pcs/example-people.svg',
                'date' => '27/11/2026',
                'category' => 'Eventos',
                'content' => '<p>Durante toda la mañana, familias, estudiantes y vecinos recorrieron las instalaciones y conocieron el trabajo de cada equipo.</p><blockquote><p>Venía por una visita corta y me quedé hasta el final.</p></blockquote><p>La jornada terminó con una muestra de los trabajos hechos en los talleres del año.</p>',
                'author' => 'Marta Ruiz',
            ],
            [
                'title' => 'Publicamos el informe anual de actividades',
                'excerpt' => 'El documento resume los programas del año, el uso de los recursos y las metas para el siguiente.',
                'url' => 'index.html',
                'image' => '.pcs/example-desk.svg',
                'mainImage' => '.pcs/example-desk.svg',
                'date' => '13/11/2026',
                'category' => 'Transparencia',
                'content' => '<p>El informe reúne en un solo documento lo que hicimos durante el año, con un lenguaje claro.</p><h2>Qué contiene</h2><ul><li>Los programas y quiénes participaron.</li><li>El uso de los recursos.</li><li>Las metas para el próximo año.</li></ul><p>También hay una copia impresa para consulta en la recepción.</p>',
                'author' => 'Ana Pérez',
            ],
            [
                'title' => 'Un taller de huerta para toda la familia',
                'excerpt' => 'Cuatro sesiones prácticas para sembrar, regar y cosechar en espacios pequeños, con materiales incluidos.',
                'url' => 'index.html',
                'image' => '.pcs/example-garden.svg',
                'mainImage' => '.pcs/example-garden.svg',
                'date' => '30/10/2026',
                'category' => 'Comunidad',
                'content' => '<p>El taller enseña a cultivar hortalizas y plantas aromáticas en macetas, balcones y patios pequeños.</p><ol><li>Preparar la tierra.</li><li>Sembrar y trasplantar.</li><li>Regar y cuidar sin desperdiciar agua.</li><li>Cosechar y volver a empezar.</li></ol><p>Los materiales están incluidos. Los menores asisten con un adulto.</p>',
                'author' => 'Luis Gómez',
            ],
            [
                'title' => 'La sala de lectura reabre renovada',
                'excerpt' => 'Más luz natural, nuevas mesas de estudio y un rincón infantil, tras seis semanas de obras.',
                'url' => 'index.html',
                'image' => '.pcs/example-books.svg',
                'mainImage' => '.pcs/example-books.svg',
                'date' => '16/10/2026',
                'category' => 'Servicios',
                'content' => '<p>Después de seis semanas de obras, la sala de lectura vuelve a abrir con <strong>más luz natural</strong>, mesas de estudio nuevas y un rincón infantil.</p><p>El acceso es ahora a nivel de calle, sin escalones, y hay dos puestos adaptados.</p>',
                'author' => 'Marta Ruiz',
            ],
            [
                'title' => 'Buscamos voluntarios para acompañar a personas mayores',
                'excerpt' => 'Dos horas a la semana bastan para leer, conversar o dar un paseo. Incluye una formación inicial.',
                'url' => 'index.html',
                'image' => '.pcs/example-people.svg',
                'mainImage' => '.pcs/example-people.svg',
                'date' => '02/10/2026',
                'category' => 'Convocatorias',
                'content' => '<p>El programa de acompañamiento busca personas con <strong>dos horas libres a la semana</strong> para leer, conversar o pasear con personas mayores del barrio.</p><p>Antes de empezar hay una formación de una tarde, y un coordinador acompaña a cada voluntario durante el primer mes.</p>',
                'author' => 'Ana Pérez',
            ],
            [
                'title' => 'Cinco hábitos para ahorrar agua en casa',
                'excerpt' => 'Pequeños cambios en la cocina, el baño y el jardín que reducen el consumo desde el primer día.',
                'url' => 'index.html',
                'image' => '.pcs/example-garden.svg',
                'mainImage' => '.pcs/example-garden.svg',
                'date' => '18/09/2026',
                'category' => 'Comunidad',
                'content' => '<p>Ahorrar agua no exige grandes cambios. Estos cinco hábitos se pueden empezar hoy:</p><ul><li>Cerrar el grifo al enjabonarse.</li><li>Llenar la lavadora antes de usarla.</li><li>Reparar los goteos en cuanto aparecen.</li><li>Regar al amanecer o al anochecer.</li><li>Guardar el agua de lavar verduras para las plantas.</li></ul>',
                'author' => 'Luis Gómez',
            ],
        ];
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
