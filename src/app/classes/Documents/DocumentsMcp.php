<?php

/**
 * DocumentsMcp.php
 */

namespace Documents;

use Forms\DocumentTypes\Controllers\DocumentTypesController;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * DocumentsMcp - Las herramientas de Documentos para el asistente del panel (ADR 0097).
 *
 * El alta: una puerta (McpTool::forRoute()) a la acción del alta del panel, con sus validaciones, sus mensajes y su
 * guardado. El archivo lo da la persona en la tarjeta de confirmación. Ni editar ni borrar documentos por aquí. Y, para
 * elegir el tipo, la lectura de los tipos: los mismos que el listado de tipos del panel (DocumentTypesController::listWhereString()).
 *
 * @package     Documents
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class DocumentsMcp
{
    const TOOL_CREATE = 'documents_create';
    const TOOL_TYPES = 'documents_types';

    /**
     * La ruta del listado de tipos del panel (document-types-admin-list): quien no la tiene no ve los tipos por aquí. Es
     * del módulo de tipos: con él apagado no existe, y Documentos tampoco se enciende (DocumentsRoutes::ENABLE).
     */
    const PERMISSION_ROUTE_TYPES = 'document-types-admin-list';
    const TYPES_LIMIT_DEFAULT = 50;
    const TYPES_LIMIT_MAX = 100;

    /**
     * La acción del alta (documents-admin-actions-add): la ejecuta la puerta, y es también su permiso.
     */
    const ACTION_ROUTE_ADD = 'documents-admin-actions-add';

    const NAME_MAX_LENGTH = 255;
    const DESCRIPTION_MAX_LENGTH = 2000;
    /**
     * Lo que la tarjeta enseña de la descripción, en caracteres.
     */
    const SUMMARY_DESCRIPTION_CHARS = 150;

    const LANG_GROUP = DocumentsLang::LANG_GROUP;

    /**
     * Registra las herramientas del módulo en el catálogo MCP. La llama DocumentsRoutes con el módulo encendido y después
     * de sus textos: las herramientas se traducen al crearse. Un clon las quita con McpToolRegistry::remove().
     *
     * @return void
     */
    public static function register(): void
    {
        if (McpToolRegistry::get(self::TOOL_CREATE) === null) {
            McpToolRegistry::register(self::createTool());
        }
        if (McpToolRegistry::get(self::TOOL_TYPES) === null) {
            McpToolRegistry::register(self::typesTool());
        }
    }

    /**
     * La lectura de los tipos de documento: los que enseña el listado de tipos del panel, con su id y su nombre.
     *
     * @return McpTool
     */
    public static function typesTool(): McpTool
    {
        return new McpTool(
            self::TOOL_TYPES,
            __(self::LANG_GROUP, 'Ver los tipos de documento'),
            __(self::LANG_GROUP, 'Devuelve los tipos de documento que el usuario ve en el listado de tipos del panel (los activos, los más nuevos primero), con su id y su nombre en el idioma de la respuesta. El id es el que pide documents_create como tipo del documento.'),
            [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::TYPES_LIMIT_MAX, 'default' => self::TYPES_LIMIT_DEFAULT, 'description' => __(self::LANG_GROUP, 'Cuántos como mucho; por omisión, 50.')],
                ],
                'additionalProperties' => false,
            ],
            self::PERMISSION_ROUTE_TYPES,
            [self::class, 'typesHandler']
        );
    }

    /**
     * El manejador de documents_types: los argumentos ya validados contra el esquema.
     *
     * @param UserDataPackage $user
     * @param array<string,mixed> $arguments
     * @return array{total:int,more:bool,lang:string,items:list<array{id:int,name:string}>}
     */
    public static function typesHandler(UserDataPackage $user, array $arguments): array
    {
        $limit = is_int($arguments['limit'] ?? null) ? $arguments['limit'] : self::TYPES_LIMIT_DEFAULT;
        return self::types($limit);
    }

    /**
     * Los tipos del listado del panel: su mismo WHERE y su mismo orden; el nombre, el que pinta el listado.
     *
     * @param int $limit
     * @return array{total:int,more:bool,lang:string,items:list<array{id:int,name:string}>}
     */
    public static function types(int $limit): array
    {
        $limit = max(1, min(self::TYPES_LIMIT_MAX, $limit));
        $table = DocumentTypesMapper::TABLE;
        $model = DocumentTypesMapper::model();
        $model->resetAll();
        $model->select(DocumentTypesMapper::fieldsToSelect());
        $model->where(DocumentTypesController::listWhereString());
        $model->orderBy("{$table}.id DESC");
        //Uno de más: solo para saber si quedan.
        $model->execute(false, 1, $limit + 1);
        $result = $model->result();
        $items = [];
        foreach (is_array($result) ? $result : [] as $row) {
            $mapper = $row instanceof \stdClass ? DocumentTypesMapper::objectToMapper($row) : null;
            if ($mapper !== null && $mapper->id !== null) {
                $items[] = ['id' => (int) $mapper->id, 'name' => (string) $mapper->currentLangData('documentTypeName')];
            }
        }
        $more = count($items) > $limit;
        $items = array_slice($items, 0, $limit);
        return ['total' => count($items), 'more' => $more, 'lang' => Config::get_lang(), 'items' => $items];
    }

    /**
     * La puerta al alta del panel. El idioma solo puede ser el del sitio: en un alta, la acción guarda siempre en ese.
     *
     * @return McpTool
     */
    public static function createTool(): McpTool
    {
        return McpTool::forRoute(
            self::TOOL_CREATE,
            __(self::LANG_GROUP, 'Crear un documento'),
            __(self::LANG_GROUP, 'Crea un documento con su nombre, su tipo y, si se dice, una descripción. No se crea al pedirlo: la persona tiene que confirmarlo en el asistente del panel y dar allí el archivo, que es obligatorio, y, si quiere, una imagen JPEG. El tipo de documento es su id, el que devuelve documents_types, y tiene que existir; si no existe, la creación se rechaza con el motivo. Se crea siempre en el idioma por omisión del sitio.'),
            [
                'type' => 'object',
                'properties' => [
                    'documentName' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::NAME_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'El nombre del documento.')],
                    'documentType' => ['type' => 'integer', 'minimum' => 1, 'description' => __(self::LANG_GROUP, 'El id del tipo de documento, el que devuelve documents_types.')],
                    'lang' => ['type' => 'string', 'enum' => [self::actionLang()], 'description' => __(self::LANG_GROUP, 'El idioma del documento: solo el idioma por omisión del sitio.')],
                    'description' => ['type' => 'string', 'maxLength' => self::DESCRIPTION_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'La descripción del documento, en texto plano.')],
                ],
                'required' => ['documentName', 'documentType'],
                'additionalProperties' => false,
            ],
            self::ACTION_ROUTE_ADD,
            McpTool::EFFECT_WRITE,
            [McpTool::AUDIENCE_ASSISTANT],
            [self::class, 'createBody'],
            [],
            [
                McpTool::fileField('document', __(self::LANG_GROUP, 'Documento'), true, [FileValidator::TYPE_ANY]),
                McpTool::fileField('documentImage', __(self::LANG_GROUP, 'Imagen'), false, [FileValidator::TYPE_JPEG, FileValidator::TYPE_JPG]),
            ]
        )->withSummarizer([self::class, 'summaryLines']);
    }

    /**
     * El adaptador de la puerta: de los argumentos al cuerpo que envía el formulario de alta. Acepta los valores como
     * cadenas. Un nombre sin nada visible va como '', para que la acción dé su mensaje de campo obligatorio.
     *
     * @param array<string,mixed> $arguments Ya validados contra el esquema
     * @return array<string,mixed>
     */
    public static function createBody(array $arguments): array
    {
        $name = is_scalar($arguments['documentName'] ?? null) ? (string) $arguments['documentName'] : '';
        $type = is_scalar($arguments['documentType'] ?? null) ? (string) $arguments['documentType'] : '';
        $description = is_scalar($arguments['description'] ?? null) ? (string) $arguments['description'] : '';
        $body = [
            'lang' => self::actionLang(),
            'documentType' => $type,
            'documentName' => self::isBlank($name) ? '' : $name,
        ];
        //Sin descripción no se envía: la acción la toma como '' (con '' la rechazaría).
        if (!self::isBlank($description)) {
            $body['description'] = $description;
        }
        return $body;
    }

    /**
     * El resumen de la tarjeta: qué documento se crea, con el nombre del tipo, y la descripción recortada si viene. Texto
     * plano: el asistente lo escapa y lo recorta.
     *
     * @param array<string,mixed> $arguments
     * @param UserDataPackage $user Quien pide la acción (el tipo se nombra igual para todos los que tienen el alta)
     * @return list<string>
     */
    public static function summaryLines(array $arguments, UserDataPackage $user): array
    {
        $name = is_scalar($arguments['documentName'] ?? null) ? trim((string) $arguments['documentName']) : '';
        $typeId = is_scalar($arguments['documentType'] ?? null) ? (string) $arguments['documentType'] : '';
        $types = $typeId !== '' ? DocumentTypesMapper::allForSelect('', '') : [];
        $typeName = $typeId !== '' && array_key_exists($typeId, $types) ? trim((string) $types[$typeId]) : '';
        $lines = [
            //strtr sustituye en una pasada: un nombre con «${lang}» no se rellena con el valor real.
            strtr(__(self::LANG_GROUP, 'Documento «${name}», tipo ${type} (id ${id}), idioma ${lang}.'), [
                '${name}' => $name,
                '${type}' => $typeName !== '' ? "«{$typeName}»" : __(self::LANG_GROUP, 'que no existe'),
                '${id}' => $typeId,
                '${lang}' => self::actionLang(),
            ]),
        ];
        $description = is_scalar($arguments['description'] ?? null) ? trim((string) $arguments['description']) : '';
        if (!self::isBlank($description)) {
            $short = mb_substr($description, 0, self::SUMMARY_DESCRIPTION_CHARS);
            $lines[] = strtr(__(self::LANG_GROUP, 'Descripción: ${description}'), ['${description}' => $short . ($short !== $description ? '…' : '')]);
        }
        return $lines;
    }

    /**
     * El idioma en que la acción guarda un alta (DocumentsController::action()).
     *
     * @return string
     */
    private static function actionLang(): string
    {
        return (string) get_config('default_lang');
    }

    /**
     * Sin nada visible: también solo de NBSP u otros espacios Unicode, que trim() no quita.
     *
     * @param string $text
     * @return bool
     */
    private static function isBlank(string $text): bool
    {
        return preg_replace('/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', '', $text) === '';
    }
}
