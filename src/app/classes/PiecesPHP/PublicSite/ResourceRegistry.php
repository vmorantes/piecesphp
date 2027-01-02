<?php

/**
 * ResourceRegistry.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Config;
use Publications\Controllers\PublicationsController;
use Publications\Controllers\PublicationsPublicController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsRoutes;

/**
 * ResourceRegistry - Los recursos que puede pedir <pcs-list>. El framework registra `publications` (las visibles al
 * público, si el módulo está encendido) y `search`, el buscador de todo el sitio (SiteSearch); un proyecto añade, quita o sustituye desde el routes() de su módulo.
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
     * Las categorías ya leídas en esta petición, por idioma: sus nombres y su orden cambian con él.
     *
     * @var array<string,array<int,string>>
     */
    private static $offeredCategories = [];

    /**
     * El `search` de fábrica cede: un proyecto que registre el suyo se queda con el suyo, y actualizar no lo tumba (ADR 0109).
     *
     * @param ResourceContract $contract
     * @return void
     * @throws \InvalidArgumentException Si ya hay un recurso con ese nombre: usa replace()
     */
    public static function register(ResourceContract $contract): void
    {
        self::loadDefaults();
        if (array_key_exists($contract->name, self::$resources) && self::$resources[$contract->name] !== SiteSearch::contract()) {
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
     * Para las pruebas: cambia el registro entero y devuelve el anterior. Con null, vuelve a los de fábrica. Las categorías
     * se vuelven a leer.
     *
     * @param array<string,ResourceContract>|null $restore
     * @return array<string,ResourceContract>
     */
    public static function swapForTesting(?array $restore = null): array
    {
        self::loadDefaults();
        $previous = self::$resources;
        self::$offeredCategories = [];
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
        self::$resources[SiteSearch::RESOURCE] = SiteSearch::contract();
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
                'dateLong' => ['type' => ResourceContract::TYPE_DATE, 'example' => '20 de noviembre de 2026'],
                'dateISO' => ['type' => ResourceContract::TYPE_DATE, 'example' => '2026-11-20'],
                'category' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Noticias'],
                'content' => ['type' => ResourceContract::TYPE_HTML, 'example' => '<p>El texto de la publicación, con <strong>negritas</strong> y <a href="index.html">enlaces</a>.</p>'],
                'author' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Ana Pérez'],
            ],
            fn (int $count): array => self::publicationsPage(1, max(1, $count), null),
            self::publicationExamples(),
            //Las filas [offset, offset + limit) de la misma consulta, por páginas del tamaño del límite: si el desplazamiento
            //cae a mitad de una, se juntan esa y la siguiente (nunca más de 2 × limit filas).
            function (int $offset, int $limit, string $query, MarkContext $context, array $filters = []): array {
                $title = $query !== '' ? $query : null;
                $category = null;
                $value = $filters['category'] ?? '';
                if ($value !== '') {
                    $category = is_scalar($value) ? self::offeredCategoryID((string) $value) : null;
                    //Null es «sin filtro» en la consulta: lo que no se ofrece daría todas las filas.
                    if ($category === null) {
                        return [];
                    }
                }
                $first = intdiv($offset, $limit) + 1;
                $rows = self::publicationsPage($first, $limit, $title, $category);
                $from = $offset - ($first - 1) * $limit;
                if ($from > 0 && count($rows) === $limit) {
                    $rows = array_merge($rows, self::publicationsPage($first + 1, $limit, $title, $category));
                }
                return array_slice($rows, $from, $limit);
            },
            [
                'category' => [
                    'field' => 'category',
                    'options' => fn (MarkContext $context): array => self::publicationCategories(),
                ],
            ],
        );
    }

    /**
     * Las opciones del filtro por categoría, nombre => nombre: el mismo valor que en la vista previa, así que un botón o un
     * enlace con «Eventos» vale en los dos lados. Dos categorías con el mismo nombre son una sola opción.
     *
     * @return array<int|string,string>
     */
    private static function publicationCategories(): array
    {
        $options = [];
        foreach (self::offeredCategories() as $name) {
            $options[$name] = $name;
        }
        return $options;
    }

    /**
     * La categoría que pide un visitante, por su nombre o por su id, solo si se ofrece. El nombre manda sobre el id, y entre
     * dos categorías con el mismo nombre, la más antigua.
     *
     * @param string $value Ya limpio por SiteLists
     * @return int|null
     */
    private static function offeredCategoryID(string $value): ?int
    {
        $offered = self::offeredCategories();
        //Por la misma limpieza que el valor de la petición: un nombre de más de 100 caracteres llega cortado.
        $cleaner = ResourceContract::estimated('publications', [], []);
        //mb_trim(): el JavaScript de la lista recorta también el espacio duro, y SiteLists no.
        $wanted = mb_trim($value);
        foreach ($offered as $id => $name) {
            if (mb_trim(SiteLists::criteria($cleaner, ['q' => mb_trim($name)])['text'] ?? '') === $wanted) {
                return $id;
            }
        }
        //Como clave y no con (int): «3x», « 3» o «03» darían las filas de la 3.
        return array_key_exists($value, $offered) ? (int) $value : null;
    }

    /**
     * Las categorías que se ofrecen para filtrar, id => nombre en el idioma actual y por nombre; una consulta por petición.
     * La de las publicaciones huérfanas no se ofrece: es interna.
     *
     * @return array<int,string>
     */
    private static function offeredCategories(): array
    {
        $lang = Config::get_lang();
        if (array_key_exists($lang, self::$offeredCategories)) {
            return self::$offeredCategories[$lang];
        }
        $names = [];
        /** @var PublicationCategoryMapper|null $category */
        foreach (PublicationCategoryMapper::all(true) as $category) {
            if ($category !== null && (int) $category->id !== PublicationCategoryMapper::UNCATEGORIZED_ID) {
                $name = (string) $category->currentLangData('name');
                //Un valor vacío es «sin filtro»: esa opción daría todas las filas.
                if (mb_trim($name) !== '') {
                    $names[(int) $category->id] = $name;
                }
            }
        }
        //Por id antes que por nombre: con dos nombres iguales gana siempre la misma.
        ksort($names);
        //Las claves son los ids: solo un orden que las conserve.
        if (class_exists(\Collator::class)) {
            (new \Collator($lang))->asort($names);
        } else {
            asort($names, \SORT_STRING | \SORT_FLAG_CASE);
        }
        self::$offeredCategories[$lang] = $names;
        return $names;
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
                'dateLong' => '18 de diciembre de 2026',
                'dateISO' => '2026-12-18',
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
                'dateLong' => '11 de diciembre de 2026',
                'dateISO' => '2026-12-11',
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
                'dateLong' => '27 de noviembre de 2026',
                'dateISO' => '2026-11-27',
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
                'dateLong' => '13 de noviembre de 2026',
                'dateISO' => '2026-11-13',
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
                'dateLong' => '30 de octubre de 2026',
                'dateISO' => '2026-10-30',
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
                'dateLong' => '16 de octubre de 2026',
                'dateISO' => '2026-10-16',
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
                'dateLong' => '2 de octubre de 2026',
                'dateISO' => '2026-10-02',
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
                'dateLong' => '18 de septiembre de 2026',
                'dateISO' => '2026-09-18',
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
     * @param int|null $category
     * @return array<int,array<string,string>>
     */
    private static function publicationsPage(int $page, int $perPage, ?string $title, ?int $category = null): array
    {
        $rows = [];
        foreach (PublicationsController::_all($page, $perPage, $category, null, null, $title, withItemHTML: false)->elements() as $element) {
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
     * @param string $dateFormatter La clase que escribe dateLong; solo la cambian las pruebas
     * @return array<string,string>
     */
    public static function publicationRow(\stdClass $element, string $dateFormatter = \IntlDateFormatter::class): array
    {
        $date = (string) ($element->publicDateFormat ?? '');
        /** @var \DateTimeInterface|null $publicDate */
        $publicDate = self::publicationDate($element->publicDate ?? null);
        $mainImage = self::publicationImage($element->mainImage ?? '');
        $thumbImage = self::publicationImage($element->thumbImage ?? '');
        return [
            'title' => (string) ($element->title ?? ''),
            'excerpt' => (string) ($element->excerptAlt ?? ''),
            'url' => (string) ($element->link ?? ''),
            'image' => $thumbImage !== '' ? $thumbImage : $mainImage,
            'mainImage' => $mainImage,
            'date' => $date,
            'dateLong' => $publicDate !== null ? self::longDate($publicDate, $dateFormatter) ?? $date : '',
            'dateISO' => $publicDate !== null ? $publicDate->format('Y-m-d') : '',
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
            'publicDate' => $element->publicDate,
            'publicDateFormat' => $element->publicDateFormat(),
            'categoryName' => $category instanceof PublicationCategoryMapper && $category->id !== null ? (string) $category->currentLangData('name') : '',
            'authorName' => $element->authorFullName(),
        ];
    }

    /**
     * La fecha de publicación, tal como está en la base o en el mapper; null si no es una fecha real.
     *
     * @param mixed $value
     * @return \DateTimeInterface|null
     */
    private static function publicationDate(mixed $value): ?\DateTimeInterface
    {
        if ($value instanceof \DateTimeInterface) {
            return (int) $value->format('Y') > 0 ? $value : null;
        }
        //checkdate(): DateTime acepta «0000-00-00» y «2026-02-30», y los corre a otro día.
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: |T|$)/D', $value, $parts) !== 1 || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }
        return new \DateTimeImmutable("{$parts[1]}-{$parts[2]}-{$parts[3]}");
    }

    /**
     * «17 de diciembre de 2026» en el idioma actual; null sin la extensión intl o si falla.
     *
     * @param \DateTimeInterface $date
     * @param string $formatter
     * @return string|null
     */
    private static function longDate(\DateTimeInterface $date, string $formatter): ?string
    {
        if (!class_exists($formatter)) {
            return null;
        }
        try {
            //Con la zona de la propia fecha: con otra, la medianoche cae en el día anterior.
            /** @var \IntlDateFormatter $writer */
            $writer = (new \ReflectionClass($formatter))->newInstance(Config::get_lang(), \IntlDateFormatter::LONG, \IntlDateFormatter::NONE, $date->getTimezone());
            $text = $writer instanceof \IntlDateFormatter ? $writer->format($date) : null;
        } catch (\Throwable) {
            return null;
        }
        return is_string($text) && $text !== '' ? $text : null;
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
