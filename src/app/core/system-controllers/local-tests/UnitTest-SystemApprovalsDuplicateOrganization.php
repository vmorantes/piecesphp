<?php

/**
 * UnitTest-SystemApprovalsDuplicateOrganization.php
 */

//@requires-module SystemApprovals\SystemApprovalsRoutes

use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\SystemApprovalsRoutes;
use SystemApprovals\Util\SystemApprovalManager;

CliActions::make('unit-tests:core/system-approvals-duplicate-organization', function ($args) {

    echoTerminal("\e[33m[TEST:SystemApprovalsDuplicateOrganization] Una organización con dos filas de aprobación: el estado de su miembro sale de la misma fila que lee isApproved()\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
        return $condition;
    };

    //gates no la corre con el módulo apagado (//@requires-module); esto cubre la llamada directa.
    if (!SystemApprovalsRoutes::enabled()) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m toda la suite: esta instalación tiene SYSTEM_APPROVALS_MODULE apagado.");
        echoTerminal("\e[32m BALANCE FINAL: 0/0 PASADAS \e[39m");
        return ['success' => true, 'message' => '0/0'];
    }

    $database = (new BaseModel())->getDatabase();
    $familia = 'zz-prueba-approvals-dup-org-';
    $prefijo = $familia . bin2hex(random_bytes(3));
    $interruptor = OrganizationsRoutes::swapEnabledForTesting(true);
    $aprobaciones = $database->prepare('INSERT INTO `' . SystemApprovalsMapper::TABLE . '` (referenceAlias, referenceValue, referenceTable, referenceDate, createdAt, createdBy, status) VALUES (?, ?, ?, ?, NOW(), ?, ?)');
    $quitarAprobaciones = function (string $tabla, int $id) use ($database): void {
        $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([$tabla, (string) $id]);
    };

    //Una organización zz con dos filas en el orden dado y un miembro con su aprobación PENDIENTE; devuelve [org, miembro].
    $montar = function (string $sufijo, array $estados) use ($prefijo, $aprobaciones, $quitarAprobaciones): array {
        $o = new OrganizationMapper();
        $o->name = "{$prefijo}-org-{$sufijo}";
        $o->nit = "{$prefijo}-nit-{$sufijo}";
        $o->folder = "{$prefijo}-{$sufijo}";
        $o->status = OrganizationMapper::ACTIVE;
        $o->activitySector = 'Sector de prueba';
        $o->informativeEmail = "{$prefijo}-org-{$sufijo}@example.com";
        $o->save();
        $org = (int) $o->id;
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Duplicado';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_GENERAL;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = $org;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $miembro = (int) $u->id;
        //Solo las filas de la prueba, en el orden dado: la de menor id es la primera.
        $quitarAprobaciones(OrganizationMapper::TABLE, $org);
        $quitarAprobaciones(UsersModel::TABLE, $miembro);
        foreach ($estados as $estado) {
            $aprobaciones->execute([$prefijo, (string) $org, OrganizationMapper::TABLE, date('Y-m-d H:i:s'), $miembro, $estado]);
        }
        $aprobaciones->execute([$prefijo, (string) $miembro, UsersModel::TABLE, date('Y-m-d H:i:s'), $miembro, SystemApprovalsMapper::STATUS_PENDING]);
        return [$org, $miembro];
    };
    //El estado de la organización tal como lo calcula el listado (SystemApprovalsMapper.php:283), por la fila del miembro.
    $delListado = function (int $miembro): array {
        try {
            $fila = SystemApprovalsMapper::getByMultipleCriteries([
                ['column' => 'referenceTable', 'value' => UsersModel::TABLE],
                ['column' => 'referenceValue', 'value' => $miembro],
            ], [], true);
            return ['ok' => true, 'valor' => $fila !== null ? ($fila->referenceOrtanizationApprovalValue ?? null) : 'SIN FILA'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'valor' => get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 160)];
        }
    };

    try {
        $casos = [
            'a la primera APPROVED y la segunda PENDING' => [[SystemApprovalsMapper::STATUS_APPROVED, SystemApprovalsMapper::STATUS_PENDING], 'a'],
            'b la primera PENDING y la segunda APPROVED' => [[SystemApprovalsMapper::STATUS_PENDING, SystemApprovalsMapper::STATUS_APPROVED], 'b'],
        ];
        foreach ($casos as $nombre => [$estados, $sufijo]) {
            [$org, $miembro] = $montar($sufijo, $estados);
            $leido = SystemApprovalManager::getInstance()->isApproved(OrganizationMapper::class, $org);
            $listado = $delListado($miembro);
            $check($listado['ok'], "{$nombre}: el estado de la organización se calcula sin error (dos filas)", (string) $listado['valor']);
            $check($listado['ok'] && ($listado['valor'] === SystemApprovalsMapper::STATUS_APPROVED) === $leido && $listado['valor'] === $estados[0], "{$nombre}: el listado y isApproved() leen la misma fila, la de menor id ({$estados[0]})", 'listado ' . var_export($listado['valor'], true) . ' · isApproved ' . var_export($leido, true));
        }
    } catch (\Throwable $e) {
        $check(false, 'sin excepciones', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        OrganizationsRoutes::swapEnabledForTesting($interruptor);
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceAlias LIKE ?')->execute(["{$familia}%"]);
            $buscar = $database->prepare('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?');
            $buscar->execute(["{$familia}%"]);
            foreach (array_map('intval', $buscar->fetchAll(\PDO::FETCH_COLUMN)) as $id) {
                $quitarAprobaciones(UsersModel::TABLE, $id);
                $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$id]);
            }
            $buscar = $database->prepare('SELECT id FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ?');
            $buscar->execute(["{$familia}%"]);
            foreach (array_map('intval', $buscar->fetchAll(\PDO::FETCH_COLUMN)) as $id) {
                $quitarAprobaciones(OrganizationMapper::TABLE, $id);
                $database->prepare('DELETE FROM `' . OrganizationMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $restos = $database->prepare('SELECT (SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?) + (SELECT COUNT(*) FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ?) + (SELECT COUNT(*) FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceAlias LIKE ?)');
        $restos->execute(["{$familia}%", "{$familia}%", "{$familia}%"]);
        $check((int) $restos->fetchColumn() === 0, 'z1 no queda usuario, organización ni aprobación de la prueba');
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Una organización con dos filas de aprobación (el índice no es único): el estado que el listado de Aprobaciones calcula para su miembro sale de la fila de menor id, la misma que lee SystemApprovalManager::isApproved(), y no hace caer la consulta. Siembra zz- y lo retira.')->setEffects([CliActions::EFFECT_DATABASE])->register();
