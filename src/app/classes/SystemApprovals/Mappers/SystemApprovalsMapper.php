<?php

/**
 * SystemApprovalsMapper.php
 */

namespace SystemApprovals\Mappers;

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\Database\ActiveRecordModel;
use PiecesPHP\Core\Database\EntityMapperExtensible;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\UserSystem\ORM\UsersModel;
use SystemApprovals\SystemApprovalsLang;
use SystemApprovals\Util\SystemApprovalManager;

/**
 * SystemApprovalsMapper.
 *
 * @package     SystemApprovals\Mappers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2025
 * @property int|null $id
 * @property string $referenceAlias
 * @property string $referenceValue
 * @property string $referenceTable
 * @property string|\DateTime $referenceDate
 * @property string|null $reason
 * @property string|\DateTime $createdAt
 * @property string|\DateTime|null $approvalAt
 * @property int|UsersModel $createdBy
 * @property int|UsersModel|null $approvalBy
 * @property string $status
 * @property \stdClass|string|null $meta
 */
class SystemApprovalsMapper extends EntityMapperExtensible
{

    protected $fields = [
        'id' => [
            'type' => 'int',
            'primary_key' => true,
        ],
        'referenceAlias' => [
            'type' => 'text',
        ],
        'referenceValue' => [
            'type' => 'varchar',
            'length' => 191,
        ],
        'referenceTable' => [
            'type' => 'varchar',
            'length' => 191,
        ],
        'referenceDate' => [
            'type' => 'text',
        ],
        'reason' => [
            'type' => 'text',
            'null' => true,
        ],
        'createdAt' => [
            'type' => 'datetime',
            'default' => 'timestamp',
        ],
        'approvalAt' => [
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
        'approvalBy' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'human_readable_reference_field' => 'username',
            'mapper' => UsersModel::class,
            'null' => true,
        ],
        'status' => [
            'type' => 'text',
            'default' => self::STATUS_PENDING,
        ],
        'meta' => [
            'type' => 'json',
            'null' => true,
            'default' => null,
        ],
    ];

    const STATUS_PENDING = 'PENDING';
    const STATUS_APPROVED = 'APPROVED';
    const STATUS_REJECTED = 'REJECTED';
    const STATUS_DELETED = 'DELETED';
    const STATUSES = [
        self::STATUS_PENDING => 'Pendiente',
        self::STATUS_APPROVED => 'Aprobado',
        self::STATUS_REJECTED => 'Rechazado',
        self::STATUS_DELETED => 'Eliminado',
    ];

    const CAN_APPROVAL_ALL = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
        UsersModel::TYPE_USER_INSTITUCIONAL,
    ];
    const CAN_APPROVAL_SELF = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
        UsersModel::TYPE_USER_INSTITUCIONAL,
    ];

    const TABLE = 'system_approvals_elements';
    const LANG_GROUP = SystemApprovalsLang::LANG_GROUP;
    const ORDER_BY_PREFERENCE = [
        //Por el id REAL: `idPadding` es una cadena con ceros, y ordenada como texto se descoloca desde el 100.000.
        '`' . self::TABLE . '`.`id` DESC',
    ];

    /**
     * @var string
     */
    protected $table = self::TABLE;

    /**
     * @var \stdClass
     */
    protected $extendedRecord = null;

    /**
     * @param int $value
     * @param string $fieldCompare
     * @return static
     */
    public function __construct(?int $value = null, string $fieldCompare = 'primary_key')
    {
        parent::__construct($value, $fieldCompare);
        if ($this->id !== null) {
            $model = SystemApprovalsMapper::model();
            $model->select(SystemApprovalsMapper::fieldsToSelect())->where("id = {$this->id}");
            $row = $model->row();
            $this->extendedRecord = is_object($row) ? $row : null;
        }
    }

    /**
     * HTML tag para tiempo de diferencia
     *
     * @return string
     */
    public function getTimeTag()
    {
        $e = $this->extendedRecord;
        $timeDisplay = '';
        if ($e !== null) {
            $asMonths = $e->elapsedMonths > 1;
            $timeText = __(self::LANG_GROUP, 'días');
            $timeValue = $e->elapsedDays;
            $timeTagStatus = $timeValue < 8 ? 'green' : (
                $timeValue <= 15 ? 'orange' : 'red'
            );
            $timeIcon = $timeTagStatus == 'green' ? 'check' : (
                $timeTagStatus == 'orange' ? 'exclamation' :
                'times'
            );
            if ($asMonths) {
                $timeText = __(self::LANG_GROUP, 'meses');
                $timeValue = $e->elapsedMonths;
            }

            $timeIcon = "<i class='icon {$timeIcon}'></i>";
            $timeText = "<span class='text'>{$timeValue} {$timeText}</span>";
            $timeDisplay = "<div class='ui {$timeTagStatus} basic label time-tag'>{$timeIcon} {$timeText}</div>";
        }
        return $timeDisplay;
    }

    /**
     * Obtiene un objeto que representa la entidad con campos extendidos por fieldsToSelect
     *
     * @return \stdClass|null
     */
    public function getExtendedElement()
    {
        return $this->extendedRecord;
    }

    /**
     * Para el referenceAlias por la función __()
     * @return string
     */
    public function referenceAliasLangSensitive()
    {
        return __(self::LANG_GROUP, $this->referenceAlias);
    }

    /**
     * @inheritDoc
     */
    public function save()
    {
        $this->createdAt = new \DateTime();
        //Sin sesión se respeta el createdBy que ponga quien llama; si no lo puso, el ORM rechaza el campo nulo.
        $user = getLoggedFrameworkUser();
        if ($user !== null) {
            $this->createdBy = $user->id;
        }
        $saveResult = parent::save();

        if ($saveResult) {
            $idInserted = $this->getInsertIDOnSave();
            if ($idInserted !== null) {
                $this->id = $idInserted;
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
        return parent::update();
    }

    /**
     * Campos extra:
     *  - idPadding
     *  - elapsedDays
     *  - elapsedWeeks
     *  - elapsedMonths
     *  - referenceDateFormat
     *  - approvalAtFormat
     *  - referenceCreatedBy
     *  - referenceOrganization
     *  - referenceOrganizationAdministrator
     *  - referenceOrtanizationApprovalValue
     *  - referenceUserFirstName
     *  - referenceUserSecondName
     *  - referenceUserFirstLastName
     *  - referenceUserSecondLastName
     *  - referenceUserNames
     *  - referenceUserLastNames
     *  - referenceUserFullName
     *  - referenceUserType
     *  - referenceIsActive 1|0
     *  - referenceAwaitsOwnApproval 1|0 Si es el perfil de un administrador de organización pendiente (o bloqueado): no lo
     *    aprueba su organización, así que se lista y se resuelve aunque ella esté aprobada
     *  - statusText
     * @return string[]
     */
    protected static function fieldsToSelect(?string $formatDate = null)
    {
        $formatDate ??= get_default_format_date(null, true);
        $mapper = (new SystemApprovalsMapper);
        $model = $mapper->getModel();
        $table = $model->getTable();
        $tableUsers = UsersModel::TABLE;
        $tableOrganizations = OrganizationMapper::TABLE;
        $approvalManager = SystemApprovalManager::getInstance();

        //Datos del contenido
        $referenceIsActive = $approvalManager->generateCaptureDataFromReferenceForTableOnSQL('isActive');
        $referenceCreatedByUserID = $approvalManager->generateCaptureDataFromReferenceForTableOnSQL('createdBy');
        $referenceUserType = "(SELECT {$tableUsers}.type FROM {$tableUsers} WHERE {$tableUsers}.id = (SELECT referenceCreatedBy))";
        $referenceUserOrganizationID = "(SELECT {$tableUsers}.organization FROM {$tableUsers} WHERE {$tableUsers}.id = (SELECT referenceCreatedBy))";
        $referenceUserFirstNameSegment = "(SELECT {$tableUsers}.firstname FROM {$tableUsers} WHERE {$tableUsers}.id = (SELECT referenceCreatedBy))";
        $referenceUserFirstLastNameSegment = "(SELECT {$tableUsers}.firstLastname FROM {$tableUsers} WHERE {$tableUsers}.id = (SELECT referenceCreatedBy))";
        $referenceUserSecondNameSegment = "(SELECT IF({$tableUsers}.secondname IS NOT NULL, CONCAT(' ', {$tableUsers}.secondname), '') FROM {$tableUsers} WHERE {$tableUsers}.id = (SELECT referenceCreatedBy))";
        $referenceUserSecondLastNameSegment = "(SELECT IF({$tableUsers}.secondLastname IS NOT NULL, CONCAT(' ', {$tableUsers}.secondLastname), '') FROM {$tableUsers} WHERE {$tableUsers}.id = (SELECT referenceCreatedBy))";
        //Apagado, el encargado no existe y su tabla no se lee (H381).
        $referenceOrganizationAdministrator = \Organizations\OrganizationsRoutes::enabled() ? "(SELECT JSON_UNQUOTE(JSON_EXTRACT({$tableOrganizations}.meta, '$.administrator')) FROM {$tableOrganizations} WHERE {$tableOrganizations}.id = (SELECT referenceOrganization))" : 'NULL';
        //El estado de la organización cuando es ella lo que se aprueba; NULL en lo demás. Apagado, su tabla no se lee.
        $referenceOrganizationStatus = \Organizations\OrganizationsRoutes::enabled() ? "(SELECT {$tableOrganizations}.status FROM {$tableOrganizations} WHERE {$table}.referenceTable = '{$tableOrganizations}' AND {$tableOrganizations}.id = {$table}.referenceValue)" : 'NULL';
        //Una organización puede tener dos filas (el índice no es único): la de menor id, la que leen isApproved() y systemApprovalStatus.
        $referenceOrtanizationApprovalValue = "(SELECT subMain.status FROM {$table} AS subMain WHERE subMain.referenceTable = '{$tableOrganizations}' AND subMain.referenceValue = (SELECT referenceOrganization) ORDER BY subMain.id ASC LIMIT 1)";
        $awaitingStatuses = implode(', ', [UsersModel::STATUS_USER_APPROVED_PENDING, UsersModel::STATUS_USER_ATTEMPTS_BLOCK]);
        $referenceAwaitsOwnApproval = "(SELECT COUNT({$tableUsers}.id) FROM {$tableUsers} WHERE {$table}.referenceTable = '{$tableUsers}' AND {$tableUsers}.id = {$table}.referenceValue AND {$tableUsers}.type = " . UsersModel::TYPE_USER_ADMIN_ORG . " AND {$tableUsers}.status IN ({$awaitingStatuses}))";

        //Literal hexadecimal: la etiqueta es del SERVIDOR, pero editable por traducción dinámica (ADR 0009, T2 de #040).
        $statusesJSON = json_encode((object) self::statuses(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        $fields = [
            "LPAD({$table}.id, GREATEST(5, CHAR_LENGTH({$table}.id)), '0') AS idPadding",
            "TIMESTAMPDIFF(DAY, {$table}.referenceDate, NOW()) AS elapsedDays",
            "TIMESTAMPDIFF(WEEK, {$table}.referenceDate, NOW()) AS elapsedWeeks",
            "TIMESTAMPDIFF(MONTH, {$table}.referenceDate, NOW()) AS elapsedMonths",
            "DATE_FORMAT({$table}.referenceDate, '{$formatDate}') AS referenceDateFormat",
            "DATE_FORMAT({$table}.approvalAt, '{$formatDate}') AS approvalAtFormat",
            "TRIM({$referenceCreatedByUserID}) AS referenceCreatedBy",
            "TRIM({$referenceUserOrganizationID}) AS referenceOrganization",
            "{$referenceUserType} AS referenceUserType",
            "TRIM({$referenceOrganizationAdministrator}) AS referenceOrganizationAdministrator",
            "{$referenceOrganizationStatus} AS referenceOrganizationStatus",
            "TRIM({$referenceOrtanizationApprovalValue}) AS referenceOrtanizationApprovalValue",
            "TRIM({$referenceUserFirstNameSegment}) AS referenceUserFirstName",
            "TRIM({$referenceUserSecondNameSegment}) AS referenceUserSecondName",
            "TRIM({$referenceUserFirstLastNameSegment}) AS referenceUserFirstLastName",
            "TRIM({$referenceUserSecondLastNameSegment}) AS referenceUserSecondLastName",
            "TRIM(CONCAT((SELECT referenceUserFirstName), ' ', (SELECT referenceUserSecondName))) AS referenceUserNames",
            "TRIM(CONCAT((SELECT referenceUserFirstLastName), ' ', (SELECT referenceUserSecondLastName))) AS referenceUserLastNames",
            "TRIM(CONCAT((SELECT referenceUserNames), ' ', (SELECT referenceUserLastNames))) AS referenceUserFullName",
            "IF({$referenceIsActive} IS NULL, 1, {$referenceIsActive}) AS referenceIsActive",
            "{$referenceAwaitsOwnApproval} AS referenceAwaitsOwnApproval",
            "JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($statusesJSON) . ", CONCAT('$.', {$table}.status))) AS statusText",
        ];

        //Multi-idioma
        $fieldsElement = array_keys($mapper->getFields());
        foreach ($fieldsElement as $fieldName) {
            $fields[] = "{$table}.{$fieldName}";
        }
        return $fields;
    }

    /**
     * Los "nombres de contenido" de los handlers registrados: CLAVE el valor CRUDO de la columna, TEXTO el
     * traducido.
     *
     * Devolvía el traducido en las dos, y la columna guarda el crudo: en cualquier idioma que
     * no fuera español el desplegable mandaba una etiqueta que el `WHERE` no encontraba nunca.
     * Ver T162.
     *
     * @return array<string,string>
     */
    public static function getReferencesAliases()
    {
        //DEL CÓDIGO, NO DE LA TABLA (P38): consultar los alias existentes enseñaba qué tipos de
        //contenido hay en otras organizaciones. La lista es la de los handlers registrados.
        $opciones = [];
        foreach (SystemApprovalManager::getInstance()->getContentTypes() as $crudo) {
            $opciones[$crudo] = __(self::LANG_GROUP, $crudo);
        }
        return $opciones;
    }

    /**
     * Obtiene los días transcurridos existentes
     *
     * @return string[]
     */
    public static function getElapsepDaysExistents()
    {
        $options = [
            '1' => '>= 1 ' . __(self::LANG_GROUP, 'día(s)'),
            '5' => '>= 5 ' . __(self::LANG_GROUP, 'día(s)'),
            '10' => '>= 10 ' . __(self::LANG_GROUP, 'día(s)'),
            '15' => '>= 15 ' . __(self::LANG_GROUP, 'día(s)'),
            '20' => '>= 20 ' . __(self::LANG_GROUP, 'día(s)'),
            '30' => '>= 30 ' . __(self::LANG_GROUP, 'día(s)'),
            '45' => '>= 45 ' . __(self::LANG_GROUP, 'día(s)'),
            '60' => '>= 60 ' . __(self::LANG_GROUP, 'día(s)'),
        ];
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
     * Un array listo para ser usado en array_to_html_options
     * @param string $defaultLabel
     * @param string $defaultValue
     * @param bool $withOptionAny
     * @return array
     */
    public static function getReferencesAliasesForSelect(string $defaultLabel = '', string $defaultValue = '', bool $withOptionAny = false)
    {
        $sourceOptions = self::getReferencesAliases();
        $defaultLabel = $defaultLabel !== '' ? $defaultLabel : __(self::LANG_GROUP, 'Tipo de contenido');
        $options = [];
        $options[$defaultValue] = $defaultLabel;
        if ($withOptionAny) {
            $options['-1'] = __(self::LANG_GROUP, 'Todos');
        }
        foreach ($sourceOptions as $value => $text) {
            $options[$value] = $text;
        }
        return $options;
    }

    /**
     * Un array listo para ser usado en array_to_html_options
     * @param string $defaultLabel
     * @param string $defaultValue
     * @param bool $withOptionAny
     * @return array
     */
    public static function getElapsepDaysExistentsForSelect(string $defaultLabel = '', string $defaultValue = '', bool $withOptionAny = false)
    {
        $sourceOptions = self::getElapsepDaysExistents();
        $defaultLabel = $defaultLabel !== '' ? $defaultLabel : __(self::LANG_GROUP, 'Tiempo');
        $options = [];
        $options[$defaultValue] = $defaultLabel;
        if ($withOptionAny) {
            $options['-1'] = __(self::LANG_GROUP, 'En cualquier momento');
        }
        foreach ($sourceOptions as $value => $text) {
            $options[$value] = $text;
        }
        return $options;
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
     * @param array[] $criteries Cada elemento debe tener las claves value, column y opcionalmente beforeOperator
     * @param string[] $orderBy
     * @param bool $extendedFields
     * @param bool $asMapper
     * @return ($asMapper is true ? static : \stdClass)|null
     */
    public static function getByMultipleCriteries(array $criteries = [], array $orderBy = [], bool $extendedFields = false, bool $asMapper = false)
    {

        $orderBy = array_map(fn($e) => is_string($e) && mb_strlen($e) > 1 ? $e : null, $orderBy);
        $orderBy = array_filter($orderBy, fn($e) => $e !== null);

        $model = self::model();
        $selectFields = $extendedFields ? self::fieldsToSelect() : '*';
        $model->select($selectFields);
        $where = [];
        $criteriesAdded = 0;

        if (!empty($criteries)) {
            foreach ($criteries as $critery) {
                $column = $critery['column'] ?? null;
                $value = $critery['value'] ?? null;
                $beforeOperatorBase = array_key_exists('beforeOperator', $critery) ? $critery['beforeOperator'] : 'AND';
                if ($column !== null && $value !== null) {
                    //Por marcador (ADR 0009). El operador que lo une al anterior es el `after` de ese.
                    if (!empty($where)) {
                        $where[count($where) - 1]->setAfterOperator($beforeOperatorBase);
                    }
                    $where[] = WhereItem::isEqual($column, $value);
                    $criteriesAdded++;
                }
            }
        }

        if ($criteriesAdded > 0) {

            if (!empty($where)) {
                $model->where(new WhereSegment($where));
            }

            if (!empty($orderBy)) {
                $model->orderBy($orderBy);
            }

            $model->execute();

            $result = $model->result();
            $result = !empty($result) ? $result[0] : null;

            if ($asMapper && $result !== null) {
                $result = new SystemApprovalsMapper($result->id);
            }

            return $result;
        } else {
            return null;
        }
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
     * Devuelve el mapeador desde un objeto
     *
     * @param \stdClass $element
     * @param bool $setExtended
     * @return SystemApprovalsMapper|null
     */
    public static function objectToMapper(\stdClass $element, bool $setExtended = true)
    {

        $origialElement = $element;
        $element = (array) $element;
        $mapper = new SystemApprovalsMapper;
        //La foto es el argumento: ya se tiene la fila entera. Ver T87.
        $mapper->seedSnapshotFrom($element);
        $fieldsFilleds = [];
        $fields = array_merge(array_keys($mapper->fields), array_keys($mapper->getMetaProperties()));

        if ($setExtended) {
            $mapper->extendedRecord = $origialElement;
        }

        foreach ($element as $property => $value) {

            if (in_array($property, $fields)) {

                if ($property == 'meta') {

                    $value = $value instanceof \stdClass ? $value : @json_decode($value);

                    if ($value instanceof \stdClass) {
                        foreach ($value as $metaPropertyName => $metaPropertyValue) {

                            if ($mapper->hasMetaProperty($metaPropertyName)) {
                                $mapper->$metaPropertyName = $metaPropertyValue;
                                $fieldsFilleds[] = $metaPropertyName;
                            }

                        }
                    }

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

        return $allFilled ? $mapper : null;

    }

    /**
     * @return ActiveRecordModel
     */
    public static function model()
    {
        return (new SystemApprovalsMapper)->getModel();
    }
}
