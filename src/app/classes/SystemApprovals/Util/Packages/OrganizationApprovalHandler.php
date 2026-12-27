<?php

/**
 * OrganizationApprovalHandler.php
 */

namespace SystemApprovals\Util\Packages;

use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\Database\EntityMapper;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserDataPackage;
use SystemApprovals\Mappers\SystemApprovalsMapper;

/**
 * OrganizationApprovalHandler.
 *
 * @package     SystemApprovals\Util\Packages
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2025
 */
class OrganizationApprovalHandler extends BaseApprovalHandler
{

    protected static $APPROVALS_ALLOW = true;
    protected static $MAPPER_NAME = OrganizationMapper::class;
    protected static $REFERENCE_TABLE = OrganizationMapper::TABLE;
    protected static $REFERENCE_COLUMN = 'id';
    protected static $CREATION_DATE_COLUMN = 'createdAt';
    protected static $BASE_TEXT = 'Organización';
    public static string $STATUS_ACTIVATION_COLUMN = 'status';
    public static array $STATUS_ACTIVATION_POSITIVES_VALUES = [
        OrganizationMapper::ACTIVE,
        OrganizationMapper::INACTIVE,
        OrganizationMapper::PENDING_APPROVAL,
    ];

    /**
     * Con el módulo de organizaciones apagado no se registra: aprobar o rechazar una no arrastra a sus usuarios (P384 a).
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return OrganizationsRoutes::enabled() && parent::isEnabled();
    }

    /**
     * Una organización que no existe o está eliminada queda fuera de las aprobaciones: ni se le crea fila ni se resuelve.
     * Lee la base, no un objeto ya cargado.
     *
     * @param int $id
     * @return bool
     */
    public static function excludesElement(int $id): bool
    {
        return !OrganizationMapper::existsNotDeletedByID($id);
    }

    /**
     * Las eliminadas ni se leen: nunca tendrán fila y volverían en cada petición.
     *
     * @return string
     */
    public static function initCondition(): string
    {
        return OrganizationMapper::TABLE . '.status <> ' . OrganizationMapper::DELETED;
    }

    /**
     * A quién va el aviso de una organización (P216): a su encargado; si no tiene, o fue Eliminado, a quien la creó.
     *
     * @param EntityMapper $reference
     * @return UsersModel|null
     */
    public static function getContactUserSpecificMapper(EntityMapper $reference): ?UsersModel
    {
        $toUser = fn ($value): ?UsersModel => $value instanceof UsersModel ? $value : (is_numeric($value) ? new UsersModel((int) $value) : null);
        $administrator = $reference instanceof OrganizationMapper ? $toUser($reference->administrator) : null;
        if ($administrator !== null && $administrator->id !== null && (int) $administrator->status !== UsersModel::STATUS_USER_DELETED) {
            return $administrator;
        }
        $creator = $reference instanceof OrganizationMapper ? $toUser($reference->createdBy) : null;
        return $creator !== null && $creator->id !== null ? $creator : null;
    }

    /**
     * Obtiene el tipo de contenido específico del mapper.
     *
     * @param int|OrganizationMapper $reference Referencia al mapper o su ID.
     * @return string Texto base del tipo de contenido.
     */
    public static function getContentTypeSpecificMapper(int|OrganizationMapper $reference): string
    {
        $text = static::$BASE_TEXT;
        return $text;
    }

    /**
     * Verifica si el mapper específico debe ser aprobado automáticamente.
     *
     * @param int|OrganizationMapper $reference Referencia al mapper o su ID.
     * @return bool True si el mapper debe ser aprobado automáticamente, false en caso contrario.
     */
    public static function isAutoApprovalSpecificMapper(int|OrganizationMapper $reference): bool
    {
        $approved = false;
        $mapper = $reference instanceof OrganizationMapper ? $reference : new OrganizationMapper($reference);
        $approved = $mapper->id == OrganizationMapper::INITIAL_ID_GLOBAL;
        //Auto aprobación cuando lo crea ciertos tipos de usuarios
        $createdBy = $mapper->createdBy;
        $createdByType = $createdBy instanceof UsersModel ? $createdBy->type : null;
        $autoApprovalUserTypes = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
        ];
        if (in_array($createdByType, $autoApprovalUserTypes)) {
            $approved = true;
        }
        return $approved;
    }

    /**
     * Método que se ejecuta cuando un elemento es aprobado.
     *
     * @param OrganizationMapper $element El elemento que ha sido aprobado.
     */
    public static function onApprovedSpecificMapper(OrganizationMapper $element)
    {
        //Eliminada, ni ella ni sus usuarios se tocan, venga de donde venga la llamada.
        if (!self::activateNotDeleted((int) $element->id)) {
            return;
        }
        $users = UsersModel::allByMultipleCriteries([
            [
                'column' => 'organization',
                'value' => $element->id,
            ],
        ], [], new UserDataPackage(1), true);
        $users = !empty($users) ? $users : [];
        //De la base, no del objeto que llega: puede haberse cargado antes de ponerle encargado.
        $administrator = (new OrganizationMapper((int) $element->id))->administrator;
        $administratorID = $administrator instanceof UsersModel ? $administrator->id : $administrator;
        foreach ($users as $user) {
            //Solo activos y pendientes: inactivo, rechazado y borrado no se tocan, ni su estado ni su fila de aprobación.
            //Antes los dejaba activos a todos. Un bloqueado sigue bloqueado: cuenta, y se mueve, su estado guardado.
            $status = (int) $user->status;
            $isBlocked = $status === UsersModel::STATUS_USER_ATTEMPTS_BLOCK;
            $effectiveStatus = $isBlocked ? UsersModel::effectiveStatus((int) $user->id) : $status;
            if (!in_array($effectiveStatus, [UsersModel::STATUS_USER_ACTIVE, UsersModel::STATUS_USER_APPROVED_PENDING], true)) {
                continue;
            }
            $approvalMapperUser = SystemApprovalsMapper::getByMultipleCriteries([
                [
                    'column' => 'referenceTable',
                    'value' => UsersModel::TABLE,
                ],
                [
                    'column' => 'referenceValue',
                    'value' => $user->id,
                ],
            ], [], false, true);
            //Un perfil que una persona rechazó no lo aprueba su organización: ni la fila ni el estado (pendientes.md 392).
            if ($approvalMapperUser !== null && (string) $approvalMapperUser->status === SystemApprovalsMapper::STATUS_REJECTED) {
                continue;
            }
            //Un administrador de organización pendiente que no es su encargado espera su propia aprobación. Quien ya la
            //tenía volvió a pendiente al rechazarse la organización, y vuelve con ella: lo dice su fila.
            $alreadyApproved = $approvalMapperUser !== null && (string) $approvalMapperUser->status === SystemApprovalsMapper::STATUS_APPROVED;
            $isAdministrator = $administratorID !== null && (int) $administratorID === (int) $user->id;
            if ((int) $user->type === UsersModel::TYPE_USER_ADMIN_ORG && $effectiveStatus === UsersModel::STATUS_USER_APPROVED_PENDING && !$isAdministrator && !$alreadyApproved) {
                continue;
            }
            if ($approvalMapperUser !== null) {
                $approvalMapperUser->status = SystemApprovalsMapper::STATUS_APPROVED;
                $approvalMapperUser->update();
            }
            if ($isBlocked) {
                //Si se desbloqueó entre tanto, se aplica a su estado vivo. RETORNO-IGNORADO: sin [pendiente] no hay nada que mover.
                UsersModel::applyStatusTransition((int) $user->id, [UsersModel::STATUS_USER_APPROVED_PENDING], UsersModel::STATUS_USER_ACTIVE);
            } elseif ($status === UsersModel::STATUS_USER_APPROVED_PENDING) {
                $user->status = UsersModel::STATUS_USER_ACTIVE;
                $user->update();
            }
        }
    }

    /**
     * Activa la organización sobre la fila bloqueada y releída: una eliminada entre la comprobación y la escritura no vuelve.
     *
     * @param int $id
     * @return bool False si no existe o está eliminada: no se escribió nada
     */
    private static function activateNotDeleted(int $id): bool
    {
        $connection = OrganizationMapper::model()->getDatabase();
        if ($connection === null) {
            throw new \RuntimeException('No hay conexión a la base de datos para aprobar la organización.');
        }
        $ownTransaction = !$connection->inTransaction();
        if ($ownTransaction) {
            $connection->beginTransaction();
        }
        try {
            /** @var OrganizationMapper|null $current */
            $current = OrganizationMapper::lockNotDeletedByID($connection, $id);
            if ($current !== null) {
                $current->status = OrganizationMapper::ACTIVE;
                $current->update();
            }
            if ($ownTransaction) {
                $connection->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $e;
        }
        return $current !== null;
    }

    /**
     * Método que se ejecuta cuando un elemento es rechazado.
     *
     * @param OrganizationMapper $element El elemento que ha sido rechazado.
     */
    public static function onRejectedSpecificMapper(OrganizationMapper $element): void
    {
        //Como al aprobar: el rechazo de una eliminada no cambia a sus usuarios.
        if (self::excludesElement((int) $element->id)) {
            return;
        }
        $users = UsersModel::allByMultipleCriteries([
            [
                'column' => 'organization',
                'value' => $element->id,
            ],
        ], [], new UserDataPackage(1), true);
        $users = !empty($users) ? $users : [];
        //Solo el activo vuelve a pendiente: los demás estados no se tocan. Antes los dejaba a todos por aprobar. Un
        //bloqueado sigue bloqueado y se mueve su estado guardado.
        foreach ($users as $user) {
            if ((int) $user->status === UsersModel::STATUS_USER_ATTEMPTS_BLOCK) {
                //Si se desbloqueó entre tanto, se aplica a su estado vivo. RETORNO-IGNORADO: sin [activo] no hay nada que mover.
                UsersModel::applyStatusTransition((int) $user->id, [UsersModel::STATUS_USER_ACTIVE], UsersModel::STATUS_USER_APPROVED_PENDING);
            } elseif ((int) $user->status === UsersModel::STATUS_USER_ACTIVE) {
                $user->status = UsersModel::STATUS_USER_APPROVED_PENDING;
                $user->update();
            }
        }
    }

    /**
     * Método cuando el elemento es actualizado
     *
     * @param OrganizationMapper $element El elemento que ha sido actualizado.
     * @param ?SystemApprovalsMapper $approvalMapper El elemento que gestiona la aprobación
     */
    public static function onUpdatedRecordSpecificMapper(OrganizationMapper $element, ?SystemApprovalsMapper $approvalMapper = null): void
    {
    }

    /**
     * Sellos de auditoría: el mapper los escribe él mismo en cada guardado, así que su
     * cambio NO es una edición. Ver T87.
     *
     * @return string[]
     */
    public static function auditFields(): array
    {
        return ['updatedAt', 'modifiedBy'];
    }
}
