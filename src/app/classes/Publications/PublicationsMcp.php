<?php

/**
 * PublicationsMcp.php
 */

namespace Publications;

use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItem;
use PiecesPHP\Core\Database\ORM\Statements\HavingSegment;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\UserSystem\UserDataPackage;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\AttachmentPublicationMapper;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;

/**
 * PublicationsMcp - Las herramientas de Publicaciones para el asistente del panel (ADR 0083). Las dos de lectura sirven
 * también a los programas externos (ADR 0097, E1), con el dueño de la clave como usuario actual.
 *
 * Las de lectura solo devuelven lo que el listado del panel le enseña al usuario que pregunta: el criterio es el mismo,
 * PublicationsController::listWhereString() y listHavingItems(), no uno parecido escrito aquí. Las que escriben son
 * puertas (McpTool::forRoute()) a las acciones del alta, la edición y la eliminación: sus validaciones, sus permisos,
 * sus mensajes y su guardado son los de la acción.
 *
 * @package     Publications
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublicationsMcp
{
    const TOOL_SEARCH = 'publications_search';
    const TOOL_GET = 'publications_get';
    const TOOL_CREATE_DRAFT = 'publications_create_draft';
    const TOOL_EDIT = 'publications_edit';
    const TOOL_DELETE = 'publications_delete';

    /**
     * La ruta del listado del panel (publications-admin-list): quien no la tiene no ve el listado ni las herramientas.
     */
    const PERMISSION_ROUTE_LIST = 'publications-admin-list';

    /**
     * La acción del alta (publications-admin-actions-add): la ejecuta la puerta, y es también su permiso.
     */
    const ACTION_ROUTE_ADD = 'publications-admin-actions-add';

    /**
     * La acción de editar del panel (publications-admin-actions-edit): la ejecuta la puerta de edición, y es su permiso.
     */
    const ACTION_ROUTE_EDIT = 'publications-admin-actions-edit';

    /**
     * La acción de eliminar del panel (publications-admin-actions-delete, con {id}): borrado lógico, pasa a inactiva.
     */
    const ACTION_ROUTE_DELETE = 'publications-admin-actions-delete';

    /**
     * Lo que la puerta admite en cada imagen: MENOS que la acción (que acepta cualquier imagen, SVG incluido, y el tope de
     * PHP). Lo valida el despachador antes de ejecutar la acción.
     */
    const IMAGE_TYPES = [FileValidator::TYPE_JPG, FileValidator::TYPE_JPEG, FileValidator::TYPE_PNG, FileValidator::TYPE_WEBP];
    const IMAGE_MAX_MEGABYTES = 5;

    const SEARCH_LIMIT_DEFAULT = 10;
    const SEARCH_LIMIT_MAX = 50;
    /**
     * Lo que admite la columna del título.
     */
    const QUERY_MAX_LENGTH = 255;
    const CONTENT_MAX_LENGTH = 2000;
    /**
     * Lo que admite el contenido del borrador, en caracteres: el peor escape (« " » → «&quot;», 6 bytes) cabe en la
     * columna TEXT (65.535 bytes) y en el tope de 64 KiB del cuerpo de la confirmación.
     */
    const DRAFT_CONTENT_MAX_LENGTH = 10000;
    /**
     * La descripción para buscadores de la edición: con el título y el contenido en su peor escape, cabe aún en el tope de
     * 64 KiB del cuerpo de la confirmación.
     */
    const SEO_DESCRIPTION_MAX_LENGTH = 300;
    /**
     * Cuántos caracteres del contenido nuevo enseña el resumen de la edición.
     */
    const SUMMARY_CONTENT_START_CHARS = 80;

    const LANG_GROUP = PublicationsLang::LANG_GROUP;

    /**
     * Registra las herramientas del módulo en el catálogo MCP. La llama PublicationsRoutes con el módulo encendido y
     * después de sus textos: las herramientas se traducen al crearse. Un clon las quita con McpToolRegistry::remove().
     *
     * @return void
     */
    public static function register(): void
    {
        if (McpToolRegistry::get(self::TOOL_SEARCH) === null) {
            McpToolRegistry::register(self::searchTool());
        }
        if (McpToolRegistry::get(self::TOOL_GET) === null) {
            McpToolRegistry::register(self::getTool());
        }
        if (McpToolRegistry::get(self::TOOL_CREATE_DRAFT) === null) {
            McpToolRegistry::register(self::createDraftTool());
        }
        if (McpToolRegistry::get(self::TOOL_EDIT) === null) {
            McpToolRegistry::register(self::editTool());
        }
        if (McpToolRegistry::get(self::TOOL_DELETE) === null) {
            McpToolRegistry::register(self::deleteTool());
        }
    }

    /**
     * La puerta al alta del panel: crea un borrador sin publicar. Las imágenes las da la persona en la tarjeta de
     * confirmación; lo demás lo pone el adaptador como lo pone el formulario de alta por omisión.
     *
     * @return McpTool
     */
    public static function createDraftTool(): McpTool
    {
        return McpTool::forRoute(
            self::TOOL_CREATE_DRAFT,
            __(self::LANG_GROUP, 'Crear un borrador de publicación'),
            __(self::LANG_GROUP, 'Crea una publicación como BORRADOR, sin publicar, con el título, el contenido y, si se dice, la categoría. No se crea al pedirla: la persona tiene que confirmarla en el asistente del panel y dar allí la imagen principal y la miniatura, que son obligatorias. El autor es siempre quien pregunta: solo pueden crear borradores por el asistente las personas que pueden ser autoras (las de comunicaciones e institucionales); a las demás, la creación se les rechaza con el motivo.'),
            [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::QUERY_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'El título de la publicación.')],
                    'content' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::DRAFT_CONTENT_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'El contenido, en texto plano; los párrafos, separados por una línea en blanco.')],
                    'category' => ['type' => 'integer', 'description' => __(self::LANG_GROUP, 'El id de la categoría; sin él, la publicación queda sin categoría.')],
                ],
                'required' => ['title', 'content'],
                'additionalProperties' => false,
            ],
            self::ACTION_ROUTE_ADD,
            McpTool::EFFECT_WRITE,
            [McpTool::AUDIENCE_ASSISTANT],
            [self::class, 'createDraftBody'],
            [],
            [
                McpTool::fileField('mainImage', __(self::LANG_GROUP, 'Imagen principal'), true, self::IMAGE_TYPES, self::IMAGE_MAX_MEGABYTES),
                McpTool::fileField('thumbImage', __(self::LANG_GROUP, 'Imagen miniatura'), true, self::IMAGE_TYPES, self::IMAGE_MAX_MEGABYTES),
                McpTool::fileField('ogImage', __(self::LANG_GROUP, 'SEO: Imagen'), false, self::IMAGE_TYPES, self::IMAGE_MAX_MEGABYTES),
            ],
            ['content']
        );
    }

    /**
     * El adaptador de la puerta: de los argumentos al cuerpo que envía el formulario de alta, con sus valores por
     * omisión. El autor es siempre el usuario de la sesión, que el despachador exige que sea el de la herramienta; si no puede ser autor, lo rechaza la acción (assertValidAuthor), no esto. `draft` siempre 'yes': esta puerta no publica.
     *
     * @param array<string,mixed> $arguments Ya validados contra el esquema
     * @return array<string,mixed>
     */
    public static function createDraftBody(array $arguments): array
    {
        $lang = Config::get_default_lang();
        $category = $arguments['category'] ?? null;
        return [
            'lang' => $lang,
            'baseLang' => $lang,
            'author' => (int) (getLoggedFrameworkUser()->id ?? 0),
            'title' => (string) ($arguments['title'] ?? ''),
            'content' => self::plainTextToHtml((string) ($arguments['content'] ?? '')),
            'category' => is_int($category) ? $category : PublicationCategoryMapper::UNCATEGORIZED_ID,
            'publicDate' => date('d-m-Y'),
            'draft' => 'yes',
            'toTranslation' => 'no',
        ];
    }

    /**
     * El texto plano del modelo, en el HTML que guarda el editor del alta: TODO escapado antes de dar forma (nada de lo que
     * traiga se interpreta como HTML), cada bloque separado por una línea en blanco en un <p> y un salto simple en un <br>.
     * Sin Markdown ni enlaces automáticos. Uno sin nada visible (también solo de NBSP u otros espacios Unicode, que trim()
     * no quita) va como '', para que la acción dé su mensaje de campo obligatorio.
     * Sin esto la acción (clean_string()) borra los saltos de línea y junta las palabras de dos líneas.
     *
     * @param string $text
     * @return string
     */
    public static function plainTextToHtml(string $text): string
    {
        //ENT_SUBSTITUTE: sin él, un solo byte que no es UTF-8 deja todo el texto en ''.
        $escaped = htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        if (preg_replace('/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', '', $escaped) === '') {
            return '';
        }
        //El tabulador, a espacio: clean_string() de la acción lo borra sin dejar hueco y juntaría las palabras.
        $escaped = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $escaped);
        $blocks = preg_split('/\n(?:[ \t]*\n)+/', trim($escaped));
        $paragraphs = [];
        foreach (is_array($blocks) ? $blocks : [] as $block) {
            $lines = array_map('trim', explode("\n", trim($block)));
            $paragraphs[] = '<p>' . implode('<br>', $lines) . '</p>';
        }
        return implode('', $paragraphs);
    }

    /**
     * La puerta a la edición del panel: cambia el título, el contenido o la descripción para buscadores de una publicación,
     * en un idioma. La acción sustituye TODO lo que recibe: el adaptador reenvía lo demás tal como está.
     *
     * @return McpTool
     */
    public static function editTool(): McpTool
    {
        return McpTool::forRoute(
            self::TOOL_EDIT,
            __(self::LANG_GROUP, 'Editar una publicación'),
            __(self::LANG_GROUP, 'Cambia el título, el contenido o la descripción para buscadores de una publicación, en un idioma; hay que dar al menos uno de los tres. Lo demás (autor, categoría, fechas, destacada, imágenes y anexos) se queda como está, y el estado no cambia nunca: una en borrador sigue en borrador y una publicada sigue publicada. El contenido nuevo sustituye entero al actual: léelo antes con publications_get. En el asistente del panel no se edita al pedirlo: la persona tiene que confirmarlo. Por la entrada para programas, con una clave que incluya esta herramienta, se edita en el acto, sin confirmación. Solo vale para las publicaciones que el usuario puede editar en el panel; a las demás, la edición se les rechaza.'),
            [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1, 'description' => __(self::LANG_GROUP, 'El id de la publicación, el que devuelve publications_search.')],
                    'lang' => ['type' => 'string', 'enum' => array_values(Config::get_allowed_langs()), 'description' => __(self::LANG_GROUP, 'El idioma que se edita; sin él, el idioma base de la publicación.')],
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::QUERY_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'El título nuevo.')],
                    'content' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::DRAFT_CONTENT_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'El contenido nuevo, en texto plano; sustituye entero al actual. Los párrafos, separados por una línea en blanco.')],
                    'seoDescription' => ['type' => 'string', 'maxLength' => self::SEO_DESCRIPTION_MAX_LENGTH, 'description' => __(self::LANG_GROUP, 'La descripción nueva para buscadores; vacía, la quita.')],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            self::ACTION_ROUTE_EDIT,
            McpTool::EFFECT_DESTRUCTIVE,
            [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL],
            [self::class, 'editBody'],
            [],
            [],
            ['content']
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
        foreach (['title', 'content', 'seoDescription'] as $name) {
            if (array_key_exists($name, $arguments)) {
                return null;
            }
        }
        return __(self::LANG_GROUP, 'Propón al menos un cambio: el título, el contenido o la descripción para buscadores.');
    }

    /**
     * El adaptador de la edición: el cuerpo que enviaría el formulario de edición del panel para ese idioma, con lo actual
     * en todo salvo lo propuesto. El estado (`draft`) y el autor son SIEMPRE los actuales: sin `draft` la acción publica.
     * Las imágenes no se envían (la acción conserva las que hay) y los anexos del idioma van con su id y su nombre, como
     * los reenvía el formulario. Todo en cadenas, como un formulario.
     *
     * @param array<string,mixed> $arguments Ya validados contra el esquema
     * @return array<string,mixed>
     */
    public static function editBody(array $arguments): array
    {
        $id = (int) ($arguments['id'] ?? 0);
        $publication = $id > 0 ? new PublicationMapper($id) : null;
        if ($publication === null || $publication->id === null || !PublicationMapper::existsNotDeletedByID((int) $publication->id)) {
            //Con id 0 la acción responde «no existe»: una creada entretanto con ese id no se pisa con este relleno.
            $title = (string) ($arguments['title'] ?? '');
            $content = self::plainTextToHtml((string) ($arguments['content'] ?? ''));
            return [
                'id' => '0',
                'lang' => (string) ($arguments['lang'] ?? Config::get_default_lang()),
                'author' => (string) (int) (getLoggedFrameworkUser()->id ?? 0),
                'title' => $title !== '' ? $title : '-',
                'content' => $content !== '' ? $content : '-',
                'category' => (string) PublicationCategoryMapper::UNCATEGORIZED_ID,
                'publicDate' => date('d-m-Y'),
                'draft' => 'yes',
            ];
        }
        $lang = (string) ($arguments['lang'] ?? $publication->baseLang);
        $current = self::currentValues($publication, $lang);
        $body = [
            'id' => (string) $publication->id,
            'lang' => $lang,
            'author' => (string) self::idOf($publication->author),
            'title' => array_key_exists('title', $arguments) ? (string) $arguments['title'] : $current['title'],
            'content' => array_key_exists('content', $arguments) ? self::plainTextToHtml((string) $arguments['content']) : $current['content'],
            'seoDescription' => array_key_exists('seoDescription', $arguments) ? (string) $arguments['seoDescription'] : $current['seoDescription'],
            'category' => (string) self::idOf($publication->category),
            'publicDate' => self::formatDate($publication->publicDate, 'd-m-Y') ?? date('d-m-Y'),
            'featured' => (string) ($publication->isFeatured() ? PublicationMapper::FEATURED : PublicationMapper::UNFEATURED),
        ];
        foreach (['startDate', 'endDate'] as $dateField) {
            $date = self::formatDate($publication->$dateField, 'd-m-Y h:i A');
            if ($date !== null) {
                $body[$dateField] = $date;
            }
        }
        if ($publication->isDraft()) {
            $body['draft'] = 'yes';
        }
        $index = 0;
        foreach ($publication->getAttachmentsByLang($lang, true) as $attachment) {
            if ($attachment instanceof AttachmentPublicationMapper && $attachment->id !== null) {
                $index++;
                $body["attachmentsID_{$index}"] = (string) $attachment->id;
                $body["attachmentsName_{$index}"] = (string) $attachment->attachmentName;
            }
        }
        return $body;
    }

    /**
     * El resumen de la tarjeta de la edición, en texto plano: qué publicación y qué cambia, campo a campo. El título actual
     * solo si quien pide puede editarla; si no, lo mismo que para una que no existe.
     *
     * @param array<string,mixed> $arguments
     * @param UserDataPackage $user
     * @return list<string>
     */
    public static function editSummary(array $arguments, UserDataPackage $user): array
    {
        $id = (int) ($arguments['id'] ?? 0);
        $publication = self::reachablePublication($user, $id, 'forms-edit');
        if ($publication === null) {
            return [sprintf(__(self::LANG_GROUP, 'No hay ninguna publicación con el id %d entre las que puedes editar: confirmar no cambiará nada.'), $id)];
        }
        $lang = (string) ($arguments['lang'] ?? $publication->baseLang);
        $current = self::currentValues($publication, $lang);
        $lines = [sprintf(__(self::LANG_GROUP, 'Publicación «%s» (id %d), idioma %s.'), (string) $publication->title, $id, $lang)];
        if (array_key_exists('title', $arguments) && (string) $arguments['title'] !== $current['title']) {
            $lines[] = sprintf(__(self::LANG_GROUP, 'Título: «%s» → «%s».'), $current['title'], (string) $arguments['title']);
        }
        if (array_key_exists('seoDescription', $arguments) && (string) $arguments['seoDescription'] !== $current['seoDescription']) {
            $lines[] = sprintf(__(self::LANG_GROUP, 'Descripción para buscadores: «%s» → «%s».'), $current['seoDescription'], (string) $arguments['seoDescription']);
        }
        if (array_key_exists('content', $arguments)) {
            $before = self::htmlToPlainText($current['content']);
            $after = trim((string) preg_replace('/\s+/u', ' ', (string) $arguments['content']));
            $start = mb_strlen($after) > self::SUMMARY_CONTENT_START_CHARS ? mb_substr($after, 0, self::SUMMARY_CONTENT_START_CHARS) . '…' : $after;
            $lines[] = sprintf(__(self::LANG_GROUP, 'Contenido: %d caracteres → %d; empieza «%s».'), mb_strlen($before), mb_strlen($after), $start);
            //Entero: la tarjeta lo recorta con «Ver todo» y busca enlaces y HTML en todo él, no solo en el comienzo.
            $lines[] = sprintf(__(self::LANG_GROUP, 'Contenido nuevo: «%s»'), (string) $arguments['content']);
        }
        if (count($lines) === 1) {
            $lines[] = __(self::LANG_GROUP, 'Lo propuesto es igual a lo que ya tiene: no cambia nada.');
        }
        $lines[] = self::stateLine(self::visibility($id));
        return $lines;
    }

    /**
     * La línea del estado que la edición conserva, con el nombre que le da el listado del panel.
     *
     * @param int|null $visibility Una de PublicationMapper::VISIBILITY_*
     * @return string
     */
    private static function stateLine(?int $visibility): string
    {
        return match ($visibility) {
            PublicationMapper::VISIBILITY_VISIBLE => __(self::LANG_GROUP, 'Sigue publicada; el autor no cambia.'),
            PublicationMapper::VISIBILITY_SCHEDULED => __(self::LANG_GROUP, 'Sigue programada; el autor no cambia.'),
            default => __(self::LANG_GROUP, 'Sigue en borrador; el autor no cambia.'),
        };
    }

    /**
     * El estado con que el listado del panel nombra la publicación (la columna visibility de
     * PublicationMapper::fieldsToSelect(): estado y fechas); null si no está.
     *
     * @param int $id
     * @return int|null
     */
    private static function visibility(int $id): ?int
    {
        $table = PublicationMapper::TABLE;
        $model = PublicationMapper::model();
        $model->resetAll();
        $model->select(PublicationMapper::fieldsToSelect());
        $model->where("{$table}.id = {$id}");
        $model->execute(false, 1, 1);
        $result = $model->result();
        $row = is_array($result) ? ($result[0] ?? null) : null;
        return $row instanceof \stdClass && is_numeric($row->visibility ?? null) ? (int) $row->visibility : null;
    }

    /**
     * La puerta a la eliminación del panel: borrado lógico (pasa a inactiva y sus archivos dejan de servirse al público).
     *
     * @return McpTool
     */
    public static function deleteTool(): McpTool
    {
        return McpTool::forRoute(
            self::TOOL_DELETE,
            __(self::LANG_GROUP, 'Eliminar una publicación'),
            __(self::LANG_GROUP, 'Elimina una publicación: deja de verse en el sitio y en el listado del panel (pasa a inactiva y sus archivos dejan de servirse al público). En el asistente del panel no se elimina al pedirlo: la persona tiene que confirmarlo. Por la entrada para programas, con una clave que incluya esta herramienta, se elimina en el acto, sin confirmación. Solo vale para las publicaciones que el usuario puede eliminar en el panel; a las demás, se les rechaza.'),
            [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1, 'description' => __(self::LANG_GROUP, 'El id de la publicación, el que devuelve publications_search.')],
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
     * El resumen de la tarjeta de la eliminación. El título solo si quien pide puede eliminarla.
     *
     * @param array<string,mixed> $arguments
     * @param UserDataPackage $user
     * @return list<string>
     */
    public static function deleteSummary(array $arguments, UserDataPackage $user): array
    {
        $id = (int) ($arguments['id'] ?? 0);
        $publication = self::reachablePublication($user, $id, 'actions-delete');
        if ($publication === null) {
            return [sprintf(__(self::LANG_GROUP, 'No hay ninguna publicación con el id %d entre las que puedes eliminar: confirmar no cambiará nada.'), $id)];
        }
        return [
            sprintf(__(self::LANG_GROUP, 'Publicación «%s» (id %d).'), (string) $publication->title, $id),
            __(self::LANG_GROUP, 'Dejará de verse: pasa a inactiva y sus archivos dejan de servirse al público.'),
        ];
    }

    /**
     * La publicación, si existe, no está eliminada y quien pide (el de la sesión) tiene esa ruta sobre ella; si no, null.
     *
     * @param UserDataPackage $user
     * @param int $id
     * @param string $routeSuffix forms-edit o actions-delete
     * @return PublicationMapper|null
     */
    private static function reachablePublication(UserDataPackage $user, int $id, string $routeSuffix): ?PublicationMapper
    {
        $logged = getLoggedFrameworkUser();
        if ($id < 1 || $logged === null || (int) $logged->id !== (int) $user->id || !PublicationMapper::existsNotDeletedByID($id)) {
            return null;
        }
        if (!PublicationsController::allowedRoute($routeSuffix, ['id' => $id])) {
            return null;
        }
        $publication = new PublicationMapper($id);
        return $publication->id !== null ? $publication : null;
    }

    /**
     * Lo que el formulario de edición pinta en ese idioma para los campos que la edición propone.
     *
     * @param PublicationMapper $publication
     * @param string $lang
     * @return array{title:string,content:string,seoDescription:string}
     */
    private static function currentValues(PublicationMapper $publication, string $lang): array
    {
        return [
            'title' => (string) $publication->getLangData($lang, 'title', false, ''),
            'content' => (string) $publication->getLangData($lang, 'content', false, ''),
            'seoDescription' => (string) $publication->getLangData($lang, 'seoDescription', true, ''),
        ];
    }

    /**
     * @param string $html
     * @return string
     */
    private static function htmlToPlainText(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $text));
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
     * Una fecha del mapper en el formato que espera la acción; null si no hay.
     *
     * @param mixed $value
     * @param string $format
     * @return string|null
     */
    private static function formatDate(mixed $value, string $format): ?string
    {
        if ($value instanceof \stdClass && is_string($value->date ?? null)) {
            $value = new \DateTime($value->date);
        } elseif (is_string($value) && trim($value) !== '') {
            $value = new \DateTime($value);
        }
        return $value instanceof \DateTimeInterface ? $value->format($format) : null;
    }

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
            fn (UserDataPackage $user, array $arguments): array => self::search($user, (string) ($arguments['query'] ?? ''), (int) ($arguments['limit'] ?? self::SEARCH_LIMIT_DEFAULT)),
            McpTool::EFFECT_READ,
            [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL]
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
            fn (UserDataPackage $user, array $arguments): array => self::get($user, (int) ($arguments['id'] ?? 0)),
            McpTool::EFFECT_READ,
            [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL]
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
