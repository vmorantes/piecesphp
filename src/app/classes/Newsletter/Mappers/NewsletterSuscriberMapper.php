<?php

/**
 * NewsletterSuscriberMapper.php
 */

namespace Newsletter\Mappers;

use App\Controller\ContactFormsController;
use Newsletter\NewsletterLang;
use PiecesPHP\Core\Database\ActiveRecordModel;
use PiecesPHP\Core\Database\EntityMapperExtensible;
use PiecesPHP\Core\Database\Meta\MetaProperty;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * NewsletterSuscriberMapper.
 *
 * @package     Newsletter\Mappers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 * @property int|null $id
 * @property string $name
 * @property string $email
 * @property int $acceptUpdates
 * @property string|\DateTime $createdAt
 * @property string|\DateTime $updatedAt
 * @property \stdClass|string|null $meta
 * @property mixed $consentHistory Meta-propiedad, tal como está guardada: se lee con consentHistory() y se escribe con setConsent()
 */
class NewsletterSuscriberMapper extends EntityMapperExtensible
{

    protected $fields = [
        'id' => [
            'type' => 'int',
            'primary_key' => true,
        ],
        'name' => [
            'type' => 'text',
            'null' => false,
            'default' => self::UNSPECIFIED_VALUE,
        ],
        'email' => [
            'null' => false,
            'type' => 'text',
            'default' => self::UNSPECIFIED_VALUE,
        ],
        'acceptUpdates' => [
            'type' => 'int',
            'default' => self::ACCEPT_UPDATES_NO,
            'null' => false,
        ],
        'createdAt' => [
            'type' => 'datetime',
            'default' => 'timestamp',
            'null' => false,
        ],
        'updatedAt' => [
            'type' => 'datetime',
            'null' => true,
        ],
        'meta' => [
            'type' => 'json',
            'null' => true,
            'default' => null,
        ],
    ];

    const ACCEPT_UPDATES_YES = 1;
    const ACCEPT_UPDATES_NO = 0;
    const UNSPECIFIED_VALUE = 'Sin especificar';

    /**
     * El maxlength del nombre en su ficha.
     */
    const NAME_MAX_LENGTH = 200;

    /**
     * De dónde viene una decisión sobre las comunicaciones.
     */
    const CONSENT_ORIGIN_CONTACT = 'contact';
    const CONSENT_ORIGIN_PANEL = 'panel';
    const CONSENT_ORIGIN_SUBSCRIPTION = 'subscription';
    const CONSENT_ORIGINS = [
        self::CONSENT_ORIGIN_CONTACT,
        self::CONSENT_ORIGIN_PANEL,
        self::CONSENT_ORIGIN_SUBSCRIPTION,
    ];

    /**
     * Cuántos cambios se guardan en el historial; al pasarse, sale el más viejo.
     */
    const CONSENT_HISTORY_LIMIT = 20;

    /**
     * Lo que puede separar, al crear un contacto, la fecha de su primera decisión de la de su registro.
     */
    const CREATION_MARGIN_SECONDS = 60;

    const CAN_DELETE_ALL = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];

    const TABLE = 'newsletter_sucribers';
    const LANG_GROUP = NewsletterLang::LANG_GROUP;
    const ORDER_BY_PREFERENCE = [
        '`id` DESC',
        '`name` ASC',
        '`email` ASC',
        '`acceptUpdates` DESC',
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
        //JSON y no ARRAY: con otra forma guardada, ARRAY lanzaría al cargar el registro.
        $this->addMetaProperty(new MetaProperty(MetaProperty::TYPE_JSON, null, true), 'consentHistory');
        parent::__construct($value, $fieldCompare);
    }

    /**
     * @return string
     */
    public function nameDisplay()
    {
        $value = $this->name;
        if ($value == self::UNSPECIFIED_VALUE) {
            $value = __(self::LANG_GROUP, $value);
        }
        return $value;

    }

    /**
     * @return string
     */
    public function emailDisplay()
    {
        $value = $this->email;
        return $value;
    }

    /**
     * @return string
     */
    public function acceptUpdatesDisplay()
    {
        $value = $this->acceptUpdates == self::ACCEPT_UPDATES_YES ? __(self::LANG_GROUP, 'Sí') : __(self::LANG_GROUP, 'No');
        return $value;
    }

    /**
     * @return string
     */
    public function createdAtDisplay()
    {
        //El tipo admite la cadena con que se asigna antes de guardar: se interpreta, no se le pide format().
        $createdAt = $this->createdAt instanceof \DateTime ? $this->createdAt : new \DateTime($this->createdAt);
        $value = $createdAt->format('d-m-Y');
        return $value;
    }

    /**
     * @return string
     */
    public function updatedAtDisplay()
    {
        $updatedAt = $this->updatedAt instanceof \DateTime || $this->updatedAt === null ? $this->updatedAt : new \DateTime($this->updatedAt);
        $value = $updatedAt !== null ? $updatedAt->format('d-m-Y') : __(self::LANG_GROUP, 'Sin modificar');
        return $value;
    }

    /**
     * @return bool
     */
    public function acceptUpdates()
    {
        return $this->acceptUpdates == self::ACCEPT_UPDATES_YES;
    }

    /**
     * Pone la decisión sobre las comunicaciones, y la anota si cambia o si es la primera de un registro nuevo. No guarda.
     *
     * @param bool $accepts
     * @param string $origin Una de CONSENT_ORIGINS
     * @return bool Si la decisión cambió: también la primera de un registro nuevo
     * @throws \InvalidArgumentException Si el origen no es uno de los conocidos
     */
    public function setConsent(bool $accepts, string $origin): bool
    {
        self::assertConsentOrigin($origin);

        $history = $this->consentHistory();
        $isFirst = $this->id === null && $history === [];
        if (!$isFirst && $this->acceptUpdates() === $accepts) {
            return false;
        }

        $this->acceptUpdates = $accepts ? self::ACCEPT_UPDATES_YES : self::ACCEPT_UPDATES_NO;
        array_unshift($history, [
            'date' => (new \DateTime())->format('Y-m-d H:i:s'),
            'accepts' => $accepts,
            'origin' => $origin,
        ]);
        //Se guarda de la más vieja a la más nueva.
        $this->consentHistory = array_reverse(array_slice($history, 0, self::CONSENT_HISTORY_LIMIT));

        return true;
    }

    /**
     * Los cambios de decisión, del más nuevo al más viejo. Lo que no tenga la forma esperada se salta.
     *
     * @return array<int,array{date:string,accepts:bool,origin:string}>
     */
    public function consentHistory(): array
    {
        $stored = $this->consentHistory;
        $history = [];
        foreach (is_array($stored) ? $stored : [] as $entry) {
            $entry = (array) $entry;
            $date = $entry['date'] ?? null;
            $accepts = $entry['accepts'] ?? null;
            $origin = $entry['origin'] ?? null;
            if (!is_string($date) || !is_bool($accepts) || !is_string($origin) || preg_match('/^\d{4}(-\d{2}){2} \d{2}(:\d{2}){2}$/D', $date) !== 1) {
                continue;
            }
            $parsedDate = \DateTime::createFromFormat('Y-m-d H:i:s', $date);
            if ($parsedDate !== false) {
                $history[] = ['date' => $parsedDate->format('Y-m-d H:i:s'), 'accepts' => $accepts, 'origin' => $origin];
            }
        }
        return array_reverse($history);
    }

    /**
     * El historial con sus textos para mostrar, SIN escapar.
     *
     * @return array<int,array{date:string,accepts:string,origin:string}>
     */
    public function consentHistoryDisplay(): array
    {
        $origins = [
            self::CONSENT_ORIGIN_CONTACT => __(self::LANG_GROUP, 'Formulario de contacto'),
            self::CONSENT_ORIGIN_PANEL => __(self::LANG_GROUP, 'Panel'),
            self::CONSENT_ORIGIN_SUBSCRIPTION => __(self::LANG_GROUP, 'Suscripción'),
        ];
        return array_map(fn (array $change): array => [
            'date' => (new \DateTime($change['date']))->format('d-m-Y H:i'),
            'accepts' => $change['accepts'] ? __(self::LANG_GROUP, 'Sí') : __(self::LANG_GROUP, 'No'),
            'origin' => $origins[$change['origin']] ?? $change['origin'],
        ], $this->consentHistory());
    }

    /**
     * Si un contacto en «No» solo lo puede volver a apuntar el equipo, porque quien escribe en un formulario público puede no ser él:
     * cuando el equipo lo dio de baja en el panel, y cuando no hay historial que se pueda leer, porque no se sabe quién puso el «No».
     * Un alta del equipo sin la casilla marcada no es una baja: con un solo cambio, lo es si no es de cuando se creó el contacto.
     *
     * @return bool
     */
    public function isLeftToStaff(): bool
    {
        $history = $this->consentHistory();
        $last = $history[0] ?? null;
        if ($last === null) {
            return true;
        }
        if ($last['accepts'] || $last['origin'] !== self::CONSENT_ORIGIN_PANEL) {
            return false;
        }
        if (count($history) > 1) {
            return true;
        }
        $createdAt = $this->createdAt instanceof \DateTime ? $this->createdAt->getTimestamp() : strtotime((string) $this->createdAt);
        $changedAt = strtotime($last['date']);
        //Ante una fecha que no se entiende o que no cuadra, el «No» se respeta.
        return $createdAt === false || $changedAt === false || abs($changedAt - $createdAt) > self::CREATION_MARGIN_SECONDS;
    }

    /**
     * El alta desde fuera del panel. Quien ya existe solo puede pasar de «No» a «Sí»: dejar la casilla vacía no es pedir
     * la baja. Ni a quien solo puede volver a apuntar el equipo (isLeftToStaff()). Su nombre no se toca.
     *
     * @param string $name Solo para un registro nuevo
     * @param string $email
     * @param bool $accepts
     * @param string $origin Una de CONSENT_ORIGINS
     * @return bool Si se creó el registro o pasó a «Sí»; false si ya existía y no había nada que cambiar
     * @throws \InvalidArgumentException Si el correo no es válido o el origen no es uno de los conocidos
     * @throws \RuntimeException Si no se pudo guardar
     */
    public static function register(string $name, string $email, bool $accepts, string $origin): bool
    {
        self::assertConsentOrigin($origin);
        $email = self::normalizeEmail($email);
        if (!ContactFormsController::isValidEmail($email)) {
            throw new \InvalidArgumentException('El correo del contacto no es válido.');
        }

        $id = self::idByEmail($email);
        $contact = new NewsletterSuscriberMapper($id);

        if ($id === null) {
            $contact->name = self::cleanName($name);
            $contact->email = $email;
            $contact->setConsent($accepts, $origin);
            try {
                $saved = $contact->save();
            } catch (\Exception $e) {
                //Otra petición lo guardó a la vez: ya está registrado, y ese error llevaría el correo al registro.
                if (self::idByEmail($email) !== null) {
                    return false;
                }
                throw $e;
            }
        } elseif ($accepts && !$contact->acceptUpdates() && $contact->isLeftToStaff()) {
            if ($origin !== self::CONSENT_ORIGIN_SUBSCRIPTION) {
                //La suscripción ya deja su propio aviso al contestar.
                log_soft_error('Un formulario público pidió apuntar a un contacto en «No» que solo puede cambiar el equipo, en el panel: sigue igual.'); //RETORNO-IGNORADO: la respuesta al visitante es la de siempre
            }
            return false;
        } elseif ($accepts && $contact->setConsent(true, $origin)) {
            $saved = $contact->update();
        } else {
            return false;
        }

        if (!$saved) {
            throw new \RuntimeException('No se pudo guardar el contacto.');
        }
        return true;
    }

    /**
     * @param string $origin
     * @return void
     * @throws \InvalidArgumentException
     */
    private static function assertConsentOrigin(string $origin): void
    {
        if (!in_array($origin, self::CONSENT_ORIGINS, true)) {
            throw new \InvalidArgumentException("Origen de consentimiento desconocido: {$origin}");
        }
    }

    /**
     * @param bool $updateOnExists
     * @inheritDoc
     */
    public function save(bool $updateOnExists = false)
    {
        $exists = self::existByEmail($this->email);
        $saveResult = false;

        if (!$exists) {
            $this->createdAt = new \DateTime();
            $saveResult = parent::save();
        } else {

            if ($updateOnExists) {

                return $this->update();

            } else {
                throw self::duplicatedEmailException($this->email);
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
        if (!$noDateUpdate) {
            $this->updatedAt = new \DateTime();
        }
        return parent::update();
    }

    /**
     * @return string[]
     */
    protected static function fieldsToSelect()
    {

        $mapper = (new NewsletterSuscriberMapper);
        $model = $mapper->getModel();
        $table = $model->getTable();

        $acceptValue = self::ACCEPT_UPDATES_YES;
        $yes = __(self::LANG_GROUP, 'Sí');
        $no = __(self::LANG_GROUP, 'No');

        $fields = [
            "LPAD({$table}.id, GREATEST(5, CHAR_LENGTH({$table}.id)), '0') AS idPadding",
            "IF({$table}.acceptUpdates = {$acceptValue}, '{$yes}', '{$no}') AS acceptUpdatesDisplay",
        ];
        $allFields = array_keys($mapper->getFields());

        foreach ($allFields as $field) {
            $fields[] = "{$table}.{$field}";
        }

        return $fields;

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
     * @param string $email
     * @return bool
     */
    public static function existByEmail(string $email)
    {
        return self::idByEmail($email) !== null;
    }

    /**
     * El registro de un correo. La misma dirección escrita con otras mayúsculas, o con su dominio con tildes o eñes en
     * cualquiera de sus dos formas (algunos navegadores envían «xn--…»), es el mismo.
     *
     * @param string $email
     * @param int|null $exceptID El registro que no cuenta
     * @return int|null Si hay varios, primero el escrito igual y después el más antiguo
     */
    private static function idByEmail(string $email, ?int $exceptID = null): ?int
    {
        $database = self::model()->getDatabase();
        if ($database === null) {
            throw new \RuntimeException('Sin conexión a la base de datos.');
        }

        $forms = self::equivalentEmails($email);
        $table = self::TABLE;
        //Por marcador: el correo llega de un alta pública, y una comilla es legal en su parte local.
        $markers = implode(', ', array_fill(0, count($forms), 'LOWER(?)'));
        $statement = $database->prepare("SELECT id FROM {$table} WHERE LOWER(email) IN ({$markers}) AND id <> ? ORDER BY (email = ?) DESC, id ASC LIMIT 1");
        $statement->execute(array_merge($forms, [$exceptID ?? 0, $email]));
        $id = $statement->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * Si el correo ya es de otro contacto.
     *
     * @param string $email
     * @param int $ownID
     * @return bool
     */
    public static function isEmailOfAnother(string $email, int $ownID): bool
    {
        return self::idByEmail($email, $ownID) !== null;
    }

    /**
     * Si dos correos son la misma dirección, aunque estén escritos de otra forma: un navegador puede enviar en «xn--» el
     * dominio que se guardó con eñe.
     *
     * @param string $one
     * @param string $other
     * @return bool
     */
    public static function isSameEmail(string $one, string $other): bool
    {
        return array_intersect(self::comparableEmails($one), self::comparableEmails($other)) !== [];
    }

    /**
     * @param string $email
     * @return string[] Sus formas, limpias y en minúsculas
     */
    private static function comparableEmails(string $email): array
    {
        return array_map(mb_strtolower(...), self::equivalentEmails(self::normalizeEmail($email)));
    }

    /**
     * El correo como se guarda: limpio y, si su dominio lleva tildes o eñes, con el dominio en su forma normalizada. La base
     * pasa la «İ» a «i», y la norma de dominios no: sin esto, dos dominios distintos serían el mismo contacto.
     *
     * @param string $email
     * @return string
     */
    public static function normalizeEmail(string $email): string
    {
        $email = ContactFormsController::cleanEmail($email);
        return preg_match('/[^\x00-\x7F]/', $email) === 1 ? self::unicodeEmail($email) ?? $email : $email;
    }

    /**
     * @param string $email
     * @return string|null Con su dominio en letras y no en «xn--»; null si no se puede convertir
     */
    private static function unicodeEmail(string $email): ?string
    {
        $ascii = ContactFormsController::asciiEmail($email);
        if ($ascii === null || !function_exists('idn_to_utf8')) {
            return null;
        }
        $at = strrpos($ascii, '@');
        //Sin dominio, idn_to_utf8() lanza.
        if ($at === false || $at === strlen($ascii) - 1) {
            return null;
        }
        $domainStart = $at + 1;
        $domain = idn_to_utf8(substr($ascii, $domainStart), \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46);
        return is_string($domain) ? substr($ascii, 0, $domainStart) . $domain : null;
    }

    /**
     * @param string $email
     * @return string[] El correo con su dominio en las dos formas; tal cual si no se puede convertir
     */
    private static function equivalentEmails(string $email): array
    {
        $forms = array_filter([ContactFormsController::asciiEmail($email), self::unicodeEmail($email)], is_string(...));
        return $forms !== [] ? array_values(array_unique($forms)) : [$email];
    }

    /**
     * El nombre que llega de fuera, para que siempre quepa: sin bytes rotos ni caracteres de control o que inviertan la escritura.
     *
     * @param string $name
     * @return string
     */
    private static function cleanName(string $name): string
    {
        $name = (string) preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', mb_scrub($name, 'UTF-8'));
        $name = mb_trim(mb_substr(mb_trim($name), 0, self::NAME_MAX_LENGTH));
        return $name !== '' ? $name : self::UNSPECIFIED_VALUE;
    }

    /**
     * @param string $email
     * @return \Exception
     */
    public static function duplicatedEmailException(string $email): \Exception
    {
        return new \Exception(strReplaceTemplate(__(self::LANG_GROUP, 'El email "{EMAIL}" ya existe'), [
            '{EMAIL}' => $email,
        ]));
    }

    /**
     * Devuelve el mapeador desde un objeto
     *
     * @param \stdClass $element
     * @return NewsletterSuscriberMapper|null
     */
    public static function objectToMapper(\stdClass $element)
    {

        $element = (array) $element;
        $mapper = new NewsletterSuscriberMapper;
        //La foto es el argumento: ya se tiene la fila entera. Ver T87.
        $mapper->seedSnapshotFrom($element);
        $fieldsFilleds = [];
        //Solo las columnas: a un registro de antes le falta la meta-propiedad, y no por eso sale incompleto.
        $fields = array_keys($mapper->fields);

        foreach ($element as $property => $value) {

            if (in_array($property, $fields)) {

                //La columna `meta` también se asigna entera: sin ella, guardar perdería lo que no conocemos.
                $mapper->$property = $value;

                if ($property == 'meta') {

                    $value = is_string($value) ? json_decode($value) : $value;

                    if ($value instanceof \stdClass) {
                        foreach (get_object_vars($value) as $metaPropertyName => $metaPropertyValue) {

                            if ($mapper->hasMetaProperty((string) $metaPropertyName)) {
                                $mapper->$metaPropertyName = $metaPropertyValue;
                            }

                        }
                    }

                }

                $fieldsFilleds[] = $property;

            }

        }

        $allFilled = count($fieldsFilleds) === count($fields);

        return $allFilled ? $mapper : null;

    }

    /**
     * @return ActiveRecordModel
     */
    public static function model()
    {
        return (new NewsletterSuscriberMapper)->getModel();
    }
}
