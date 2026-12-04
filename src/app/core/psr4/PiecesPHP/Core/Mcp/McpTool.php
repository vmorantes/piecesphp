<?php

/**
 * McpTool.php
 */

namespace PiecesPHP\Core\Mcp;

use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * McpTool - Una herramienta del servidor MCP del panel (ADR 0075): la declara el módulo dueño de lo que responde.
 *
 * La ve y la usa quien tiene permiso a `permissionRoute`: el nombre de la ruta es el permiso, como en todo el framework.
 * La función recibe al usuario que pregunta y los argumentos ya validados contra `inputSchema`, y devuelve lo que se
 * responde.
 *
 * Su efecto dice si cambia datos: una `read` se ejecuta al pedirla; una `write` o `destructive` nunca se ejecuta por
 * tools/call, solo cuando la persona la confirma en el asistente (PanelServer::executeConfirmed(), ADR 0083). Sus públicos
 * dicen quién la ve: el asistente del panel, los programas externos, o varios (una lista). Por omisión, `read` y el asistente: una
 * herramienta declarada sin esos dos argumentos es de solo lectura y del asistente.
 *
 * Una PUERTA (forRoute(), ADR 0097) escribe ejecutando la acción de una ruta POST con `require_login`, que es también su
 * permiso: no hay forma de separarlos. Su función es McpRouteDispatcher::run().
 *
 * @package     PiecesPHP\Core\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class McpTool
{
    /**
     * La key es también el name de MCP.
     */
    const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /**
     * Solo lee.
     */
    const EFFECT_READ = 'read';
    /**
     * Cambia datos, sin borrar ni sustituir.
     */
    const EFFECT_WRITE = 'write';
    /**
     * Cambia datos y borra o sustituye: también escribe.
     */
    const EFFECT_DESTRUCTIVE = 'destructive';
    const EFFECTS = [self::EFFECT_READ, self::EFFECT_WRITE, self::EFFECT_DESTRUCTIVE];

    /**
     * El asistente del panel, y el servidor del panel (admin/mcp/).
     */
    const AUDIENCE_ASSISTANT = 'assistant';
    /**
     * Los programas externos.
     */
    const AUDIENCE_EXTERNAL = 'external';
    /**
     * Los públicos que se conocen: una herramienta declara una lista de ellos (ADR 0083). Uno nuevo se añade aquí.
     */
    const AUDIENCES = [self::AUDIENCE_ASSISTANT, self::AUDIENCE_EXTERNAL];

    /**
     * Un nombre que parece un secreto (normalizado por isSensitiveName()); «key», «pass» y los códigos, solo en compuestos o
     * como palabra entera, para no cortar «keywords» ni «passenger». Una puerta no lo acepta en su esquema (forRoute()).
     */
    const SENSITIVE_NAME_PATTERN = '/(?:password|passwd|passphrase|passcode|pincode|contrase|credential|secret|apikey|cvv|cvc|token|session|jwt|bearer|oauth|cookie|credit_?card)'
        . '|(?:api|private|secret|access|auth|signing|encryption|pass)_?keys?|(?:user|db|smtp|mail|root|admin|login|ftp|ssh)_?pass'
        . '|(?:two_?factor|2fa|recovery|backup|security|reset|confirmation|verification|otp)_?codes?|(?<![a-z])cc_?num'
        . '|(?<![a-z])(?:pass|pwd|clave|claves|keys?|auth|pin|otp|totp|mfa|signature|hash|salt|iban|nonce|seed)(?![a-z])|(?<![a-z])authori[sz]|card_?number/u';

    /**
     * Lista blanca de write: solo una ruta con un segmento add, create, send o mark (alta, envío o marca) admite
     * EFFECT_WRITE; cualquier otra (editar, guardar, ajustar, aprobar, publicar, borrar…) exige EFFECT_DESTRUCTIVE.
     */
    const WRITE_ROUTE_SEGMENT_PATTERN = '/(?:^|-)(?:add|create|send|mark)(?:-|$)/i';

    /**
     * El nombre de un campo de archivo de una puerta: el de su campo en $_FILES para la acción.
     */
    const FILE_FIELD_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/';

    /**
     * @var string
     */
    private $key;

    /**
     * @var string
     */
    private $title;

    /**
     * @var string
     */
    private $description;

    /**
     * @var array<string,mixed>
     */
    private $inputSchema;

    /**
     * @var string
     */
    private $permissionRoute;

    /**
     * @var (callable(UserDataPackage,array<string,mixed>):array<mixed>)|(callable(array<string,mixed>):mixed) En una puerta,
     * su adaptador: recibe solo los argumentos y devuelve el cuerpo de la acción
     */
    private $handler;

    /**
     * @var string Uno de EFFECTS
     */
    private $effect;

    /**
     * @var list<string> De AUDIENCES, sin repetidos
     */
    private $audiences;

    /**
     * @var string|null La ruta de la acción, solo en una puerta (forRoute()): la misma que permissionRoute
     */
    private $actionRoute = null;

    /**
     * @var list<string> Argumentos de la puerta que no van al registro sin ser secretos (un dato personal): los secretos no
     * llegan a declararse (forRoute() rechaza su nombre)
     */
    private $sensitiveArguments = [];

    /**
     * @var list<array{name:string,label:string,required:bool,accept:list<string>,maxBytes:int,types:list<string>}> Los campos de archivo de
     * la puerta (ADR 0097 §5)
     */
    private $fileFields = [];

    /**
     * @var list<string> Las propiedades de texto de la puerta que el resumen de la confirmación pinta con sus saltos de
     * línea; van fuera del esquema, que viaja tal cual al proveedor de IA
     */
    private $multilineArguments = [];

    /**
     * @param string $key El name de MCP: ^[a-z][a-z0-9_]{0,63}$
     * @param string $title Ya traducido, con __()
     * @param string $description Ya traducida: qué hace, qué devuelve y que solo ve lo del usuario que pregunta
     * @param array<string,mixed> $inputSchema JSON Schema de tipo object, dentro de lo que admite McpProtocol::schemaProblem()
     * @param string $permissionRoute El nombre de la ruta cuyo permiso exige
     * @param callable(UserDataPackage,array<string,mixed>):array<mixed> $handler
     * @param string $effect Uno de EFFECTS: si cambia datos
     * @param list<string> $audiences De AUDIENCES, al menos uno: quién la ve
     * @throws \InvalidArgumentException si la key, el esquema, el efecto o el público no valen
     */
    public function __construct(string $key, string $title, string $description, array $inputSchema, string $permissionRoute, callable $handler, string $effect = self::EFFECT_READ, array $audiences = [self::AUDIENCE_ASSISTANT])
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException("La key de una herramienta MCP tiene que casar con " . self::KEY_PATTERN . ", y llegó «{$key}».");
        }
        $problem = McpProtocol::schemaProblem($inputSchema);
        if ($problem !== null) {
            throw new \InvalidArgumentException("El inputSchema de la herramienta MCP «{$key}» no vale: {$problem}.");
        }
        if (trim($permissionRoute) === '') {
            throw new \InvalidArgumentException("La herramienta MCP «{$key}» necesita una ruta de permiso.");
        }
        if (!in_array($effect, self::EFFECTS, true)) {
            throw new \InvalidArgumentException("El efecto de la herramienta MCP «{$key}» tiene que ser uno de " . implode(', ', self::EFFECTS) . ", y llegó «{$effect}».");
        }
        if ($audiences === []) {
            throw new \InvalidArgumentException("La herramienta MCP «{$key}» necesita al menos un público.");
        }
        foreach ($audiences as $audience) {
            if (!in_array($audience, self::AUDIENCES, true)) {
                throw new \InvalidArgumentException("Cada público de la herramienta MCP «{$key}» tiene que ser uno de " . implode(', ', self::AUDIENCES) . ", y llegó " . json_encode($audience) . ".");
            }
        }
        $this->key = $key;
        $this->title = $title;
        $this->description = $description;
        $this->inputSchema = $inputSchema;
        $this->permissionRoute = $permissionRoute;
        $this->handler = $handler;
        $this->effect = $effect;
        $this->audiences = array_values(array_unique($audiences));
    }

    /**
     * @return string
     */
    public function key(): string
    {
        return $this->key;
    }

    /**
     * @return string
     */
    public function title(): string
    {
        return $this->title;
    }

    /**
     * @return string
     */
    public function description(): string
    {
        return $this->description;
    }

    /**
     * @return array<string,mixed>
     */
    public function inputSchema(): array
    {
        return $this->inputSchema;
    }

    /**
     * @return string
     */
    public function permissionRoute(): string
    {
        return $this->permissionRoute;
    }

    /**
     * @return string Uno de EFFECTS
     */
    public function effect(): string
    {
        return $this->effect;
    }

    /**
     * @return list<string> De AUDIENCES
     */
    public function audiences(): array
    {
        return $this->audiences;
    }

    /**
     * Si cambia datos: entonces no se ejecuta sin la confirmación de la persona.
     *
     * @return bool
     */
    public function writes(): bool
    {
        return $this->effect !== self::EFFECT_READ;
    }

    /**
     * @return bool
     */
    public function isDestructive(): bool
    {
        return $this->effect === self::EFFECT_DESTRUCTIVE;
    }

    /**
     * Si la ve ese público: si está en su lista.
     *
     * @param string $audience Uno de AUDIENCES
     * @return bool
     */
    public function servesAudience(string $audience): bool
    {
        return in_array($audience, $this->audiences, true);
    }

    /**
     * Ejecuta la función; en una puerta, su adaptador y después McpRouteDispatcher::run(). Solo la llama PanelServer, que antes comprueba público, permiso y argumentos, y que no ejecuta lo
     * que escribe sin la confirmación de la persona (H8): llamada desde fuera lanza, para que nadie se salte ese flujo.
     *
     * @internal
     * @param UserDataPackage $user
     * @param array<string,mixed> $arguments
     * @param array<string,array<string,mixed>> $files Solo en una puerta: las subidas de la persona, por campo, como en $_FILES
     * @return array<mixed>
     * @throws \LogicException si no la llama PanelServer
     */
    public function call(UserDataPackage $user, array $arguments, array $files = []): array
    {
        $caller = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? [];
        if (($caller['class'] ?? null) !== PanelServer::class) {
            throw new \LogicException("La herramienta MCP «{$this->key}» solo se ejecuta desde PanelServer.");
        }
        //Una sola llamada a la función: en una puerta es su adaptador, que recibe solo los argumentos.
        $output = ($this->handler)(...($this->actionRoute === null ? [$user, $arguments] : [$arguments]));
        if ($this->actionRoute === null) {
            return $output;
        }
        return McpRouteDispatcher::run($this, $user, $this->checkedBody($output), $arguments, McpRouteDispatcher::LAYER_PANEL, $files);
    }

    /**
     * Una herramienta que escribe ejecutando la acción de una ruta (ADR 0097): su permiso ES esa ruta, y call() la ejecuta
     * con McpRouteDispatcher::run(), que hace lo que el middleware global haría con la petición (sesión, require_login, el
     * permiso del rol, el mantenimiento) y ejecuta la ruta con su middleware de grupo.
     *
     * La ruta tiene que existir, ser POST, pedir sesión y no estar vetada (McpRouteDispatcher::VETOED_ROUTES). Ninguna
     * propiedad del esquema puede parecer un secreto (isSensitiveName()): una puerta no recibe secretos del modelo. Si las
     * rutas ya están registradas (RouteGroup::initRoutes()),
     * se comprueba aquí y lanza; si no (al declararla desde [Módulo]Routes, antes de initRoutes), lo comprueban
     * McpToolRegistry::visibleFor(), PanelServer y el despachador con routeDoorProblem(): una puerta mal declarada no se
     * lista ni se ejecuta.
     *
     * @param string $key
     * @param string $title Ya traducido
     * @param string $description Ya traducida
     * @param array<string,mixed> $inputSchema
     * @param string $actionRoute El nombre de la ruta POST de la acción: también su permiso
     * @param string $effect EFFECT_WRITE o EFFECT_DESTRUCTIVE
     * @param list<string> $audiences
     * @param callable(array<string,mixed>):array<string,mixed>|null $adapter Los argumentos ya validados → el cuerpo de
     * la acción; sin él, el cuerpo son los argumentos
     * @param list<string> $sensitiveArguments Argumentos que no van al registro sin ser secretos (un dato personal)
     * @param list<array{name:string,label:string,required:bool,accept:list<string>,maxBytes:int,types:list<string>}> $fileFields Los
     * archivos que la acción recibe, de fileField(): los pide la tarjeta de confirmación y solo esos llegan a la acción
     * @param list<string> $multilineArguments Propiedades de texto del esquema cuyo resumen conserva los saltos de línea
     * @return McpTool
     * @throws \InvalidArgumentException si el efecto es read, o write sobre una ruta que no da de alta, ni marca ni envía
     * (WRITE_ROUTE_SEGMENT_PATTERN), una propiedad parece un secreto, un campo de archivo no vale, una propiedad de varias
     * líneas no es de texto, la ruta no vale o lo demás no vale (como el constructor)
     */
    public static function forRoute(string $key, string $title, string $description, array $inputSchema, string $actionRoute, string $effect, array $audiences, ?callable $adapter = null, array $sensitiveArguments = [], array $fileFields = [], array $multilineArguments = []): McpTool
    {
        if ($effect === self::EFFECT_READ) {
            throw new \InvalidArgumentException("La puerta MCP «{$key}» escribe: su efecto tiene que ser write o destructive.");
        }
        if ($effect !== self::EFFECT_DESTRUCTIVE && preg_match(self::WRITE_ROUTE_SEGMENT_PATTERN, $actionRoute) !== 1) {
            throw new \InvalidArgumentException("La puerta MCP «{$key}» va a la ruta «{$actionRoute}», que no da de alta, ni marca ni envía: su efecto tiene que ser destructive.");
        }
        $properties = is_array($inputSchema['properties'] ?? null) ? $inputSchema['properties'] : [];
        foreach (array_keys($properties) as $name) {
            if (is_string($name) && self::isSensitiveName($name)) {
                throw new \InvalidArgumentException("La puerta MCP «{$key}» declara «{$name}», que parece un secreto: una puerta no recibe secretos del modelo.");
            }
        }
        $fieldNames = [];
        foreach ($fileFields as $field) {
            $problem = self::fileFieldProblem($field, $properties);
            if ($problem === null && in_array($field['name'], $fieldNames, true)) {
                $problem = 'el campo «' . $field['name'] . '» está repetido';
            }
            if ($problem !== null) {
                throw new \InvalidArgumentException("La puerta MCP «{$key}» tiene un campo de archivo que no vale: {$problem}.");
            }
            $fieldNames[] = $field['name'];
        }
        foreach ($sensitiveArguments as $name) {
            if (!is_string($name) || !array_key_exists($name, $properties)) {
                throw new \InvalidArgumentException("La puerta MCP «{$key}» marca como sensible un argumento que su esquema no declara: " . json_encode($name) . '.');
            }
        }
        foreach ($multilineArguments as $name) {
            if (!is_string($name) || !is_array($properties[$name] ?? null) || ($properties[$name]['type'] ?? null) !== 'string') {
                throw new \InvalidArgumentException("La puerta MCP «{$key}» declara de varias líneas un argumento que no es una propiedad de texto de su esquema: " . json_encode($name) . '.');
            }
        }
        //En una puerta, la función es su adaptador (los argumentos → el cuerpo de la acción) y call() despacha la ruta.
        $tool = new self($key, $title, $description, $inputSchema, $actionRoute, fn(): array => [], $effect, $audiences);
        $tool->handler = $adapter ?? fn(array $arguments): array => $arguments;
        $tool->actionRoute = $actionRoute;
        $tool->sensitiveArguments = array_values(array_unique($sensitiveArguments));
        $tool->fileFields = array_values($fileFields);
        $tool->multilineArguments = array_values(array_unique($multilineArguments));
        if (McpRouteDispatcher::routesAreRegistered()) {
            $problem = $tool->routeDoorProblem();
            if ($problem !== null) {
                throw new \InvalidArgumentException("La puerta MCP «{$key}» no vale: {$problem}.");
            }
        }
        return $tool;
    }

    /**
     * Un campo de archivo para forRoute(), con los tipos de FileValidator que pasa la ACCIÓN a su subida: las extensiones
     * salen de FileValidator::extensionsFor() (TYPE_ANY, ninguna: cualquiera) y el tamaño, si la acción no fija uno, es el mismo
     * que FileValidator toma por omisión (el menor de post_max_size y upload_max_filesize de este PHP).
     *
     * @param string $name El campo en $_FILES que lee la acción
     * @param string $label Ya traducido: lo pinta la tarjeta de confirmación
     * @param bool $required
     * @param list<string> $validatorTypes Los mismos tipos de FileValidator que usa la acción
     * @param int|null $maxMegabytes El de la acción, si fija uno (FileValidator cuenta 1 MB = 1000 × 1000 bytes)
     * @return array{name:string,label:string,required:bool,accept:list<string>,maxBytes:int,types:list<string>}
     * @throws \InvalidArgumentException si un tipo no existe o no hay ningún tamaño máximo
     */
    public static function fileField(string $name, string $label, bool $required, array $validatorTypes, ?int $maxMegabytes = null): array
    {
        $accept = [];
        foreach ($validatorTypes as $type) {
            if (!is_string($type)) {
                throw new \InvalidArgumentException('El campo de archivo «' . $name . '» nombra un tipo que FileValidator no conoce: ' . json_encode($type) . '.');
            }
            try {
                $extensions = FileValidator::extensionsFor($type);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException('El campo de archivo «' . $name . '» nombra un tipo que FileValidator no conoce: ' . json_encode($type) . '.', 0, $e);
            }
            if ($type === FileValidator::TYPE_ANY) {
                $accept = [];
                break;
            }
            foreach ($extensions as $extension) {
                $accept[] = '.' . mb_strtolower($extension);
            }
        }
        if ($maxMegabytes !== null) {
            $maxBytes = $maxMegabytes * 1000 * 1000;
        } else {
            $postMax = ini_get('post_max_size');
            $uploadMax = ini_get('upload_max_filesize');
            $maxBytes = FileValidator::defaultMaxBytes(is_string($postMax) ? $postMax : '0', is_string($uploadMax) ? $uploadMax : '0');
        }
        if ($maxBytes === null || $maxBytes < 1) {
            throw new \InvalidArgumentException('El campo de archivo «' . $name . '» necesita un tamaño máximo: este PHP no tiene ninguno.');
        }
        return ['name' => $name, 'label' => $label, 'required' => $required, 'accept' => array_values(array_unique($accept)), 'maxBytes' => $maxBytes, 'types' => array_values($validatorTypes)];
    }

    /**
     * Los campos de archivo de la puerta, como los anuncia la pendiente (sin sus tipos de FileValidator); vacío si no es
     * una puerta o no recibe archivos.
     *
     * @return list<array{name:string,label:string,required:bool,accept:list<string>,maxBytes:int}>
     */
    public function fileFields(): array
    {
        return array_map(fn(array $field): array => ['name' => $field['name'], 'label' => $field['label'], 'required' => $field['required'], 'accept' => $field['accept'], 'maxBytes' => $field['maxBytes']], $this->fileFields);
    }

    /**
     * Los tipos de FileValidator de un campo de archivo, con los que se valida su contenido; vacío si no existe.
     *
     * @param string $name
     * @return list<string>
     */
    public function fileTypes(string $name): array
    {
        foreach ($this->fileFields as $field) {
            if ($field['name'] === $name) {
                return $field['types'];
            }
        }
        return [];
    }

    /**
     * Si un nombre de argumento parece un secreto (SENSITIVE_NAME_PATTERN): «otpCode», «api_key» o «password» sí;
     * «author», «keywords» o «title» no.
     *
     * @param string $name
     * @return bool
     */
    public static function isSensitiveName(string $name): bool
    {
        $normalized = mb_strtolower((string) preg_replace('/(?<=[\p{Ll}\d])(?=\p{Lu})|(?<=\p{Lu})(?=\p{Lu}\p{Ll})/u', '_', $name));
        return preg_match(self::SENSITIVE_NAME_PATTERN, $normalized) === 1;
    }

    /**
     * Por qué un campo de archivo no vale; null si vale.
     *
     * @param mixed $field
     * @param array<mixed> $properties Las del esquema: un archivo no puede llamarse como un argumento
     * @return string|null
     */
    private static function fileFieldProblem(mixed $field, array $properties): ?string
    {
        if (!is_array($field) || array_keys($field) !== ['name', 'label', 'required', 'accept', 'maxBytes', 'types']) {
            return 'tiene que ser el arreglo de McpTool::fileField()';
        }
        if (!is_string($field['name']) || preg_match(self::FILE_FIELD_PATTERN, $field['name']) !== 1) {
            return 'el nombre tiene que casar con ' . self::FILE_FIELD_PATTERN;
        }
        if (array_key_exists($field['name'], $properties)) {
            return 'el campo «' . $field['name'] . '» se llama como un argumento del esquema';
        }
        if (self::isSensitiveName($field['name'])) {
            return 'el campo «' . $field['name'] . '» parece un secreto';
        }
        if (!is_string($field['label']) || trim($field['label']) === '' || !is_bool($field['required']) || !is_int($field['maxBytes']) || $field['maxBytes'] < 1) {
            return 'el campo «' . $field['name'] . '» necesita etiqueta, required y un maxBytes positivo';
        }
        if (!is_array($field['accept']) || !array_is_list($field['accept'])) {
            return 'accept tiene que ser una lista';
        }
        foreach ($field['accept'] as $extension) {
            if (!is_string($extension) || preg_match('/^\.[a-z0-9]{1,10}$/', $extension) !== 1) {
                return 'cada extensión de accept tiene que ser «.ext» en minúsculas';
            }
        }
        if (!is_array($field['types']) || $field['types'] === [] || !array_is_list($field['types'])) {
            return 'types tiene que ser la lista no vacía de tipos de FileValidator';
        }
        foreach ($field['types'] as $type) {
            try {
                //RETORNO-IGNORADO: solo importa que el tipo exista; si no, lanza.
                FileValidator::extensionsFor(is_string($type) ? $type : '');
            } catch (\InvalidArgumentException $e) {
                return 'types nombra un tipo que FileValidator no conoce: ' . json_encode($type);
            }
        }
        return null;
    }

    /**
     * La ruta de la acción si es una puerta (forRoute()); null si no lo es.
     *
     * @return string|null
     */
    public function actionRoute(): ?string
    {
        return $this->actionRoute;
    }

    /**
     * @return bool
     */
    public function isRouteDoor(): bool
    {
        return $this->actionRoute !== null;
    }

    /**
     * Por qué la puerta no vale (su ruta no existe, no es POST, no pide sesión o no es la de su permiso); null si vale o
     * si no es una puerta. Con las rutas aún sin registrar, la ruta no existe.
     *
     * @return string|null
     */
    public function routeDoorProblem(): ?string
    {
        if ($this->actionRoute === null) {
            return null;
        }
        return McpRouteDispatcher::routeProblem($this->actionRoute, $this->permissionRoute);
    }

    /**
     * Lo que devolvió el adaptador de una puerta, comprobado: un arreglo con claves de texto.
     *
     * @param mixed $body
     * @return array<string,mixed>
     * @throws \UnexpectedValueException si no lo es
     */
    private function checkedBody(mixed $body): array
    {
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            throw new \UnexpectedValueException("El adaptador de la puerta MCP «{$this->key}» tiene que devolver un arreglo con claves de texto.");
        }
        return $body;
    }

    /**
     * Los argumentos declarados como sensibles en forRoute().
     *
     * @return list<string>
     */
    public function sensitiveArguments(): array
    {
        return $this->sensitiveArguments;
    }

    /**
     * Las propiedades declaradas de varias líneas en forRoute(); [] en una herramienta que no es puerta.
     *
     * @return list<string>
     */
    public function multilineArguments(): array
    {
        return $this->multilineArguments;
    }

    /**
     * Lo que va en tools/list. Una de lectura se anuncia solo con readOnlyHint, sin destructiveHint: igual que antes de
     * que hubiera herramientas que escriben, para que ningún cliente vea cambiar las que ya conocía.
     *
     * @return array{name:string,title:string,description:string,inputSchema:array<string,mixed>,annotations:array{readOnlyHint:bool,destructiveHint?:bool}}
     */
    public function definition(): array
    {
        $annotations = $this->writes() ? ['readOnlyHint' => false, 'destructiveHint' => $this->isDestructive()] : ['readOnlyHint' => true];
        return [
            'name' => $this->key,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
            'annotations' => $annotations,
        ];
    }
}
