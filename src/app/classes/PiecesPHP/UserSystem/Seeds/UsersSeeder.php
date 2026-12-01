<?php

/**
 * UsersSeeder.php
 */

namespace PiecesPHP\UserSystem\Seeds;

use EventsLog\LogsRoutes;
use EventsLog\Mappers\LogsMapper;
use News\Mappers\NewsReadedMapper;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\OTPSecretsUsersMapper;
use PiecesPHP\UserSystem\ORM\TimeOnPlatformModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\SystemApprovalsRoutes;
use Terminal\Seeding\ModuleSeeder;
use Terminal\Seeding\SeedContext;

/**
 * UsersSeeder.
 *
 * Usuarios de prueba, tres por cada tipo salvo el principal (el Directorio necesita varias personas),
 * repartidos entre las organizaciones sembradas. El correo usa el dominio reservado `.invalid`, que no se
 * entrega nunca. Su clave es aleatoria y no se guarda: nadie entra con ellos.
 *
 * @package     PiecesPHP\UserSystem\Seeds
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class UsersSeeder extends ModuleSeeder
{

    /** Cuántos usuarios de cada tipo; `UserProfilesSeeder` cuenta con él. */
    const USERS_PER_TYPE = 3;

    public function mapper(): string
    {
        return UsersModel::class;
    }

    public function markerColumn(): string
    {
        return 'username';
    }

    public function dependsOn(): array
    {
        //Con Organizaciones apagado su seeder no corre (H381) y los usuarios van a la global.
        return OrganizationsRoutes::enabled() ? [OrganizationMapper::class] : [];
    }

    /**
     * Un usuario de UserTypes::profileTypes() puede tener un perfil vacío (`bin/cli profiles-create-missing`), y
     * cada arranque le crea su fila de aprobación (`SystemApprovalManager::init()`), que apunta por número de id y por tabla.
     *
     * La actividad de un usuario sembrado (quien lo suplanta la deja) es dato de prueba y se va con él. Lo que creó o
     * editó (createdBy, modifiedBy, author, approvalBy del contenido) no se borra: si existe, el limpiado para (1451).
     *
     * @return array<string,string|array{column: string, where: array<string,string|int>}>
     */
    public function ownedRows(): array
    {
        return [
            UserProfileMapper::TABLE => 'belongsTo',
            //Con las aprobaciones apagadas su tabla no se toca, y puede no existir (H381).
             ...(SystemApprovalsRoutes::enabled() ? [SystemApprovalsMapper::TABLE => ['column' => 'referenceValue', 'where' => ['referenceTable' => UsersModel::TABLE]]] : []),
            ...(LogsRoutes::enabled() ? [LogsMapper::TABLE => 'createdBy'] : []),
            TimeOnPlatformModel::TABLE => 'userID',
            LoginAttemptsModel::TABLE => 'userID',
            NewsReadedMapper::TABLE => 'readerUser',
            OTPSecretsUsersMapper::TABLE => 'user',
        ];
    }

    public function defaultCount(): int
    {
        return self::USERS_PER_TYPE * count(self::types());
    }

    /**
     * @param int $index
     * @param SeedContext $context
     * @return array<string,mixed>
     */
    public function row(int $index, SeedContext $context): array
    {
        $types = self::types();
        $now = date('Y-m-d H:i:s');
        return [
            'username' => $this->text('usuario', $index),
            'password' => $context->passwordHash(),
            'firstname' => $this->text('nombre', $index),
            'firstLastname' => $this->text('apellido', $index),
            'email' => $this->text('usuario', $index) . '@example.invalid',
            'type' => $types[$index % count($types)],
            'organization' => OrganizationsRoutes::enabled() ? $context->reference(OrganizationMapper::class, $index) : OrganizationMapper::INITIAL_ID_GLOBAL,
            'status' => UsersModel::STATUS_USER_ACTIVE,
            'failedAttempts' => 0,
            'createdAt' => $now,
            'modifiedAt' => $now,
        ];
    }

    /**
     * Los tipos de usuario que se siembran: todos los de UserTypes::codes() menos el principal.
     *
     * @return int[]
     */
    public static function types(): array
    {
        //Con Organizaciones apagado el administrador de organización no tiene rol (P384 a): no se siembra.
        $skip = OrganizationsRoutes::enabled() ? [UsersModel::TYPE_USER_ROOT] : [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_ORG];
        return array_values(array_filter(array_map('intval', UserTypes::codes()), static fn (int $type): bool => !in_array($type, $skip, true)));
    }

}
