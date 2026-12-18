<?php

/**
 * McpToolRegistry.php
 */

namespace PiecesPHP\Core\Mcp;

use PiecesPHP\Core\Roles;

/**
 * McpToolRegistry - El registro de las herramientas del servidor MCP del panel (ADR 0075). Cada módulo registra las suyas
 * desde su propio Routes; un clon quita (remove()) o sustituye (replace()) las que no quiera, como con las tarjetas del
 * inicio.
 *
 * También guarda los textos de `instructions` de initialize (ADR 0102 §5): cada módulo registra el suyo, atado a sus
 * herramientas, y solo llega a quien ve alguna de ellas.
 *
 * @package     PiecesPHP\Core\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class McpToolRegistry
{
    /**
     * El tope de `instructions`, en caracteres: lo que no cabe entero se queda fuera (instructionsFor()).
     */
    const INSTRUCTIONS_MAX_CHARS = 4000;

    const INSTRUCTIONS_SEPARATOR = "\n\n";

    /**
     * @var array<string,McpTool>
     */
    private static $tools = [];

    /**
     * @var array<string,array{audience:string,provider:callable():string,toolKeys:list<string>}>
     */
    private static $instructions = [];

    /**
     * @param McpTool $tool
     * @return void
     * @throws \InvalidArgumentException si la key ya está registrada
     */
    public static function register(McpTool $tool): void
    {
        if (array_key_exists($tool->key(), self::$tools)) {
            throw new \InvalidArgumentException("Ya hay una herramienta MCP con la key «{$tool->key()}».");
        }
        self::$tools[$tool->key()] = $tool;
    }

    /**
     * @param string $key
     * @return bool false si no estaba
     */
    public static function remove(string $key): bool
    {
        if (!array_key_exists($key, self::$tools)) {
            return false;
        }
        unset(self::$tools[$key]);
        return true;
    }

    /**
     * Sustituye una herramienta registrada por otra con la misma key, en su sitio del orden de registro.
     *
     * @param McpTool $tool
     * @return void
     * @throws \InvalidArgumentException si no hay ninguna con esa key
     */
    public static function replace(McpTool $tool): void
    {
        if (!array_key_exists($tool->key(), self::$tools)) {
            throw new \InvalidArgumentException("No hay ninguna herramienta MCP con la key «{$tool->key()}» que sustituir.");
        }
        self::$tools[$tool->key()] = $tool;
    }

    /**
     * En el orden de registro.
     *
     * @return array<string,McpTool>
     */
    public static function all(): array
    {
        return self::$tools;
    }

    /**
     * @param string $key
     * @return McpTool|null
     */
    public static function get(string $key): ?McpTool
    {
        return self::$tools[$key] ?? null;
    }

    /**
     * Las herramientas de ese público cuya ruta concede el rol: un módulo apagado no registra su ruta, y su herramienta
     * no se ve. Una puerta cuya ruta no vale (McpTool::routeDoorProblem()) tampoco.
     *
     * @param int $userType
     * @param string $audience Uno de McpTool::AUDIENCES
     * @return array<string,McpTool>
     */
    public static function visibleFor(int $userType, string $audience = McpTool::AUDIENCE_ASSISTANT): array
    {
        return array_filter(self::$tools, fn(McpTool $tool): bool => $tool->servesAudience($audience) && Roles::hasPermissions($tool->permissionRoute(), $userType, true) && $tool->routeDoorProblem() === null);
    }

    /**
     * Registra un texto de `instructions` para un público. Llega a quien vea al menos una de $toolKeys; con $toolKeys
     * vacío, a todo el público, y va delante (el texto de la plataforma). El proveedor se llama en cada initialize, para
     * que el texto salga traducido y al día.
     *
     * @param string $id
     * @param string $audience Uno de McpTool::AUDIENCES
     * @param callable():string $provider El texto, ya traducido
     * @param list<string> $toolKeys Las herramientas a las que acompaña
     * @return void
     * @throws \InvalidArgumentException si el id está vacío o repetido, el público no existe o una key no es texto
     */
    public static function registerInstructions(string $id, string $audience, callable $provider, array $toolKeys): void
    {
        if (trim($id) === '' || array_key_exists($id, self::$instructions)) {
            throw new \InvalidArgumentException("Las instrucciones MCP «{$id}» necesitan un id no vacío y que no esté registrado.");
        }
        if (!in_array($audience, McpTool::AUDIENCES, true)) {
            throw new \InvalidArgumentException("El público de las instrucciones MCP «{$id}» tiene que ser uno de " . implode(', ', McpTool::AUDIENCES) . ", y llegó «{$audience}».");
        }
        foreach ($toolKeys as $key) {
            if (!is_string($key) || $key === '') {
                throw new \InvalidArgumentException("Las instrucciones MCP «{$id}» nombran una herramienta que no es texto: " . json_encode($key) . '.');
            }
        }
        self::$instructions[$id] = ['audience' => $audience, 'provider' => $provider, 'toolKeys' => array_values(array_unique($toolKeys))];
    }

    /**
     * @param string $id
     * @return bool false si no estaba
     */
    public static function removeInstructions(string $id): bool
    {
        if (!array_key_exists($id, self::$instructions)) {
            return false;
        }
        unset(self::$instructions[$id]);
        return true;
    }

    /**
     * El texto de `instructions` para ese público y esas herramientas visibles: los de todo el público primero y después
     * los demás, en orden de registro, separados por una línea en blanco. Como mucho INSTRUCTIONS_MAX_CHARS: un texto que
     * no cabe entero se omite (nunca se corta a media frase), salvo el primero, que se corta en el último espacio con «…».
     * Un proveedor que lanza o no devuelve texto se anota y se omite.
     *
     * @param string $audience
     * @param list<string> $visibleToolKeys
     * @return string Vacío si no hay ninguno
     */
    public static function instructionsFor(string $audience, array $visibleToolKeys): string
    {
        $general = [];
        $specific = [];
        foreach (self::$instructions as $id => $entry) {
            if ($entry['audience'] !== $audience) {
                continue;
            }
            if ($entry['toolKeys'] === []) {
                $general[$id] = $entry;
            } elseif (array_intersect($entry['toolKeys'], $visibleToolKeys) !== []) {
                $specific[$id] = $entry;
            }
        }
        $text = '';
        foreach (array_merge($general, $specific) as $id => $entry) {
            try {
                $part = ($entry['provider'])(); //@pcsphp-llama \Publications\PublicationsMcp::externalInstructions, \Documents\DocumentsMcp::externalInstructions, \PiecesPHP\Mcp\McpRoutes::platformInstructions
            } catch (\Throwable $e) {
                log_exception($e);
                continue;
            }
            if (!is_string($part)) {
                log_exception(new \UnexpectedValueException("Las instrucciones MCP «{$id}» no devolvieron texto."));
                continue;
            }
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $candidate = $text === '' ? $part : $text . self::INSTRUCTIONS_SEPARATOR . $part;
            if (mb_strlen($candidate) <= self::INSTRUCTIONS_MAX_CHARS) {
                $text = $candidate;
            } elseif ($text === '') {
                $cut = mb_substr($part, 0, self::INSTRUCTIONS_MAX_CHARS - 1);
                $space = mb_strrpos($cut, ' ');
                $text = rtrim($space !== false && $space > 0 ? mb_substr($cut, 0, $space) : $cut) . '…';
            }
        }
        return $text;
    }
}
