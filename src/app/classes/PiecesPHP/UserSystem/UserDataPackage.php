<?php
/**
 * UserDataPackage.php
 */
namespace PiecesPHP\UserSystem;

use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\UserSystem\ORM\AvatarModel;
use PiecesPHP\UserSystem\ORM\OTPSecretsUsersMapper;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;

/**
 * UserDataPackage.
 *
 * @package     PiecesPHP\UserSystem
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2022
 * @property-read int $id
 * @property-read UsersModel $userMapper
 * @property-read \stdClass $userStdClass
 * @property-read int|null $organization
 * @property-read OrganizationMapper|null $organizationMapper
 * @property-read string $password
 * @property-read string $username
 * @property-read string $firstname
 * @property-read string $secondname
 * @property-read string $firstLastname
 * @property-read string $secondLastname
 * @property-read string $fullName
 * @property-read string $email
 * @property-read string|array|\stdClass $meta
 * @property-read int $type
 * @property-read int $status
 * @property-read int $failedAttempts
 * @property-read \DateTime $createdAt
 * @property-read \DateTime|null $modifiedAt
 * @property-read string $createdAtString
 * @property-read string $modifiedAtString
 * @property-read \DateTime $dateInstantiated
 * @property-read string $avatar
 * @property-read bool $hasAvatar
 * @property-read OTPSecretsUsersMapper|null $TOTPData
 * @property-read UserProfileMapper $profile
 */
class UserDataPackage
{
    /**
     * @var int
     */
    protected $id = null;
    /**
     * @var UsersModel
     */
    protected $userMapper = null;
    /**
     * @var \stdClass
     */
    protected $userStdClass = null;
    /**
     * @var int|null
     */
    protected $organization = null;
    /**
     * @var OrganizationMapper
     */
    protected $organizationMapper = null;
    /**
     * @var string
     */
    protected $password = null;
    /**
     * @var string
     */
    protected $username = null;
    /**
     * @var string
     */
    protected $firstname = null;
    /**
     * @var string
     */
    protected $secondname = null;
    /**
     * @var string
     */
    protected $firstLastname = null;
    /**
     * @var string
     */
    protected $secondLastname = null;
    /**
     * @var string
     */
    protected $fullName = null;
    /**
     * @var string
     */
    protected $email = null;
    /**
     * @var string|array|\stdClass
     */
    protected $meta = null;
    /**
     * @var int
     */
    protected $type = null;
    /**
     * @var int
     */
    protected $status = null;
    /**
     * @var int
     */
    protected $failedAttempts = null;
    /**
     * @var \DateTime
     */
    protected $createdAt = null;
    /**
     * @var \DateTime|null
     */
    protected $modifiedAt = null;
    /**
     * @var string
     */
    protected $createdAtString = null;
    /**
     * @var string
     */
    protected $modifiedAtString = null;
    /**
     * @var \DateTime
     */
    protected $dateInstantiated = null;
    /**
     * @var string
     */
    protected $avatar = null;
    /**
     * @var bool
     */
    protected $hasAvatar = false;
    /**
     * @var OTPSecretsUsersMapper|null
     */
    protected $TOTPData = null;
    /**
     * @var UserProfileMapper|null
     */
    protected $profile = null;

    /**
     * @var array<string,string>
     */
    protected static $aliasToReal = [
        'first_lastname' => 'firstLastname',
        'second_lastname' => 'secondLastname',
        'failed_attempts' => 'failedAttempts',
        'created_at' => 'createdAt',
        'modified_at' => 'modifiedAt',
        'fullname' => 'fullName',
        'full_name' => 'fullName',
    ];

    const LANG_GROUP = 'usersModule';

    /**
     * @param int $userID
     * @throws \Exception Si el usuario no existe
     */
    public function __construct(int $userID)
    {
        $this->setUserID($userID);
    }

    /**
     * @param string $name
     * @return mixed
     */
    public function __get(string $name)
    {
        $parseName = $name;
        if (array_key_exists($name, self::$aliasToReal)) {
            $parseName = self::$aliasToReal[$name];
        }
        return $this->$parseName;
    }

    /**
     * Solo lectura: sin esto, un nombre nuevo creaba una propiedad dinámica en silencio.
     *
     * @param string $name
     * @param mixed $value
     * @return never
     */
    public function __set(string $name, mixed $value): never
    {
        throw new \LogicException("UserDataPackage no admite escrituras desde fuera: «{$name}».");
    }

    /**
     * @return UsersModel
     */
    public function getMapper()
    {
        return $this->userMapper;
    }

    /**
     * @param integer $userID
     * @return UserDataPackage
     * @throws \Exception Si el usuario no existe
     */
    protected function setUserID(int $userID)
    {
        $this->id = $userID;
        $this->userMapper = new UsersModel($userID);
        $userStdClass = (new UsersModel())->getByID($userID);
        if ($userStdClass instanceof \stdClass) {
            $this->userStdClass = $userStdClass;
        }
        //Sin su fila en getByID() (que rechaza los ids <= 0, como el del usuario de sistema, -10) no hay paquete: falla
        //como un usuario que no existe, y no a mitad de construir (H166).
        if ($this->userMapper->id === null || !($userStdClass instanceof \stdClass)) {
            throw new \Exception(__(self::LANG_GROUP, "El usuario no existe."));
        }

        $this->dateInstantiated = new \DateTime();
        $this->organization = $this->userMapper->organization;
        //Con Organizaciones apagado no se lee su tabla (H381): el mapper queda en null.
        $this->organizationMapper = OrganizationsRoutes::enabled() && $this->organization !== null ? new OrganizationMapper($this->organization) : null;
        $this->password = $this->userMapper->password;
        $this->username = $this->userMapper->username;
        $this->firstname = $this->userMapper->firstname;
        $this->secondname = $this->userMapper->secondname;
        $this->firstLastname = $this->userMapper->firstLastname;
        $this->secondLastname = $this->userMapper->secondLastname;
        $this->fullName = $this->userMapper->getFullName();
        $this->email = $this->userMapper->email;
        $this->meta = $this->userMapper->meta;
        $this->type = $this->userMapper->type;
        $this->status = $this->userMapper->status;
        $this->failedAttempts = $this->userMapper->failedAttempts;
        $this->createdAt = $this->userMapper->createdAt instanceof \DateTime ? $this->userMapper->createdAt : new \DateTime($this->userMapper->createdAt);
        $this->modifiedAt = null;
        if ($this->userMapper->modifiedAt instanceof \DateTime) {
            $this->modifiedAt = $this->userMapper->modifiedAt;
        } elseif (is_string($this->userMapper->modifiedAt)) {
            $this->modifiedAt = new \DateTime($this->userMapper->modifiedAt);
        }
        $this->createdAtString = $this->createdAt->format('Y-m-d H:i:s');
        $this->modifiedAtString = $this->modifiedAt !== null ? $this->modifiedAt->format('Y-m-d H:i:s') : '';
        $avatar = AvatarModel::getAvatar($userID);
        $avatar ??= '';
        $this->avatar = $avatar;
        $this->hasAvatar = mb_strlen($avatar) > 0;
        $this->TOTPData = OTPSecretsUsersMapper::getTOTPData($this->id);
        //Este constructor se alcanza SIN AUTENTICAR: aquí no puede haber un buscador que cree.
        $this->profile = UserProfileMapper::getProfileForDisplay($this->id);

        $fromInstanceToStdClass = [
            'firstLastname',
            'secondLastname',
            'fullName',
            'failedAttempts',
            'createdAt',
            'modifiedAt',
            'createdAtString',
            'modifiedAtString',
        ];

        foreach ($fromInstanceToStdClass as $i) {
            $this->userStdClass->$i = $this->$i;
        }

        return $this;
    }

    /**
     * @param string|null $onDefault
     * @return string
     */
    public function getAvatarURL(string|null $onDefault = 'statics/images/default-avatar.png')
    {
        return $this->hasAvatar ? $this->avatar : (is_string($onDefault) ? $onDefault : '');
    }

    /**
     * @return string
     */
    public function getTypeText()
    {
        $types = UsersModel::getTypesUser();
        $type = $this->type;

        $typeText = '-';

        if ($type !== null && isset($types[$type])) {
            $typeText = $types[$type];
        }

        return $typeText;
    }

    /**
     * Obtiene el usuario actual configurado.
     * @return \stdClass|null El objeto del usuario actual configurado o null si no hay un usuario configurado.
     */
    public static function getConfigCurrentUser()
    {
        $currentUser = get_config('current_user');
        if (is_object($currentUser)) {
            return $currentUser;
        }
        return null;
    }
}
