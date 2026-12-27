<?php

/**
 * UsersModel.php
 */

namespace PiecesPHP\UserSystem\ORM;

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\Database\ActiveRecordModel;
use PiecesPHP\Core\Database\EntityMapper;
use PiecesPHP\Core\Database\EntityMapperExtensible;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserHierarchy;
use PiecesPHP\UserSystem\UserTypes;

/**
 * UsersModel.
 *
 * Modelo de Usuarios.
 *
 * @package     PiecesPHP\Core
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 * @property int|null $id
 * @property int $organization Es el ID de OrganizationMapper, no puede ser instanciado porque se vuelve circular
 * @property string $password
 * @property string $username
 * @property string $firstname
 * @property string $secondname
 * @property string $firstLastname
 * @property string $secondLastname
 * @property string $email
 * @property string|array|\stdClass $meta
 * @property int $type
 * @property int $status
 * @property int $failedAttempts
 * @property string|\DateTime $createdAt
 * @property string|\DateTime $modifiedAt
 * @property string|\DateTime|null $sessionsValidFrom Un token del usuario vale si nació DESPUÉS de esta fecha
 */
class UsersModel extends EntityMapperExtensible
{

    //Criterios de login
    const REQUIRE_APPROBATION_FOR_LOGIN = false;

    //Constantes de status de usuario
    const STATUS_USER_INACTIVE = 0;
    const STATUS_USER_ACTIVE = 1;
    const STATUS_USER_ATTEMPTS_BLOCK = 2;
    const STATUS_USER_APPROVED_PENDING = 3;
    const STATUS_USER_REJECTED = 4;
    const STATUS_USER_DELETED = 6;
    const STATUSES_VALUES = [
        self::STATUS_USER_INACTIVE,
        self::STATUS_USER_ACTIVE,
        self::STATUS_USER_ATTEMPTS_BLOCK,
        self::STATUS_USER_APPROVED_PENDING,
        self::STATUS_USER_REJECTED,
        self::STATUS_USER_DELETED,
    ];
    const STATUSES = [
        self::STATUS_USER_INACTIVE => 'Inactivo',
        self::STATUS_USER_ACTIVE => 'Activo',
        self::STATUS_USER_ATTEMPTS_BLOCK => 'Bloqueado por intentos fallidos',
        self::STATUS_USER_APPROVED_PENDING => 'Por aprobar',
        self::STATUS_USER_REJECTED => 'No aprobado',
        self::STATUS_USER_DELETED => 'Eliminado',
    ];
    const STATUSES_FOR_DISPLAY_QUERY = [
        self::STATUS_USER_INACTIVE => 'No',
        self::STATUS_USER_ACTIVE => 'Sí',
        self::STATUS_USER_ATTEMPTS_BLOCK => 'Bloqueado por intentos fallidos',
        self::STATUS_USER_APPROVED_PENDING => 'Por aprobar',
        self::STATUS_USER_REJECTED => 'No aprobado',
        self::STATUS_USER_DELETED => 'Eliminado',
    ];
    const STATUSES_OK_FOR_LOGIN_ON_REQUIRE_APPROBATION = [
        self::STATUS_USER_ACTIVE,
    ];
    const STATUSES_OK_FOR_LOGIN_ON_NO_REQUIRE_APPROBATION = [
        self::STATUS_USER_ACTIVE,
        self::STATUS_USER_APPROVED_PENDING,
        self::STATUS_USER_REJECTED,
    ];
    const STATUSES_HIDDEN_ON_CREATION = [
        self::STATUS_USER_ATTEMPTS_BLOCK,
        self::STATUS_USER_DELETED,
    ];
    const STATUSES_HIDDEN_ON_EDIT = [
        self::STATUS_USER_ATTEMPTS_BLOCK,
        self::STATUS_USER_APPROVED_PENDING,
        self::STATUS_USER_REJECTED,
        self::STATUS_USER_DELETED,
    ];
    /**
     * Clave de `meta` con el estado que tenía el usuario al bloquearse por intentos.
     */
    const META_STATUS_BEFORE_BLOCK = 'statusBeforeBlock';
    const STATUSES_INACTIVE_EQUIVALENT = [
        self::STATUS_USER_INACTIVE,
        self::STATUS_USER_DELETED,
    ];
    /**
     * Entran, pero solo a lo suyo (P103/P104): su rol se reduce a las rutas generales y a keepsWhenRestricted().
     * Lo aplica index.php §8, con el módulo de aprobaciones encendido o apagado.
     */
    const STATUSES_RESTRICTED_TO_OWN = [
        self::STATUS_USER_APPROVED_PENDING,
        self::STATUS_USER_REJECTED,
    ];
    /**
     * @deprecated 10.44.x: solo los de fábrica; usa UserTypes::isAutoApproval(), y para ajustarlo 'autoApproval' en user-types.php; sale en la 11.0.0
     */
    const ARE_AUTO_APPROVAL = UserTypes::CORE_AUTO_APPROVAL;

    //Constantes de tipos de usuario
    const TYPE_USER_ROOT = 0;
    const TYPE_USER_ADMIN_GRAL = 1;
    const TYPE_USER_ADMIN_ORG = 12;
    const TYPE_USER_GENERAL = 2;
    const TYPE_USER_INSTITUCIONAL = 3;
    const TYPE_USER_COMUNICACIONES = 4;
    const TYPE_USER_GOOGLE_PLAY = 50;

    /**
     * El autor de lo hecho sin sesión (B14). Ni 0 (root, `empty()`) ni -1 (centinela de isDuplicateEmail/Username).
     * Su fila: databases/actualizaciones/2026-10-14-usuario-de-sistema.sql.
     */
    const SYSTEM_USER_ID = -10;
    /**
     * Fuera de las etiquetas de UserTypes a propósito: no se ofrece en ningún formulario y no tiene rol.
     */
    const TYPE_USER_SYSTEM = 99;

    /**
     * @deprecated 10.44.x: solo los de fábrica; usa UserTypes::labels() o codes(); sale en la 11.0.0
     */
    const TYPES_USERS = UserTypes::CORE_LABELS;

    /**
     * @deprecated 10.44.x: solo los de fábrica; usa UserTypes::priorities() o priority(), y para ajustarlo 'priority' en user-types.php; sale en la 11.0.0
     */
    const TYPES_USER_PRIORITY = UserTypes::CORE_PRIORITY;

    /**
     * @deprecated 10.44.x: solo los de fábrica; usa UserTypes::hasAuthorityOverSameType(), y para ajustarlo 'authorityOverSameType' en user-types.php; sale en la 11.0.0
     */
    const TYPES_USER_DO_NOT_HAVE_AUTHORITY_OVER_SAME_TYPE = UserTypes::CORE_NO_AUTHORITY_OVER_SAME_TYPE;

    /**
     * @deprecated 10.44.x: solo los de fábrica; usa UserTypes::requiresOrganization(), y para ajustarlo 'organization' en user-types.php; sale en la 11.0.0
     */
    const TYPES_USER_DONT_REQUIRE_ORGANIZATION = UserTypes::CORE_NO_ORGANIZATION;

    /**
     * @deprecated 10.44.x: solo los de fábrica; usa UserTypes::shouldHaveProfile() o profileTypes(), y para ajustarlo 'profile' en user-types.php; sale en la 11.0.0
     */
    const TYPES_USER_SHOULD_HAVE_PROFILE = UserTypes::CORE_PROFILE;

    /**
     * @deprecated 10.44.x: solo los de fábrica; usa UserTypes::hasExternalLogin(), y para ajustarlo 'externalLogin' en user-types.php; sale en la 11.0.0
     */
    const TYPES_WITH_EXTERNAL_LOGIN = UserTypes::CORE_EXTERNAL_LOGIN;

    const LANG_GROUP = UserDataPackage::LANG_GROUP;
    const TABLE = 'pcsphp_users';

    /**
     * No se serializan nunca. Motivos, de files/dev/login-user-data-declared.json: password «nunca viaja: es el hash
     * de la contraseña»; meta «nunca viaja: JSON interno del mapper»; failedAttempts, «telemetría de seguridad»;
     * sessionsValidFrom, «condición de acceso, no dato del usuario».
     *
     * @var string[]
     */
    const HIDDEN_FIELDS = ['password', 'meta', 'failedAttempts', 'sessionsValidFrom'];

    protected $table = self::TABLE;

    protected $fields = [
        'id' => [
            'type' => 'bigint',
            'primary_key' => true,
        ],
        'organization' => [
            'type' => 'int',
            'null' => true,
        ],
        'password' => [
            'type' => 'varchar',
        ],
        'username' => [
            'type' => 'varchar',
        ],
        'firstname' => [
            'type' => 'varchar',
        ],
        'secondname' => [
            'type' => 'varchar',
            'null' => true,
            'default' => '',
        ],
        'firstLastname' => [
            'type' => 'varchar',
        ],
        'secondLastname' => [
            'type' => 'varchar',
            'null' => true,
            'default' => '',
        ],
        'email' => [
            'type' => 'varchar',
        ],
        'meta' => [
            'type' => 'json',
            'null' => true,
        ],
        'type' => [
            'type' => 'int',
        ],
        'status' => [
            'type' => 'int',
        ],
        'failedAttempts' => [
            'type' => 'int',
        ],
        'createdAt' => [
            'type' => 'datetime',
        ],
        'modifiedAt' => [
            'type' => 'datetime',
        ],
        //Un token de este usuario vale si nació DESPUÉS de esta fecha. NULL es «sin revocaciones».
        'sessionsValidFrom' => [
            'type' => 'datetime',
            'null' => true,
        ],
    ];

    /**
     * @param integer $id
     * @return static
     */
    public function __construct(?int $id = null)
    {
        parent::__construct($id);
    }

    /**
     * @inheritDoc
     */
    public function save()
    {

        if (self::isDuplicateUsername($this->username, -1)) {
            throw new \Exception(__(self::LANG_GROUP, "Ya existe el nombre de usuario."));
        }

        //Desde database 5.2.0 el padre deja en ->id el de la inserción: el perfil lo lee tras el alta.
        return parent::save();

    }

    /**
     * @inheritDoc
     */
    public function update()
    {

        if (self::isDuplicateUsername($this->username, $this->id)) {
            throw new \Exception(__(self::LANG_GROUP, "Ya existe el nombre de usuario."));
        }

        return parent::update();

    }

    /**
     * Las rutas de su rol que conserva un usuario acotado a lo suyo (sin aprobar por el módulo, o en un estado de
     * STATUSES_RESTRICTED_TO_OWN), además de las generales.
     *
     * @param string $routeName
     * @return bool
     */
    public static function keepsWhenRestricted(string $routeName): bool
    {
        return $routeName === 'configurations-integrations-mapbox-key'
            || str_starts_with($routeName, 'my-profile-admin-')
            || str_starts_with($routeName, 'my-organization-profile-admin-')
            || str_starts_with($routeName, 'profile-organization-admin-')
            || str_starts_with($routeName, 'profile-admin-')
        //Solo enviar la edición del propio perfil y los ajustes de su cuenta: «users-» entero concedería la gestión de usuarios.
            || $routeName === 'users-edit-request'
        //Quien actúa como otro tiene que poder volver: si el suplantado está recortado, terminar no puede dar 403.
            || $routeName === 'user-impersonation-end'
            || str_starts_with($routeName, 'user-system-features-')
            || str_starts_with($routeName, 'my-space-admin-')
            || str_starts_with($routeName, 'api-admin-')
            || str_starts_with($routeName, 'SAMPLE');
    }

    /**
     * El recorte: las rutas generales más las del rol que conserva keepsWhenRestricted(). Aplicarlo dos veces da lo mismo.
     *
     * @param string[] $allowedRoutes Las rutas del rol
     * @return string[]
     */
    public static function restrictRoutes(array $allowedRoutes): array
    {
        $generals = get_config('roles')['baseInitialSegmentedPermissions']['generals'] ?? [];
        $kept = array_filter($allowedRoutes, fn($e) => self::keepsWhenRestricted((string) $e));
        return array_values(array_unique(array_merge(is_array($generals) ? $generals : [], $kept)));
    }

    /**
     * Si puede administrar a los usuarios de ese tipo: crearlos, editarlos o cambiarles la contraseña. Prioridad suficiente
     * y, si quien actúa es de un tipo de fábrica, un rango no menor que el del otro; los del proyecto, solo por prioridad.
     *
     * @param int $type
     * @return bool
     */
    public function hasAuthorityOver(int $type)
    {
        $outranked = UserTypes::isCore((int) $this->type) && UserHierarchy::rank((int) $this->type) < UserHierarchy::rank($type);
        return !$outranked && $this->hasPriorityOver($type);
    }

    /**
     * Si la prioridad de su tipo alcanza la del otro, sin mirar el rango. Va aparte de hasAuthorityOver() porque aprobar un
     * perfil no es administrarlo: solo cambia su estado, y quien aprueba puede tener menos rango que el aprobado.
     *
     * @param int $type
     * @return bool
     */
    public function hasPriorityOver(int $type): bool
    {
        $typesOver = $this->getHigherPriorityTypes();
        $hasAuthority = !in_array((int) $type, $typesOver);
        //Verificar si el tipo tiene autoridad o no sobre su mismo tipo
        if (!UserTypes::hasAuthorityOverSameType($type)) {
            $hasAuthority = $hasAuthority && $type != $this->type;
        }
        return $hasAuthority;
    }

    /**
     * Los tipos con más prioridad que el de este usuario; sin usuario, todos los que tienen etiqueta.
     *
     * Se filtra por CLAVE: dos tipos pueden compartir prioridad, y darle la vuelta al array se comería uno.
     *
     * @return int[]
     */
    public function getHigherPriorityTypes()
    {
        if ($this->id === null) {
            return UserTypes::codes();
        }

        $currentPriority = UserTypes::priority((int) $this->type);
        return array_keys(array_filter(UserTypes::priorities(), fn(int $priority): bool => $priority > $currentPriority));
    }

    /**
     * @return string
     */
    public function getNames()
    {

        $fullname = [
            $this->firstname,
            $this->secondname,
        ];

        $fullname = implode(' ', array_filter($fullname, function ($e) {
            return is_string($e) && mb_strlen(trim($e)) > 0;
        }));

        return $fullname;

    }

    /**
     * @return string
     */
    public function getLastNames()
    {

        $fullname = [
            $this->firstLastname,
            $this->secondLastname,
        ];

        $fullname = implode(' ', array_filter($fullname, function ($e) {
            return is_string($e) && mb_strlen(trim($e)) > 0;
        }));

        return $fullname;

    }

    /**
     * @return string
     */
    public function getFullName()
    {

        $fullname = [
            $this->firstname,
            $this->secondname,
            $this->firstLastname,
            $this->secondLastname,
        ];

        $fullname = implode(' ', array_filter($fullname, function ($e) {
            return is_string($e) && mb_strlen(trim($e)) > 0;
        }));

        return $fullname;

    }

    /**
     * @return array
     */
    public function getPublicData()
    {
        $data = $this->humanReadable();
        unset($data['password']);
        unset($data['modifiedAt']);
        unset($data['createdAt']);
        unset($data['failedAttempts']);
        unset($data['status']);
        return $data;
    }

    /**
     * @param mixed $where
     * @return \stdClass|null
     */
    public function getWhere($where)
    {
        $model = $this->getModel();
        $model->resetAll();
        $result = $model
            ->select()
            ->where($where)
            ->row();
        return is_object($result) ? $result : null;
    }

    /**
     * @param mixed $username
     * @return object|null
     */
    public function getByUsername($username)
    {
        $model = $this->getModel();
        $model->resetAll();
        $result = $model
            ->select()
            ->where(['username' => $username])
            ->row();
        return is_object($result) ? $result : null;
    }

    /**
     * @param mixed $id
     * @return object|null
     */
    public function getByID($id)
    {
        //El id se valida antes de consultar: ligado, una cadena como "1' OR ..." se convierte en el entero 1.
        if (!(is_int($id) || (is_string($id) && ctype_digit($id))) || (int) $id <= 0) {
            return null;
        }
        $model = $this->getModel();
        $model->resetAll();
        $result = $model
            ->select()
            ->where(new WhereSegment([WhereItem::isEqual('id', (int) $id)]))
            ->row();
        return is_object($result) ? $result : null;
    }

    /**
     * @param mixed $email
     * @return object|null
     */
    public function getByEmail($email)
    {
        $model = $this->getModel();
        $model->resetAll();
        $result = $model
            ->select()
            ->where(['email' => $email])
            ->row();
        return is_object($result) ? $result : null;
    }

    /**
     * @param mixed $username
     * @param mixed $id
     * @return bool
     */
    public function changeUsername($username, $id)
    {
        $this->updateModifiedAt($id);
        $model = $this->getModel();
        $model->resetAll();
        return $model->update([
            'username' => $username,
        ])->where(['id' => $id])->execute();
    }

    /**
     * @param mixed $criterio
     * @param mixed $password
     * @param mixed $isEmail
     * @return bool
     */
    public function changePassword($criterio, $password, $isEmail = true)
    {
        $this->updateModifiedAt($criterio, $isEmail);
        if ($isEmail) {
            $model = $this->getModel();
            $model->resetAll();
            return $model->update([
                'password' => $password,
            ])->where(['email' => $criterio])->execute();
        } else {
            $model = $this->getModel();
            $model->resetAll();
            return $model->update([
                'password' => $password,
            ])->where(['id' => $criterio])->execute();
        }
    }

    /**
     * @param mixed $firstname
     * @param mixed $id
     * @return bool
     */
    public function changeFirstName($firstname, $id)
    {
        $this->updateModifiedAt($id);
        $model = $this->getModel();
        $model->resetAll();
        return $model->update([
            'firstname' => $firstname,
        ])->where(['id' => $id])->execute();
    }

    /**
     * @param mixed $secondname
     * @param mixed $id
     * @return bool
     */
    public function changeSecondName($secondname, $id)
    {
        $this->updateModifiedAt($id);
        $model = $this->getModel();
        $model->resetAll();
        return $model->update([
            'secondname' => $secondname,
        ])->where(['id' => $id])->execute();
    }

    /**
     * @param mixed $fristLastname
     * @param mixed $id
     * @return bool
     */
    public function changeFirstLastname($fristLastname, $id)
    {
        $this->updateModifiedAt($id);
        $model = $this->getModel();
        $model->resetAll();
        return $model->update([
            'fristLastname' => $fristLastname,
        ])->where(['id' => $id])->execute();
    }

    /**
     * @param mixed $second_lastname
     * @param mixed $id
     * @return bool
     */
    public function changeSecondLastname($second_lastname, $id)
    {
        $this->updateModifiedAt($id);
        $model = $this->getModel();
        $model->resetAll();
        return $model->update([
            'secondLastname' => $second_lastname,
        ])->where(['id' => $id])->execute();
    }

    /**
     * @param mixed $email
     * @param mixed $id
     * @return bool
     */
    public function changeEmail($email, $id)
    {
        $this->updateModifiedAt($id);
        $model = $this->getModel();
        $model->resetAll();
        return $model->update([
            'email' => $email,
        ])->where(['id' => $id])->execute();
    }

    /**
     * Cambia el tipo y, si el nuevo lleva perfil, lo garantiza (UserProfileMapper::ensureFor(), P266).
     *
     * @param mixed $type
     * @param mixed $id
     * @return bool
     */
    public function changeType($type, $id)
    {
        $this->updateModifiedAt($id);
        $model = $this->getModel();
        $model->resetAll();
        $changed = $model->update([
            'type' => $type,
        ])->where(['id' => $id])->execute();
        return $changed && UserProfileMapper::ensureFor((int) $id);
    }

    /**
     * @param mixed $status
     * @param mixed $id
     * @return bool
     */
    public function changeStatus($status, $id)
    {
        $this->updateModifiedAt($id);
        //Bloquear guarda en `meta` el estado de antes, en la misma sentencia, con lo leído en el WHERE (otra escritura de
        //`meta` no se pierde: se relee una vez). Un `meta` que no es un objeto JSON se deja (el desbloqueo usa su respaldo).
        if ((int) $status === self::STATUS_USER_ATTEMPTS_BLOCK) {
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $fresh = static::freshStatusAndRawMeta((int) $id);
                if ($fresh === null || $fresh['status'] === self::STATUS_USER_ATTEMPTS_BLOCK) {
                    return true;
                }
                $meta = self::metaObjectOf($fresh['meta']);
                if ($meta !== null) {
                    $meta->{self::META_STATUS_BEFORE_BLOCK} = $fresh['status'];
                }
                $statement = self::model()->prepare('UPDATE `' . self::TABLE . '` SET meta = ?, status = ? WHERE id = ? AND meta <=> ? AND status = ? AND status <> ?');
                //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o escribe o lanza; lo que cuenta es el rowCount().
                $statement->execute([
                    $meta !== null ? self::metaToStore($meta) : $fresh['meta'],
                    self::STATUS_USER_ATTEMPTS_BLOCK,
                    (int) $id,
                    $fresh['meta'],
                    $fresh['status'],
                    self::STATUS_USER_ATTEMPTS_BLOCK,
                ]);
                if ($statement->rowCount() > 0) {
                    return true;
                }
            }
            //RETORNO-IGNORADO: lo que importa es dejar constancia; la referencia no tiene a quién darse.
            log_exception(new \RuntimeException("Bloqueo no aplicado al usuario {$id}: su estado o su meta cambiaron dos veces entre la lectura y la escritura."));
            return false;
        }
        $model = $this->getModel();
        $model->resetAll();
        return $model->update([
            'status' => $status,
        ])->where(['id' => $id])->execute();
    }

    /**
     * Desbloquea al bloqueado por intentos y le devuelve el estado que tenía al bloquearse. A quien no está bloqueado
     * no lo toca.
     *
     * @param int $id
     * @param int $statusIfNoneSaved Para un bloqueo sin estado guardado (anterior a guardarlo)
     * @param int|null $statusOverride Manda sobre lo guardado (un perfil rechazado vuelve rechazado). Los dos los decide
     *                                 quien llama: el modelo no conoce las aprobaciones
     * @return bool Si desbloqueó: false también si otra petición lo cambió antes
     */
    public function unblockFromAttempts(int $id, int $statusIfNoneSaved, ?int $statusOverride = null): bool
    {
        $path = '$.' . self::META_STATUS_BEFORE_BLOCK;
        //El estado, lo guardado que se leyó y el `meta` leído, en el WHERE: si algo cambió, no se pisa; se relee una vez y,
        //si no casa, no se desbloquea. La clave se quita en PHP y `meta` se escribe con el formato del mapper.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $fresh = static::freshStatusAndMeta($id);
            if ($fresh === null || $fresh['status'] !== self::STATUS_USER_ATTEMPTS_BLOCK) {
                return false;
            }
            $rawSaved = $fresh['meta'][self::META_STATUS_BEFORE_BLOCK] ?? null;
            $status = $statusOverride ?? self::validStatusBeforeBlock($rawSaved) ?? $statusIfNoneSaved;
            $row = static::freshStatusAndRawMeta($id);
            $raw = $row === null ? null : $row['meta'];
            //Vacío, NULL o '[]' se quedan como están (como el IF(JSON_VALID…) de antes); lo que no es objeto, también.
            $meta = in_array($raw, [null, '', '[]'], true) ? null : self::metaObjectOf($raw);
            if ($meta !== null) {
                unset($meta->{self::META_STATUS_BEFORE_BLOCK});
            }
            $this->updateModifiedAt($id);
            $statement = self::model()->prepare('UPDATE `' . self::TABLE . '` SET status = ?, failedAttempts = 0, meta = ?'
                . ' WHERE id = ? AND status = ? AND meta <=> ? AND ' . self::sqlSavedStatusIs());
            $statement->execute([$status, $meta !== null ? self::metaToStore($meta) : $raw, $id, self::STATUS_USER_ATTEMPTS_BLOCK, $raw, $path, $path, $path, self::validStatusBeforeBlock($rawSaved) ?? -1]);
            if ($statement->rowCount() > 0) {
                return true;
            }
        }
        //RETORNO-IGNORADO: lo que importa es dejar constancia; la referencia no tiene a quién darse.
        log_exception(new \RuntimeException("Desbloqueo no aplicado al usuario {$id}: su estado guardado cambió dos veces entre la lectura y la escritura."));
        return false;
    }

    /**
     * Guarda una clave en `meta` sin perder el resto: lee, pone la clave y escribe con el formato del mapper (metaToStore()),
     * con lo leído en el WHERE; si otra escritura llegó entre medias, relee una vez. El valor se guarda como texto.
     *
     * @param int $id
     * @param string $key Letras, cifras y _; empieza por letra
     * @param string $value
     * @return bool
     * @throws \InvalidArgumentException Con una clave que no tiene esa forma: va dentro de una ruta JSON
     */
    public static function setMetaValue(int $id, string $key, string $value): bool
    {
        return self::writeMetaKey($id, $key, $value);
    }

    /**
     * Quita una clave de `meta` sin perder el resto, como setMetaValue(). Sin la clave, no escribe y devuelve true.
     *
     * @param int $id
     * @param string $key Letras, cifras y _; empieza por letra
     * @return bool
     * @throws \InvalidArgumentException Con una clave que no tiene esa forma
     */
    public static function removeMetaValue(int $id, string $key): bool
    {
        return self::writeMetaKey($id, $key, null);
    }

    /**
     * @param int $id
     * @param string $key
     * @param string|null $value null: quitar la clave
     * @return bool
     * @throws \InvalidArgumentException Con una clave que no tiene esa forma
     */
    private static function writeMetaKey(int $id, string $key, ?string $value): bool
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $key) !== 1) {
            throw new \InvalidArgumentException("Clave de meta no válida: {$key}");
        }
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $fresh = static::freshStatusAndRawMeta($id);
            //Sin usuario, o con un `meta` que no es un objeto JSON, no se escribe nada (como el CASE de antes).
            $meta = $fresh === null ? null : self::metaObjectOf($fresh['meta']);
            if ($fresh === null || $meta === null) {
                return true;
            }
            if ($value === null) {
                unset($meta->{$key});
            } else {
                $meta->{$key} = $value;
            }
            $text = self::metaToStore($meta);
            if ($text === $fresh['meta']) {
                return true;
            }
            $statement = self::model()->prepare('UPDATE `' . self::TABLE . '` SET meta = ? WHERE id = ? AND meta <=> ?');
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o escribe o lanza; lo que cuenta es el rowCount().
            $statement->execute([$text, $id, $fresh['meta']]);
            if ($statement->rowCount() > 0) {
                return true;
            }
        }
        //RETORNO-IGNORADO: lo que importa es dejar constancia; la referencia no tiene a quién darse.
        log_exception(new \RuntimeException("Meta no guardado en el usuario {$id} ({$key}): cambió dos veces entre la lectura y la escritura."));
        return false;
    }

    /**
     * Una clave de `meta`, fresca de la base.
     *
     * @param int $id
     * @param string $key
     * @return mixed null si no está
     */
    public static function metaValue(int $id, string $key)
    {
        $fresh = static::freshStatusAndMeta($id);
        return $fresh['meta'][$key] ?? null;
    }

    /**
     * El estado que tenía al bloquearse, si sigue bloqueado y lo tiene guardado.
     *
     * @param int $id
     * @return int|null
     */
    public static function statusBeforeBlock(int $id): ?int
    {
        $fresh = static::freshStatusAndMeta($id);
        if ($fresh === null || $fresh['status'] !== self::STATUS_USER_ATTEMPTS_BLOCK) {
            return null;
        }
        return self::validStatusBeforeBlock($fresh['meta'][self::META_STATUS_BEFORE_BLOCK] ?? null);
    }

    /**
     * Una transición de estado sobre un bloqueado: se aplica a su estado guardado y el usuario sigue bloqueado. Así una
     * aprobación o un rechazo resueltos durante el bloqueo no se pierden al desbloquear.
     *
     * @param int $id
     * @param int[] $from Los estados guardados que la transición mueve
     * @param int $to
     * @return bool Si la aplicó
     */
    public static function transitionStatusBeforeBlock(int $id, array $from, int $to): bool
    {
        //Con lo leído en el WHERE: si cambió, no se pisa; se relee una vez y, si no casa, no se transiciona. El estado se
        //guarda como número: validStatusBeforeBlock() no reconoce "1".
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $saved = static::statusBeforeBlock($id);
            if ($saved === null || !in_array($saved, $from, true)) {
                return false;
            }
            $fresh = static::freshStatusAndRawMeta($id);
            $meta = $fresh === null ? null : self::metaObjectOf($fresh['meta']);
            if ($fresh !== null && $meta !== null && $fresh['status'] === self::STATUS_USER_ATTEMPTS_BLOCK && self::validStatusBeforeBlock($meta->{self::META_STATUS_BEFORE_BLOCK} ?? null) === $saved) {
                $meta->{self::META_STATUS_BEFORE_BLOCK} = $to;
                $text = self::metaToStore($meta);
                if ($text === $fresh['meta']) {
                    return true;
                }
                $statement = self::model()->prepare('UPDATE `' . self::TABLE . '` SET meta = ? WHERE id = ? AND status = ? AND meta <=> ?');
                //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o escribe o lanza; lo que cuenta es el rowCount().
                $statement->execute([$text, $id, self::STATUS_USER_ATTEMPTS_BLOCK, $fresh['meta']]);
                if ($statement->rowCount() > 0) {
                    return true;
                }
            }
        }
        //RETORNO-IGNORADO: lo que importa es dejar constancia; la referencia no tiene a quién darse.
        log_exception(new \RuntimeException("Transición no aplicada al usuario {$id}: su estado guardado cambió dos veces entre la lectura y la escritura."));
        return false;
    }

    /**
     * Si un usuario entra solo a lo suyo: pendiente o rechazado, y el bloqueado que lo era al bloquearse o del que no se
     * guardó nada. Un bloqueado que era activo conserva su rol: el bloqueo protege la contraseña, no recorta.
     *
     * @param int $id
     * @param int $status
     * @return bool
     */
    public static function isRestrictedToOwn(int $id, int $status): bool
    {
        if (in_array($status, self::STATUSES_RESTRICTED_TO_OWN, true)) {
            return true;
        }
        if ($status !== self::STATUS_USER_ATTEMPTS_BLOCK) {
            return false;
        }
        $saved = static::statusBeforeBlock($id);
        return $saved === null || in_array($saved, self::STATUSES_RESTRICTED_TO_OWN, true);
    }

    /**
     * Lo guardado en `meta`, en SQL con la misma regla que validStatusBeforeBlock(): un entero JSON de los que entran, y
     * si no (sin clave, otro tipo, otro valor, `meta` no JSON), -1, que es «sin guardado». Por tipo y no por texto: como
     * texto, un `true` o un `1.0` no casaban nunca y el desbloqueo fallaba para siempre. Cuatro marcadores: la ruta tres
     * veces y el valor de validStatusBeforeBlock() ?? -1.
     *
     * @return string
     */
    private static function sqlSavedStatusIs(): string
    {
        //La pertenencia, sobre el texto JSON exacto: `3e0` es INTEGER para MariaDB y CAST lo da como 3, pero PHP lo decodifica
        //como float y no lo reconoce.
        $allowed = implode(', ', array_map(fn ($status) => "'" . (int) $status . "'", self::STATUSES_OK_FOR_LOGIN_ON_NO_REQUIRE_APPROBATION));
        return "IF(JSON_VALID(meta) AND JSON_TYPE(JSON_EXTRACT(meta, ?)) = 'INTEGER' AND CAST(JSON_EXTRACT(meta, ?) AS CHAR) IN ({$allowed}),"
            . ' CAST(JSON_EXTRACT(meta, ?) AS SIGNED), -1) = ?';
    }

    /**
     * Una transición de estado, en la base: si está bloqueado, sobre lo guardado (sigue en 2); si no, sobre el estado vivo,
     * con el leído en el WHERE. Así una resolución que pierde la carrera con el desbloqueo no se pierde: se aplica al
     * estado al que volvió.
     *
     * @param int $id
     * @param int[] $from
     * @param int $to
     * @return bool Si la aplicó
     */
    public static function applyStatusTransition(int $id, array $from, int $to): bool
    {
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $fresh = static::freshStatusAndMeta($id);
            if ($fresh === null) {
                return false;
            }
            if ($fresh['status'] === self::STATUS_USER_ATTEMPTS_BLOCK) {
                $saved = self::validStatusBeforeBlock($fresh['meta'][self::META_STATUS_BEFORE_BLOCK] ?? null);
                if ($saved === null || !in_array($saved, $from, true)) {
                    return false;
                }
                if (static::transitionStatusBeforeBlock($id, $from, $to)) {
                    return true;
                }
                continue;
            }
            if (!in_array($fresh['status'], $from, true)) {
                return false;
            }
            $statement = self::model()->prepare('UPDATE `' . self::TABLE . '` SET status = ? WHERE id = ? AND status = ?');
            $statement->execute([$to, $id, $fresh['status']]);
            if ($statement->rowCount() > 0) {
                (new static())->updateModifiedAt($id);
                return true;
            }
        }
        //RETORNO-IGNORADO: lo que importa es dejar constancia; la referencia no tiene a quién darse.
        log_exception(new \RuntimeException("Transición de estado no aplicada al usuario {$id}: su estado cambió dos veces entre la lectura y la escritura."));
        return false;
    }

    /**
     * El estado que cuenta para una resolución: el vivo, o el guardado si está bloqueado (null si no hay guardado).
     *
     * @param int $id
     * @return int|null
     */
    public static function effectiveStatus(int $id): ?int
    {
        $fresh = static::freshStatusAndMeta($id);
        if ($fresh === null) {
            return null;
        }
        return $fresh['status'] === self::STATUS_USER_ATTEMPTS_BLOCK ? self::validStatusBeforeBlock($fresh['meta'][self::META_STATUS_BEFORE_BLOCK] ?? null) : $fresh['status'];
    }

    /**
     * Solo se bloquea a quien puede iniciar sesión: otro valor guardado no es de un bloqueo y no se devuelve.
     *
     * @param mixed $saved
     * @return int|null
     */
    private static function validStatusBeforeBlock($saved): ?int
    {
        return is_int($saved) && in_array($saved, self::STATUSES_OK_FOR_LOGIN_ON_NO_REQUIRE_APPROBATION, true) ? $saved : null;
    }

    /**
     * Si el usuario existe y no está Eliminado. Un Eliminado deja de existir en la práctica (PO, 2026-10-16): no se elige,
     * aunque su fila se conserve por sus relaciones.
     *
     * @param int $id
     * @return bool
     */
    public static function existsAndNotDeleted(int $id): bool
    {
        $fresh = static::freshStatusAndMeta($id);
        return $fresh !== null && $fresh['status'] !== self::STATUS_USER_DELETED;
    }

    /**
     * `meta` con el texto que escribiría el mapper para un campo 'json': EntityMapper::castPHPToSQLTypes('json', …), que es
     * json_encode() sin flags (piecesphp/database, EntityMapper.php:1766-1771), sobre el objeto que da su hidratación,
     * json_decode() sin asociativo (:1843-1848). Así un guardado sin cambios no cuenta una fila (#2826, P329 a).
     *
     * @param \stdClass $meta
     * @return string
     */
    public static function metaToStore(\stdClass $meta): string
    {
        return (string) EntityMapper::castPHPToSQLTypes('json', $meta);
    }

    /**
     * El `meta` guardado reescrito con metaToStore(), o null si no es un objeto JSON (vacío, NULL, '[]', inválido u otro
     * valor JSON): lo que normaliza users-meta-normalize.
     *
     * @param string|null $raw
     * @return string|null
     */
    public static function normalizedMeta(?string $raw): ?string
    {
        if ($raw === null || $raw === '' || $raw === '[]') {
            return null;
        }
        $meta = self::metaObjectOf($raw);
        return $meta === null ? null : self::metaToStore($meta);
    }

    /**
     * El `meta` como objeto para escribirle una clave: vacío, NULL o '[]' empiezan uno nuevo; un objeto JSON se decodifica;
     * cualquier otra cosa da null (no se toca).
     *
     * @param string|null $raw
     * @return \stdClass|null
     */
    private static function metaObjectOf(?string $raw): ?\stdClass
    {
        if ($raw === null || $raw === '' || $raw === '[]') {
            return new \stdClass();
        }
        $decoded = json_decode($raw);
        return $decoded instanceof \stdClass ? $decoded : null;
    }

    /**
     * El estado y el `meta` crudo, frescos de la base: lo que las escrituras de `meta` comparan en su WHERE. Sobrescribible
     * en las pruebas, como freshStatusAndMeta(), para provocar una escritura entre la lectura y el UPDATE.
     *
     * @param int $id
     * @return array{status:int,meta:string|null}|null
     */
    protected static function freshStatusAndRawMeta(int $id): ?array
    {
        $statement = self::model()->prepare('SELECT status, meta FROM `' . self::TABLE . '` WHERE id = ?');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o lee o lanza; lo que cuenta es el fetch().
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return ['status' => (int) $row['status'], 'meta' => $row['meta'] === null ? null : (string) $row['meta']];
    }

    /**
     * El estado y el `meta` del usuario, frescos de la base (no los que este mapper leyó antes).
     *
     * @param int $id
     * @return array{status:int,meta:array<string,mixed>}|null
     */
    protected static function freshStatusAndMeta(int $id): ?array
    {
        $model = self::model();
        $model->resetAll();
        $model->select(['status', 'meta'])->where(new WhereSegment([WhereItem::isEqual('id', $id)]))->execute();
        $row = ((array) $model->result())[0] ?? null;
        if (!is_object($row)) {
            return null;
        }
        $row = get_object_vars($row);
        $raw = $row['meta'] ?? null;
        $meta = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;
        $meta = is_object($meta) ? (array) json_decode((string) json_encode($meta), true) : $meta;
        return [
            'status' => (int) ($row['status'] ?? -1),
            'meta' => is_array($meta) ? $meta : [],
        ];
    }

    /**
     * Quien pasa a un estado que index.php ya rechaza pierde sus sesiones: los archivos protegidos solo miran la sesión.
     * Lo llama todo el que escriba el estado de un usuario; el bloqueo por intentos no entra (lo provoca un tercero).
     *
     * @param int $id
     * @param int $before El estado guardado antes de escribir
     * @param int $after El que se acaba de guardar
     * @return bool Si cerró sus sesiones
     */
    public static function closeSessionsIfInactivated(int $id, int $before, int $after): bool
    {
        if (!in_array($after, self::STATUSES_INACTIVE_EQUIVALENT, true) || in_array($before, self::STATUSES_INACTIVE_EQUIVALENT, true)) {
            return false;
        }
        return (new self())->revokeSessions($id);
    }

    /**
     * Cierra todas las sesiones del usuario: mueve su marca `sessionsValidFrom` a ahora (ADR 0026).
     *
     * Solo esa columna: `update()` reescribiría la fila entera con lo que el mapper leyó antes. La hora sale de PHP
     * y no de la base porque `index.php` la compara con el `created` del token, que también es de PHP; un token nacido
     * en este mismo segundo queda revocado (`<=`).
     *
     * @param int $id
     * @param string $reason El motivo que queda en sus filas de sesión (UserSessions::REASON_*)
     * @return bool
     */
    public function revokeSessions(int $id, string $reason = UserSessions::REASON_REVOKE_ALL_USER): bool
    {
        $model = $this->getModel();
        $model->resetAll();
        $marked = $model->update([
            'sessionsValidFrom' => date('Y-m-d H:i:s'),
        ])->where(['id' => $id])->execute() === true;
        //Y sus filas (fase B): la marca sigue siendo la que echa; la fila dice en la lista que ya no está abierta.
        if ($marked) {
            $actor = getLoggedFrameworkUser();
            UserSessions::closeAllOfUser($id, $actor !== null ? (int) $actor->id : null, $reason);
            McpApiKeys::onOwnerSessionsClosed($id, $reason);
        }
        return $marked;
    }

    /**
     * Cuántos root activos quedan sin contar a uno: type root, estado fuera de STATUSES_INACTIVE_EQUIVALENT, sin el de
     * sistema. Bloquea esas filas (FOR UPDATE): se llama dentro de la transacción que va a quitarle el root a $exceptID.
     *
     * @param int $exceptID
     * @return int
     */
    public static function otherActiveRootsCount(int $exceptID): int
    {
        $inactive = implode(', ', array_map('intval', self::STATUSES_INACTIVE_EQUIVALENT));
        $statement = self::model()->prepare('SELECT COUNT(*) FROM `' . self::TABLE . "` WHERE type = ? AND status NOT IN ({$inactive}) AND id <> ? AND " . self::excludeSystemUserSQL() . ' FOR UPDATE');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o cuenta o lanza.
        $statement->execute([self::TYPE_USER_ROOT, $exceptID]);
        return (int) $statement->fetchColumn();
    }

    /**
     * @param mixed $id
     * @return int Los intentos fallidos
     */
    public function updateAttempts($id)
    {
        $user = $this->getByID($id);
        if (is_object($user)) {
            $model = $this->getModel();
            $model->resetAll();
            $model->update([
                'failedAttempts' => ($user->failedAttempts + 1),
            ])->where(['id' => $id])->execute();
            $user = $this->getByID($id);
            return is_object($user) ? $user->failedAttempts : 0;
        } else {
            return 0;
        }
    }

    /**
     * @param mixed $criterio
     * @return bool
     */
    public function updateModifiedAt($criterio, $isEmail = false)
    {
        if ($isEmail) {
            $model = $this->getModel();
            $model->resetAll();
            return $model->update([
                'modifiedAt' => date('Y-m-d H:i:s'),
            ])->where(['email' => $criterio])->execute();
        } else {
            $model = $this->getModel();
            $model->resetAll();
            return $model->update([
                'modifiedAt' => date('Y-m-d H:i:s'),
            ])->where(['id' => $criterio])->execute();
        }
    }

    /**
     * @param mixed $id
     * @return bool
     */
    public function resetAttempts($id)
    {
        $model = $this->getModel();
        $model->resetAll();
        return $model->update([
            'failedAttempts' => 0,
        ])->where(['id' => $id])->execute();
    }

    /**
     * Devuelve los valores de STATUSES pasados por función __()
     *
     * @return array<int,string>
     */
    public static function statuses()
    {
        $options = self::STATUSES;
        foreach ($options as $key => $value) {
            $options[$key] = __(self::LANG_GROUP, $value);
        }
        return $options;
    }

    /**
     * Devuelve los valores de STATUSES_FOR_DISPLAY_QUERY pasados por función __()
     *
     * @return array<int,string>
     */
    public static function statusesForDisplayQuery()
    {
        $options = self::STATUSES_FOR_DISPLAY_QUERY;
        foreach ($options as $key => $value) {
            $options[$key] = __(self::LANG_GROUP, $value);
        }
        return $options;
    }

    /**
     * @param int $type
     * @param int[] $ignoreIDs
     * @return \stdClass[]
     */
    public static function getUsersByType(int $type, array $ignoreIDs = [])
    {

        $model = self::model();

        $where = [
            "type = {$type}",
            'AND ' . self::excludeSystemUserSQL(),
        ];

        if (!empty($ignoreIDs)) {

            //Como enteros: la lista va escrita en el SQL, no por marcador (IN no lo admite).
            $ignoreIDs = implode(', ', array_map('intval', $ignoreIDs));
            $where[] = "AND id NOT IN ({$ignoreIDs})";
        }

        $model->select()->where(implode(' ', $where));

        $model->execute();

        $result = $model->result();

        return is_array($result) ? $result : [];

    }

    /**
     * @param int[] $types
     * @param int[] $ignoreIDs
     * @return \stdClass[]
     */
    public static function getUsersByTypes(array $types, array $ignoreIDs = [])
    {

        $model = self::model();

        $where = [
            '(type = ' . implode(' OR type = ', array_map('intval', $types)) . ')',
            'AND ' . self::excludeSystemUserSQL(),
        ];

        if (!empty($ignoreIDs)) {

            //Como enteros: la lista va escrita en el SQL, no por marcador (IN no lo admite).
            $ignoreIDs = implode(', ', array_map('intval', $ignoreIDs));
            $where[] = "AND id NOT IN ({$ignoreIDs})";
        }

        $model->select()->where(implode(' ', $where));

        $model->execute();

        $result = $model->result();

        return is_array($result) ? $result : [];

    }

    /**
     * @param int[] $ids
     * @return \stdClass[]
     */
    public static function getUsersByIDs(array $ids = [])
    {

        $model = self::model();

        //Como enteros: la lista va escrita en el SQL, no por marcador (IN no lo admite).
        $ids = !empty($ids) ? implode(', ', array_map('intval', $ids)) : -1;
        $where = [
            "id IN ({$ids})",
        ];

        $model->select()->where(implode(' ', $where));

        $model->execute();

        $result = $model->result();

        return is_array($result) ? $result : [];

    }

    /**
     * @return array
     */
    public static function getTypesUser()
    {

        $types = [];
        $assignable = UserTypes::assignableCodes();

        foreach (UserTypes::labels() as $key => $value) {

            if (in_array($key, $assignable, true) && Roles::roleExists($key)) {
                $types[$key] = __(self::LANG_GROUP, $value);
            }

        }

        return $types;

    }

    /**
     * @return string|null
     */
    public static function getTypeUserName(int $type)
    {
        $userTypes = self::getTypesUser();
        return $userTypes[$type] ?? null;
    }

    /**
     * Un array listo para ser usado en array_to_html_options
     * @param string $defaultLabel
     * @param string $defaultValue
     * @return array
     */
    public static function typesUserForSelect(string $defaultLabel = '', string $defaultValue = '')
    {
        $defaultLabel = $defaultLabel !== '' ? $defaultLabel : __(self::LANG_GROUP, 'Tipos de usuario');
        $options = [];
        $options[$defaultValue] = $defaultLabel;

        $types = self::getTypesUser();

        foreach ($types as $k => $i) {
            $options[$k] = $i;
        }

        return $options;
    }

    /**
     * Un array listo para ser usado en array_to_html_options de los usuario de una organización que pueden ser administradores
     * @param int $organizationID
     * @param string $defaultLabel
     * @param string $defaultValue
     * @return array
     */
    public static function allOrganizationUsersCanBeAdminForSelect(int $organizationID, string $defaultLabel = '', string $defaultValue = '')
    {

        $model = self::model();
        $table = self::TABLE;
        $allowerdTypes = implode(', ', array_map('intval', OrganizationMapper::PROFILE_EDITOR));

        $defaultLabel = $defaultLabel !== '' ? $defaultLabel : __(self::LANG_GROUP, 'Usuarios');
        $options = [];
        $options[$defaultValue] = $defaultLabel;

        //Un usuario Eliminado deja de existir en la práctica: no se elige como encargado.
        $model->select(self::fieldsToSelect())->where(implode(' ', [
            "{$table}.organization = {$organizationID} AND",
            "{$table}.type IN ({$allowerdTypes}) AND",
            "{$table}.status != " . self::STATUS_USER_DELETED,
        ]));
        $model->execute();
        $users = $model->result();

        foreach ($users ?? [] as $user) {
            $userMapper = new UsersModel($user->id);
            $options[(string) $userMapper->id] = $userMapper->getFullName() . " ({$userMapper->username})";
        }

        return $options;
    }

    /**
     * @param string $username
     * @param string $email
     * @return bool
     */
    public static function isDuplicate(string $username, string $email)
    {
        $model = self::model();
        $model->resetAll();

        $model->select()->where([
            'username' => [
                '=' => $username,
                'and_or' => 'OR',
            ],
            'email' => [
                '=' => $email,
            ],
        ])->execute();

        return !empty($model->result());
    }

    /**
     * @param int|null $id
     * @return bool
     */
    public static function isSystemUser(?int $id): bool
    {
        return $id === self::SYSTEM_USER_ID;
    }

    /**
     * El criterio que deja fuera al usuario de sistema, para un WhereSegment.
     *
     * @param string $idColumn La columna del id, escrita en el código
     * @param string $afterOperator
     * @return WhereItem
     */
    public static function excludeSystemUserWhereItem(string $idColumn = 'id', string $afterOperator = WhereItem::AND_OPERATOR): WhereItem
    {
        return new WhereItem($idColumn, WhereItem::NOT_EQUAL_OPERATOR, self::SYSTEM_USER_ID, $afterOperator);
    }

    /**
     * El mismo criterio en SQL, para las consultas que se arman como cadena. Solo constantes.
     *
     * @param string $idColumn La columna del id, escrita en el código
     * @return string
     */
    public static function excludeSystemUserSQL(string $idColumn = 'id'): string
    {
        return "{$idColumn} != " . self::SYSTEM_USER_ID;
    }

    /**
     * @param string $email
     * @param int $id
     * @return bool
     */
    public static function isDuplicateEmail(string $email, int $id = -1)
    {
        $model = self::model();
        $model->resetAll();

        $model->select()->where([
            'email' => [
                '=' => $email,
            ],
            'id' => [
                '!=' => $id,
            ],
        ])->execute();

        return !empty($model->result());
    }

    /**
     * @param string $username
     * @param int $id
     * @return bool
     */
    public static function isDuplicateUsername(string $username, int $id = -1)
    {
        $model = self::model();
        $model->resetAll();

        $model->select()->where([
            'username' => [
                '=' => $username,
            ],
            'id' => [
                '!=' => $id,
            ],
        ]);

        $model->execute();

        return !empty($model->result());
    }

    /**
     * Campos extra:
     *  - idPadding
     *  - fullname
     *  - names
     *  - lastNames
     *  - typeName
     *  - statusText
     * @return string[]
     */
    protected static function fieldsToSelect()
    {

        $table = self::TABLE;
        $secondNameSegment = "IF({$table}.secondname IS NOT NULL, CONCAT(' ', {$table}.secondname), '')";
        $secondLastNameSegment = "IF({$table}.secondLastname IS NOT NULL, CONCAT(' ', {$table}.secondLastname), '')";
        //Literal hexadecimal: la etiqueta es del SERVIDOR, pero editable por traducción dinámica (ADR 0009, T2 de #040).
        $typesJSON = json_encode((object) UserTypes::labels(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        $statusDisplay = self::statusesForDisplayQuery();
        $statusDisplayJSON = json_encode((object) $statusDisplay, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        //El hash de la contraseña nunca sale en un SELECT de listado: se leía en rawData (#054).
        $columns = array_values(array_filter(array_keys((new UsersModel)->getFields()), fn ($f) => $f !== 'password'));
        $fields = array_map(function ($f) use ($table) {
            return "{$table}.{$f}";
        }, $columns);
        $fieldsToAdd = [
            "LPAD({$table}.id, GREATEST(5, CHAR_LENGTH({$table}.id)), '0') AS idPadding",
            "TRIM(CONCAT(TRIM(CONCAT({$table}.firstname, {$secondNameSegment})), ' ', TRIM(CONCAT({$table}.firstLastname, {$secondLastNameSegment})))) AS fullname",
            "TRIM(CONCAT(TRIM({$table}.firstname), {$secondNameSegment})) AS names",
            "TRIM(CONCAT({$table}.firstLastname, {$secondLastNameSegment})) AS lastNames",
            "JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($typesJSON) . ", CONCAT('$.', {$table}.type))) AS typeName",
            "JSON_UNQUOTE(JSON_EXTRACT(" . sqlStringLiteral($statusDisplayJSON) . ", CONCAT('$.', {$table}.status))) AS statusText",
        ];

        foreach ($fieldsToAdd as $fieldToAdd) {
            $fields[] = $fieldToAdd;
        }

        return $fields;

    }

    /**
     * @param UserDataPackage $currentUser
     * @param bool $asMapper
     * @return static[]|array
     */
    public static function all(?UserDataPackage $currentUser = null, bool $asMapper = false)
    {

        $currentUser ??= getLoggedFrameworkUser();
        $currentOrganizationID = $currentUser !== null ? $currentUser->organization : null;

        $model = self::model();
        $selectFields = self::fieldsToSelect();
        $model->select($selectFields);

        $where = [
            '(' . self::excludeSystemUserSQL() . ')',
        ];

        if ($currentUser !== null) {
            $canModifyOrganizations = OrganizationMapper::canModifyAnyOrganization($currentUser->type);
            if (!$canModifyOrganizations) {
                //Sin organización no ve a nadie, nunca a todos: antes el criterio quedaba «organization = » y daba 500.
                //Ojo: aquí -10 cuenta como «sin organización»; UserHierarchy::canActOn() sí la trata como una más.
                if (!Validator::isInteger($currentOrganizationID) || (int) $currentOrganizationID <= 0) {
                    return [];
                }
                $criteryValue = (int) $currentOrganizationID;
                $beforeOperator = !empty($where) ? 'AND' : '';
                $critery = "organization = {$criteryValue}";
                $where[] = "{$beforeOperator} ({$critery})";
            }
        }

        if (!empty($where)) {
            $whereString = trim(implode(' ', $where));
            $model->where($whereString);
        }

        $model->execute();

        $result = $model->result();
        $result = is_array($result) ? $result : [];

        if ($asMapper) {
            foreach ($result as $key => $value) {
                $result[$key] = new UsersModel($value->id);
            }
        }

        return $result;
    }

    /**
     * @param array[] $criteries Cada elemento debe tener las claves value, column y opcionalmente beforeOperator
     * @param string[] $orderBy
     * @param UserDataPackage $currentUser
     * @param bool $asMapper
     * @return static[]|array|null
     */
    public static function allByMultipleCriteries(array $criteries = [], array $orderBy = [], ?UserDataPackage $currentUser = null, bool $asMapper = false)
    {

        $orderBy = array_map(fn($e) => is_string($e) && mb_strlen($e) > 1 ? $e : null, $orderBy);
        $orderBy = array_filter($orderBy, fn($e) => $e !== null);
        $currentUser ??= getLoggedFrameworkUser();
        $currentOrganizationID = $currentUser !== null ? $currentUser->organization : null;

        $model = self::model();
        $selectFields = self::fieldsToSelect();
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

            if ($currentUser !== null) {
                $canModifyOrganizations = OrganizationMapper::canModifyAnyOrganization($currentUser->type);
                if (!$canModifyOrganizations) {
                    if (!empty($where)) {
                        $where[count($where) - 1]->setAfterOperator(WhereItem::AND_OPERATOR);
                    }
                    $where[] = WhereItem::isEqual('organization', $currentOrganizationID);
                }
            }

            //Lo pedido va en su propio grupo: sus OR no pueden saltarse la exclusión del usuario de sistema.
            $whereSegment = new WhereSegment();
            $whereSegment->addCriteria($where);
            $whereSegment->addCritery(self::excludeSystemUserWhereItem());
            $model->where($whereSegment);

            if (!empty($orderBy)) {
                $model->orderBy($orderBy);
            }

            $model->execute();

            $result = $model->result();

            if ($asMapper) {
                foreach ($result ?? [] as $key => $value) {
                    $result[$key] = new UsersModel($value->id);
                }
            }

            return $result;
        } else {
            return null;
        }
    }

    /**
     * @param mixed $value
     * @param string $column
     * @param string[] $orderBy
     * @param UserDataPackage $currentUser
     * @param bool $asMapper
     * @return ($asMapper is true ? static : \stdClass)|null
     */
    public static function getBy($value, string $column = 'id', array $orderBy = [], ?UserDataPackage $currentUser = null, bool $asMapper = false)
    {

        $orderBy = array_map(fn($e) => is_string($e) && mb_strlen($e) > 1 ? $e : null, $orderBy);
        $orderBy = array_filter($orderBy, fn($e) => $e !== null);
        $currentUser ??= null;
        $currentOrganizationID = $currentUser !== null ? $currentUser->organization : null;

        $model = self::model();
        $selectFields = self::fieldsToSelect();
        $model->select($selectFields);

        //Por marcador: el valor viaja como dato y no depende de sql_mode (ADR 0009).
        $where = [
            WhereItem::isEqual($column, $value),
        ];

        if ($currentUser !== null) {
            $canModifyOrganizations = OrganizationMapper::canModifyAnyOrganization($currentUser->type);
            if (!$canModifyOrganizations) {
                if (!empty($where)) {
                    $where[count($where) - 1]->setAfterOperator(WhereItem::AND_OPERATOR);
                }
                $where[] = WhereItem::isEqual('organization', $currentOrganizationID);
            }
        }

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
            $result = new UsersModel($result->id);
        }

        return $result;
    }

    /**
     * @param array[] $criteries Cada elemento debe tener las claves value, column y opcionalmente beforeOperator
     * @param string[] $orderBy
     * @param UserDataPackage $currentUser
     * @param bool $asMapper
     * @return ($asMapper is true ? static : \stdClass)|null
     */
    public static function getByMultipleCriteries(array $criteries = [], array $orderBy = [], ?UserDataPackage $currentUser = null, bool $asMapper = false)
    {

        $orderBy = array_map(fn($e) => is_string($e) && mb_strlen($e) > 1 ? $e : null, $orderBy);
        $orderBy = array_filter($orderBy, fn($e) => $e !== null);
        $currentUser ??= getLoggedFrameworkUser();
        $currentOrganizationID = $currentUser !== null ? $currentUser->organization : null;

        $model = self::model();
        $selectFields = self::fieldsToSelect();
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

            if ($currentUser !== null) {
                $canModifyOrganizations = OrganizationMapper::canModifyAnyOrganization($currentUser->type);
                if (!$canModifyOrganizations) {
                    if (!empty($where)) {
                        $where[count($where) - 1]->setAfterOperator(WhereItem::AND_OPERATOR);
                    }
                    $where[] = WhereItem::isEqual('organization', $currentOrganizationID);
                }
            }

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
                $result = new UsersModel($result->id);
            }

            return $result;
        } else {
            return null;
        }
    }

    /**
     * @return ActiveRecordModel
     */
    public static function model()
    {
        return (new UsersModel())->getModel();
    }
}
