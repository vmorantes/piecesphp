<?php

/**
 * McpTool.php
 */

namespace PiecesPHP\Core\Mcp;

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
     * @var callable(UserDataPackage,array<string,mixed>):array<mixed>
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
     * @param UserDataPackage $user
     * @param array<string,mixed> $arguments
     * @return array<mixed>
     */
    public function call(UserDataPackage $user, array $arguments): array
    {
        return ($this->handler)($user, $arguments);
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
