<?php
/**
 * RecoveryPasswordModel.php
 */
namespace PiecesPHP\UserSystem\ORM;

use PiecesPHP\Core\BaseEntityMapper;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;

/**
 * RecoveryPasswordModel.
 *
 * Modelo de recuperación de contraseñas.
 *
 * @package     PiecesPHP\Core
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 * @property int|null $id
 * @property string $email
 * @property string $code
 * @property \DateTime|string $created
 * @property \DateTime|string $expired
 */
class RecoveryPasswordModel extends BaseEntityMapper
{
    /**
     * La caducidad de un código cuyo envío falló: fija y en el pasado, para que ningún reloj que retroceda (cambio de hora,
     * NTP) lo vuelva a dar por vigente.
     */
    const EXPIRED_UNSENT = '2000-01-01 00:00:00';

    protected $fields = [
        'id' => [
            'type' => 'int',
            'primary_key' => true,
        ],
        'email' => [
            'type' => 'varchar',
        ],
        'code' => [
            'type' => 'varchar',
        ],
        'created' => [
            'type' => 'datetime',
        ],
        'expired' => [
            'type' => 'datetime',
        ],
    ];
    protected $table = 'pcsphp_recovery_password';

    /**
     * @param integer $id
     * @return static
     */
    public function __construct(?int $id = null)
    {
        parent::__construct($id);
    }

    /**
     * El código vigente de ese correo, y solo si es el último pedido NO caducado: los anteriores multiplicarían los aciertos
     * posibles, y uno cuyo envío falló (caducado por expireByID()) no deja sin efecto el que ya estaba en el buzón.
     *
     * @param string $email
     * @param string $code
     * @return self|null
     */
    public static function findValid(string $email, string $code): ?self
    {
        $latest = self::latestValidIDFor($email);
        if ($latest === null) {
            return null;
        }
        $instance = new RecoveryPasswordModel();
        $data = $instance->getModel()->select()->where(new WhereSegment([
            WhereItem::isEqual('id', $latest, WhereItem::AND_OPERATOR),
            WhereItem::isEqual('email', $email, WhereItem::AND_OPERATOR),
            WhereItem::isEqual('code', $code, WhereItem::AND_OPERATOR),
            WhereItem::isGreaterThan('expired', date('Y-m-d H:i:s')),
        ]))->row();

        return is_object($data) ? new RecoveryPasswordModel((int) $data->id) : null;
    }

    /**
     * El id del último código NO caducado de ese correo.
     *
     * @param string $email
     * @return int|null
     */
    public static function latestValidIDFor(string $email): ?int
    {
        $instance = new RecoveryPasswordModel();
        $model = $instance->getModel();
        $model->select(['id'])->where(new WhereSegment([
            WhereItem::isEqual('email', $email, WhereItem::AND_OPERATOR),
            WhereItem::isGreaterThan('expired', date('Y-m-d H:i:s')),
        ]));
        //Por id y no por created: created es la hora de PHP, que puede retroceder; el id sigue el orden de inserción.
        $model->orderBy('id DESC');
        $model->execute(false, 1, 1);
        $rows = $model->result();
        $data = is_array($rows) && count($rows) > 0 ? $rows[0] : null;
        $id = is_object($data) ? (((array) $data)['id'] ?? null) : null;
        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Si ese código existe para ese correo, vigente o no: separa «caducado» de «inexistente o ya usado».
     *
     * @param string $email
     * @param string $code
     * @return bool
     */
    public static function existsCode(string $email, string $code): bool
    {
        $instance = new RecoveryPasswordModel();
        $data = $instance->getModel()->select()->where(new WhereSegment([
            WhereItem::isEqual('email', $email, WhereItem::AND_OPERATOR),
            WhereItem::isEqual('code', $code),
        ]))->row();

        return is_object($data);
    }

    /**
     * Cuántos códigos se crearon para ese correo desde esa fecha.
     *
     * @param string $email
     * @param \DateTime $since
     * @return int
     */
    public static function countSince(string $email, \DateTime $since): int
    {
        $instance = new RecoveryPasswordModel();
        $data = $instance->getModel()->select(['COUNT(id) AS total'])->where(new WhereSegment([
            WhereItem::isEqual('email', $email, WhereItem::AND_OPERATOR),
            WhereItem::isGreaterThanOrEqualTo('created', $since->format('Y-m-d H:i:s')),
        ]))->row();

        return is_object($data) ? (int) (((array) $data)['total'] ?? 0) : 0;
    }

    /**
     * Deja caducado (expired = EXPIRED_UNSENT) ese código, sin borrarlo: el tope de códigos por correo cuenta filas por su
     * creación.
     *
     * @param int $id
     * @return bool
     */
    public static function expireByID(int $id): bool
    {
        $instance = new RecoveryPasswordModel();

        return $instance->getModel()->update([
            'expired' => self::EXPIRED_UNSENT,
        ])->where(new WhereSegment([
            WhereItem::isEqual('id', $id),
        ]))->execute() === true;
    }

    /**
     * Deja caducados (expired = EXPIRED_UNSENT) todos los códigos vigentes de ese correo, sin borrarlos: el tope de códigos
     * por correo cuenta filas por su creación.
     *
     * @param string $email
     * @return bool
     */
    public static function expireValidFor(string $email): bool
    {
        $instance = new RecoveryPasswordModel();

        return $instance->getModel()->update([
            'expired' => self::EXPIRED_UNSENT,
        ])->where(new WhereSegment([
            WhereItem::isEqual('email', $email, WhereItem::AND_OPERATOR),
            WhereItem::isGreaterThan('expired', date('Y-m-d H:i:s')),
        ]))->execute() === true;
    }

    /**
     * Borra todos los códigos de ese correo.
     *
     * @param string $email
     * @return bool
     */
    public static function deleteByEmail(string $email): bool
    {
        $instance = new RecoveryPasswordModel();

        return $instance->getModel()->delete(new WhereSegment([
            WhereItem::isEqual('email', $email),
        ]))->execute() === true;
    }
}
