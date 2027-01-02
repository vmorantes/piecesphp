<?php

/**
 * PublicationMapper.php
 */

namespace Publications\Mappers;

use PiecesPHP\Core\BaseHashEncryption;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ActiveRecordModel;
use PiecesPHP\Core\Database\EntityMapperExtensible;
use PiecesPHP\Core\Database\Meta\MetaProperty;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Database\PreferSlugMinter;
use PiecesPHP\Core\Database\ReadableMetaColumn;
use PiecesPHP\Core\StringManipulate;
use PiecesPHP\Core\Utilities\Helpers\StatusLabel;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Publications\Controllers\PublicationsPublicController;
use Publications\Exceptions\DuplicateException;
use Publications\PublicationsLang;
use Spatie\Url\Url as URLManager;
use SystemApprovals\SystemApprovalsRoutes;
use SystemApprovals\Util\SystemApprovalManager;

/**
 * PublicationMapper.
 *
 * @package     Publications\Mappers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 * @property int|null $id
 * @property string|null $preferSlug El id con un sufijo aleatorio, ofuscado (no cifrado) para que la dirección
 *     no sea un número correlativo: se puede deshacer y no oculta el id.
 * @property string $title
 * @property string $content
 * @property string|null $seoDescription
 * @property int|UsersModel $author
 * @property int|PublicationCategoryMapper $category
 * @property string $mainImage
 * @property string $thumbImage
 * @property string $ogImage
 * @property string $folder
 * @property int $visits
 * @property string|\DateTime $publicDate
 * @property string|\DateTime|null $startDate
 * @property string|\DateTime|null $endDate
 * @property string|\DateTime $createdAt
 * @property string|\DateTime $updatedAt
 * @property int|UsersModel $createdBy
 * @property int|UsersModel|null $modifiedBy
 * @property int $status
 * @property int $featured
 * @property \stdClass|string|null $meta
 * @property string $baseLang
 * @property \stdClass|null $langData
 */
class PublicationMapper extends EntityMapperExtensible
{

    use PreferSlugMinter;
    use ReadableMetaColumn;

    /** @var string|null Campo que da nombre: sin él no se acuña slug. */
    const SLUG_NAME_FIELD = 'title';

    protected $fields = [
        'id' => [
            'type' => 'int',
            'primary_key' => true,
        ],
        'preferSlug' => [
            'type' => 'text',
            'null' => true,
        ],
        'title' => [
            'type' => 'varchar',
            'length' => 255,
        ],
        'content' => [
            'type' => 'text',
        ],
        'seoDescription' => [
            'type' => 'text',
            'null' => true,
            'default' => '',
        ],
        'author' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'human_readable_reference_field' => 'username',
            'mapper' => UsersModel::class,
        ],
        'category' => [
            'type' => 'int',
            'reference_table' => PublicationCategoryMapper::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'human_readable_reference_field' => 'id',
            'mapper' => PublicationCategoryMapper::class,
        ],
        'mainImage' => [
            'type' => 'text',
        ],
        'thumbImage' => [
            'type' => 'text',
        ],
        'ogImage' => [
            'type' => 'text',
        ],
        'folder' => [
            'type' => 'text',
        ],
        'visits' => [
            'type' => 'int',
        ],
        'publicDate' => [
            'type' => 'datetime',
            'default' => 'timestamp',
        ],
        'startDate' => [
            'type' => 'datetime',
            'null' => true,
        ],
        'endDate' => [
            'type' => 'datetime',
            'null' => true,
        ],
        'createdAt' => [
            'type' => 'datetime',
            'default' => 'timestamp',
        ],
        'updatedAt' => [
            'type' => 'datetime',
            'null' => true,
        ],
        'createdBy' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'human_readable_reference_field' => 'username',
            'mapper' => UsersModel::class,
        ],
        'modifiedBy' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'human_readable_reference_field' => 'username',
            'mapper' => UsersModel::class,
            'null' => true,
        ],
        'status' => [
            'type' => 'int',
            'default' => self::ACTIVE,
        ],
        'featured' => [
            'type' => 'int',
            'default' => self::UNFEATURED,
        ],
        'meta' => [
            'type' => 'json',
            'null' => true,
            'default' => null,
        ],
    ];

    const ACTIVE = 1;
    const INACTIVE = 0;
    const DRAFT = 2;

    const STATUSES = [
        self::ACTIVE => 'Activo',
        self::INACTIVE => 'Inactivo',
        self::DRAFT => 'Borrador',
    ];

    const VISIBILITY_VISIBLE = 1;
    const VISIBILITY_DRAFT = 0;
    const VISIBILITY_SCHEDULED = 2;
    const VISIBILITY_INACTIVE = 3;

    const VISIBILITIES = [
        self::VISIBILITY_VISIBLE => 'Publicado',
        self::VISIBILITY_DRAFT => 'Borrador',
        self::VISIBILITY_SCHEDULED => 'Programado',
        self::VISIBILITY_INACTIVE => 'Desactivado',
    ];

    const VISIBILITIES_COLORS = [
        self::VISIBILITY_VISIBLE => StatusLabel::POSITIVE,
        self::VISIBILITY_DRAFT => StatusLabel::WARNING,
        self::VISIBILITY_SCHEDULED => StatusLabel::INFO,
        self::VISIBILITY_INACTIVE => StatusLabel::NEGATIVE,
    ];

    const FEATURED = 1;
    const UNFEATURED = 0;

    const CAN_DELETE_ALL = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];

    const CAN_EDIT_ALL = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];

    const CAN_VIEW_ALL = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];

    //Los que pueden editar publicaciones (publications-admin-actions-add, P207).
    const CAN_VIEW_DRAFT = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
        UsersModel::TYPE_USER_COMUNICACIONES,
        UsersModel::TYPE_USER_INSTITUCIONAL,
    ];

    const TABLE = 'publications_elements';
    const VIEW_ACTIVE_DATE = 'publications_active_date_elements';
    const LANG_GROUP = PublicationsLang::LANG_GROUP;
    const ORDER_BY_PREFERENCE = [
        '`featured` DESC',
        '`publicDate` DESC',
        '`title` ASC',
        '`category` ASC',
        '`startDate` ASC',
        '`endDate` ASC',
    ];
    const WITH_ATTACHMENTS = true;

    /**
     * Propiedades que no necesitan multi-idioma
     * Si está vacía se llenará automáticamente con los campos no incluidos en $translatableProperties
     * @var string[]
     */
    protected $noTranslatableProperties = [];

    /**
     * Propiedades necesitan multi-idioma
     *
     * @var string[]
     */
    protected $translatableProperties = [
        'title',
        'content',
        'seoDescription',
        'mainImage',
        'thumbImage',
        'ogImage',
    ];

    /**
     * @var string
     */
    protected $table = self::TABLE;

    /**
     * @param int $value
     * @param string $fieldCompare
     * @return static
     */
    public function __construct(?int $value = null, string $fieldCompare = 'primary_key')
    {

        $this->addMetaProperty(new MetaProperty(MetaProperty::TYPE_JSON, new \stdClass, true), 'langData');
        $this->addMetaProperty(new MetaProperty(MetaProperty::TYPE_TEXT, Config::get_default_lang(), true), 'baseLang');
        parent::__construct($value, $fieldCompare);

        //Definición de campos no traducibles en caso de que estén vacíos
        $fields = array_keys($this->fields);
        if (count($this->noTranslatableProperties) == 0) {
            foreach ($fields as $fieldName) {
                if (!in_array($fieldName, $this->translatableProperties) && $this->metaColumnName !== $fieldName) {
                    $this->noTranslatableProperties[] = $fieldName;
                }
            }
        }
    }

    /**
     * @param int $maxLength
     * @return string
     */
    public function excerptTitle(int $maxLength = 300)
    {
        return self::excerptOf(strip_tags($this->currentLangData('title')), $maxLength);
    }

    /**
     * @param int $maxLength
     * @return string
     */
    public function excerpt(int $maxLength = 300)
    {
        return self::excerptOf(strip_tags($this->currentLangData('content')), $maxLength);
    }

    /**
     * Un texto hasta $maxLength, con sus puntos suspensivos, sin cortar una palabra; una que no cabe entera, sí.
     *
     * @param string $content
     * @param int $maxLength
     * @return string
     */
    private static function excerptOf(string $content, int $maxLength): string
    {
        if (mb_strlen($content) <= $maxLength) {
            return $content;
        }
        $length = $maxLength >= 6 ? $maxLength - 3 : $maxLength;
        $excerpt = mb_substr($content, 0, $length);
        $rest = mb_substr($content, $length, 32);
        //Una entidad partida por el corte no dice nada: se queda entera al otro lado.
        if (preg_match('/&#?\w*$/Du', $excerpt, $half) === 1 && preg_match('/^#?\w*;/u', $rest) === 1) {
            $excerpt = substr($excerpt, 0, -strlen($half[0]));
            $rest = $half[0] . $rest;
        }
        //El editor escribe &nbsp; entre palabras. Si lo que sigue es un blanco, la última ya está entera.
        $blank = '(?:\s|&nbsp;|&#160;)';
        if (preg_match("/^{$blank}/u", $rest) !== 1) {
            $whole = (string) preg_replace("/{$blank}++(?:(?!{$blank})\S)*+$/Du", '', $excerpt);
            $excerpt = trim($whole) !== '' ? $whole : $excerpt;
        }
        return rtrim($excerpt) . '...';
    }

    /**
     * @param bool $onlyCurrentLang
     * @param bool $asMapper
     * @return AttachmentPublicationMapper[]
     */
    public function getAttachments(bool $onlyCurrentLang = false, bool $asMapper = false)
    {
        $attachments = AttachmentPublicationMapper::allBy('publication', $this->id, $asMapper, $onlyCurrentLang);
        return $attachments;
    }

    /**
     * @param string $lang
     * @param bool $asMapper
     * @return AttachmentPublicationMapper[]
     */
    public function getAttachmentsByLang(string $lang, bool $asMapper = false)
    {
        $attachments = AttachmentPublicationMapper::allBy('publication', $this->id, $asMapper, false, $lang);
        return $attachments;
    }

    /**
     * @return string
     */
    public function authorFullName()
    {
        $author = $this->author;

        if (!is_object($author)) {
            $this->author = new UsersModel($author);
            $author = $this->author;
        }

        return $author->getFullName();
    }

    /**
     * @return string
     */
    public function createdByFullName()
    {
        $createdBy = $this->createdBy;

        if (!is_object($createdBy)) {
            $this->createdBy = new UsersModel($createdBy);
            $createdBy = $this->createdBy;
        }

        return $createdBy->getFullName();
    }

    /**
     * @return string|null
     */
    public function modifiedByFullName()
    {
        $modifiedBy = $this->modifiedBy;

        if (!is_object($modifiedBy) && $modifiedBy !== null) {
            $this->modifiedBy = new UsersModel($modifiedBy);
            $modifiedBy = $this->modifiedBy;
        }

        return $modifiedBy !== null ? $modifiedBy->getFullName() : null;
    }

    /**
     * Suma una visita: la suma la base y solo cambia esa columna, así que dos visitas a la vez cuentan las dos.
     * No es una edición: no pasa por update(), ni mueve la fecha de modificación, ni avisa a las aprobaciones.
     *
     * @return static
     */
    public function addVisit()
    {
        $database = $this->id !== null ? $this->getModel()->getDatabase() : null;
        if ($database !== null) {
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION; el valor nuevo sale de releerlo.
            $database->prepare('UPDATE `' . self::TABLE . '` SET visits = visits + 1 WHERE id = ?')->execute([$this->id]);
            $statement = $database->prepare('SELECT visits FROM `' . self::TABLE . '` WHERE id = ?');
            //RETORNO-IGNORADO: ídem.
            $statement->execute([$this->id]);
            $visits = $statement->fetchColumn();
            if ($visits !== false) {
                $this->visits = (int) $visits;
                //Y en la instantánea: si no, el siguiente update() de este objeto daría la columna por cambiada y la reescribiría.
                if (is_array($this->rowSnapshot)) {
                    $this->refreshRowSnapshot(['visits' => (int) $visits]);
                }
            }
        }
        return $this;
    }

    /**
     * Verifica si ya está disponible según startDate y endDate
     * @return string
     */
    public function isActiveByDates()
    {
        $active = true;
        $now = \DateTime::createFromFormat('Y-m-d H:i:s', date('Y-m-d H:i:00'));

        if ($this->startDate !== null) {
            $active = $active && $this->startDate <= $now;
        }

        if ($this->endDate !== null) {
            $active = $active && $this->endDate > $now;
        }

        return $active;
    }

    /**
     * @return bool
     */
    public function isFeatured()
    {
        return $this->featured == self::FEATURED;
    }

    /**
     * @return bool
     */
    public function isDraft()
    {
        return $this->status == self::DRAFT;
    }

    /**
     * Quién ve lo que NO es público (borrador, programado, sin aprobar): quien ve borradores y, si no puede verlo
     * todo, solo lo de su organización (la del creador; con el módulo de organizaciones encendido); sin ella, nada. Quien aprueba de todas (CAN_APPROVAL_ALL) ve
     * además lo que espera su aprobación. Es la regla de la vista individual, de la API y de los archivos: el slug y
     * el id se pueden fabricar, así que ninguna salida puede ser más generosa que el listado (pendientes.md 380-382).
     *
     * @param PublicationMapper $element
     * @param \PiecesPHP\UserSystem\UserDataPackage|null $user
     * @param bool $pendingApproval Si lo que se pide es activo y en fecha, a falta de aprobación (P25)
     * @return bool
     */
    public static function canBePreviewedBy(PublicationMapper $element, ?\PiecesPHP\UserSystem\UserDataPackage $user, bool $pendingApproval = false): bool
    {
        if ($user === null || !in_array((int) $user->type, self::CAN_VIEW_DRAFT)) {
            return false;
        }
        if (in_array((int) $user->type, self::CAN_VIEW_ALL)) {
            return true;
        }
        if ($pendingApproval && in_array((int) $user->type, \SystemApprovals\Mappers\SystemApprovalsMapper::CAN_APPROVAL_ALL)) {
            return true;
        }
        //Con Organizaciones apagado la organización no acota (P384 a): basta el permiso de borradores.
        if (!\Organizations\OrganizationsRoutes::enabled()) {
            return true;
        }
        $own = $user->organization;
        if ($own === null) {
            return false;
        }
        $creator = $element->createdBy instanceof UsersModel ? $element->createdBy : new UsersModel((int) $element->createdBy);
        return $creator->organization !== null && (int) $creator->organization === (int) $own;
    }

    //Las columnas que lee isVisibleToPublic(), incluidos los métodos que llama: un campo nuevo en la regla va también aquí.
    const PUBLIC_VISIBILITY_FIELDS = ['id', 'status', 'startDate', 'endDate'];

    /**
     * Si la ve un visitante sin permiso de borradores: existe, está activa, está en fecha y está aprobada.
     *
     * @return bool
     */
    public function isVisibleToPublic(): bool
    {
        //Lo usan singleView() y el validador de la carpeta de subidas: relajarlo aquí los relaja a los dos.
        //La aprobación va la última (P25): solo se consulta la base si lo demás ya se cumple.
        return $this->id !== null && $this->status == self::ACTIVE && $this->isActiveByDates() && $this->isApprovedForPublic();
    }

    /**
     * Si una lectura de la vista pública suma visita: solo lo que ve el público.
     * La vista previa de un borrador, una programada o una pendiente de aprobación no cuenta.
     *
     * @return bool
     */
    public function countsVisits(): bool
    {
        return $this->isVisibleToPublic();
    }

    /**
     * Con SystemApprovals activo y un manejador para publicaciones, si su aprobación está APPROVED; sin ellos, true.
     *
     * @return bool
     */
    public function isApprovedForPublic(): bool
    {
        $manager = SystemApprovalManager::getInstance();
        if (!SystemApprovalsRoutes::enabled() || $manager->getHandler(self::TABLE) === null) {
            return true;
        }
        return $manager->isApproved(self::class, $this->id);
    }

    /**
     * @param string $format
     * @param array $replaceTemplate Para remplazar contenido dentro del formato, el array debe ser ['VALOR_A_REEMPLAZAR' => 'VALOR_DE_REEMPLAZO']
     * @return string
     */
    public function publicDateFormat(?string $format = null, array $replaceTemplate = [])
    {
        $format = is_string($format) ? $format : get_default_format_date();
        $formated = localeDateFormat($format, $this->publicDate, $replaceTemplate);
        return $formated;
    }

    /**
     * @param string $format
     * @param array $replaceTemplate Para remplazar contenido dentro del formato, el array debe ser ['VALOR_A_REEMPLAZAR' => 'VALOR_DE_REEMPLAZO']
     * @return string
     */
    public function createdAtFormat(?string $format = null, array $replaceTemplate = [])
    {
        $format = is_string($format) ? $format : get_default_format_date();
        $formated = localeDateFormat($format, $this->createdAt, $replaceTemplate);
        return $formated;
    }

    /**
     * @param string $format
     * @param array $replaceTemplate Para remplazar contenido dentro del formato, el array debe ser ['VALOR_A_REEMPLAZAR' => 'VALOR_DE_REEMPLAZO']
     * @return string|null
     */
    public function updatedAtFormat(?string $format = null, array $replaceTemplate = [])
    {
        $format = is_string($format) ? $format : get_default_format_date();
        $formated = $this->updatedAt instanceof \DateTime ? localeDateFormat($format, $this->updatedAt, $replaceTemplate) : null;
        return $formated;
    }

    /**
     * @param string $format
     * @param array $replaceTemplate Para remplazar contenido dentro del formato, el array debe ser ['VALOR_A_REEMPLAZAR' => 'VALOR_DE_REEMPLAZO']
     * @return string|null
     */
    public function startDateFormat(?string $format = null, array $replaceTemplate = [])
    {
        $format = is_string($format) ? $format : get_default_format_date();
        $formated = $this->startDate instanceof \DateTime ? localeDateFormat($format, $this->startDate, $replaceTemplate) : null;
        return $formated;
    }

    /**
     * @param string $format
     * @param array $replaceTemplate Para remplazar contenido dentro del formato, el array debe ser ['VALOR_A_REEMPLAZAR' => 'VALOR_DE_REEMPLAZO']
     * @return string|null
     */
    public function endDateFormat(?string $format = null, array $replaceTemplate = [])
    {
        $format = is_string($format) ? $format : get_default_format_date();
        $formated = $this->endDate instanceof \DateTime ? localeDateFormat($format, $this->endDate, $replaceTemplate) : null;
        return $formated;
    }

    /**
     * @param bool $includeCurrentLang
     * @return string[]
     */
    public function getURLAlternatives(bool $includeCurrentLang = false)
    {

        $currentLang = Config::get_lang();
        $allowedLangs = Config::get_allowed_langs();
        $urls = [];

        foreach ($allowedLangs as $lang) {
            $existOnLang = $this->hasLang($lang);
            if ($existOnLang) {
                $isSameLang = $lang == $currentLang;
                if (!$isSameLang || $includeCurrentLang) {
                    //En modo headless la página de detalle no existe: sin URL por idioma.
                    $url = PublicationsPublicController::routeName('single', ['slug' => $this->getSlug($lang)], true);
                    if ($url === '') {
                        continue;
                    }
                    if (get_config('lang_by_cookie') === true) {
                        $url = URLManager::fromString($url)->withQueryParameter('i18n', $lang)->__toString();
                    } else {
                        $url = convert_lang_url($url, $currentLang, $lang);
                    }
                    $urls[$lang] = $url;
                }
            }
        }

        return $urls;

    }

    /**
     * Devuelve el slug
     *
     * @param string $lang
     * @return string
     */
    public function getSlug(?string $lang = null)
    {
        return self::elementFriendlySlug($this, $lang);
    }

    /**
     * @inheritDoc
     */
    public function save()
    {
        $categoryID = is_object($this->category) ? $this->category->id : $this->category;
        $categoryID ??= -1;
        if (self::existsByTitle($this->title, $categoryID, -1)) {
            throw new DuplicateException(__(self::LANG_GROUP, 'Ya existe la publicación.'));
        }

        $this->createdAt = new \DateTime();
        $this->createdBy = getLoggedFrameworkUserOrFail()->id;
        $saveResult = parent::save();

        if ($saveResult) {
            $idInserted = $this->getInsertIDOnSave();
            if ($idInserted !== null) {
                $this->id = $idInserted;
                $this->preferSlug = self::getEncryptIDForSlug($idInserted);
                $this->update(true);
            }
        }

        return $saveResult;

    }

    /**
     * @param bool $noDateUpdate
     * @inheritDoc
     */
    public function update(bool $noDateUpdate = false)
    {
        $categoryID = is_object($this->category) ? $this->category->id : $this->category;
        $categoryID ??= -1;
        if (self::existsByTitle($this->title, $categoryID, $this->id)) {
            throw new DuplicateException(__(self::LANG_GROUP, 'Ya existe la publicación.'));
        }
        if (!$noDateUpdate) {
            $this->modifiedBy = getLoggedFrameworkUserOrFail()->id;
            $this->updatedAt = new \DateTime();
        }
        return parent::update();
    }

    /**
     * Asigna datos a una propiedad para múltiples idiomas.
     *
     * Este método itera sobre un arreglo de idiomas y llama a setLangData para cada idioma,
     * permitiendo la asignación de datos específicos para cada uno.
     * Se asegura de que solo se asignen datos si el idioma está presente en el arreglo de datos.
     *
     * @param string $name El nombre de la propiedad a la que se asignarán los datos.
     * @param array<string,mixed> $data Un arreglo asociativo donde la clave es el idioma y el valor es el dato a asignar.
     * @param string[] $langs Un arreglo de idiomas para los cuales se asignarán los datos.
     */
    public function addDataManyLangs(string $name, array $data, array $langs)
    {
        foreach ($langs as $lang) {
            if (is_string($lang) && array_key_exists($lang, $data)) {
                $this->setLangData($lang, $name, $data[$lang]);
            }
        }
    }

    /**
     * Define una propiedad que está habilitada en multi-idioma en un idioma en específico
     * @param string $lang
     * @param string $property
     * @param mixed $data
     * @return static
     */
    public function setLangData(string $lang, string $property, $data)
    {

        $translatables = $this->translatableProperties;
        $noTranslatables = $this->noTranslatableProperties;
        $baseLang = $this->baseLang;

        if (in_array($property, $translatables)) {

            if ($lang !== $baseLang) {

                if (!isset($this->langData->$lang)) {
                    $this->langData->$lang = new \stdClass;
                }

                $this->langData->$lang->$property = $data;

            } else {
                $this->$property = $data;
            }

        } elseif (in_array($property, $noTranslatables)) {
            $this->$property = $data;
        }

        return $this;
    }

    /**
     * Obtiene una propiedad que está habilitada en multi-idioma en un idioma en específico o
     * el valor de la propiedad por defecto
     * @param string $lang
     * @param string $property
     * @param bool $defaultOnEmpty
     * @param mixed $returnOnEmpty
     * @return mixed
     * Si la propiedad no existe se devolerá null
     * Si $defaultOnEmpty está en true, cuando no exista en el idioma seleccionado se tomará de las propiedades principales
     * Si $defaultOnEmpty está en false, cuando no exista en el idioma seleccionado se devolverá $returnOnEmpty
     */
    public function getLangData(string $lang, string $property, bool $defaultOnEmpty = true, $returnOnEmpty = '')
    {

        $baseLang = $this->baseLang;

        if (isset($this->langData->$lang) && isset($this->langData->$lang->$property)) {

            $value = $this->langData->$lang->$property;

            //Si para una propiedad se quiere un compartamiento particular en su obtención
            //puede definírsele aquí
            $specialBehaviour = [
                'SAMPLE_FIELD' => function ($value) {
                    return $value;
                },
            ];

            return array_key_exists($property, $specialBehaviour) ? ($specialBehaviour[$property])($value) : $value;

        } elseif ($defaultOnEmpty || $lang === $baseLang) {

            $propertiesExpected = array_merge($this->noTranslatableProperties, $this->translatableProperties);

            if (in_array($property, $propertiesExpected)) {

                $value = $this->$property;

                //Si para una propiedad se quiere un compartamiento particular en su obtención
                //puede definírsele aquí
                $specialBehaviour = [
                    'SAMPLE_FIELD' => function ($value) {
                        return $value;
                    },
                ];

                return array_key_exists($property, $specialBehaviour) ? ($specialBehaviour[$property])($value) : $value;

            }

            return null;

        } else {

            return $returnOnEmpty;

        }

    }

    /**
     * @param string $property
     * @return mixed
     */
    public function currentLangData(string $property)
    {
        $lang = Config::get_lang();
        return $this->getLangData($lang, $property);
    }

    /**
     * Verifica si existe un idioma en los datos del elemento
     * @param string $lang
     * @return bool
     */
    public function hasLang(string $lang)
    {
        $baseLang = $this->baseLang;
        $langData = $this->langData;
        $hasLangData = isset($langData->$lang);
        return $baseLang === $lang || $hasLangData;
    }

    /**
     * Devuelve los campos que no son traducibles
     *
     * @return string[]
     */
    public function getNoTranslatableProperties()
    {
        return $this->noTranslatableProperties;
    }

    /**
     * Devuelve los campos que son traducibles
     *
     * @return string[]
     */
    public function getTranslatableProperties()
    {
        return $this->translatableProperties;
    }

    /**
     * Campos extra:
     *  - idPadding
     *  - categoryName
     *  - authorUser (en desuso hasta la 11.0.0: el nombre visible, ya no el usuario de acceso)
     *  - authorName
     *  - featuredDisplay
     *  - statusText
     *  - isActiveByDate
     *  - visibility
     *  - visibilityText
     *  - publicDateFormat
     *  - startDateFormat
     *  - endDateFormat
     *  - organizationID
     *  - baseLang
     * @return string[]
     */
    protected static function fieldsToSelect(?string $formatDate = null)
    {

        $formatDate ??= get_default_format_date(null, true);
        $mapper = (new PublicationMapper);
        $model = $mapper->getModel();
        $table = $model->getTable();

        $tableView = self::VIEW_ACTIVE_DATE;
        $tableCategory = PublicationCategoryMapper::TABLE;
        $tableUser = UsersModel::TABLE;

        $authorSecondName = "IF({$tableUser}.secondname IS NOT NULL, CONCAT(' ', {$tableUser}.secondname), '')";
        $authorSecondLastName = "IF({$tableUser}.secondLastname IS NOT NULL, CONCAT(' ', {$tableUser}.secondLastname), '')";
        $authorFullname = "TRIM(CONCAT(TRIM(CONCAT({$tableUser}.firstname, {$authorSecondName})), ' ', TRIM(CONCAT({$tableUser}.firstLastname, {$authorSecondLastName}))))";

        //Usuario-Organización
        $organizationID = "(SELECT {$tableUser}.organization FROM {$tableUser} WHERE {$tableUser}.id = {$table}.createdBy)";

        //Otros
        $currentLang = Config::get_lang();

        $categoryNameCurrentLang = PublicationCategoryMapper::fieldCurrentLangForSQL('name');
        $categoryNameSubQuery = "SELECT $categoryNameCurrentLang FROM {$tableCategory} WHERE {$tableCategory}.id = {$table}.category";

        //Literal hexadecimal: la etiqueta es del SERVIDOR, pero editable por traducción dinámica (ADR 0009, T2 de #040).
        $statusesJSON = json_encode((object) self::statuses(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        $visibilitiesJSON = json_encode((object) self::visibilities(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        $yesText = __(self::LANG_GROUP, 'Sí');
        $noText = __(self::LANG_GROUP, 'No');

        $isActiveByDate = "(SELECT COUNT({$tableView}.id) > 0 FROM {$tableView} WHERE {$tableView}.id = {$table}.id)";

        $statusActive = self::ACTIVE;
        $statusInactive = self::INACTIVE;
        $visibilitiyVisible = self::VISIBILITY_VISIBLE;
        $visibilitiyInvisible = self::VISIBILITY_DRAFT;
        $visibilitiySchedule = self::VISIBILITY_SCHEDULED;
        $visibilitiyInactive = self::VISIBILITY_INACTIVE;

        $visibilityConditions = "IF(
            {$isActiveByDate},
            IF(
                {$statusActive} = {$table}.status,
                {$visibilitiyVisible},
                {$visibilitiyInvisible}
            ),
            IF(
                {$statusActive} = {$table}.status,
                {$visibilitiySchedule},
                {$visibilitiyInvisible}
            )
        )";
        $visibilityConditions = "IF({$statusInactive} = {$table}.status, {$visibilitiyInactive}, {$visibilityConditions})";

        $fields = [
            "LPAD({$table}.id, GREATEST(5, CHAR_LENGTH({$table}.id)), '0') AS idPadding",
            "({$categoryNameSubQuery}) AS categoryName",
            "(SELECT {$authorFullname} FROM {$tableUser} WHERE {$tableUser}.id = {$table}.author) AS authorUser",
            //El nombre visible, como el fullname de UsersModel: el listado del panel no enseña el usuario de acceso.
            "(SELECT {$authorFullname} FROM {$tableUser} WHERE {$tableUser}.id = {$table}.author) AS authorName",
            "IF({$table}.featured, '{$yesText}', '{$noText}') AS featuredDisplay",
            "JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($statusesJSON) . ", CONCAT('$.', {$table}.status))) AS statusText",
            "{$isActiveByDate} AS isActiveByDate",
            "$visibilityConditions AS visibility",
            "JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($visibilitiesJSON) . ", CONCAT('$.', $visibilityConditions))) AS visibilityText",
            "DATE_FORMAT({$table}.publicDate, '{$formatDate}') AS publicDateFormat",
            "IF({$table}.startDate IS NOT NULL, DATE_FORMAT({$table}.startDate, '{$formatDate}'), '-') AS startDateFormat",
            "IF({$table}.endDate IS NOT NULL, DATE_FORMAT({$table}.endDate, '{$formatDate}'), '-') AS endDateFormat",
            "{$organizationID} AS organizationID",
            self::baseLangForSQL() . ' AS baseLang',
            "{$table}.meta",
        ];

        //Multi-idioma
        $noTranslatables = $mapper->getNoTranslatableProperties();
        foreach ($noTranslatables as $field) {
            $fields[] = "{$table}.{$field}";
        }
        $translatables = $mapper->getTranslatableProperties();
        $specialBehaviour = [
            'FIELD_NAME' => function ($fieldName) {
                return $fieldName;
            },
        ];
        foreach ($translatables as $fieldToLang) {
            if (!array_key_exists($fieldToLang, $specialBehaviour)) {
                $normalField = "{$table}.{$fieldToLang}";
                $baseLang = self::baseLangForSQL();
                $langField = "JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.langData.{$currentLang}.{$fieldToLang}'))";
                $langFieldCondition = "IF({$langField} IS NOT NULL, {$langField}, {$normalField})";
                $fields[] = "IF('{$currentLang}' = {$baseLang}, {$normalField}, {$langFieldCondition}) AS `{$fieldToLang}`";
            } else {
                $fields[] = ($specialBehaviour[$fieldToLang])($fieldToLang);
            }
        }
        return $fields;
    }

    /**
     * @param string $fieldName
     * @return string
     */
    public static function fieldCurrentLangForSQL(string $fieldName)
    {

        $table = self::TABLE;

        $currentLang = Config::get_lang();

        $fieldSQL = '';

        $jsonExtractFieldConditional = "JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.langData.{$currentLang}.{$fieldName}'))";
        $baseLangField = self::baseLangForSQL();
        $fieldSQL = "IF({$baseLangField} = '{$currentLang}', {$table}.{$fieldName}, {$jsonExtractFieldConditional})";

        return $fieldSQL;

    }

    /**
     * Devuelve el nombre amigable del elemento
     *
     * @param \stdClass|PublicationMapper|int $elementOrID
     * @param string $lang
     * @return string
     */
    public static function elementFriendlySlug($elementOrID, ?string $lang = null)
    {
        $slug = '';

        if ($elementOrID instanceof \stdClass) {
            if (isset($elementOrID->id) && Validator::isInteger($elementOrID->id)) {
                $elementOrID = (int) $elementOrID->id;
            }
        }

        if (is_int($elementOrID)) {

            $elementOrID = self::getBy($elementOrID, 'id', true);

        }

        if ($elementOrID instanceof PublicationMapper && $elementOrID->id !== null) {

            $uniqid = $elementOrID->preferSlug ?? self::getEncryptIDForSlug($elementOrID->id);
            $title = StringManipulate::friendlyURLString($lang === null ? $elementOrID->currentLangData('title') : $elementOrID->getLangData($lang, 'title'));

            $slug = "{$title}-{$uniqid}";

        }

        return $slug;
    }

    /**
     * Devuelve el ID desde el Slug válido, de lo contrario devuelve null
     *
     * @param string $slug
     * @return int|null
     */
    public static function extractIDFromSlug(string $slug)
    {
        $slug = explode('-', $slug);
        $slug = is_array($slug) && count($slug) > 1 ? $slug[count($slug) - 1] : null;
        $slug = $slug !== null ? BaseHashEncryption::deobfuscate(strtr($slug, '._', '-_'), self::TABLE) : null;
        $slug = $slug !== null ? explode('-', $slug) : null;
        $slugID = is_array($slug) && count($slug) === 2 ? $slug[0] : null;
        $slugID = Validator::isInteger($slugID) ? (int) $slugID : null;
        return $slugID;
    }

    /**
     * Devuelve el ID encriptado para generar un Slug
     *
     * @return string
     */
    public static function getEncryptIDForSlug(int $id)
    {
        $uniqid = mb_strtolower(str_replace(['.', '-'], '', uniqid()));
        $uniqid = strtr(BaseHashEncryption::obfuscate("{$id}-{$uniqid}", self::TABLE), '-_', '._');
        return $uniqid;
    }

    /**
     * @return array
     */
    public static function statuses()
    {
        $options = [];
        foreach (self::STATUSES as $value => $text) {
            $options[$value] = __(self::LANG_GROUP, $text);
        }
        return $options;
    }

    /**
     * @return array
     */
    public static function visibilities()
    {
        $options = [];
        foreach (self::VISIBILITIES as $value => $text) {
            $options[$value] = __(self::LANG_GROUP, $text);
        }
        return $options;
    }

    /**
     * @param int $categoryID
     * @param bool $onlyActives
     * @return int
     */
    public static function countByCategory(int $categoryID, bool $onlyActives = true)
    {
        $model = self::model();
        $statusActive = self::ACTIVE;
        $selectFields = [
            'COUNT(id) AS total',
        ];
        $model->select($selectFields);
        if ($onlyActives) {
            $model->where("category = {$categoryID} AND status = {$statusActive}");
        } else {
            $model->where("category = {$categoryID}");
        }
        $model->execute();
        $result = $model->result();
        $result = !empty($result) ? (int) $result[0]->total : 0;
        return $result;
    }

    /**
     * @param bool $asMapper
     *
     * @return static[]|array
     */
    public static function all(bool $asMapper = false)
    {
        $model = self::model();

        $selectFields = [];

        $model->select($selectFields);

        $model->execute();

        $result = $model->result();
        $result = is_array($result) ? $result : [];

        if ($asMapper) {
            foreach ($result as $key => $value) {
                $result[$key] = self::objectToMapper($value);
            }
        }

        return $result;
    }

    /**
     * @param string $column
     * @param int $value
     * @param bool $asMapper
     *
     * @return static[]|array
     */
    public static function allBy(string $column, $value, bool $asMapper = false)
    {
        $model = self::model();

        $model->select()->where([
            $column => $value,
        ])->execute();

        $result = $model->result();
        $result = is_array($result) ? $result : [];

        if ($asMapper) {
            foreach ($result as $key => $value) {
                $result[$key] = self::objectToMapper($value);
            }
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @param string $column
     * @param boolean $as_mapper
     * @return ($as_mapper is true ? static : \stdClass)|null
     */
    public static function getBy($value, string $column = 'id', bool $as_mapper = false)
    {
        $model = self::model();

        $where = [
            $column => $value,
        ];

        $model->select()->where($where);

        $model->execute();

        $result = $model->result();

        $result = !empty($result) ? $result[0] : null;

        if (!is_null($result) && $as_mapper) {
            $result = self::objectToMapper($result);
        }

        return $result;
    }

    /**
     * @param bool $asMapper
     * @param bool $onlyActives
     * @return ($asMapper is true ? static : \stdClass)|null
     */
    public static function lastModifiedElement(bool $asMapper = false, bool $onlyActives = false)
    {
        $table = self::TABLE;
        $model = self::model();

        $selectFields = [];

        $model->select($selectFields);

        $model->orderBy("{$table}.updatedAt DESC, {$table}.createdAt DESC");

        $whereString = null;
        $where = [];
        $and = 'AND';

        if ($onlyActives) {

            $now = \DateTime::createFromFormat('Y-m-d H:i:s', date('Y-m-d H:i:00'));
            $now = $now->getTimestamp();
            $unixNowDate = "FROM_UNIXTIME({$now})";
            $startDateSQL = "{$table}.startDate";
            $endDateSQL = "{$table}.endDate";

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$startDateSQL} <= {$unixNowDate} OR {$table}.startDate IS NULL";
            $where[] = "{$beforeOperator} ({$critery})";

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$endDateSQL} > {$unixNowDate} OR {$table}.endDate IS NULL";
            $where[] = "{$beforeOperator} ({$critery})";

            $statusActive = self::ACTIVE;
            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.status = {$statusActive}";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        if (!empty($where)) {
            $whereString = implode(' ', $where);
        }

        if ($whereString !== null) {
            $model->where($whereString);
        }

        $model->execute(false, 1, 1);

        $result = $model->result();
        $result = !empty($result) ? $result[0] : null;

        if ($asMapper && $result !== null) {
            $result = self::objectToMapper($result);
        }

        return $result;
    }

    /**
     * @return string|null Los ID separados por comas, i.e.: 1,2,3,4 O null si no hay resultados
     */
    public static function activesByDateIDs()
    {
        $table = self::VIEW_ACTIVE_DATE;
        $model = clone self::model();
        $model->setTable($table);

        $selectFields = [
            "GROUP_CONCAT({$table}.id) AS ids",
        ];

        $model->select($selectFields);
        $model->having("ids IS NOT NULL");
        $model->execute();

        $result = $model->result();
        $result = !empty($result) ? $result[0]->ids : null;

        return $result;
    }

    /**
     * @param int $id
     * @return bool
     */
    public static function existsByID(int $id)
    {
        $model = self::model();

        $where = [
            "id = $id",
        ];
        $where = trim(implode(' ', $where));

        $model->select()->where($where);

        $model->execute();

        $result = $model->result();

        return !empty($result);
    }

    /**
     * Lo eliminado (INACTIVE) cuenta como inexistente para la interfaz (P380).
     *
     * @param int $id
     * @return bool
     */
    public static function existsNotDeletedByID(int $id): bool
    {
        $model = self::model();
        $model->select()->where(new WhereSegment([
            WhereItem::isEqual('id', $id, WhereItem::AND_OPERATOR),
            WhereItem::isNotEqual('status', self::INACTIVE),
        ]));
        $model->execute();
        return !empty($model->result());
    }

    /**
     * Verifica si existe algún registro igual
     *
     * @param string $title
     * @param int $categoryID
     * @param int $ignoreID
     * @param bool $onlyActives
     * @return bool
     */
    public static function existsByTitle(string $title, int $categoryID, ?int $ignoreID = null, bool $onlyActives = true)
    {

        $ignoreID ??= -1;
        $model = self::model();

        $statusInactive = self::INACTIVE;

        //Por marcador: el valor viaja como dato y no depende de sql_mode (ADR 0009).
        $where = [
            WhereItem::isEqual('title', $title, WhereItem::AND_OPERATOR),
            WhereItem::isEqual('category', $categoryID, WhereItem::AND_OPERATOR),
            WhereItem::isNotEqual('id', $ignoreID),
        ];

        if ($onlyActives) {
            $where[count($where) - 1]->setAfterOperator(WhereItem::AND_OPERATOR);
            $where[] = WhereItem::isNotEqual('status', $statusInactive);
        }

        $model->select()->where(new WhereSegment($where));

        $model->execute();

        $result = $model->result();

        return !empty($result);

    }

    /**
     * Devuelve el mapeador desde un objeto
     *
     * @param \stdClass $element
     * @return PublicationMapper|null
     *
     * ATENCIÓN: ESTE CONVERTIDOR ESCRIBE. Acuña el `preferSlug` de las filas que no lo
     * tienen —importadas o dadas de alta directamente en base—. Ver T61.
     */
    public static function objectToMapper(\stdClass $element)
    {

        $element = (array) $element;
        $mapper = new PublicationMapper;
        //La foto es el argumento: ya se tiene la fila entera. Ver T87.
        $mapper->seedSnapshotFrom($element);
        $fieldsFilleds = [];
        $fields = array_merge(array_keys($mapper->fields), array_keys($mapper->getMetaProperties()));

        $defaultPropertiesValues = [
            'featured' => self::UNFEATURED,
        ];

        foreach ($defaultPropertiesValues as $defaultProperty => $defaultPropertyValue) {
            if (!array_key_exists($defaultProperty, $element)) {
                $element[$defaultProperty] = $defaultPropertyValue;
            }
        }

        foreach ($element as $property => $value) {

            if (in_array($property, $fields)) {

                if ($property == 'meta') {
                    $fieldsFilleds = array_merge($fieldsFilleds, self::fillMeta($mapper, $value));
                } else {
                    $mapper->$property = $value;
                }

                $fieldsFilleds[] = $property;

            }

        }

        $fieldsFilleds = array_unique($fieldsFilleds);
        $fields = array_unique($fields);
        sort($fieldsFilleds);
        sort($fields);
        $allFilled = count($fieldsFilleds) === count($fields);

        if ($allFilled) {

            if ($mapper->id !== null) {
                //Acuña el slug si falta. ES UNA ESCRITURA, declarada en el docblock y en
                //files/dev/volatile-state.json.
                self::mintPreferSlugIfMissing($mapper);
            }

        }

        return $allFilled ? $mapper : null;

    }

    /**
     * @return ActiveRecordModel
     */
    public static function model()
    {
        return (new PublicationMapper)->getModel();
    }
}
