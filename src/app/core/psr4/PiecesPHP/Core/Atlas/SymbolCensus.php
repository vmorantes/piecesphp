<?php

/**
 * SymbolCensus.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * SymbolCensus - El censo de declaraciones de un archivo, contado token a token y sin ámbitos: el denominador contra el
 * que se mide el índice de símbolos (ADR 0091, R2a; LEY 15: el instrumento dice su propia cobertura).
 *
 * No comparte mecanismo con SymbolIndex: no empareja llaves ni sigue ámbitos; mira cada palabra clave y lo que la rodea.
 * Si los dos dan lo mismo por archivo y por tipo de entidad, el índice no se calla nada.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SymbolCensus
{
    /**
     * Los grupos del censo y los tipos de entidad del índice que les corresponden.
     */
    const GROUPS = [
        'types' => [SymbolIndex::KIND_CLASS, SymbolIndex::KIND_INTERFACE, SymbolIndex::KIND_TRAIT, SymbolIndex::KIND_ENUM],
        'anonymousClasses' => [SymbolIndex::KIND_ANONYMOUS_CLASS],
        'namedFunctions' => [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION],
        'closures' => [SymbolIndex::KIND_CLOSURE],
        'arrows' => [SymbolIndex::KIND_ARROW],
        'constants' => [SymbolIndex::KIND_CONSTANT, SymbolIndex::KIND_GLOBAL_CONSTANT],
        'cases' => [SymbolIndex::KIND_CASE],
        'properties' => [SymbolIndex::KIND_PROPERTY],
    ];

    const PROPERTY_MODIFIERS = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR, T_READONLY];

    /**
     * Cuántas declaraciones de cada grupo tiene un código.
     *
     * @param string $code
     * @return array<string,int>
     */
    public static function count(string $code): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), fn(\PhpToken $token): bool => !$token->isIgnorable()));
        $count = count($tokens);
        $totals = array_fill_keys(array_keys(self::GROUPS), 0);
        $inProperty = false;
        $depth = 0;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            if ($inProperty) {
                //`public $a = [1, 2], $b;`: las variables tras una coma de primer nivel son más propiedades.
                if ($token->id === ord('(') || $token->id === ord('[')) {
                    $depth++;
                } elseif ($token->id === ord(')') || $token->id === ord(']')) {
                    $depth--;
                } elseif ($token->id === ord(';')) {
                    $inProperty = false;
                } elseif ($depth === 0 && $token->is(T_VARIABLE) && $previous !== null && $previous->id === ord(',')) {
                    $totals['properties']++;
                }
                continue;
            }
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                if ($previous !== null && $previous->is(T_DOUBLE_COLON)) {
                    continue;
                }
                if ($token->is(T_ENUM) && ($next === null || !$next->is(T_STRING))) {
                    continue;
                }
                $j = $i - 1;
                while ($j >= 0 && ($tokens[$j]->is([T_READONLY, T_FINAL, T_ABSTRACT]) || $tokens[$j]->id === ord(']'))) {
                    if ($tokens[$j]->id === ord(']')) {
                        //Saltar `#[…]` hacia atrás.
                        while ($j >= 0 && !$tokens[$j]->is(T_ATTRIBUTE)) {
                            $j--;
                        }
                    }
                    $j--;
                }
                $totals[$j >= 0 && $tokens[$j]->is(T_NEW) ? 'anonymousClasses' : 'types']++;
                continue;
            }
            if ($token->is(T_FUNCTION)) {
                if ($previous !== null && $previous->is(T_USE)) {
                    continue;
                }
                $name = $next !== null && $next->id === ord('&') ? ($tokens[$i + 2] ?? null) : $next;
                $totals[$name !== null && $name->id === ord('(') ? 'closures' : 'namedFunctions']++;
                continue;
            }
            if ($token->is(T_FN)) {
                $totals['arrows']++;
                continue;
            }
            if ($token->is(T_CONST)) {
                if ($previous !== null && $previous->is(T_USE)) {
                    continue;
                }
                $level = 0;
                for ($j = $i + 1; $j < $count && !($level === 0 && $tokens[$j]->id === ord(';')); $j++) {
                    if ($tokens[$j]->id === ord('(') || $tokens[$j]->id === ord('[')) {
                        $level++;
                    } elseif ($tokens[$j]->id === ord(')') || $tokens[$j]->id === ord(']')) {
                        $level--;
                    } elseif ($level === 0 && ($tokens[$j + 1] ?? null)?->id === ord('=') && preg_match('/^[a-zA-Z_\x80-\xff][\w\x80-\xff]*$/', $tokens[$j]->text) === 1) {
                        $totals['constants']++;
                    }
                }
                continue;
            }
            if ($token->is(T_CASE)) {
                $after = $tokens[$i + 2] ?? null;
                if ($next !== null && $next->is(T_STRING) && $after !== null && ($after->id === ord(';') || $after->id === ord('='))) {
                    $totals['cases']++;
                }
                continue;
            }
            if ($token->is(T_VARIABLE)) {
                //Hacia atrás por el tipo (`?int`, `A|B`, `(A&B)|null`) hasta un modificador de propiedad.
                $j = $i - 1;
                while ($j >= 0 && ($tokens[$j]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY, T_CALLABLE, T_STATIC, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG])
                    || in_array($tokens[$j]->text, ['?', '|', '(', ')'], true))) {
                    $j--;
                }
                while ($j >= 0 && ($tokens[$j]->is(self::PROPERTY_MODIFIERS) || $tokens[$j]->is([T_STATIC, T_FINAL, T_ABSTRACT]))) {
                    if ($tokens[$j]->is(self::PROPERTY_MODIFIERS)) {
                        $totals['properties']++;
                        //Un parámetro promovido acaba en coma o paréntesis; una propiedad, en `;` (y puede declarar varias).
                        $inProperty = !self::insideParameters($tokens, $i);
                        $depth = 0;
                        break;
                    }
                    $j--;
                }
            }
        }
        return $totals;
    }

    /**
     * Lo que el índice tiene de un archivo, agrupado como el censo.
     *
     * @param array<int,array<string,mixed>> $symbols
     * @return array<string,int>
     */
    public static function fromSymbols(array $symbols): array
    {
        $totals = array_fill_keys(array_keys(self::GROUPS), 0);
        foreach ($symbols as $symbol) {
            foreach (self::GROUPS as $group => $kinds) {
                if (in_array($symbol['kind'] ?? '', $kinds, true)) {
                    $totals[$group]++;
                }
            }
        }
        return $totals;
    }

    /**
     * Si la variable está en una lista de parámetros (el primer `(` sin cerrar hacia atrás va tras `function` o su nombre).
     *
     * @param \PhpToken[] $tokens
     * @param int $index
     * @return bool
     */
    private static function insideParameters(array $tokens, int $index): bool
    {
        $level = 0;
        for ($j = $index - 1; $j >= 0; $j--) {
            $id = $tokens[$j]->id;
            if ($id === ord(')')) {
                $level++;
            } elseif ($id === ord('(')) {
                if ($level === 0) {
                    return true;
                }
                $level--;
            } elseif ($id === ord(';') || $id === ord('{') || $id === ord('}')) {
                return false;
            }
        }
        return false;
    }
}
