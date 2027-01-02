<?php

/**
 * McpApiKeysAdminController.php
 */

namespace PiecesPHP\Mcp\Controllers;

use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\AdminPanel\Controllers\HelperController;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Core\Database\ORM\Statements\HavingSegment;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Utilities\Helpers\DataTablesHelper;
use PiecesPHP\Core\Utilities\Helpers\RowActions;
use PiecesPHP\Core\Utilities\Helpers\StatusLabel;
use PiecesPHP\Mcp\Mappers\McpApiKeyMapper;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\Mcp\McpApiKeysPolicy;
use PiecesPHP\Mcp\McpLang;
use PiecesPHP\Mcp\McpRoutes;
use PiecesPHP\RoutingUtils\DefaultAccessControlModules;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\UserSystem\Authentication\Impersonation;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserHierarchy;
use PiecesPHP\UserSystem\UserTypes;
use PiecesPHP\UserSystem\UserTypesInUse;

/**
 * McpApiKeysAdminController - «Claves de API» en Configuración: las claves que alcanza quien mira y la política de qué
 * puede cada tipo de usuario (ADR 0097, E2b).
 *
 * Alcance (P474): las claves propias y las de dueños de rango estrictamente menor (root, todas), la misma regla que las
 * sesiones (UserHierarchy). Una clave fuera de ese alcance responde 404, igual que una que no existe.
 *
 * @package     PiecesPHP\Mcp\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class McpApiKeysAdminController extends AdminPanelController
{
    use ControllerRoutingTrait;

    const LANG_GROUP = McpLang::LANG_GROUP;

    const ALLOWED = [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL];

    /**
     * Quién guarda la política (P530). Un tipo añadido aquí no cambia su fila ni las superiores (lockedTypes()). Volver a lo de
     * fábrica es solo de root: las cambia TODAS.
     */
    const POLICY_ALLOWED = [UsersModel::TYPE_USER_ROOT];

    /**
     * Cuántas entradas del registro enseña «Actividad».
     */
    const ACTIVITY_LIMIT = 50;

    /**
     * @var string
     */
    protected static $URLDirectory = 'api-keys';

    /**
     * @var string
     */
    protected static $baseRouteName = 'api-keys-admin';

    /**
     * @var HelperController
     */
    protected $helpController;

    public function __construct()
    {
        parent::__construct();
        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());
        $this->setInstanceViewDir(__DIR__ . '/../Views/');
    }

    /**
     * La pantalla: «Claves» y «Qué puede cada tipo».
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function listView(Request $request, Response $response): Response
    {
        set_custom_assets([McpRoutes::staticRoute('js/api-keys-admin.js')], 'js');

        $title = __(self::LANG_GROUP, 'Claves de API');
        set_title($title);
        $header = SettingsController::sectionHeaderData($title, __(self::LANG_GROUP, 'Las claves con las que los programas externos consultan la plataforma, y qué puede crear y usar cada tipo de usuario.'));
        unset($header['breadcrumbs']);

        $actor = getLoggedFrameworkUserOrFail();
        $policy = self::policyMatrix($actor);
        $this->helpController->render('panel/layout/header');
        $this->render('api-keys/admin', [
            'langGroup' => self::LANG_GROUP,
            'helpController' => $this->helpController,
            'hasTable' => McpApiKeys::tableExists(),
            //La misma regla que filtra la tabla: el texto no puede prometer otra cosa.
            'seesAll' => McpApiKeys::adminVisibilityGroup($actor) === null,
            'updateFile' => McpApiKeyMapper::UPDATE_FILE,
            'processTableLink' => self::routeName('datatables'),
            //Quién la cambia lo dice la ruta (POLICY_ALLOWED); para los demás, la pestaña es de solo lectura.
            'policyURL' => self::allowedRoute('actions-policy') ? self::routeName('actions-policy') : '',
            'policyResetURL' => self::allowedRoute('actions-policy-reset') ? self::routeName('actions-policy-reset') : '',
            'policy' => $policy,
            'readOnly' => ConfigOptions::isFixedByFile(McpApiKeysPolicy::CONFIG_NAME),
            'uncovered' => self::uncoveredTools($policy),
            'uploadLimits' => [
                'maxUploadMegabytes' => McpApiKeysPolicy::maxUploadMegabytes(),
                'ticketTtlMinutes' => McpApiKeysPolicy::ticketTtlMinutes(),
                'ceilingMegabytes' => McpApiKeysPolicy::phpUploadCeilingMegabytes(),
                'minMegabytes' => McpApiKeysPolicy::MIN_MAX_UPLOAD_MEGABYTES,
                'minMinutes' => McpApiKeysPolicy::MIN_TICKET_TTL_MINUTES,
                'maxMinutes' => McpApiKeysPolicy::MAX_TICKET_TTL_MINUTES,
            ],
        ] + $header);
        $this->helpController->render('panel/layout/footer');

        return $response;
    }

    /**
     * Las claves que quien mira alcanza. Sin la tabla, una respuesta vacía, nunca un 500.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTables(Request $request, Response $response): Response
    {
        if (!McpApiKeys::tableExists()) {
            $draw = $request->getQueryParam('draw', 0);
            return $response->withJson(['draw' => is_numeric($draw) ? (int) $draw : 0, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => []]);
        }
        $actor = getLoggedFrameworkUserOrFail();
        $table = McpApiKeys::TABLE;
        //El alcance (P474), en HAVING sobre los alias de adminSelectFields(); null para root.
        $visibility = McpApiKeys::adminVisibilityGroup($actor);
        $havingSegment = null;
        if ($visibility !== null) {
            $havingSegment = new HavingSegment();
            $havingSegment->addGroup($visibility);
        }

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $now = time();
        $result = DataTablesHelper::process([
            'having_segment' => $havingSegment,
            'select_fields' => McpApiKeys::adminSelectFields(),
            //Por POSICIÓN, como las columnas de la vista; el estado y las acciones no se ordenan.
            'columns_order' => [
                ['label', "{$table}.id"],
                'ownerUsername',
                'tools',
                "{$table}.revokedAt",
                'expiresAt',
                'lastUsedAt',
                'createdAt',
                "{$table}.id",
            ],
            'custom_order' => ["{$table}.id" => 'DESC'],
            'mapper' => new McpApiKeyMapper(),
            'request' => $request,
            'on_set_data' => function ($e) use ($actor, $now): array {
                $row = (array) $e;
                $id = (int) $row['id'];
                $status = McpApiKeys::status($row, $now);
                $ownerType = is_numeric($row['ownerType'] ?? null) ? (int) $row['ownerType'] : null;
                $ownerTypeName = $ownerType !== null ? UsersModel::getTypeUserName($ownerType) : null;
                $own = (int) $row['owner'] === (int) $actor->id;
                $lastUsed = self::timeHTML($row['lastUsedAt'] ?? null);
                $lastUsedIp = (string) ($row['lastUsedIp'] ?? '');
                return [
                    '<span class="ui muted text">#' . $id . '</span> ' . escape_html((string) $row['label']),
                    escape_html((string) ($row['ownerUsername'] ?? '')) . ($own ? ' ' . StatusLabel::neutral(__(self::LANG_GROUP, 'Tuya')) : '')
                        . ($ownerTypeName !== null ? '<br><small class="ui muted text">' . escape_html((string) $ownerTypeName) . '</small>' : ''),
                    escape_html(implode(', ', self::toolTitles(json_decode((string) ($row['tools'] ?? ''), true)))),
                    self::statusHTML($status),
                    $row['expiresAt'] !== null ? self::timeHTML($row['expiresAt']) : escape_html(__(self::LANG_GROUP, 'Sin caducidad')),
                    $lastUsed !== '' ? $lastUsed . ($lastUsedIp !== '' ? '<br><small class="ui muted text">' . escape_html($lastUsedIp) . '</small>' : '') : escape_html(__(self::LANG_GROUP, 'Nunca')),
                    self::timeHTML($row['createdAt'] ?? null),
                    self::actionsCell($id, $status),
                ];
            },
        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * JSON: la actividad de una clave (registro de eventos y uso de hoy).
     *
     * @param Request $request
     * @param Response $response
     * @param array<string,mixed> $args
     * @return Response
     */
    public function activity(Request $request, Response $response, array $args = []): Response
    {
        $key = self::visibleKey($args['id'] ?? null, getLoggedFrameworkUserOrFail());
        if ($key === null) {
            return self::notFound($response);
        }
        $id = (int) $key['id'];
        $entries = array_map(fn(array $entry): array => [
            'createdAt' => self::date($entry['createdAt'] ?? null),
            'text' => (string) ($entry['text'] ?? ''),
        ], McpApiKeys::activity($id, self::ACTIVITY_LIMIT));
        $usage = McpApiKeys::usage($id);
        return $response->withJson([
            'success' => true,
            'key' => [
                'id' => $id,
                'label' => (string) $key['label'],
                'owner' => (string) ($key['ownerUsername'] ?? ''),
            ],
            'usage' => [
                'minute' => (int) ($usage['minute'] ?? 0),
                'day' => (int) ($usage['day'] ?? 0),
                'maxMinute' => McpApiKeys::MAX_CALLS_PER_MINUTE,
                'maxDay' => McpApiKeys::MAX_CALLS_PER_DAY,
            ],
            'activity' => $entries,
        ]);
    }

    /**
     * Revoca una clave viva del alcance de quien mira.
     *
     * @param Request $request
     * @param Response $response
     * @param array<string,mixed> $args
     * @return Response
     */
    public function revoke(Request $request, Response $response, array $args = []): Response
    {
        $actor = getLoggedFrameworkUserOrFail();
        $key = self::visibleKey($args['id'] ?? null, $actor);
        //Quien actúa de verdad: con suplantación, el root original.
        if ($key === null || !McpApiKeys::revoke((int) $key['id'], Impersonation::rootOriginalID() ?? (int) $actor->id)) {
            return self::notFound($response);
        }
        return $response->withJson([
            'success' => true,
            'name' => __(self::LANG_GROUP, 'Revocar clave'),
            'message' => __(self::LANG_GROUP, 'La clave quedó revocada: ya no da acceso.'),
        ]);
    }

    /**
     * Guarda la política con la matriz entera del formulario. Con dryRun=yes no guarda: dice qué claves vivas perderían
     * herramientas.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function savePolicy(Request $request, Response $response): Response
    {
        $name = __(self::LANG_GROUP, 'Qué puede cada tipo');
        if (ConfigOptions::isFixedByFile(McpApiKeysPolicy::CONFIG_NAME)) {
            return $response->withStatus(409)->withJson(['success' => false, 'name' => $name, 'message' => self::fixedByFileMessage()]);
        }
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $types = self::integerList($body['types'] ?? null);
        $creators = array_values(array_intersect(self::integerList($body['creators'] ?? null), $types));
        $posted = is_array($body['grantable'] ?? null) ? $body['grantable'] : [];
        //La matriz ENTERA: un tipo de la pantalla sin casillas marcadas no lleva nada.
        $grantable = [];
        foreach ($types as $type) {
            $tools = $posted[$type] ?? [];
            $grantable[$type] = is_array($tools) ? array_values(array_unique(array_filter($tools, fn($key): bool => is_string($key) && preg_match(McpTool::KEY_PATTERN, $key) === 1))) : [];
        }
        //Sin esto, save() dejaría sin nada a un tipo vigente que no llega: las filas bloqueadas (D1), ocultas o de solo
        //lectura (H784) conservan lo que rige y se ignora lo que mande en ellas.
        $rows = self::policyRows();
        $locked = array_values(array_unique(array_merge(self::lockedTypes(getLoggedFrameworkUserOrFail()), $rows['hidden'], $rows['frozen'])));
        if ($locked !== []) {
            $current = McpApiKeysPolicy::current();
            //Solo lo del catálogo de hoy: lo guardado de un módulo apagado lo vuelve a poner save(), que lo conserva.
            $catalog = array_map(fn(McpTool $tool): string => $tool->key(), McpApiKeys::externalTools());
            foreach ($locked as $type) {
                $effective = McpApiKeysPolicy::effectiveFor($type, $current);
                $grantable[$type] = $current['factory'] ? $effective['tools'] : array_values(array_intersect($current['grantable'][$type] ?? [], $catalog));
                $creators = array_values(array_diff($creators, [$type]));
                if ($effective['canCreate']) {
                    $creators[] = $type;
                }
            }
        }

        //Los topes de las subidas son de toda la instalación, no de un tipo: no los bloquea D1.
        $maxUploadMegabytes = $body['maxUploadMegabytes'] ?? null;
        $ticketTtlMinutes = $body['ticketTtlMinutes'] ?? null;

        if (($body['dryRun'] ?? '') === 'yes') {
            try {
                if ($maxUploadMegabytes !== null) {
                    McpApiKeysPolicy::validMaxUploadMegabytes($maxUploadMegabytes);
                }
                if ($ticketTtlMinutes !== null) {
                    McpApiKeysPolicy::validTicketTtlMinutes($ticketTtlMinutes);
                }
                $candidate = McpApiKeysPolicy::candidate($creators, $grantable);
            } catch (\InvalidArgumentException $e) {
                /** @var \InvalidArgumentException $e */
                return $response->withStatus(400)->withJson(['success' => false, 'name' => $name, 'message' => $e->getMessage()]);
            }
            $visible = [];
            $others = 0;
            //Las que quien mira no alcanza llegan sin id ni nombre: se cuentan, no se nombran.
            foreach (McpApiKeys::liveKeysLosingTools($candidate, getLoggedFrameworkUserOrFail()) as $key) {
                if (!$key['visible']) {
                    $others++;
                    continue;
                }
                $visible[] = [
                    'id' => $key['id'],
                    'label' => $key['label'],
                    'owner' => $key['ownerName'],
                    'tools' => self::toolTitles($key['tools']),
                ];
            }
            return $response->withJson(['success' => true, 'dryRun' => true, 'losing' => $visible, 'others' => $others]);
        }

        try {
            McpApiKeysPolicy::save($creators, $grantable, $maxUploadMegabytes, $ticketTtlMinutes);
        } catch (\InvalidArgumentException $e) {
            return $response->withStatus(400)->withJson(['success' => false, 'name' => $name, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $response->withStatus(500)->withJson(['success' => false, 'name' => $name, 'message' => sprintf(__(self::LANG_GROUP, 'No se pudo guardar (referencia %s).'), log_exception($e))]);
        }
        return $response->withJson(['success' => true, 'name' => $name, 'message' => __(self::LANG_GROUP, 'La política de claves quedó guardada.')]);
    }

    /**
     * Borra la política guardada: vuelve a regir lo de fábrica.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function resetPolicy(Request $request, Response $response): Response
    {
        $name = __(self::LANG_GROUP, 'Volver a lo de fábrica');
        if (ConfigOptions::isFixedByFile(McpApiKeysPolicy::CONFIG_NAME)) {
            return $response->withStatus(409)->withJson(['success' => false, 'name' => $name, 'message' => self::fixedByFileMessage()]);
        }
        try {
            $done = McpApiKeysPolicy::resetToFactory();
        } catch (\Throwable $e) {
            return $response->withStatus(500)->withJson(['success' => false, 'name' => $name, 'message' => sprintf(__(self::LANG_GROUP, 'No se pudo volver a lo de fábrica (referencia %s).'), log_exception($e))]);
        }
        if (!$done) {
            return $response->withStatus(500)->withJson(['success' => false, 'name' => $name, 'message' => __(self::LANG_GROUP, 'No se pudo volver a lo de fábrica.')]);
        }
        return $response->withJson(['success' => true, 'name' => $name, 'message' => __(self::LANG_GROUP, 'Rige otra vez lo de fábrica.')]);
    }

    /**
     * La matriz de «Qué puede cada tipo»: por tipo de policyRows(), si crea, cada herramienta externa con su estado y si
     * la fila es de solo lectura para quien mira (D1: su tipo y los de rango igual o superior, si no es root).
     *
     * @param UserDataPackage $actor
     * @return array{factory:bool, equalsFactory:bool, tools:list<array{key:string,title:string}>, types:list<array{code:int,name:string,canCreate:bool,locked:bool,frozen:bool,tools:list<array{key:string,title:string,checked:bool,allowed:bool}>}>}
     */
    protected static function policyMatrix(UserDataPackage $actor): array
    {
        $locked = self::lockedTypes($actor);
        $rows = self::policyRows();
        $policy = McpApiKeysPolicy::current();
        $external = McpApiKeys::externalTools();
        $types = [];
        foreach ($rows['painted'] as $code => $typeName) {
            $code = (int) $code;
            $effective = McpApiKeysPolicy::effectiveFor($code, $policy);
            $granted = $effective['tools'];
            $tools = [];
            foreach ($external as $tool) {
                //La que su tipo no puede usar por permisos no se ofrece, sea cual sea la política.
                $allowed = McpApiKeys::ownerCanUse($tool, $code);
                $tools[] = [
                    'key' => $tool->key(),
                    'title' => $tool->title(),
                    'checked' => $allowed && in_array($tool->key(), $granted, true),
                    'allowed' => $allowed,
                ];
            }
            $types[] = [
                'code' => $code,
                'name' => (string) $typeName,
                'canCreate' => $effective['canCreate'],
                'locked' => in_array($code, $locked, true) || in_array($code, $rows['frozen'], true),
                'frozen' => in_array($code, $rows['frozen'], true),
                'tools' => $tools,
            ];
        }
        return [
            'factory' => (bool) $policy['factory'],
            'equalsFactory' => McpApiKeysPolicy::equalsFactory($policy),
            'tools' => array_map(fn(McpTool $tool): array => ['key' => $tool->key(), 'title' => $tool->title()], $external),
            'types' => $types,
        ];
    }

    /**
     * Las herramientas que hoy ningún tipo que crea claves puede llevar en una, con los tipos a los que bastaría dejar crear
     * (los que tienen permiso para ella): el aviso de la decisión 8 del ADR 0102. La que ningún tipo puede usar no sale.
     *
     * @param array{factory:bool, equalsFactory:bool, tools:list<array{key:string,title:string}>, types:list<array{code:int,name:string,canCreate:bool,locked:bool,frozen:bool,tools:list<array{key:string,title:string,checked:bool,allowed:bool}>}>} $policy La de policyMatrix()
     * @return list<array{tool:string,types:list<string>}>
     */
    protected static function uncoveredTools(array $policy): array
    {
        $uncovered = [];
        foreach ($policy['tools'] as $index => $tool) {
            $covered = false;
            $candidates = [];
            foreach ($policy['types'] as $type) {
                $cell = $type['tools'][$index] ?? null;
                if ($cell === null || $cell['key'] !== $tool['key'] || !$cell['allowed']) {
                    continue;
                }
                if ($type['canCreate'] && $cell['checked']) {
                    $covered = true;
                    break;
                }
                $candidates[] = $type['name'];
            }
            if (!$covered && $candidates !== []) {
                $uncovered[] = ['tool' => $tool['title'], 'types' => $candidates];
            }
        }
        return $uncovered;
    }

    /**
     * La clave de ese id si quien mira la alcanza (McpApiKeys::visibleRow(), P474); null si no existe, no la alcanza o no
     * hay tabla, que responden igual.
     *
     * @param mixed $id
     * @param UserDataPackage $actor
     * @return array<string,mixed>|null
     */
    protected static function visibleKey($id, UserDataPackage $actor): ?array
    {
        if (!is_string($id) || preg_match('/^[1-9][0-9]{0,18}$/D', $id) !== 1 || !McpApiKeys::tableExists()) {
            return null;
        }
        return McpApiKeys::visibleRow((int) $id, $actor);
    }

    /**
     * Los títulos de unas claves de herramienta; la que ya no existe, por su clave.
     *
     * @param mixed $keys
     * @return list<string>
     */
    protected static function toolTitles(mixed $keys): array
    {
        if (!is_array($keys)) {
            return [];
        }
        $titles = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                continue;
            }
            $tool = McpToolRegistry::get($key);
            $titles[] = $tool instanceof McpTool ? $tool->title() : $key;
        }
        return $titles;
    }

    /**
     * @param string $status
     * @return string
     */
    protected static function statusHTML(string $status): string
    {
        return match ($status) {
            McpApiKeys::STATUS_LIVE => StatusLabel::html(__(self::LANG_GROUP, 'Viva'), StatusLabel::POSITIVE),
            McpApiKeys::STATUS_EXPIRED => StatusLabel::html(__(self::LANG_GROUP, 'Caducada'), StatusLabel::WARNING),
            default => StatusLabel::html(__(self::LANG_GROUP, 'Revocada'), StatusLabel::NEGATIVE),
        };
    }

    /**
     * «Actividad» siempre; «Revocar», solo la viva.
     *
     * @param int $id
     * @param string $status
     * @return string
     */
    protected static function actionsCell(int $id, string $status): string
    {
        $direct = null;
        if (self::allowedRoute('ajax-activity', ['id' => $id])) {
            $direct = RowActions::action(__(self::LANG_GROUP, 'Actividad'), '#', 'history', [
                'data-api-key-activity' => self::routeName('ajax-activity', ['id' => $id]),
            ]);
        }
        $menu = [];
        if ($status === McpApiKeys::STATUS_LIVE && self::allowedRoute('actions-revoke', ['id' => $id])) {
            //En rojo como lo destructivo; lo confirma api-keys-admin.js.
            $menu[] = RowActions::negative(__(self::LANG_GROUP, 'Revocar'), '#', 'ban', [
                'data-api-key-revoke' => self::routeName('actions-revoke', ['id' => $id]),
                'data-confirmation-message' => __(self::LANG_GROUP, '¿Revocar esta clave? El programa que la use dejará de tener acceso, y no se puede deshacer.'),
            ]);
        }
        return RowActions::cell($direct, $menu);
    }

    /**
     * @return string
     */
    protected static function fixedByFileMessage(): string
    {
        return __(self::LANG_GROUP, 'La política de claves la fija la configuración del servidor de esta instalación: aquí solo se puede consultar.');
    }

    /**
     * @param Response $response
     * @return Response
     */
    protected static function notFound(Response $response): Response
    {
        return $response->withStatus(404)->withJson([
            'success' => false,
            'name' => __(self::LANG_GROUP, 'Claves de API'),
            'message' => __(self::LANG_GROUP, 'No existe esa clave.'),
        ]);
    }

    /**
     * @param mixed $date
     * @return string
     */
    protected static function date($date): string
    {
        $time = is_string($date) ? strtotime($date) : false;
        return $time !== false ? date('d-m-Y H:i', $time) : '';
    }

    /**
     * La fecha en `<time>`, ya escapada; vacía si no hay.
     *
     * @param mixed $date
     * @return string
     */
    protected static function timeHTML($date): string
    {
        $time = is_string($date) ? strtotime($date) : false;
        if ($time === false) {
            return '';
        }
        return '<time datetime="' . escape_html(date('Y-m-d\TH:i', $time)) . '">' . escape_html(date('d-m-Y H:i', $time)) . '</time>';
    }

    /**
     * Las filas de «Qué puede cada tipo» (H784): las de UserTypesInUse::rows() sobre los tipos con rol, como «Agregar
     * usuario». Lo de `hidden` y `frozen` se conserva al guardar, como la fila bloqueada de D1. La autoridad de quien mira
     * no filtra aquí: la pone lockedTypes().
     *
     * @return array{painted:array<int,string>, frozen:list<int>, hidden:list<int>} painted: código => nombre traducido
     */
    protected static function policyRows(): array
    {
        return UserTypesInUse::rows(UsersModel::getTypesUser());
    }

    /**
     * Los tipos cuya fila de la política no puede cambiar quien mira (D1): ninguno para root; para los demás, el suyo y
     * los de rango igual o superior (UserHierarchy::rank(), el criterio de las sesiones y de P474).
     *
     * @param UserDataPackage $actor
     * @return list<int>
     */
    protected static function lockedTypes(UserDataPackage $actor): array
    {
        $actorType = (int) $actor->type;
        if ($actorType === UsersModel::TYPE_USER_ROOT) {
            return [];
        }
        $actorRank = UserHierarchy::rank($actorType);
        return array_values(array_filter(UserTypes::codes(), fn(int $type): bool => UserHierarchy::rank($type) >= $actorRank));
    }

    /**
     * Los enteros de una lista del formulario (códigos de tipo); lo demás se descarta.
     *
     * @param mixed $list
     * @return list<int>
     */
    private static function integerList(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }
        return array_values(array_unique(array_map('intval', array_filter($list, fn($value): bool => is_string($value) && preg_match('/^\d{1,9}$/D', $value) === 1))));
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $startRoute = (last_char($group->getGroupSegment()) == '/' ? '' : '/') . self::$URLDirectory;
        $group->register([
            new Route("{$startRoute}/list[/]", self::class . ':listView', self::$baseRouteName . '-list', 'GET', true, null, self::ALLOWED),
            new Route("{$startRoute}/datatables[/]", self::class . ':dataTables', self::$baseRouteName . '-datatables', 'GET', true, null, self::ALLOWED),
            new Route("{$startRoute}/ajax/activity/{id}[/]", self::class . ':activity', self::$baseRouteName . '-ajax-activity', 'GET', true, null, self::ALLOWED),
            new Route("{$startRoute}/action/revoke/{id}[/]", self::class . ':revoke', self::$baseRouteName . '-actions-revoke', 'POST', true, null, self::ALLOWED),
            new Route("{$startRoute}/action/policy[/]", self::class . ':savePolicy', self::$baseRouteName . '-actions-policy', 'POST', true, null, self::POLICY_ALLOWED),
            new Route("{$startRoute}/action/policy-reset[/]", self::class . ':resetPolicy', self::$baseRouteName . '-actions-policy-reset', 'POST', true, null, [UsersModel::TYPE_USER_ROOT]),
        ]);
        $group->addMiddleware(function (Request $request, $handler) {
            return (new DefaultAccessControlModules(self::$baseRouteName . '-', function (string $name, array $params) {
                return self::routeName($name, $params);
            }))->getResponse($request, $handler);
        });
        return $group;
    }
}
