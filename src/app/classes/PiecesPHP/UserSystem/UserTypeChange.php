<?php

/**
 * UserTypeChange.php
 */

namespace PiecesPHP\UserSystem;

use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\ORM\UserTypeArchiveMapper;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use SystemApprovals\SystemApprovalsRoutes;
use SystemApprovals\Util\Packages\UsersApprovalHandler;

/**
 * UserTypeChange - Root cambia el tipo de un usuario (H184, fase 2; P290). Todo en UNA transacción: las guardas, la
 * validación del destino como en el alta, el archivo de lo que tenía (3a, user_type_archive), un solo UPDATE (tipo,
 * organización y modifiedAt) y su perfil si el destino lo lleva. Después cierra sus sesiones, lo anota en el registro y,
 * como el alta, lo aprueba si entra en una organización aprobada.
 *
 * Quién puede pedirlo (solo root) lo comprueba el borde HTTP; aquí, solo lo que vale para cualquier borde.
 *
 * @package     PiecesPHP\UserSystem
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class UserTypeChange
{
    const LANG_GROUP = UserDataPackage::LANG_GROUP;

    const OK = 'OK';
    const USER_MISSING = 'USER_MISSING';
    const SYSTEM_USER = 'SYSTEM_USER';
    const SELF_CHANGE = 'SELF_CHANGE';
    const TYPE_MISSING = 'TYPE_MISSING';
    const TYPE_RESERVED = 'TYPE_RESERVED';
    const SAME_TYPE = 'SAME_TYPE';
    const TYPE_NOT_CREATABLE = 'TYPE_NOT_CREATABLE';
    const LAST_ROOT = 'LAST_ROOT';
    const ORGANIZATION_ADMINISTRATOR = 'ORGANIZATION_ADMINISTRATOR';
    const ORGANIZATION_REQUIRED = 'ORGANIZATION_REQUIRED';
    const ORGANIZATION_MISSING = 'ORGANIZATION_MISSING';
    const TABLE_MISSING = 'TABLE_MISSING';
    const ERROR = 'ERROR';

    /**
     * El código HTTP de cada resultado, para el borde que lo sirva.
     */
    const HTTP_STATUS = [
        self::OK => 200,
        self::USER_MISSING => 404,
        self::SYSTEM_USER => 403,
        self::SELF_CHANGE => 403,
        self::TYPE_MISSING => 400,
        self::TYPE_RESERVED => 400,
        self::SAME_TYPE => 400,
        self::TYPE_NOT_CREATABLE => 400,
        self::LAST_ROOT => 409,
        self::ORGANIZATION_ADMINISTRATOR => 409,
        self::ORGANIZATION_REQUIRED => 400,
        self::ORGANIZATION_MISSING => 400,
        //No es del usuario ni de la petición: a la instalación le falta una actualización.
        self::TABLE_MISSING => 503,
        self::ERROR => 500,
    ];

    /**
     * El error de las guardas que no necesitan la transacción, o null si el cambio puede intentarse: lo que la pantalla
     * comprueba antes de pintar el formulario y lo que change() vuelve a comprobar.
     *
     * @param int $userID
     * @param int $toType
     * @param int $actorID
     * @return string|null Un código de esta clase
     */
    public static function precheck(int $userID, int $toType, int $actorID): ?string
    {
        $error = self::subjectError($userID, $actorID);
        $error ??= self::destinationError((int) (new UsersModel($userID))->type, $toType);
        //Después de las guardas de la petición, que siguen diciendo lo suyo. Solo si la base dice que falta: si no
        //contesta, se intenta y un fallo da el ERROR de siempre.
        if ($error === null && UserTypeArchiveMapper::tableState() === false) {
            $error = self::TABLE_MISSING;
        }
        return $error;
    }

    /**
     * Las guardas del usuario: existe y no está eliminado, no es el de sistema ni quien lo pide.
     *
     * @param int $userID
     * @param int $actorID
     * @return string|null
     */
    public static function subjectError(int $userID, int $actorID): ?string
    {
        if (UsersModel::isSystemUser($userID)) {
            return self::SYSTEM_USER;
        }
        $user = new UsersModel($userID);
        if ($user->id === null || (int) $user->status === UsersModel::STATUS_USER_DELETED) {
            return self::USER_MISSING;
        }
        if ($userID === $actorID) {
            return self::SELF_CHANGE;
        }
        return null;
    }

    /**
     * Las guardas del tipo destino: no reservado, existente (con rol), distinto del actual y que se asigne desde el panel.
     *
     * @param int $fromType
     * @param int $toType
     * @return string|null
     */
    public static function destinationError(int $fromType, int $toType): ?string
    {
        if (in_array($toType, UserTypes::RESERVED, true)) {
            return self::TYPE_RESERVED;
        }
        if (!Roles::roleExists($toType) || !array_key_exists($toType, UsersModel::getTypesUser())) {
            return self::TYPE_MISSING;
        }
        if ($fromType === $toType) {
            return self::SAME_TYPE;
        }
        //Como el alta: uno con creatable en false no se asigna desde el panel.
        if (!UserTypes::isCreatable($toType)) {
            return self::TYPE_NOT_CREATABLE;
        }
        return null;
    }

    /**
     * Cambia el tipo. Un fallo en cualquier punto de la transacción no deja nada: ni el tipo cambiado ni la fila de archivo.
     *
     * @param int $userID
     * @param int $toType
     * @param mixed $organization La que trae la petición; solo cuenta si el destino la requiere
     * @param int $actorID Quien lo pide
     * @return array{success:bool,code:string,message:string,organizations:array<int,array{id:int,name:string}>,archiveID:int|null}
     */
    public static function change(int $userID, int $toType, mixed $organization, int $actorID): array
    {
        $error = self::precheck($userID, $toType, $actorID);
        if ($error !== null) {
            return self::result($error);
        }

        $pdo = UsersModel::model()::getDb(Config::app_db('default')['db']);
        if ($pdo === null) {
            return self::result(self::ERROR);
        }

        $from = null;
        $archiveID = null;
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('SELECT type, organization, status, meta FROM `' . UsersModel::TABLE . '` WHERE id = ? FOR UPDATE');
            $statement->execute([$userID]);
            $row = $statement->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row) || (int) $row['status'] === UsersModel::STATUS_USER_DELETED) {
                $pdo->rollBack();
                return self::result(self::USER_MISSING);
            }
            $from = (int) $row['type'];
            //Con la fila ya bloqueada: otro pudo cambiarlo entre la primera comprobación y esta.
            $error = self::destinationError($from, $toType);
            if ($error === null && $from === UsersModel::TYPE_USER_ROOT && static::remainingRoots($userID) === 0) {
                $error = self::LAST_ROOT;
            }
            $administered = OrganizationsRoutes::enabled() ? OrganizationMapper::administeredBy($userID) : [];
            if ($error === null && $administered !== []) {
                $error = self::ORGANIZATION_ADMINISTRATOR;
            }
            $newOrganization = null;
            if ($error === null && UserTypes::requiresOrganization($toType)) {
                if (!OrganizationsRoutes::enabled()) {
                    $newOrganization = OrganizationMapper::INITIAL_ID_GLOBAL;
                } elseif (!Validator::isInteger($organization)) {
                    $error = self::ORGANIZATION_REQUIRED;
                } elseif (!OrganizationMapper::existsNotDeletedByID((int) $organization)) {
                    $error = self::ORGANIZATION_MISSING;
                } else {
                    $newOrganization = (int) $organization;
                }
            }
            if ($error !== null) {
                $pdo->rollBack();
                return self::result($error, $error === self::ORGANIZATION_ADMINISTRATOR ? $administered : []);
            }

            $rawMeta = $row['meta'] !== null ? (string) $row['meta'] : null;
            $decodedMeta = $rawMeta !== null ? json_decode($rawMeta) : null;
            //Ninguna clave del meta dice de qué tipo es (medido: todas son preferencias o marcas del núcleo): va entero.
            $archiveID = UserTypeArchiveMapper::archive($pdo, $userID, $from, $toType, $actorID, [
                'meta' => $decodedMeta ?? $rawMeta,
                'organization' => $row['organization'] !== null ? (int) $row['organization'] : null,
            ]);

            static::applyProjectTypeRules($pdo, $userID, $from, $toType);

            $update = $pdo->prepare('UPDATE `' . UsersModel::TABLE . '` SET type = ?, organization = ?, modifiedAt = ? WHERE id = ?');
            $update->execute([$toType, $newOrganization, date('Y-m-d H:i:s'), $userID]);

            if (!UserProfileMapper::ensureFor($userID)) {
                throw new \RuntimeException("No se pudo garantizar el perfil del usuario {$userID} tras cambiarle el tipo.");
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return self::result(self::ERROR, [], CustomSlimErrorHandler::genericMessage(log_exception($e)));
        }

        return self::afterCommit($userID, $from, $toType, $actorID, $archiveID);
    }

    /**
     * Los root activos que quedarían, con sus filas bloqueadas: un método aparte para que la suite pueda medir el «último root».
     *
     * @param int $userID
     * @return int
     */
    protected static function remainingRoots(int $userID): int
    {
        return UsersModel::otherActiveRootsCount($userID);
    }

    /**
     * Fase 3 (H184): aquí engancharán los tipos de cada proyecto qué pide, limpia y crea el destino; hoy no hace nada.
     *
     * @param \PDO $pdo La conexión de la transacción en curso: lo que se escriba aquí se deshace con ella
     * @param int $userID
     * @param int $fromType
     * @param int $toType
     * @return void
     */
    protected static function applyProjectTypeRules(\PDO $pdo, int $userID, int $fromType, int $toType): void
    {
    }

    /**
     * Lo que va después de confirmar: el cambio ya está hecho, así que un fallo aquí se anota y se dice, no lo deshace.
     *
     * @param int $userID
     * @param int $fromType
     * @param int $toType
     * @param int $actorID
     * @param int|null $archiveID
     * @return array{success:bool,code:string,message:string,organizations:array<int,array{id:int,name:string}>,archiveID:int|null}
     */
    private static function afterCommit(int $userID, int $fromType, int $toType, int $actorID, ?int $archiveID): array
    {
        $user = new UsersModel($userID);
        $actor = new UsersModel($actorID);
        $toName = UsersModel::getTypeUserName($toType) ?? (string) $toType;
        //strtr y no strReplaceTemplate: de una pasada, así un «%t» en el nombre de usuario no se sustituye.
        $message = strtr(__(self::LANG_GROUP, 'Se cambió el tipo de %s a «%t».'), [
            '%s' => escape_html((string) $user->username),
            '%t' => escape_html($toName),
        ]);

        $revoked = false;
        try {
            $revoked = (new UsersModel())->revokeSessions($userID, UserSessions::REASON_TYPE_CHANGED);
        } catch (\Throwable $e) {
            log_exception($e);
        }
        if (!$revoked) {
            $message .= ' ' . __(self::LANG_GROUP, 'No se pudieron cerrar sus sesiones: ciérralas desde su pestaña «Sesiones».');
        }

        //RETORNO-IGNORADO: un fallo al anotar queda en el registro de errores y no cambia la respuesta.
        LogsMapper::addLogSafe(LogsMapper::MSG_USER_TYPE_CHANGED, [
            '%username%' => (string) $actor->username,
            '%target%' => (string) $user->username,
            '%from%' => UsersModel::getTypeUserName($fromType) ?? (string) $fromType,
            '%to%' => $toName,
        ], 'id', (string) $userID, UsersModel::TABLE);

        //Como el alta: un pendiente que entra en una organización aprobada se aprueba al entrar (P220 b).
        if (SystemApprovalsRoutes::enabled() && UserTypes::requiresOrganization($toType) && $user->id !== null) {
            try {
                //RETORNO-IGNORADO: la respuesta es la misma, quede aprobado o pendiente.
                UsersApprovalHandler::approveIfOrganizationApproved($user);
            } catch (\Throwable $e) {
                log_exception($e);
            }
        }

        $result = self::result(self::OK, [], $message);
        $result['archiveID'] = $archiveID;
        return $result;
    }

    /**
     * @param string $code
     * @param array<int,array{id:int,name:string}> $organizations
     * @param string|null $message Sin él, el de su código
     * @return array{success:bool,code:string,message:string,organizations:array<int,array{id:int,name:string}>,archiveID:int|null}
     */
    private static function result(string $code, array $organizations = [], ?string $message = null): array
    {
        return [
            'success' => $code === self::OK,
            'code' => $code,
            'message' => $message ?? self::message($code, $organizations),
            'organizations' => $organizations,
            'archiveID' => null,
        ];
    }

    /**
     * El mensaje de un código, en texto plano escapado para pintarse como HTML.
     *
     * @param string $code
     * @param array<int,array{id:int,name:string}> $organizations
     * @return string
     */
    public static function message(string $code, array $organizations = []): string
    {
        return match ($code) {
            self::USER_MISSING => __(self::LANG_GROUP, 'El usuario no existe.'),
            self::SYSTEM_USER => __(self::LANG_GROUP, 'El usuario de sistema no cambia de tipo.'),
            self::SELF_CHANGE => __(self::LANG_GROUP, 'No puedes cambiar tu propio tipo de usuario.'),
            self::TYPE_MISSING => __(self::LANG_GROUP, 'El tipo de usuario elegido no existe.'),
            self::TYPE_RESERVED => __(self::LANG_GROUP, 'Ese tipo de usuario está reservado al sistema.'),
            self::SAME_TYPE => __(self::LANG_GROUP, 'El usuario ya es de ese tipo.'),
            self::TYPE_NOT_CREATABLE => __(self::LANG_GROUP, 'Ese tipo de usuario no se asigna desde el panel.'),
            self::LAST_ROOT => __(self::LANG_GROUP, 'Es el único superadministrador activo y el sistema no puede quedarse sin ninguno. Da antes ese tipo a otro usuario.'),
            self::ORGANIZATION_ADMINISTRATOR => strtr(__(self::LANG_GROUP, 'Es el encargado de %s. Asigna otro encargado antes de cambiarle el tipo.'), [
                '%s' => implode(', ', array_map(fn (array $organization): string => '«' . escape_html($organization['name']) . '»', $organizations)),
            ]),
            self::ORGANIZATION_REQUIRED => __(self::LANG_GROUP, 'Debe seleccionar una organización.'),
            self::ORGANIZATION_MISSING => __(self::LANG_GROUP, 'La organización indicada no existe.'),
            self::TABLE_MISSING => sprintf(
                __(self::LANG_GROUP, 'Falta la tabla del archivo de cambios de tipo: no se puede cambiar el tipo de un usuario. Aplique «%s» en la base de datos de esta instalación.'),
                escape_html(UserTypeArchiveMapper::UPDATE_FILE)
            ),
            default => __(self::LANG_GROUP, 'Ha ocurrido un error inesperado.'),
        };
    }
}
