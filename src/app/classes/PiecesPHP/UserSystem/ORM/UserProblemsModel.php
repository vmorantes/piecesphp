<?php
/**
 * UserProblemsModel.php
 */
namespace PiecesPHP\UserSystem\ORM;

use PiecesPHP\Core\BaseEntityMapper;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;

/**
 * UserProblemsModel.
 *
 * Modelo de problemas de con el usuario
 *
 * @package     PiecesPHP\Core
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 * @property int|null $id
 * @property string $email
 * @property string $code
 * @property \DateTime|string $created
 * @property \DateTime|string $expired
 * @property string $type
 */
class UserProblemsModel extends BaseEntityMapper
{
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
        'type' => [
            'type' => 'varchar',
        ],
    ];
    protected $table = 'pcsphp_user_problems';

    /**
     * @param integer $id
     * @return static
     */
    public function __construct(?int $id = null)
    {
        parent::__construct($id);
    }

    /**
     * La caducidad de un código cuyo envío falló: fija y en el pasado, para que ningún reloj que retroceda (cambio de hora,
     * NTP) lo vuelva a dar por vigente.
     */
    const EXPIRED_UNSENT = '2000-01-01 00:00:00';

    /**
     * @param mixed $code
     * @return bool
     */
    public static function exist($code)
    {
        $instance = new UserProblemsModel();

        return $instance->getModel()
            ->select()
            ->where([
                'code' => $code,
            ])
            ->row() !== -1;
    }

    /**
     * La fila más reciente con ese código, vigente o no.
     *
     * @param mixed $code
     * @return UserProblemsModel|null
     */
    public static function instanceByCode($code)
    {
        $instance = new UserProblemsModel();
        $model = $instance->getModel();
        $model->select(['id'])->where([
            'code' => $code,
        ]);
        //Sin orden, row() devolvía la que el motor quisiera cuando dos filas comparten el código.
        $model->orderBy('id DESC');
        $model->execute(false, 1, 1);
        $rows = $model->result();
        $data = is_array($rows) && count($rows) > 0 ? $rows[0] : null;
        $id = is_object($data) ? (((array) $data)['id'] ?? null) : null;

        return is_numeric($id) ? new UserProblemsModel((int) $id) : null;
    }

    /**
     * Los id de las filas VIGENTES con ese código. Más de uno es una coincidencia entre correos (el código es de 6 cifras y
     * se busca sin el correo): quien resuelve no puede saber de quién es y debe rechazarlo.
     *
     * @param string $code
     * @param \DateTime $now
     * @return int[]
     */
    public static function validIDsByCode(string $code, \DateTime $now): array
    {
        $instance = new UserProblemsModel();
        $model = $instance->getModel();
        $model->select(['id'])->where(new WhereSegment([
            WhereItem::isEqual('code', $code, WhereItem::AND_OPERATOR),
            WhereItem::isGreaterThan('expired', $now->format('Y-m-d H:i:s')),
        ]));
        $model->orderBy('id DESC');
        $model->execute();
        $rows = $model->result();
        $ids = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = is_object($row) ? (((array) $row)['id'] ?? null) : null;
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * El id del código VIGENTE más reciente de ese correo y tipo, o null si no hay ninguno. Solo los vigentes: uno nuevo cuyo
     * envío falló queda caducado y no deja sin valor al anterior, que sí llegó.
     *
     * @param string $email
     * @param string $type
     * @param \DateTime $now
     * @return int|null
     */
    public static function latestValidIDFor(string $email, string $type, \DateTime $now): ?int
    {
        $instance = new UserProblemsModel();
        $model = $instance->getModel();
        $model->select(['id'])->where(new WhereSegment([
            WhereItem::isEqual('email', $email, WhereItem::AND_OPERATOR),
            WhereItem::isEqual('type', $type, WhereItem::AND_OPERATOR),
            WhereItem::isGreaterThan('expired', $now->format('Y-m-d H:i:s')),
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
     * Deja caducados (expired = $now) los códigos todavía vigentes de ese correo y tipo ANTERIORES a $exceptID, sin
     * borrarlos: el tope de códigos por correo cuenta filas por su creación. Solo los anteriores: con dos peticiones a la
     * vez, cada una caducaría la otra y no quedaría ninguno; así sobrevive siempre el último.
     *
     * @param string $email
     * @param string $type
     * @param \DateTime $now
     * @param int|null $exceptID El código recién enviado, que sigue vigente con los posteriores a él
     * @return bool
     */
    public static function expireValidFor(string $email, string $type, \DateTime $now, ?int $exceptID = null): bool
    {
        $instance = new UserProblemsModel();
        $moment = $now->format('Y-m-d H:i:s');
        $criteria = [
            WhereItem::isEqual('email', $email, WhereItem::AND_OPERATOR),
            WhereItem::isEqual('type', $type, WhereItem::AND_OPERATOR),
        ];
        if ($exceptID !== null) {
            $criteria[] = WhereItem::isLessThan('id', $exceptID, WhereItem::AND_OPERATOR);
        }
        $criteria[] = WhereItem::isGreaterThan('expired', $moment);

        return $instance->getModel()->update([
            'expired' => $moment,
        ])->where(new WhereSegment($criteria))->execute() === true;
    }

    /**
     * Deja caducados (expired = EXPIRED_UNSENT) los códigos vigentes de ese correo y tipo, sin borrarlos: el tope de códigos
     * por correo cuenta filas por su creación. Fecha fija, sin depender del reloj. Con $exceptID, solo los ANTERIORES a él:
     * con dos peticiones a la vez, cada una caducaría la otra y no quedaría ninguno; así sobrevive siempre el último.
     *
     * @param string $email
     * @param string $type
     * @param int|null $exceptID El código recién enviado, que sigue vigente con los posteriores a él
     * @return bool
     */
    public static function expireAllValidFor(string $email, string $type, ?int $exceptID = null): bool
    {
        $instance = new UserProblemsModel();
        $criteria = [
            WhereItem::isEqual('email', $email, WhereItem::AND_OPERATOR),
            WhereItem::isEqual('type', $type, WhereItem::AND_OPERATOR),
        ];
        if ($exceptID !== null) {
            $criteria[] = WhereItem::isLessThan('id', $exceptID, WhereItem::AND_OPERATOR);
        }
        $criteria[] = WhereItem::isGreaterThan('expired', date('Y-m-d H:i:s'));

        return $instance->getModel()->update([
            'expired' => self::EXPIRED_UNSENT,
        ])->where(new WhereSegment($criteria))->execute() === true;
    }

    /**
     * Deja caducados (expired = EXPIRED_UNSENT) todos los códigos vigentes, de cualquier correo y tipo, sin borrarlos: el tope
     * de códigos por correo cuenta filas por su creación.
     *
     * @return bool
     */
    public static function expireAllValid(): bool
    {
        $instance = new UserProblemsModel();

        return $instance->getModel()->update([
            'expired' => self::EXPIRED_UNSENT,
        ])->where(new WhereSegment([
            WhereItem::isGreaterThan('expired', date('Y-m-d H:i:s')),
        ]))->execute() === true;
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
        $instance = new UserProblemsModel();

        return $instance->getModel()->update([
            'expired' => self::EXPIRED_UNSENT,
        ])->where(new WhereSegment([
            WhereItem::isEqual('id', $id),
        ]))->execute() === true;
    }

    /**
     * Borra los códigos caducados, de cualquier correo, creados antes de $createdBefore.
     *
     * $createdBefore tiene que quedar fuera de la ventana de countSince() del tope horario: un código sustituido caduca al
     * momento y, si se borrara dentro de la hora, el tope de códigos por correo dejaría de contarlo.
     *
     * @param \DateTime $now
     * @param \DateTime $createdBefore
     * @return bool
     */
    public static function purgeExpired(\DateTime $now, \DateTime $createdBefore): bool
    {
        $instance = new UserProblemsModel();

        return $instance->getModel()->delete(new WhereSegment([
            WhereItem::isLessThanOrEqualTo('expired', $now->format('Y-m-d H:i:s'), WhereItem::AND_OPERATOR),
            WhereItem::isLessThan('created', $createdBefore->format('Y-m-d H:i:s')),
        ]))->execute() === true;
    }

    /**
     * Cuántos códigos se crearon para ese correo desde esa fecha, de cualquier tipo.
     *
     * @param string $email
     * @param \DateTime $since
     * @return int
     */
    public static function countSince(string $email, \DateTime $since): int
    {
        $instance = new UserProblemsModel();
        $data = $instance->getModel()->select(['COUNT(id) AS total'])->where(new WhereSegment([
            WhereItem::isEqual('email', $email, WhereItem::AND_OPERATOR),
            WhereItem::isGreaterThanOrEqualTo('created', $since->format('Y-m-d H:i:s')),
        ]))->row();

        return is_object($data) ? (int) (((array) $data)['total'] ?? 0) : 0;
    }
}
