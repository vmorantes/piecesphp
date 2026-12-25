<?php

/**
 * OrganizationMapper.php
 */

namespace Organizations\Mappers;

use Organizations\Exceptions\DuplicateException;
use Organizations\OrganizationsLang;
use Organizations\OrganizationsRoutes;
use PiecesPHP\App\Locations\Mappers\CityMapper;
use PiecesPHP\App\Locations\Mappers\CountryMapper;
use PiecesPHP\Core\BaseHashEncryption;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ActiveRecordModel;
use PiecesPHP\Core\Database\EntityMapperExtensible;
use PiecesPHP\Core\Database\Meta\MetaProperty;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Database\PreferSlugMinter;
use PiecesPHP\Core\StringManipulate;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\UserSystem\Authentication\Impersonation;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\ReadableMeta;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * OrganizationMapper.
 *
 * @package     Organizations\Mappers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2024
 * @property int|null $id
 * @property string|null $preferSlug El id con un sufijo aleatorio, ofuscado (no cifrado) para que la dirección
 *     no sea un número correlativo: se puede deshacer y no oculta el id.
 * @property string|null $code Código público, único e inmutable. Nulo solo en las filas anteriores a su migración
 * @property string $name
 * @property string $nit
 * @property string|null $size
 * @property string|null $activitySector
 * @property string[]|null $actionLines
 * @property string|null $esal
 * @property int|CountryMapper|null $country
 * @property int|CityMapper|null $city
 * @property string|null $address
 * @property string|null $phone
 * @property string|null $linkedinLink
 * @property string|null $websiteLink
 * @property string|null $informativeEmail
 * @property string|null $billingEmail
 * @property string|null $logo
 * @property string|null $rut
 * @property string $folder
 * @property string|\DateTime $createdAt
 * @property string|\DateTime $updatedAt
 * @property int|UsersModel $createdBy
 * @property int|UsersModel|null $modifiedBy
 * @property int $status
 * @property int $publicVisible Si el perfil se lista y se muestra (P136)
 * @property \stdClass|string|null $meta
 * @property \stdClass|null $langData
 * @property string|null $phoneCode
 * @property double|null $longitude
 * @property double|null $latitude
 * @property int|UsersModel|null $administrator
 * @property string[] $affiliatedInstitutions
 */
class OrganizationMapper extends EntityMapperExtensible
{

    use PreferSlugMinter;

    /** @var string|null Campo que da nombre: sin él no se acuña slug. */
    const SLUG_NAME_FIELD = 'name';

    protected $fields = [
        'id' => [
            'type' => 'int',
            'primary_key' => true,
        ],
        'preferSlug' => [
            'type' => 'text',
            'null' => true,
        ],
        //La TABLA lo declara NOT NULL: el volcado y el paso 3 del archivo de actualización. El `null` de aquí solo
        //existe para que las filas anteriores a la migración se puedan cargar mientras la tarea reparte los códigos.
        'code' => [
            'type' => 'varchar',
            'length' => 10,
            'null' => true,
        ],
        'name' => [
            'type' => 'text',
        ],
        'nit' => [
            'type' => 'text',
        ],
        'size' => [
            'type' => 'text',
            'null' => true,
        ],
        'activitySector' => [
            'type' => 'text',
            'null' => true,
        ],
        'actionLines' => [
            'type' => 'json',
            'null' => true,
        ],
        'esal' => [
            'type' => 'text',
            'null' => true,
        ],
        'country' => [
            'type' => 'int',
            'reference_table' => CountryMapper::PREFIX_TABLE . CountryMapper::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'human_readable_reference_field' => 'id',
            'mapper' => CountryMapper::class,
            'null' => true,
        ],
        'city' => [
            'type' => 'int',
            'reference_table' => CityMapper::PREFIX_TABLE . CityMapper::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'human_readable_reference_field' => 'id',
            'mapper' => CityMapper::class,
            'null' => true,
        ],
        'address' => [
            'type' => 'text',
            'null' => true,
        ],
        'phone' => [
            'type' => 'text',
            'null' => true,
        ],
        'linkedinLink' => [
            'type' => 'text',
            'null' => true,
        ],
        'websiteLink' => [
            'type' => 'text',
            'null' => true,
        ],
        'informativeEmail' => [
            'type' => 'text',
            'null' => true,
        ],
        'billingEmail' => [
            'type' => 'text',
            'null' => true,
        ],
        'logo' => [
            'type' => 'text',
            'null' => true,
        ],
        'rut' => [
            'type' => 'text',
            'null' => true,
        ],
        'folder' => [
            'type' => 'text',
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
        //Si el perfil se lista en el Directorio y el mapa y su página se ve (P136); lo deciden el dueño y root.
        'publicVisible' => [
            'type' => 'int',
            'default' => 1,
        ],
        'meta' => [
            'type' => 'json',
            'null' => true,
            'default' => null,
        ],
    ];

    const ACTIVE = 1;
    const INACTIVE = 2;
    const PENDING_APPROVAL = 3;
    const DELETED = 0;
    const STATUSES = [
        self::ACTIVE => 'Activa',
        self::INACTIVE => 'Inactiva',
        self::DELETED => 'Eliminada',
        self::PENDING_APPROVAL => 'Pendiente de aprobación',
    ];
    const STATUSES_FOR_LOGIN = [
        self::ACTIVE,
        self::PENDING_APPROVAL,
    ];

    const SIZE_SMALL = "SMALL";
    const SIZE_MEDIUM = "MEDIUM";
    const SIZE_BIG = "BIG";
    const SIZES = [
        self::SIZE_SMALL => 'Pequeña',
        self::SIZE_MEDIUM => 'Mediana',
        self::SIZE_BIG => 'Grande',
    ];

    const ESAL_YES = "YES";
    const ESAL_NO = "NO";
    const ESAL_OPTIONS = [
        self::ESAL_YES => 'Sí',
        self::ESAL_NO => 'No',
    ];

    const ACTION_LINE_1 = "1";
    const ACTION_LINE_2 = "2";
    const ACTION_LINE_3 = "3";
    const ACTION_LINES = [
        self::ACTION_LINE_1 => 'Línea #1',
        self::ACTION_LINE_2 => 'Línea #2',
        self::ACTION_LINE_3 => 'Línea #3',
    ];

    const INITIAL_ID_GLOBAL = -10;

    /** Prefijo del código público de una organización. */
    const CODE_PREFIX = 'ORG';

    /** Dígitos del código público, tras el prefijo. */
    const CODE_DIGITS = 7;

    /**
     * Código reservado de la organización global. La generación al azar NO puede producirlo: sortea desde 1.
     */
    const CODE_GLOBAL = self::CODE_PREFIX . '0000000';

    /**
     * Intentos de generación antes de rendirse. Con 9.999.999 combinaciones, diez choques seguidos no son mala
     * suerte: son la tabla llena o el sorteo roto, y entonces el alta FALLA en vez de guardar sin código.
     */
    const CODE_MAX_ATTEMPTS = 10;

    /**
     * Marcador de «sin información» para el nit de una organización creada sin él: NO es un nit real (P37).
     * Vacío no sirve: `existsByNit()` haría chocar el segundo vacío y `save()` lanzaría DuplicateException.
     */
    const NIT_WITHOUT_INFORMATION_PREFIX = 'SIN_INFORMACION_';

    /*
        Tiene poder de eliminación sobre todas las organizaciones
    */
    const CAN_DELETE_ALL = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];
    /*
        Tiene poder de asignación, modificación y listado sobre todas las organizaciones
    */
    const CAN_MODIFY_ALL = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];
    /*
        Tiene poder de ver el listado estándar de organizaciones (deberían ser todos)
    */
    const CAN_VIEW_BASE_LIST = [
        UsersModel::TYPE_USER_ROOT,
        //@codigo-comentado · Hoy solo root ve el listado estándar; descomentar un tipo se lo concede.
        //UsersModel::TYPE_USER_ADMIN_GRAL,
        //UsersModel::TYPE_USER_ADMIN_ORG,
        //UsersModel::TYPE_USER_GENERAL,
        //UsersModel::TYPE_USER_INSTITUCIONAL,
        //UsersModel::TYPE_USER_COMUNICACIONES,
    ];
    /*
        Tiene poder de listado sobre las organizaciones
    */
    const CAN_VIEW_ALL = [];
    /*
        Tiene poder de modificación sobre organizaciones a la que pertenezca
    */
    const EDITORS = [];
    /*
        Puede ser el administrador asignado de una organización y editar su perfil.
        Idealmente, todo tipo que pueda tener organización debería estar aquí.
    */
    const PROFILE_EDITOR = [
        UsersModel::TYPE_USER_ADMIN_ORG,
        UsersModel::TYPE_USER_GENERAL,
        UsersModel::TYPE_USER_INSTITUCIONAL,
        UsersModel::TYPE_USER_COMUNICACIONES,
    ];
    /*
        Pueden editar perfiles de organización en general, sin necesidad de poder ser asignado
        Nota: Deberían solo ser usuarios con muchos privilegios
    */
    const PROFILE_EDITOR_SUPER = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];
    /*
        Permisos adicionales cuando un usuario es el encargado/administrador
    */
    const PERMISSIONS_ON_ADMINISTRATOR = [
        //Usuarios
        "users-list", //Listado de los usuarios
        "users-selection-create", //Selección de tipo de usuario para creación
        "users-form-create", //Formulario de creación de usuarios
        "users-form-edit", //Formulario de edición de usuarios
    ];

    const DISABLE_NORMAL_EDIT_FORM = true; //En true el formulario de edición regular está desactivado

    const TABLE = 'organizations_elements';
    const VIEW_ACTIVE_DATE = 'organizations_active_date_elements';
    const LANG_GROUP = OrganizationsLang::LANG_GROUP;
    const ORDER_BY_PREFERENCE = [
        '`name` ASC',
        '`nit` ASC',
    ];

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
        'activitySector',
    ];

    /**
     * @var string
     */
    protected $table = self::TABLE;

    /**
     * Si en esta petición ya se anotó que hay `meta` que no se puede leer entera: se anota una vez, no en cada lectura.
     *
     * @var bool
     */
    private static bool $damagedMetaReported = false;

    /**
     * @var string|null El código que traía la fila al cargarse, o null si es una organización nueva.
     */
    protected ?string $codeOnLoad = null;

    /**
     * @param int $value
     * @param string $fieldCompare
     * @return static
     */
    public function __construct(?int $value = null, string $fieldCompare = 'primary_key')
    {

        $this->addMetaProperty(new MetaProperty(MetaProperty::TYPE_TEXT, null, true), 'phoneCode');
        $this->addMetaProperty(new MetaProperty(MetaProperty::TYPE_DOUBLE, null, true), 'longitude');
        $this->addMetaProperty(new MetaProperty(MetaProperty::TYPE_DOUBLE, null, true), 'latitude');
        $this->addMetaProperty(new MetaProperty(MetaProperty::TYPE_ARRAY, [], false), 'affiliatedInstitutions');
        $this->addMetaProperty(new MetaProperty(MetaProperty::TYPE_MAPPER, new UsersModel(), true, UsersModel::class), 'administrator');
        $this->addMetaProperty(new MetaProperty(MetaProperty::TYPE_JSON, new \stdClass, true), 'langData');
        parent::__construct($value, $fieldCompare);

        //El código con el que vino de la base: `update()` lo repone si alguien lo cambia. Ver `codeIsImmutable()`.
        $this->codeOnLoad = $this->id !== null && is_string($this->code) && $this->code !== '' ? $this->code : null;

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
     * Al cargar la fila, `meta` llega como texto: una dañada se lee con lo que se pueda, y el resto, por omisión.
     *
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public function __set($name, $value)
    {
        parent::__set($name, $name === $this->metaColumnName && is_string($value) ? self::readableMeta($value, $this->getMetaProperties()) : $value);
    }

    /**
     * La `meta` de una fila, siempre legible. No escribe en la base: la repara el siguiente guardado.
     *
     * @param mixed $value Como está en la fila
     * @param array<string,MetaProperty> $properties
     * @return \stdClass
     */
    private static function readableMeta(mixed $value, array $properties): \stdClass
    {
        [$meta, $damaged] = ReadableMeta::from($value, $properties, ['administrator']);
        if ($damaged && !self::$damagedMetaReported) {
            self::$damagedMetaReported = true;
            log_soft_error('Hay una organización con datos adicionales que no se pueden leer enteros: se usa lo que se puede y, para el resto, lo de por omisión. Se corrige al volver a guardarla.');
        }
        return $meta;
    }

    /**
     * @param string|null $onDefault
     * @return string
     */
    public function getLogoURL(string|null $onDefault = 'statics/images/default-avatar-org.jpg')
    {
        $logo = $this->currentLangData('logo');
        $hasLogo = is_string($logo) && mb_strlen($logo) > 0;
        return $hasLogo ? $this->currentLangData('logo') : (is_string($onDefault) ? $onDefault : '');
    }

    /**
     * Verifica si el perfil de una organización está completo.
     *
     * Un perfil se considera completo si tiene todos los campos requeridos llenos.
     * Los campos requeridos son: name, informativeEmail, activitySector, logo, country y city. Las coordenadas no: sin
     * ellas la ficha se pinta sin mapa.
     *
     * @return bool true si el perfil está completo, false de lo contrario.
     */
    public function profileIsComplete()
    {
        $mapper = $this;
        $complete = false;

        if ($mapper !== null) {

            $complete = true;
            $requiredProperties = [
                'name' => fn($e) => is_string($e) && mb_strlen(trim($e)) > 1,
                'informativeEmail' => fn($e) => is_string($e) && mb_strlen(trim($e)) > 1,
                'activitySector' => fn($e) => is_string($e) && mb_strlen(trim($e)) > 1,
                'logo' => fn($e) => is_string($e) && mb_strlen(trim($e)) > 1,
                'country' => fn($e) => Validator::isInteger($e) || $e instanceof CountryMapper,
                'city' => fn($e) => Validator::isInteger($e) || $e instanceof CityMapper,
            ];

            foreach ($requiredProperties as $requiredProperty => $validator) {
                $valid = ($validator)($mapper->$requiredProperty);
                $complete = $complete && $valid;
            }
        }
        return $complete;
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

        if (self::existsByNit($this->nit, -1)) {
            throw new DuplicateException(__(self::LANG_GROUP, 'Ya existe la organización.'));
        }

        //El código NO se pide: nace con la organización, y quien lo traiga puesto se lo queda solo si es válido.
        if (!is_string($this->code) || !self::codeIsWellFormed($this->code)) {
            $this->code = $this->id === self::INITIAL_ID_GLOBAL ? self::CODE_GLOBAL : self::generateCode();
        }

        $currentUser = getLoggedFrameworkUser();
        $this->createdAt = new \DateTime();
        $this->createdBy = $currentUser !== null ? $currentUser->id : UsersModel::SYSTEM_USER_ID;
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

        if (self::existsByNit($this->nit, $this->id)) {
            throw new DuplicateException(__(self::LANG_GROUP, 'Ya existe la organización.'));
        }
        //INMUTABLE: el código que vino de la base se repone y el intento queda en el log. No se rechaza el guardado
        //entero porque el formulario manda todos los campos, y un cambio de dirección no puede fallar por esto.
        if ($this->codeOnLoad !== null && $this->code !== $this->codeOnLoad) {
            log_exception(new \RuntimeException(
                'Se intentó cambiar el código de la organización ' . $this->id . ' de «' . $this->codeOnLoad
                    . '» a «' . (is_scalar($this->code) ? (string) $this->code : gettype($this->code)) . '». El código es inmutable: se repone.'
            ));
            $this->code = $this->codeOnLoad;
        }
        $currentUser = getLoggedFrameworkUser();
        if (!$noDateUpdate) {
            $this->modifiedBy = $currentUser !== null ? $currentUser->id : $this->modifiedBy;
            $this->updatedAt = new \DateTime();
        }
        return parent::update();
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

        if (in_array($property, $translatables)) {

            if ($lang !== Config::get_default_lang()) {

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

        } elseif ($defaultOnEmpty || $lang === Config::get_default_lang()) {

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
     *  - countryName
     *  - cityName
     *  - fullLocation
     *  - sizeText
     *  - actionLinesText
     *  - esalText
     *  - statusText
     * @return string[]
     */
    protected static function fieldsToSelect(string $formatDate = '%d-%m-%Y', string $locationSeparator = ' - ')
    {

        $mapper = (new OrganizationMapper);
        $model = $mapper->getModel();
        $table = $model->getTable();

        $tableCountry = CountryMapper::PREFIX_TABLE . CountryMapper::TABLE;
        $tableCity = CityMapper::PREFIX_TABLE . CityMapper::TABLE;
        $tableUser = UsersModel::TABLE;

        $defaultLang = Config::get_default_lang();
        $currentLang = Config::get_lang();

        //Ubicaciones
        $countryName = "SELECT {$tableCountry}.name FROM {$tableCountry} WHERE {$tableCountry}.id = {$table}.country";
        $cityName = "SELECT {$tableCity}.name FROM {$tableCity} WHERE {$tableCity}.id = {$table}.city";

        //Otros
        //Literal hexadecimal: la etiqueta es del SERVIDOR, pero editable por traducción dinámica (ADR 0009, T2 de #040).
        $statusesJSON = json_encode((object) self::statuses(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        $sizesJSON = json_encode((object) self::sizes(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        $actionLinesJSON = json_encode((object) self::actionLines(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        $esalOptionsJSON = json_encode((object) self::esalOptions(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        $fields = [
            "LPAD({$table}.id, GREATEST(5, CHAR_LENGTH({$table}.id)), '0') AS idPadding",
            "({$countryName}) AS countryName",
            "({$cityName}) AS cityName",
            "CONCAT((SELECT countryName), '{$locationSeparator}', (SELECT cityName)) AS fullLocation",
            "JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($sizesJSON) . ", CONCAT('$.', {$table}.size))) AS sizeText",
            "JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($actionLinesJSON) . ", CONCAT('$.', {$table}.actionLines))) AS actionLinesText",
            "JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($esalOptionsJSON) . ", CONCAT('$.', {$table}.esal))) AS esalText",
            "JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($statusesJSON) . ", CONCAT('$.', {$table}.status))) AS statusText",
            "{$table}.meta",
        ];

        if ($defaultLang == $currentLang || !self::jsonExtractExistsMySQL()) {

            //En caso de que las funciones JSON_* no estén disponibles en el motor SQL
            $allFields = array_merge($mapper->getNoTranslatableProperties(), $mapper->getTranslatableProperties());

            foreach ($allFields as $field) {
                $fields[] = "{$table}.{$field}";
            }

        } else {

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

                if (array_key_exists($fieldToLang, $specialBehaviour)) {
                    $fields[] = ($specialBehaviour[$fieldToLang])($fieldToLang);
                } else {
                    $normalField = "{$table}.{$fieldToLang}";
                    $langField = "JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.langData.{$currentLang}.{$fieldToLang}'))";
                    $fields[] = "IF({$langField} IS NOT NULL, {$langField}, {$normalField}) AS `{$fieldToLang}`";
                }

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

        $defaultLang = Config::get_default_lang();
        $currentLang = Config::get_lang();

        $fieldSQL = '';

        if ($defaultLang == $currentLang || !self::jsonExtractExistsMySQL()) {
            $fieldSQL = "{$table}.{$fieldName}";
        } else {
            $jsonExtractField = "JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.langData.{$currentLang}.{$fieldName}'))";
            $fieldSQL = "IF({$jsonExtractField} IS NOT NULL, {$jsonExtractField}, {$table}.{$fieldName})";
        }

        return $fieldSQL;

    }

    /**
     * Configura las versiones de las propiedades según el idioma actual
     *
     * @param \stdClass $element
     * @return \stdClass
     */
    public static function translateEntityObject(\stdClass $element)
    {

        $mapper = self::objectToMapper($element);

        $defaultLang = get_config('default_lang');
        $currentLang = Config::get_lang();

        if ($defaultLang != $currentLang && $mapper !== null) {

            $translatables = $mapper->getTranslatableProperties();

            foreach ($translatables as $property) {
                $element->$property = $mapper->getLangData($currentLang, $property);
            }

        }

        return $element;

    }

    /**
     * Devuelve el nombre amigable del elemento
     *
     * @param \stdClass|OrganizationMapper|int $elementOrID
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

        if ($elementOrID instanceof OrganizationMapper && $elementOrID->id !== null) {

            $uniqid = $elementOrID->preferSlug ?? self::getEncryptIDForSlug($elementOrID->id);
            $name = StringManipulate::friendlyURLString($lang === null ? $elementOrID->currentLangData('name') : $elementOrID->getLangData($lang, 'name'));

            $slug = "{$name}-{$uniqid}";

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
     * Un array listo para ser usado en array_to_html_options
     * @param string $defaultLabel
     * @param string $defaultValue
     * @param bool $encryptValue
     * @param bool $ignoreInitial
     * @param ?string $nameForInitial
     * @return array
     */
    public static function allForSelect(string $defaultLabel = '', string $defaultValue = '', bool $encryptValue = false, bool $ignoreInitial = false, ?string $nameForInitial = null)
    {
        $defaultLabel = $defaultLabel !== '' ? $defaultLabel : __(self::LANG_GROUP, 'Organizaciones');
        $options = [];
        $options[$defaultValue] = $defaultLabel;

        /**
         * @param OrganizationMapper $e
         */
        $elements = self::all(true);
        array_map(function ($e) use (&$options, $encryptValue, $ignoreInitial, $nameForInitial) {

            $isGlobalElement = $e->id == self::INITIAL_ID_GLOBAL;
            $ignore = $isGlobalElement && $ignoreInitial;
            if (!$ignore) {
                $value = $e->currentLangData('name');
                if ($isGlobalElement) {
                    $options[(string) ($encryptValue ? BaseHashEncryption::encryptBidirectionalHash($e->id) : $e->id)] = $nameForInitial ?? $value;
                } else {
                    $options[(string) ($encryptValue ? BaseHashEncryption::encryptBidirectionalHash($e->id) : $e->id)] = $value;
                }
            }

        }, $elements);

        return $options;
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
    public static function sizes()
    {
        $options = [];
        foreach (self::SIZES as $value => $text) {
            $options[$value] = __(self::LANG_GROUP, $text);
        }
        return $options;
    }

    /**
     * @return array
     */
    public static function actionLines()
    {
        $options = [];
        foreach (self::ACTION_LINES as $value => $text) {
            $options[$value] = __(self::LANG_GROUP, $text);
        }
        return $options;
    }

    /**
     * @return array
     */
    public static function esalOptions()
    {
        $options = [];
        foreach (self::ESAL_OPTIONS as $value => $text) {
            $options[$value] = __(self::LANG_GROUP, $text);
        }
        return $options;
    }

    /**
     * Un array listo para ser usado en array_to_html_options
     * @param string $defaultLabel
     * @param string $defaultValue
     * @return array
     */
    public static function statusesForSelect(string $defaultLabel = '', string $defaultValue = '')
    {
        $sourceOptions = self::statuses();
        $defaultLabel = $defaultLabel !== '' ? $defaultLabel : __(self::LANG_GROUP, 'Estados');
        $options = [];
        $options[$defaultValue] = $defaultLabel;
        foreach ($sourceOptions as $value => $text) {
            if ($value == self::DELETED) {
                continue;
            }
            $options[$value] = $text;
        }
        return $options;
    }

    /**
     * Un array listo para ser usado en array_to_html_options
     * @param string $defaultLabel
     * @param string $defaultValue
     * @return array
     */
    public static function sizesForSelect(string $defaultLabel = '', string $defaultValue = '')
    {
        $sourceOptions = self::sizes();
        $defaultLabel = $defaultLabel !== '' ? $defaultLabel : __(self::LANG_GROUP, 'Seleccione una opción');
        $options = [];
        $options[$defaultValue] = $defaultLabel;
        foreach ($sourceOptions as $value => $text) {
            $options[$value] = $text;
        }
        return $options;
    }

    /**
     * Un array listo para ser usado en array_to_html_options
     * @param string $defaultLabel
     * @param string $defaultValue
     * @param array $checkAdditionsFromData Verifica si hay información personalizada y la añade
     * @return array
     */
    public static function actionLinesForSelect(string $defaultLabel = '', string $defaultValue = '', array $checkAdditionsFromData = [])
    {
        $sourceOptions = self::actionLines();
        $defaultLabel = $defaultLabel !== '' ? $defaultLabel : __(self::LANG_GROUP, 'Seleccione una opción');
        $options = [];
        $options[$defaultValue] = $defaultLabel;
        foreach ($sourceOptions as $value => $text) {
            $options[$value] = $text;
        }
        foreach ($checkAdditionsFromData as $additionalValue) {
            if (is_scalar($additionalValue)) {
                $additionalValueIntegerVersion = Validator::isInteger($additionalValue) ? (int) $additionalValue : null;
                $hasAdditionalValueIntegerVersion = $additionalValueIntegerVersion !== null ? array_key_exists($additionalValueIntegerVersion, $sourceOptions) : false;
                if (!array_key_exists($additionalValue, $sourceOptions) && !$hasAdditionalValueIntegerVersion) {
                    $options[$additionalValue] = $additionalValue;
                }
            }
        }
        return $options;
    }

    /**
     * Un array listo para ser usado en array_to_html_options
     * @param string $defaultLabel
     * @param string $defaultValue
     * @return array
     */
    public static function esalOptionsForSelect(string $defaultLabel = '', string $defaultValue = '')
    {
        $sourceOptions = self::esalOptions();
        $defaultLabel = $defaultLabel !== '' ? $defaultLabel : __(self::LANG_GROUP, 'Seleccione una opción');
        $options = [];
        $options[$defaultValue] = $defaultLabel;
        foreach ($sourceOptions as $value => $text) {
            $options[$value] = $text;
        }
        return $options;
    }

    /**
     * @param bool $asMapper
     * @return static[]|array
     */
    public static function all(bool $asMapper = false, bool $onlyActives = true)
    {
        $model = self::model();

        $selectFields = [];

        $model->select($selectFields);
        if ($onlyActives) {
            $deleted = self::DELETED;
            $model->where("status != {$deleted}");
        }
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
     * Lo eliminado (DELETED) cuenta como inexistente para la interfaz (P380).
     *
     * @param int $id
     * @return bool
     */
    public static function existsNotDeletedByID(int $id): bool
    {
        $model = self::model();
        $model->select()->where(new WhereSegment([
            WhereItem::isEqual('id', $id, WhereItem::AND_OPERATOR),
            WhereItem::isNotEqual('status', self::DELETED),
        ]));
        $model->execute();
        return !empty($model->result());
    }

    /**
     * Un código público libre, con la forma `ORG` + 7 dígitos.
     *
     * AL AZAR, NO CORRELATIVO: un correlativo diría cuántas organizaciones hay y cuál es más antigua. Sortea desde 1,
     * así que nunca produce el código reservado de la organización global.
     *
     * @return string
     * @throws \RuntimeException Si tras CODE_MAX_ATTEMPTS intentos todos los candidatos estaban ocupados.
     */
    public static function generateCode(): string
    {
        $maximo = (10 ** self::CODE_DIGITS) - 1;

        for ($intento = 1; $intento <= self::CODE_MAX_ATTEMPTS; $intento++) {
            $candidato = self::CODE_PREFIX . str_pad((string) random_int(1, $maximo), self::CODE_DIGITS, '0', STR_PAD_LEFT);
            if (!self::existsByCode($candidato)) {
                return $candidato;
            }
        }

        throw new \RuntimeException(
            'No se pudo generar un código de organización libre en ' . self::CODE_MAX_ATTEMPTS . ' intentos.'
        );
    }

    /**
     * @param string $code
     * @return bool `true` si tiene la forma `ORG` + CODE_DIGITS dígitos.
     */
    public static function codeIsWellFormed(string $code): bool
    {
        return preg_match('/^' . preg_quote(self::CODE_PREFIX, '/') . '[0-9]{' . self::CODE_DIGITS . '}$/', $code) === 1;
    }

    /**
     * El id de la organización que lleva ese código, o null si ninguna lo lleva.
     *
     * @param string $code
     * @return int|null
     */
    public static function idByCode(string $code): ?int
    {

        $model = self::model();

        //Por marcador: el código puede venir de un archivo subido y viaja como dato (ADR 0009).
        $model->select(['id'])->where(new WhereSegment([WhereItem::isEqual('code', $code)]));

        $model->execute();

        $result = $model->result();

        return is_array($result) && count($result) > 0 && isset($result[0]->id) ? (int) $result[0]->id : null;

    }

    /**
     * @param string $code
     * @param int|null $ignoreID
     * @return bool
     */
    public static function existsByCode(string $code, ?int $ignoreID = null): bool
    {

        $ignoreID ??= -1;
        $model = self::model();

        //Por marcador: el valor viaja como dato y no depende de sql_mode (ADR 0009). Y SIN filtrar por estado: un
        //código de una organización eliminada NO se reparte otra vez, o dos filas contarían la misma historia.
        $model->select()->where(new WhereSegment([
            WhereItem::isEqual('code', $code, WhereItem::AND_OPERATOR),
            WhereItem::isNotEqual('id', $ignoreID),
        ]));

        $model->execute();

        return !empty($model->result());

    }

    /**
     * Verifica si existe algún registro igual
     *
     * @param string $nit
     * @param int $ignoreID
     * @param bool $onlyNoDeleted
     * @return bool
     */
    public static function existsByNit(string $nit, ?int $ignoreID = null, bool $onlyNoDeleted = true)
    {

        $ignoreID ??= -1;
        $model = self::model();

        $statusDeleted = self::DELETED;

        //Por marcador: el valor viaja como dato y no depende de sql_mode (ADR 0009).
        $where = [
            WhereItem::isEqual('nit', $nit, WhereItem::AND_OPERATOR),
            WhereItem::isNotEqual('id', $ignoreID),
        ];

        if ($onlyNoDeleted) {
            $where[count($where) - 1]->setAfterOperator(WhereItem::AND_OPERATOR);
            $where[] = WhereItem::isNotEqual('status', $statusDeleted);
        }

        $model->select()->where(new WhereSegment($where));

        $model->execute();

        $result = $model->result();

        return !empty($result);

    }

    /**
     * @param integer $userType
     * @return bool
     */
    public static function canModifyAnyOrganization(int $userType)
    {
        return in_array($userType, self::CAN_MODIFY_ALL);
    }

    /**
     * Si el estado de la organización de un usuario le deja entrar y tener sesión: login, cada petición, archivos
     * protegidos y suplantación miran aquí. Sin organización, sí; con el módulo apagado, siempre (P384 a).
     *
     * @param object|null $organization La del usuario (mapeador o fila), con su `status`
     * @return bool
     */
    public static function statusAllowsSession(?object $organization): bool
    {
        if (!OrganizationsRoutes::enabled() || $organization === null) {
            return true;
        }
        return in_array($organization->status ?? null, Impersonation::ORGANIZATION_STATUSES_WITH_SESSION);
    }

    /**
     * Si el usuario recibe PERMISSIONS_ON_ADMINISTRATOR por ser el encargado de su organización; con el módulo apagado
     * (P384 a) o Eliminado (P380), nunca. El encargado llega como UsersModel o como su id: se compara por id.
     *
     * @param int $userID
     * @param OrganizationMapper|null $organization La del usuario
     * @return bool
     */
    public static function grantsAdministratorPermissions(int $userID, ?OrganizationMapper $organization): bool
    {
        if (!OrganizationsRoutes::enabled() || $organization === null || $organization->administrator === null) {
            return false;
        }
        $administrator = $organization->administrator;
        $administratorID = $administrator instanceof UsersModel ? $administrator->id : $administrator;
        //Y de un tipo que puede ser encargado: un cambio de tipo no debe dejarle los permisos (H184, red de 1a).
        return $administratorID == $userID && UsersModel::existsAndNotDeleted($userID) && self::canBeAdministratorByType($userID);
    }

    /**
     * Si el tipo guardado del usuario puede ser encargado de una organización (PROFILE_EDITOR).
     *
     * @param int $userID
     * @return bool
     */
    private static function canBeAdministratorByType(int $userID): bool
    {
        $statement = UsersModel::model()->prepare('SELECT type FROM `' . UsersModel::TABLE . '` WHERE id = ?');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o lee o lanza.
        $statement->execute([$userID]);
        $type = $statement->fetchColumn();
        return $type !== false && in_array((int) $type, self::PROFILE_EDITOR, true);
    }

    /**
     * Las organizaciones no eliminadas de las que el usuario es el encargado, por id y nombre. Con el módulo apagado, ninguna (H381).
     *
     * @param int $userID
     * @return array<int,array{id:int,name:string}>
     */
    public static function administeredBy(int $userID): array
    {
        if (!OrganizationsRoutes::enabled()) {
            return [];
        }
        $statement = self::model()->prepare('SELECT id, name FROM `' . self::TABLE . "` WHERE JSON_UNQUOTE(JSON_EXTRACT(meta, '$.administrator')) = ? AND status <> ? ORDER BY id");
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o lee o lanza.
        $statement->execute([(string) $userID, self::DELETED]);
        $organizations = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $organizations[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }
        return $organizations;
    }

    /**
     * Bloquea la fila (FOR UPDATE) en la transacción en curso y devuelve la organización releída tras el bloqueo; null si no
     * existe o está eliminada. Lo que un guardado compruebe o conserve se mira en ELLA, no en la que cargó antes.
     *
     * @param \PDO $connection La de la transacción en curso, que es la del mapeador
     * @param int $id
     * @return OrganizationMapper|null
     */
    public static function lockNotDeletedByID(\PDO $connection, int $id): ?OrganizationMapper
    {
        $lock = $connection->prepare('SELECT status FROM `' . self::TABLE . '` WHERE id = :id FOR UPDATE');
        $status = $lock->execute([':id' => $id]) ? $lock->fetchColumn() : false;
        if ($status === false || (int) $status === self::DELETED) {
            return null;
        }
        $organization = new OrganizationMapper($id);
        return $organization->id !== null ? $organization : null;
    }

    /**
     * El id del encargado tal como está guardado, aunque esté Eliminado; null sin encargado.
     *
     * @return int|null
     */
    public function storedAdministratorID(): ?int
    {
        $administrator = $this->administrator;
        $administratorID = $administrator instanceof UsersModel ? $administrator->id : $administrator;
        return Validator::isInteger($administratorID) ? (int) $administratorID : null;
    }

    /**
     * Si el usuario puede guardar ESTA organización: quien puede con cualquiera, su encargado o un editor que pertenece a
     * ella. Repite, sobre la fila bloqueada, lo que conceden las rutas de edición y de «Mi organización»; no las sustituye.
     *
     * @param UserDataPackage $user
     * @param int[] $profileSuperTypes Los tipos que editan cualquier perfil de organización
     * @param int[] $editorTypes Los tipos que editan la organización a la que pertenecen
     * @return bool
     */
    public function canBeSavedBy(UserDataPackage $user, array $profileSuperTypes = self::PROFILE_EDITOR_SUPER, array $editorTypes = self::EDITORS): bool
    {
        $type = (int) $user->type;
        if (self::canModifyAnyOrganization($type) || in_array($type, $profileSuperTypes, true)) {
            return true;
        }
        if ($this->displayedAdministratorID() === (int) $user->id) {
            return true;
        }
        if (!in_array($type, $editorTypes, true) || $this->id === null || (int) $this->id === self::INITIAL_ID_GLOBAL) {
            return false;
        }
        //La pertenencia, de la base: la de la sesión es la de cuando empezó la petición.
        $statement = UsersModel::model()->prepare('SELECT organization FROM `' . UsersModel::TABLE . '` WHERE id = ?');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o lee o lanza.
        $statement->execute([(int) $user->id]);
        $organizationID = $statement->fetchColumn();
        return $organizationID !== false && $organizationID !== null && (int) $organizationID === (int) $this->id;
    }

    /**
     * El id del encargado que la interfaz enseña: null sin encargado o si está Eliminado (P380). Dar de baja no limpia
     * `administrator` (meta-propiedad); los permisos tampoco cuentan al Eliminado (grantsAdministratorPermissions()).
     *
     * @return int|null
     */
    public function displayedAdministratorID(): ?int
    {
        $administrator = $this->administrator;
        $administratorID = $administrator instanceof UsersModel ? $administrator->id : $administrator;
        if (!is_scalar($administratorID) || !Validator::isInteger($administratorID)) {
            return null;
        }
        return UsersModel::existsAndNotDeleted((int) $administratorID) ? (int) $administratorID : null;
    }

    /**
     * Devuelve el mapeador desde un objeto
     *
     * @param \stdClass $element
     * @return OrganizationMapper|null
     *
     * ATENCIÓN: ESTE CONVERTIDOR ESCRIBE. Acuña el `preferSlug` de las filas que no lo
     * tienen —importadas o dadas de alta directamente en base—. Ver T61.
     */
    public static function objectToMapper(\stdClass $element)
    {

        $element = (array) $element;
        $mapper = new OrganizationMapper;
        //La foto es el argumento: ya se tiene la fila entera. Ver T87.
        $mapper->seedSnapshotFrom($element);
        $fieldsFilleds = [];
        $fields = array_merge(array_keys($mapper->fields), array_keys($mapper->getMetaProperties()));

        $defaultMetaPropertiesValues = [
            'phoneCode' => null,
            'longitude' => null,
            'latitude' => null,
            'affiliatedInstitutions' => [],
            'administrator' => null,
            //Sin langData (una fila importada o a medio crear) no hay traducciones: un objeto vacío, no un null de objectToMapper().
            'langData' => new \stdClass,
        ];

        foreach ($element as $property => $value) {

            if (in_array($property, $fields)) {

                if ($property == 'meta') {

                    $value = self::readableMeta($value, $mapper->getMetaProperties());

                    foreach ($defaultMetaPropertiesValues as $defaultMetaProperty => $defaultMetaPropertyValue) {
                        if (!property_exists($value, $defaultMetaProperty)) {
                            $value->$defaultMetaProperty = $defaultMetaPropertyValue;
                        }
                    }

                    foreach ($value as $metaPropertyName => $metaPropertyValue) {

                        if ($mapper->hasMetaProperty($metaPropertyName)) {
                            $mapper->$metaPropertyName = $metaPropertyValue;
                            $fieldsFilleds[] = $metaPropertyName;
                        }

                    }

                } else {
                    $mapper->$property = $value;
                }

                $fieldsFilleds[] = $property;

            }

        }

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
     * @return bool
     */
    public static function jsonExtractExistsMySQL()
    {

        try {

            $json = [
                'ok' => true,
            ];
            $json = json_encode($json);
            $sql = "SELECT JSON_EXTRACT('{$json}'" . ', \'$.test\')';
            $prepared = self::model()->prepare($sql);
            $prepared->execute();
            return true;

        } catch (\PDOException $e) {

            if ($e->getCode() == 1305 || $e->getCode() == 42000) {
                return false;
            } else {
                throw $e;
            }

        }

    }

    /**
     * @return ActiveRecordModel
     */
    public static function model()
    {
        return (new OrganizationMapper)->getModel();
    }
}
