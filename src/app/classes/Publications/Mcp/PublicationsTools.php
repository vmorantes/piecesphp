<?php

/**
 * PublicationsTools.php
 */

namespace Publications\Mcp;

use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItem;
use PiecesPHP\Core\Database\ORM\Statements\HavingSegment;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\UserSystem\UserDataPackage;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsLang;

/**
 * PublicationsTools - Las herramientas de lectura de Publicaciones para el asistente del panel (ADR 0083, fase 1).
 *
 * Solo devuelven lo que el listado del panel le enseña al usuario que pregunta: el criterio es el mismo,
 * PublicationsController::listWhereString() y listHavingItems(), no uno parecido escrito aquí.
 *
 * @package     Publications\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublicationsTools
{
    const TOOL_SEARCH = 'publications_search';
    const TOOL_GET = 'publications_get';

    /**
     * La ruta del listado del panel (publications-admin-list): quien no la tiene no ve el listado ni las herramientas.
     */
    const PERMISSION_ROUTE_LIST = 'publications-admin-list';

    const SEARCH_LIMIT_DEFAULT = 10;
    const SEARCH_LIMIT_MAX = 50;
    /**
     * Lo que admite la columna del título.
     */
    const QUERY_MAX_LENGTH = 255;
    const CONTENT_MAX_LENGTH = 2000;

    const LANG_GROUP = PublicationsLang::LANG_GROUP;

    /**
     * @return McpTool
     */
    public static function searchTool(): McpTool
    {
        return new McpTool(
            self::TOOL_SEARCH,
            __(self::LANG_GROUP, 'Buscar publicaciones'),
            __(self::LANG_GROUP, 'Busca publicaciones por un texto de su título y devuelve, de la más nueva a la más vieja, su id, título, estado, fecha de publicación y la dirección para editarla en el panel (vacía si el usuario no puede editarla). Solo ve las publicaciones que el usuario que pregunta ve en su listado del panel, nunca las de otra organización ni las eliminadas. Para el detalle de una, usa publications_get con su id.'),
            [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::QUERY_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'El texto que se busca en el título.')],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::SEARCH_LIMIT_MAX, 'default' => self::SEARCH_LIMIT_DEFAULT, 'description' => __(self::LANG_GROUP, 'Cuántas como mucho; por omisión, 10.')],
                ],
                'required' => ['query'],
                'additionalProperties' => false,
            ],
            self::PERMISSION_ROUTE_LIST,
            fn (UserDataPackage $user, array $arguments): array => self::search($user, (string) ($arguments['query'] ?? ''), (int) ($arguments['limit'] ?? self::SEARCH_LIMIT_DEFAULT))
        );
    }

    /**
     * @return McpTool
     */
    public static function getTool(): McpTool
    {
        return new McpTool(
            self::TOOL_GET,
            __(self::LANG_GROUP, 'Ver una publicación'),
            __(self::LANG_GROUP, 'Devuelve una publicación por su id: título, estado, fechas, autor, categoría, el contenido en texto plano (recortado a 2000 caracteres) y la dirección para editarla en el panel (vacía si el usuario no puede editarla). Solo la encuentra si el usuario que pregunta la ve en su listado del panel; si no, responde lo mismo que si no existiera.'),
            [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1, 'description' => __(self::LANG_GROUP, 'El id de la publicación, el que devuelve publications_search.')],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            self::PERMISSION_ROUTE_LIST,
            fn (UserDataPackage $user, array $arguments): array => self::get($user, (int) ($arguments['id'] ?? 0))
        );
    }

    /**
     * @param UserDataPackage $user
     * @param string $query
     * @param int $limit
     * @return array{total:int,items:array<int,array{id:int,title:string,status:string,publicDate:string,editUrl:string}>}
     */
    public static function search(UserDataPackage $user, string $query, int $limit): array
    {
        $limit = max(1, min(self::SEARCH_LIMIT_MAX, $limit));
        //Los comodines del texto se buscan como texto: «%» no es «cualquier cosa».
        $like = '%' . addcslashes($query, '\\%_') . '%';
        $rows = self::rows($user, null, [new HavingItem('title', HavingItem::LIKE_OPERATOR, $like, HavingItem::AND_OPERATOR)], $limit);
        $items = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $items[] = [
                'id' => $id,
                'title' => (string) $row->title,
                'status' => (string) $row->visibilityText,
                'publicDate' => (string) $row->publicDateFormat,
                'editUrl' => self::editUrl($user, $id),
            ];
        }
        return ['total' => count($items), 'items' => $items];
    }

    /**
     * @param UserDataPackage $user
     * @param int $id
     * @return array<string,mixed>
     */
    public static function get(UserDataPackage $user, int $id): array
    {
        $rows = $id > 0 ? self::rows($user, $id, [], 1) : [];
        $row = $rows[0] ?? null;
        //La misma respuesta para lo que no existe y lo que el usuario no ve: distinguirlas diría que existe.
        if ($row === null) {
            return ['found' => false, 'message' => __(self::LANG_GROUP, 'No hay ninguna publicación con ese id entre las que puedes ver.')];
        }
        $content = html_entity_decode(strip_tags((string) $row->content), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $content = trim((string) preg_replace('/\s+/u', ' ', $content));
        $truncated = mb_strlen($content) > self::CONTENT_MAX_LENGTH;
        return [
            'found' => true,
            'id' => (int) $row->id,
            'title' => (string) $row->title,
            'status' => (string) $row->visibilityText,
            'publicDate' => (string) $row->publicDateFormat,
            'startDate' => (string) $row->startDateFormat,
            'endDate' => (string) $row->endDateFormat,
            'createdAt' => (string) $row->createdAt,
            'updatedAt' => $row->updatedAt !== null ? (string) $row->updatedAt : null,
            'author' => (string) $row->authorUser,
            'category' => (string) $row->categoryName,
            'content' => $truncated ? mb_substr($content, 0, self::CONTENT_MAX_LENGTH) . '…' : $content,
            'contentTruncated' => $truncated,
            'editUrl' => self::editUrl($user, (int) $row->id),
        ];
    }

    /**
     * Las filas del listado del panel para $user: su WHERE y su HAVING, más lo que pida la herramienta.
     *
     * @param UserDataPackage $user
     * @param int|null $id Solo esa publicación
     * @param HavingItem[] $extraHaving
     * @param int $limit
     * @return \stdClass[]
     */
    private static function rows(UserDataPackage $user, ?int $id, array $extraHaving, int $limit): array
    {
        $table = PublicationMapper::TABLE;
        $where = '(' . PublicationsController::listWhereString() . ')';
        if ($id !== null) {
            $where .= " AND {$table}.id = {$id}";
        }
        $having = array_merge($extraHaving, PublicationsController::listHavingItems($user));
        $model = PublicationMapper::model();
        $model->resetAll();
        $model->select(PublicationMapper::fieldsToSelect());
        $model->where($where);
        if (count($having) > 0) {
            $model->having(new HavingSegment($having));
        }
        $model->orderBy("{$table}.id DESC");
        $model->execute(false, 1, $limit);
        $result = $model->result();
        return is_array($result) ? array_values(array_filter($result, fn ($row): bool => $row instanceof \stdClass)) : [];
    }

    /**
     * La dirección de edición, solo si el usuario puede abrirla. routeName() decide con el usuario con sesión: si no es
     * el que pregunta, no se da ninguna.
     *
     * @param UserDataPackage $user
     * @param int $id
     * @return string
     */
    private static function editUrl(UserDataPackage $user, int $id): string
    {
        $logged = getLoggedFrameworkUser();
        if ($logged === null || (int) $logged->id !== (int) $user->id) {
            return '';
        }
        return (string) PublicationsController::routeName('forms-edit', ['id' => $id], true);
    }
}
