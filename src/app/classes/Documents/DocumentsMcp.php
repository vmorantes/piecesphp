<?php

/**
 * DocumentsMcp.php
 */

namespace Documents;

use Documents\Controllers\DocumentsController;
use Documents\Mappers\DocumentsMapper;
use Documents\Util\DocumentFileTypes;
use Forms\DocumentTypes\Controllers\DocumentTypesController;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * DocumentsMcp - Las herramientas de Documentos para el asistente del panel y la entrada externa (ADR 0097, ADR 0102).
 *
 * El alta, la edición y la eliminación: puertas (McpTool::forRoute()) a las acciones del panel, con sus validaciones,
 * sus permisos, sus mensajes y su guardado. El archivo del alta lo da la persona en la tarjeta de confirmación o, desde
 * la entrada externa, la subida del ticket. Y, para elegir el tipo, la lectura de los tipos: los mismos que el listado
 * de tipos del panel (DocumentTypesController::listWhereString()). Todas sirven a las dos capas (ADR 0102, decisión 4).
 *
 * @package     Documents
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class DocumentsMcp
{
    const TOOL_CREATE = 'documents_create';
    const TOOL_TYPES = 'documents_types';
    const TOOL_EDIT = 'documents_edit';
    const TOOL_DELETE = 'documents_delete';

    /**
     * El id del texto de instrucciones del módulo para la entrada externa (McpToolRegistry::registerInstructions()).
     */
    const INSTRUCTIONS_ID = 'documents';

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
    /**
     * La acción de la edición: no cambia los archivos si no llegan, y su permiso sobre el documento lo mira la acción.
     */
    const ACTION_ROUTE_EDIT = 'documents-admin-actions-edit';
    /**
     * La acción de la eliminación (borrado lógico): el {id} de la ruta sale del cuerpo.
     */
    const ACTION_ROUTE_DELETE = 'documents-admin-actions-delete';

    const NAME_MAX_LENGTH = 255;
    const DESCRIPTION_MAX_LENGTH = 2000;
    /**
     * Lo que la tarjeta enseña de la descripción, en caracteres.
     */
    const SUMMARY_DESCRIPTION_CHARS = 150;

    const LANG_GROUP = DocumentsLang::LANG_GROUP;

    /**
     * @var bool
     */
    private static bool $instructionsRegistered = false;

    /**
     * La puerta del alta que puso este módulo: solo esa se rehace.
     *
     * @var McpTool|null
     */
    private static ?McpTool $ownCreateTool = null;

    /**
     * Registra las herramientas del módulo en el catálogo MCP. La llama DocumentsRoutes con el módulo encendido y después
     * de sus textos: las herramientas se traducen al crearse. Un clon las quita con McpToolRegistry::remove().
     *
     * @return void
     */
    public static function register(): void
    {
        if (McpToolRegistry::get(self::TOOL_CREATE) === null) {
            self::$ownCreateTool = self::createTool();
            McpToolRegistry::register(self::$ownCreateTool);
        }
        if (McpToolRegistry::get(self::TOOL_TYPES) === null) {
            McpToolRegistry::register(self::typesTool());
        }
        if (McpToolRegistry::get(self::TOOL_EDIT) === null) {
            McpToolRegistry::register(self::editTool());
        }
        if (McpToolRegistry::get(self::TOOL_DELETE) === null) {
            McpToolRegistry::register(self::deleteTool());
        }
        //Una vez por proceso: el registro lanza con un id repetido, y un clon que las quitó no las recupera.
        if (self::$instructionsRegistered) {
            return;
        }
        self::$instructionsRegistered = true;
        McpToolRegistry::registerInstructions(self::INSTRUCTIONS_ID, McpTool::AUDIENCE_EXTERNAL, [self::class, 'externalInstructions'], [self::TOOL_TYPES, self::TOOL_CREATE, self::TOOL_EDIT, self::TOOL_DELETE]);
    }

    /**
     * Las instrucciones de Documentos para la entrada externa: el orden de uso y lo que acepta la subida. El tope de cada
     * archivo no se escribe aquí: lo da «fields» del ticket, ya recortado a la política del proyecto.
     *
     * @return string
     */
    public static function externalInstructions(): string
    {
        return strtr(__(self::LANG_GROUP, 'Documentos: 1) documents_types da los tipos y su id. 2) documents_create, con el nombre, el id del tipo y, si se quiere, una descripción, no crea todavía: devuelve un ticket de subida. 3) Al subir con ese ticket el archivo (campo «document», obligatorio; ${types}) y, si se quiere, una imagen JPEG o WEBP (campo «documentImage»), se crea el documento y la respuesta trae su id. El tamaño máximo de cada archivo lo da «fields» (maxBytes) en la respuesta del ticket. Con ese id, documents_edit cambia el nombre, el tipo o la descripción (no los archivos) y documents_delete lo elimina.'), ['${types}' => self::fileTypesText()]);
    }

    /**
     * Lo que acepta el campo «document», para las instrucciones.
     *
     * @return string
     */
    private static function fileTypesText(): string
    {
        $extensions = DocumentFileTypes::extensionsText();
        return $extensions === null
            ? __(self::LANG_GROUP, 'cualquier tipo salvo los que el servidor ejecutaría, como .php, .phtml o .htaccess')
            : sprintf(__(self::LANG_GROUP, 'solo estos tipos: %s'), $extensions);
    }

    /**
     * Rehace la puerta del alta si los tipos que rigen no son los que anuncia. Quitada o sustituida por un clon, no se toca:
     * perdería sus comprobaciones o su lista más estrecha.
     *
     * @return void
     */
    public static function refreshFileTypes(): void
    {
        $tool = McpToolRegistry::get(self::TOOL_CREATE);
        if ($tool !== null && $tool === self::$ownCreateTool && $tool->fileTypes('document') !== DocumentFileTypes::validatorTypes()) {
            self::$ownCreateTool = self::createTool();
            McpToolRegistry::replace(self::$ownCreateTool);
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
            [self::class, 'typesHandler'],
            McpTool::EFFECT_READ,
            [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL]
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
            __(self::LANG_GROUP, 'Crea un documento con su nombre, su tipo y, si se dice, una descripción. No se crea al pedirlo: en el asistente del panel, la persona tiene que confirmarlo y dar allí el archivo, que es obligatorio, y, si quiere, una imagen JPEG o WEBP; por la entrada para programas, devuelve un ticket de subida y el documento se crea al subir con él esos archivos. Al crearse, la respuesta trae su id. El tipo de documento es su id, el que devuelve documents_types, y tiene que existir; si no existe, la creación se rechaza con el motivo. Se crea siempre en el idioma por omisión del sitio.'),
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
            [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL],
            [self::class, 'createBody'],
            [],
            [
                McpTool::fileField('document', __(self::LANG_GROUP, 'Documento'), true, DocumentFileTypes::validatorTypes()),
                McpTool::fileField('documentImage', __(self::LANG_GROUP, 'Imagen'), false, [FileValidator::TYPE_JPEG, FileValidator::TYPE_JPG]),
            ]
        )->withSummarizer([self::class, 'summaryLines'])->withArgumentCheck([self::class, 'createCheck']);
    }

    /**
     * Lo que la acción del alta rechazaría, dicho antes de pedir los archivos: un tipo de documento que no está entre los
     * que ofrece su formulario (el mismo DocumentTypesMapper::allForSelect()).
     *
     * @param array<string,mixed> $arguments
     * @param UserDataPackage $user
     * @return string|null
     */
    public static function createCheck(array $arguments, UserDataPackage $user): ?string
    {
        $typeId = is_scalar($arguments['documentType'] ?? null) ? (string) $arguments['documentType'] : '';
        if (!array_key_exists($typeId, DocumentTypesMapper::allForSelect('', ''))) {
            return __(self::LANG_GROUP, 'El tipo de documento no existe o fue eliminado.');
        }
        return null;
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
     * La puerta a la edición del panel: cambia el nombre, el tipo o la descripción de un documento. La acción sustituye
     * todo lo que recibe: el adaptador reenvía lo demás tal como está. Los archivos no se tocan: sin subida, la acción
     * conserva los que hay.
     *
     * @return McpTool
     */
    public static function editTool(): McpTool
    {
        return McpTool::forRoute(
            self::TOOL_EDIT,
            __(self::LANG_GROUP, 'Editar un documento'),
            __(self::LANG_GROUP, 'Cambia el nombre, el tipo o la descripción de un documento; hay que dar al menos uno de los tres. Lo demás, y sus archivos, se quedan como están. En el asistente del panel no se edita al pedirlo: la persona tiene que confirmarlo. Por la entrada para programas, con una clave que incluya esta herramienta, se edita en el acto, sin confirmación. Solo vale para los documentos que el usuario puede editar en el panel; a los demás, la edición se les rechaza.'),
            [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1, 'description' => __(self::LANG_GROUP, 'El id del documento, el que devolvió documents_create.')],
                    'documentName' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::NAME_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'El nombre nuevo.')],
                    'documentType' => ['type' => 'integer', 'minimum' => 1, 'description' => __(self::LANG_GROUP, 'El id del tipo nuevo, el que devuelve documents_types.')],
                    'description' => ['type' => 'string', 'maxLength' => self::DESCRIPTION_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'La descripción nueva, en texto plano; vacía, la quita.')],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            self::ACTION_ROUTE_EDIT,
            McpTool::EFFECT_DESTRUCTIVE,
            [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL],
            [self::class, 'editBody']
        )->withSummarizer([self::class, 'editSummary'])->withArgumentCheck([self::class, 'editCheck']);
    }

    /**
     * La comprobación que el esquema no puede expresar: al menos un cambio.
     *
     * @param array<string,mixed> $arguments
     * @param UserDataPackage $user
     * @return string|null
     */
    public static function editCheck(array $arguments, UserDataPackage $user): ?string
    {
        foreach (['documentName', 'documentType', 'description'] as $name) {
            if (array_key_exists($name, $arguments)) {
                return null;
            }
        }
        return __(self::LANG_GROUP, 'Propón al menos un cambio: el nombre, el tipo o la descripción.');
    }

    /**
     * El adaptador de la edición: el cuerpo del formulario de edición, con lo actual en todo salvo lo propuesto. Sin
     * descripción la acción guarda '': la actual se reenvía siempre que no se proponga quitarla.
     *
     * @param array<string,mixed> $arguments Ya validados contra el esquema
     * @return array<string,mixed>
     */
    public static function editBody(array $arguments): array
    {
        $id = (int) ($arguments['id'] ?? 0);
        $document = $id > 0 ? new DocumentsMapper($id) : null;
        $exists = $document !== null && $document->id !== null && DocumentsMapper::existsNotDeletedByID((int) $document->id);
        $currentType = $exists ? self::idOf($document->documentType) : 0;
        if (!$exists) {
            //Con id 0 la acción responde «no existe»; el tipo, uno activo, o diría antes que el tipo no existe.
            //La primera opción de allForSelect() es la vacía del selector: no es un tipo.
            $types = array_values(array_filter(array_map('intval', array_keys(DocumentTypesMapper::allForSelect('', ''))), fn(int $type): bool => $type > 0));
            $currentType = $types[0] ?? 0;
        }
        $name = array_key_exists('documentName', $arguments) ? (string) $arguments['documentName'] : ($exists ? (string) $document->documentName : '-');
        $description = array_key_exists('description', $arguments) ? (string) $arguments['description'] : ($exists ? (string) $document->description : '');
        $body = [
            'id' => $exists ? (string) $document->id : '0',
            'lang' => self::actionLang(),
            'documentType' => (string) (array_key_exists('documentType', $arguments) ? (int) $arguments['documentType'] : $currentType),
            'documentName' => self::isBlank($name) ? '' : $name,
        ];
        //Con '' la acción la rechazaría: sin descripción, no se envía.
        if (!self::isBlank($description)) {
            $body['description'] = $description;
        }
        return $body;
    }

    /**
     * El resumen de la tarjeta de la edición: qué documento y qué cambia. El nombre actual solo si quien pide puede
     * editarlo; si no, lo mismo que para uno que no existe.
     *
     * @param array<string,mixed> $arguments
     * @param UserDataPackage $user
     * @return list<string>
     */
    public static function editSummary(array $arguments, UserDataPackage $user): array
    {
        $id = (int) ($arguments['id'] ?? 0);
        $document = self::reachableDocument($user, $id, 'forms-edit');
        if ($document === null) {
            return [sprintf(__(self::LANG_GROUP, 'No hay ningún documento con el id %d entre los que puedes editar: confirmar no cambiará nada.'), $id)];
        }
        $lines = [sprintf(__(self::LANG_GROUP, 'Documento «%s» (id %d).'), (string) $document->documentName, $id)];
        if (array_key_exists('documentName', $arguments) && (string) $arguments['documentName'] !== (string) $document->documentName) {
            $lines[] = sprintf(__(self::LANG_GROUP, 'Nombre: «%s» → «%s».'), (string) $document->documentName, (string) $arguments['documentName']);
        }
        $currentType = self::idOf($document->documentType);
        if (array_key_exists('documentType', $arguments) && (int) $arguments['documentType'] !== $currentType) {
            $lines[] = sprintf(__(self::LANG_GROUP, 'Tipo: %s → %s.'), self::typeLabel($currentType), self::typeLabel((int) $arguments['documentType']));
        }
        if (array_key_exists('description', $arguments) && trim((string) $arguments['description']) !== trim((string) $document->description)) {
            $after = trim((string) $arguments['description']);
            $short = mb_substr($after, 0, self::SUMMARY_DESCRIPTION_CHARS);
            $lines[] = $after === '' ? __(self::LANG_GROUP, 'Se quita la descripción.') : strtr(__(self::LANG_GROUP, 'Descripción: ${description}'), ['${description}' => $short . ($short !== $after ? '…' : '')]);
        }
        if (count($lines) === 1) {
            $lines[] = __(self::LANG_GROUP, 'Lo propuesto es igual a lo que ya tiene: no cambia nada.');
        }
        return $lines;
    }

    /**
     * La puerta a la eliminación del panel: borrado lógico (pasa a inactivo y deja de verse en el panel).
     *
     * @return McpTool
     */
    public static function deleteTool(): McpTool
    {
        return McpTool::forRoute(
            self::TOOL_DELETE,
            __(self::LANG_GROUP, 'Eliminar un documento'),
            __(self::LANG_GROUP, 'Elimina un documento: deja de verse en el listado y en el explorador del panel (pasa a inactivo). En el asistente del panel no se elimina al pedirlo: la persona tiene que confirmarlo. Por la entrada para programas, con una clave que incluya esta herramienta, se elimina en el acto, sin confirmación. Solo vale para los documentos que el usuario puede eliminar en el panel; a los demás, se les rechaza.'),
            [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1, 'description' => __(self::LANG_GROUP, 'El id del documento, el que devolvió documents_create.')],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            self::ACTION_ROUTE_DELETE,
            McpTool::EFFECT_DESTRUCTIVE,
            [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL],
            [self::class, 'deleteBody']
        )->withSummarizer([self::class, 'deleteSummary']);
    }

    /**
     * El adaptador de la eliminación: solo el {id} de la ruta.
     *
     * @param array<string,mixed> $arguments Ya validados contra el esquema
     * @return array<string,mixed>
     */
    public static function deleteBody(array $arguments): array
    {
        return ['id' => (string) (int) ($arguments['id'] ?? 0)];
    }

    /**
     * El resumen de la tarjeta de la eliminación. El nombre solo si quien pide puede eliminarlo.
     *
     * @param array<string,mixed> $arguments
     * @param UserDataPackage $user
     * @return list<string>
     */
    public static function deleteSummary(array $arguments, UserDataPackage $user): array
    {
        $id = (int) ($arguments['id'] ?? 0);
        $document = self::reachableDocument($user, $id, 'actions-delete');
        if ($document === null) {
            return [sprintf(__(self::LANG_GROUP, 'No hay ningún documento con el id %d entre los que puedes eliminar: confirmar no cambiará nada.'), $id)];
        }
        return [
            sprintf(__(self::LANG_GROUP, 'Documento «%s» (id %d).'), (string) $document->documentName, $id),
            __(self::LANG_GROUP, 'Dejará de verse: pasa a inactivo.'),
        ];
    }

    /**
     * El documento, si existe, no está eliminado y quien pide (el de la sesión) tiene esa ruta sobre él; si no, null.
     *
     * @param UserDataPackage $user
     * @param int $id
     * @param string $routeSuffix forms-edit o actions-delete
     * @return DocumentsMapper|null
     */
    private static function reachableDocument(UserDataPackage $user, int $id, string $routeSuffix): ?DocumentsMapper
    {
        $logged = getLoggedFrameworkUser();
        if ($id < 1 || $logged === null || (int) $logged->id !== (int) $user->id || !DocumentsMapper::existsNotDeletedByID($id)) {
            return null;
        }
        if (!DocumentsController::allowedRoute($routeSuffix, ['id' => $id])) {
            return null;
        }
        $document = new DocumentsMapper($id);
        return $document->id !== null ? $document : null;
    }

    /**
     * El tipo como lo nombra la tarjeta: «nombre» (id N), o que no existe.
     *
     * @param int $typeId
     * @return string
     */
    private static function typeLabel(int $typeId): string
    {
        $type = $typeId > 0 ? new DocumentTypesMapper($typeId) : null;
        $name = $type !== null && $type->id !== null ? trim((string) $type->currentLangData('documentTypeName')) : '';
        return $name !== '' ? sprintf('«%s» (id %d)', $name, $typeId) : sprintf(__(self::LANG_GROUP, 'id %d, que no existe'), $typeId);
    }

    /**
     * El id de una relación cargada (objeto con id) o guardada (número).
     *
     * @param mixed $value
     * @return int
     */
    private static function idOf(mixed $value): int
    {
        return is_object($value) ? (int) ($value->id ?? 0) : (int) $value;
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
