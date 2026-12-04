<?php

/**
 * Expression.php
 */

namespace PiecesPHP\Core\Atlas;

use PiecesPHP\UserSystem\UserTypes;

/**
 * Expression - Evalúa, sin ejecutar el código del framework, una expresión PHP leída por TokenIndex: literales, constantes
 * de clase (leídas por tokens del índice, con sus padres), propiedades estáticas (su valor DECLARADO, por tokens),
 * concatenaciones, arrays, la asignación de una variable en el mismo método (o en el que lo envuelve; si puede llegar más
 * de una con valores distintos, o se recorre en un foreach, no se resuelve), `$this->propiedad` asignada en la clase y un
 * puñado de funciones puras. Lo demás queda sin resolver y lo dice.
 *
 * No autocarga ninguna clase por un nombre leído: la reflexión (constantes fuera del índice) solo mira clases ya cargadas,
 * y evaluar el valor de una de esas constantes puede cargar las clases que nombre su inicializador. El valor de una
 * constante o estática con nombre de secreto (AtlasSecrets) o con forma de credencial sale como «…».
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class Expression
{
    const MAX_DEPTH = 8;

    /**
     * Lo que sale en lugar del valor de una constante o una estática con nombre de secreto.
     */
    const HIDDEN = '…';

    /**
     * Las funciones que se ejecutan al evaluar: puras sobre arrays.
     */
    const PURE_FUNCTIONS = ['array_merge', 'array_values', 'array_unique'];

    /**
     * Las llamadas estáticas que se ejecutan al evaluar: leen y no escriben.
     */
    const PURE_STATIC_CALLS = [UserTypes::class . '::codes'];

    /**
     * Las clases envoltorio cuyo primer argumento es el valor (`new IntegerArray($permisos)`).
     */
    const WRAPPERS = ['PiecesPHP\\Core\\DataStructures\\IntegerArray', 'PiecesPHP\\Core\\DataStructures\\StringArray', 'PiecesPHP\\DataStructures\\IntegerArray', 'PiecesPHP\\DataStructures\\StringArray'];

    /**
     * Por índice: clase en minúsculas => archivo, de los archivos que declaran constantes o rutas.
     *
     * @var \WeakMap<TokenIndex,array<string,string>>|null
     */
    private static ?\WeakMap $classFiles = null;

    /**
     * El resultado de evaluar el tramo [$start, $end) de un archivo indexado.
     *
     * - kind: literal, constante, variable, propiedad, llamada u otro (la forma escrita en el sitio).
     * - resolved: si se pudo calcular el valor.
     * - symbol: la constante `Clase::NOMBRE` de la que sale todo el valor, si la hay.
     * - at: dónde está escrito el valor que habría que editar (la constante, la asignación o el propio sitio).
     *
     * @param TokenIndex $index
     * @param string $file Relativo a src/.
     * @param int $start
     * @param int $end
     * @param int $depth
     * @return array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string}
     */
    public static function evaluate(TokenIndex $index, string $file, int $start, int $end, int $depth = 0): array
    {
        $data = $index->file($file);
        if ($data === null) {
            return self::unresolved('otro', '', $file, 0, 'archivo sin indexar');
        }
        $tokens = $data['tokens'];
        $positions = [];
        for ($i = $start; $i < $end; $i++) {
            if (!$tokens[$i]->isIgnorable()) {
                $positions[] = $i;
            }
        }
        $text = trim((string) preg_replace('/\s+/', ' ', implode('', array_map(fn(int $i): string => $tokens[$i]->text, $positions))));
        $line = $positions !== [] ? $tokens[$positions[0]]->line : 0;
        if ($positions === []) {
            return self::unresolved('otro', '', $file, $line, 'vacía');
        }
        if ($depth > self::MAX_DEPTH) {
            return self::unresolved('otro', $text, $file, $line, 'demasiadas indirecciones');
        }

        //Una concatenación de primer nivel: cada trozo, y todos escalares.
        $parts = self::splitTopLevel($tokens, $positions, '.');
        if (count($parts) > 1) {
            $value = '';
            foreach ($parts as $part) {
                $piece = self::evaluate($index, $file, $part[0], end($part) + 1, $depth + 1);
                if (!$piece['resolved'] || !is_scalar($piece['value'])) {
                    return self::unresolved('otro', $text, $file, $line, 'un trozo de la concatenación no se resuelve: ' . $piece['text']);
                }
                $value .= (string) $piece['value'];
            }
            return self::resolved('otro', $text, $value, null, $file, $line);
        }

        $first = $tokens[$positions[0]];
        $last = $tokens[end($positions)];
        $count = count($positions);

        //Paréntesis que envuelven todo.
        if (self::isChar($first, '(') && self::isChar($last, ')') && self::closes($tokens, $positions, 0) === $count - 1) {
            return self::evaluate($index, $file, $positions[1], end($positions), $depth + 1);
        }

        //Un array literal.
        if ((self::isChar($first, '[') && self::isChar($last, ']') && self::closes($tokens, $positions, 0) === $count - 1)
            || ($first->is(T_ARRAY) && $count > 2 && self::isChar($tokens[$positions[1]], '(') && self::isChar($last, ')'))) {
            $inner = self::isChar($first, '[') ? array_slice($positions, 1, -1) : array_slice($positions, 2, -1);
            $values = [];
            foreach (self::splitTopLevel($tokens, $inner, ',') as $element) {
                $arrow = null;
                foreach (self::topLevel($tokens, $element) as $position) {
                    if ($tokens[$position]->is(T_DOUBLE_ARROW)) {
                        $arrow = $position;
                    }
                }
                $spread = $tokens[$element[0]]->is(T_ELLIPSIS);
                $from = $arrow !== null ? self::after($element, $arrow) : ($spread ? ($element[1] ?? null) : $element[0]);
                if ($from === null) {
                    continue;
                }
                $item = self::evaluate($index, $file, $from, end($element) + 1, $depth + 1);
                if (!$item['resolved']) {
                    return self::unresolved('literal', $text, $file, $line, 'un elemento no se resuelve: ' . $item['text']);
                }
                if ($arrow !== null) {
                    $key = self::evaluate($index, $file, $element[0], $arrow, $depth + 1);
                    if (!$key['resolved'] || !(is_int($key['value']) || is_string($key['value']))) {
                        return self::unresolved('literal', $text, $file, $line, 'una clave no se resuelve: ' . $key['text']);
                    }
                    $values[$key['value']] = $item['value'];
                } elseif ($spread && is_array($item['value'])) {
                    foreach ($item['value'] as $spreadKey => $spreadValue) {
                        if (is_string($spreadKey)) {
                            $values[$spreadKey] = $spreadValue;
                        } else {
                            $values[] = $spreadValue;
                        }
                    }
                } else {
                    $values[] = $item['value'];
                }
            }
            return self::resolved('literal', $text, $values, null, $file, $line);
        }

        if ($count === 2 && self::isChar($first, '-') && $last->is([T_LNUMBER, T_DNUMBER])) {
            $number = str_replace('_', '', $last->text);
            return self::resolved('literal', $text, $last->is(T_LNUMBER) ? -intval($number, 0) : -floatval($number), null, $file, $line);
        }

        if ($count === 1) {
            if ($first->is(T_DNUMBER)) {
                return self::resolved('literal', $text, floatval(str_replace('_', '', $first->text)), null, $file, $line);
            }
            if ($first->is(T_LNUMBER)) {
                return self::resolved('literal', $text, intval(str_replace('_', '', $first->text), 0), null, $file, $line);
            }
            if ($first->is(T_CONSTANT_ENCAPSED_STRING)) {
                return self::resolved('literal', $text, self::unquote($first->text), null, $file, $line);
            }
            if ($first->is(T_STRING) && in_array(strtolower($first->text), ['true', 'false', 'null'], true)) {
                $literal = ['true' => true, 'false' => false, 'null' => null][strtolower($first->text)];
                return self::resolved('literal', $text, $literal, null, $file, $line);
            }
            if ($first->is(T_VARIABLE)) {
                return self::variable($index, $file, $positions[0], $text, $depth);
            }
        }

        //Clase::CONSTANTE, Clase::class, Clase::$estatica.
        if ($count === 3 && $tokens[$positions[1]]->is(T_DOUBLE_COLON)) {
            $class = self::classOf($index, $file, $positions[0]);
            $member = $tokens[$positions[2]];
            if ($class === null) {
                return self::unresolved('constante', $text, $file, $line, 'no se sabe de qué clase es «' . $first->text . '»');
            }
            if ($member->is(T_CLASS)) {
                return self::resolved('literal', $text, $class, null, $file, $line);
            }
            if ($member->is(T_STRING)) {
                return self::constant($index, $class, $member->text, $text, $file, $line, $depth);
            }
            if ($member->is(T_VARIABLE)) {
                return self::staticProperty($index, $class, ltrim($member->text, '$'), $text, $file, $line, $depth);
            }
        }

        //$this->propiedad o $variable->propiedad, con ->getArrayCopy() opcional.
        if ($first->is(T_VARIABLE) && $count >= 3 && $tokens[$positions[1]]->is(T_OBJECT_OPERATOR) && $tokens[$positions[2]]->is(T_STRING)) {
            $rest = array_slice($positions, 3);
            $restText = implode('', array_map(fn(int $i): string => $tokens[$i]->text, $rest));
            if ($restText === '' || $restText === '->getArrayCopy()') {
                return self::property($index, $file, $positions[0], $tokens[$positions[2]]->text, $text, $line, $depth);
            }
        }

        //Una llamada: Clase::metodo(...) o funcion(...), solo las puras.
        $open = self::firstTopLevel($tokens, $positions, '(');
        if ($open !== null && self::isChar($last, ')') && self::closes($tokens, $positions, $open) === $count - 1) {
            return self::call($index, $file, array_slice($positions, 0, $open), array_slice($positions, $open + 1, -1), $text, $line, $depth);
        }

        return self::unresolved($first->is(T_VARIABLE) ? 'variable' : 'otro', $text, $file, $line, 'forma que no se evalúa');
    }

    /**
     * Una constante de clase: primero por tokens (la clase o sus padres del índice); si no, por reflexión solo si la clase
     * ya está cargada. La clase no se autocarga por su nombre; evaluar el valor por reflexión sí puede cargar las clases que
     * nombre su inicializador, y por eso no se evalúa lo que ya se esconde por su nombre.
     *
     * @param TokenIndex $index
     * @param string $class
     * @param string $name
     * @param string $text
     * @param string $file
     * @param int $line
     * @param int $depth
     * @return array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string}
     */
    private static function constant(TokenIndex $index, string $class, string $name, string $text, string $file, int $line, int $depth): array
    {
        $hidden = AtlasSecrets::constantName($name);
        $symbol = self::declaringSymbol($index, $class, $name, $file);
        $declared = $symbol !== null ? $index->constant($symbol) : null;
        if ($symbol !== null && $declared !== null) {
            $value = $hidden ? self::resolved('constante', $text, self::HIDDEN, $symbol, $file, $line) : self::declaredValue($index, $declared, $name, $depth);
            if ($value['resolved']) {
                $result = self::resolved('constante', $text, AtlasSecrets::credentialLike($value['value']) ? self::HIDDEN : $value['value'], $symbol, $file, $line);
                $result['at'] = ['file' => $declared['file'], 'line' => $declared['line']];
                return $result;
            }
        }
        if (!self::loaded($class)) {
            return self::unresolved('constante', $text, $file, $line, $symbol !== null
                ? "la constante {$symbol} no se evalúa por tokens y su clase no está cargada"
                : "la constante {$class}::{$name} no está en el índice y su clase no está cargada");
        }
        try {
            $reflection = new \ReflectionClassConstant($class, $name);
        } catch (\ReflectionException) {
            return self::unresolved('constante', $text, $file, $line, "la constante {$class}::{$name} no existe");
        }
        $symbol = $reflection->getDeclaringClass()->getName() . '::' . $name;
        $declared = $index->constant($symbol);
        //Una copia de una secreta (`= self::API_KEY`) tampoco se enseña; lo escondido no se evalúa (getValue() ejecuta el inicializador).
        $native = $declared === null && $reflection->getDeclaringClass()->isInternal();
        $hidden = $hidden || (!$native && self::declarationNamesSecret($declared !== null ? ($index->file($declared['file'])['tokens'] ?? []) : self::reflectedTokens($reflection), $declared['line'] ?? null, $name));
        $value = $hidden ? self::HIDDEN : $reflection->getValue();
        $result = self::resolved('constante', $text, AtlasSecrets::credentialLike($value) ? self::HIDDEN : $value, $symbol, $file, $line);
        if ($declared !== null) {
            $result['at'] = ['file' => $declared['file'], 'line' => $declared['line']];
        }
        return $result;
    }

    /**
     * Si el valor escrito en la declaración de una constante nombra otra con nombre de secreto (AtlasSecrets::textNamesSecret).
     * Sin la declaración a la vista no se sabe qué copia: cuenta como que sí.
     *
     * @param \PhpToken[] $tokens Los del archivo que la declara.
     * @param int|null $line La línea de su nombre, si se sabe.
     * @param string $name
     * @return bool
     */
    public static function declarationNamesSecret(array $tokens, ?int $line, string $name): bool
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!$tokens[$i]->is(T_STRING) || $tokens[$i]->text !== $name || ($line !== null && $tokens[$i]->line !== $line)) {
                continue;
            }
            $before = $i - 1;
            while ($before >= 0 && $tokens[$before]->isIgnorable()) {
                $before--;
            }
            $equals = $i + 1;
            while ($equals < $count && $tokens[$equals]->isIgnorable()) {
                $equals++;
            }
            if ($equals >= $count || !self::isChar($tokens[$equals], '=') || $before < 0 || !($tokens[$before]->is([T_CONST, T_STRING, T_ARRAY, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) || self::isChar($tokens[$before], ',') || self::isChar($tokens[$before], '?'))) {
                continue;
            }
            $end = self::statementEnd($tokens, $equals + 1, true);
            $written = implode('', array_map(fn(\PhpToken $token): string => $token->text, array_slice($tokens, $equals + 1, max(0, $end - $equals - 1))));
            return AtlasSecrets::textNamesSecret($written);
        }
        return true;
    }

    /**
     * Los tokens del archivo que declara una constante que no está en el índice (se leen, no se ejecutan).
     *
     * @param \ReflectionClassConstant $reflection
     * @return \PhpToken[]
     */
    private static function reflectedTokens(\ReflectionClassConstant $reflection): array
    {
        $file = $reflection->getDeclaringClass()->getFileName();
        $code = is_string($file) ? @file_get_contents($file) : false;
        return is_string($code) ? \PhpToken::tokenize($code) : [];
    }

    /**
     * La constante `Clase::NOMBRE` del índice que declara $class o el primero de sus padres leídos que la declare.
     *
     * @param TokenIndex $index
     * @param string $class
     * @param string $name
     * @param string $hint Un archivo que puede declarar la clase (el del uso).
     * @return string|null
     */
    private static function declaringSymbol(TokenIndex $index, string $class, string $name, string $hint): ?string
    {
        $seen = [];
        $current = $class;
        while ($current !== null && !isset($seen[strtolower($current)])) {
            $seen[strtolower($current)] = true;
            if ($index->constant($current . '::' . $name) !== null) {
                return $current . '::' . $name;
            }
            $current = self::parentOf($index, $current, $hint);
        }
        return null;
    }

    /**
     * El padre (nombre completo) de una clase leída por tokens, o null si no se leyó o no tiene.
     *
     * @param TokenIndex $index
     * @param string $class
     * @param string $hint
     * @return string|null
     */
    private static function parentOf(TokenIndex $index, string $class, string $hint): ?string
    {
        $classFile = self::classFile($index, $class, $hint);
        $key = strtolower(ltrim($class, '\\'));
        foreach ($classFile !== null ? ($index->file($classFile)['classes'] ?? []) : [] as $declared) {
            if (strtolower($declared['name']) === $key) {
                return $declared['parent'];
            }
        }
        return null;
    }

    /**
     * El archivo (relativo a src/) que declara la clase: el del uso, si es él, o uno de los que el índice conoce.
     *
     * @param TokenIndex $index
     * @param string $class
     * @param string $hint
     * @return string|null
     */
    private static function classFile(TokenIndex $index, string $class, string $hint): ?string
    {
        $key = strtolower(ltrim($class, '\\'));
        foreach ($index->file($hint)['classes'] ?? [] as $declared) {
            if (strtolower($declared['name']) === $key) {
                return $hint;
            }
        }
        return self::classFiles($index)[$key] ?? null;
    }

    /**
     * Clase en minúsculas => archivo, de los archivos que el índice conoce por sus constantes y sus rutas.
     *
     * @param TokenIndex $index
     * @return array<string,string>
     */
    private static function classFiles(TokenIndex $index): array
    {
        self::$classFiles ??= new \WeakMap();
        if (!isset(self::$classFiles[$index])) {
            $files = array_unique(array_merge(array_column($index->allConstants(), 'file'), array_column($index->routes(), 'file')));
            $map = [];
            foreach ($files as $relative) {
                foreach ($index->file($relative)['classes'] ?? [] as $declared) {
                    $map[strtolower($declared['name'])] = $relative;
                }
            }
            self::$classFiles[$index] = $map;
        }
        return self::$classFiles[$index];
    }

    /**
     * El valor escrito de una constante del índice, evaluado por tokens en su archivo.
     *
     * @param TokenIndex $index
     * @param array{file:string,line:int,comment:string} $declared
     * @param string $name
     * @param int $depth
     * @return array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string}
     */
    private static function declaredValue(TokenIndex $index, array $declared, string $name, int $depth): array
    {
        $data = $index->file($declared['file']);
        $tokens = $data['tokens'] ?? [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!$tokens[$i]->is(T_STRING) || $tokens[$i]->line !== $declared['line'] || $tokens[$i]->text !== $name) {
                continue;
            }
            $equals = $index->next($tokens, $i);
            $before = $index->previous($tokens, $i);
            if ($equals === null || !self::isChar($tokens[$equals], '=') || $before === null
                || !($tokens[$before]->is([T_CONST, T_STRING, T_ARRAY, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) || self::isChar($tokens[$before], ',') || self::isChar($tokens[$before], '?'))) {
                continue;
            }
            return self::evaluate($index, $declared['file'], $equals + 1, self::statementEnd($tokens, $equals + 1, true), $depth + 1);
        }
        return self::unresolved('constante', $name, $declared['file'], $declared['line'], 'no se encontró su declaración en los tokens');
    }

    /**
     * Una propiedad estática: su valor DECLARADO (el inicializador de la declaración, por tokens, en la clase o en sus
     * padres del índice), nunca el de este proceso: el mismo esté cargada la clase o no (un constructor puede reescribirla).
     *
     * @param TokenIndex $index
     * @param string $class
     * @param string $name Sin `$`.
     * @param string $text
     * @param string $file
     * @param int $line
     * @param int $depth
     * @return array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string}
     */
    private static function staticProperty(TokenIndex $index, string $class, string $name, string $text, string $file, int $line, int $depth): array
    {
        if (AtlasSecrets::constantName($name)) {
            return self::resolved('propiedad', $text, self::HIDDEN, null, $file, $line);
        }
        $seen = [];
        $current = $class;
        $hint = $file;
        while ($current !== null && !isset($seen[strtolower($current)])) {
            $seen[strtolower($current)] = true;
            $classFile = self::classFile($index, $current, $hint) ?? self::autoloadFile($index, $current);
            if ($classFile === null) {
                return self::unresolved('propiedad', $text, $file, $line, "la clase {$current} no se lee por tokens: su estática no se resuelve");
            }
            $declaration = self::staticDeclaration($index, $classFile, $current, $name);
            if ($declaration !== null) {
                $tokens = $index->file($classFile)['tokens'] ?? [];
                $value = $declaration['equals'] === null
                    ? self::resolved('propiedad', $text, null, null, $classFile, $declaration['line'])
                    : self::evaluate($index, $classFile, $declaration['equals'] + 1, self::statementEnd($tokens, $declaration['equals'] + 1, true), $depth + 1);
                if (!$value['resolved']) {
                    return self::unresolved('propiedad', $text, $file, $line, "el valor declarado de {$current}::\${$name} no se resuelve: " . (string) $value['reason']);
                }
                $result = self::resolved('propiedad', $text, AtlasSecrets::credentialLike($value['value']) ? self::HIDDEN : $value['value'], null, $file, $line);
                $result['at'] = ['file' => $classFile, 'line' => $declaration['line']];
                return $result;
            }
            $current = self::parentOf($index, $current, $classFile);
            $hint = $classFile;
        }
        return self::unresolved('propiedad', $text, $file, $line, "la estática {$class}::\${$name} no se declara en la clase ni en sus padres leídos");
    }

    /**
     * La declaración `static $nombre` (con o sin tipo y valor) en el cuerpo de una clase: la posición de su `=` y su línea.
     *
     * @param TokenIndex $index
     * @param string $classFile
     * @param string $class
     * @param string $name Sin `$`.
     * @return array{equals:?int,line:int}|null
     */
    private static function staticDeclaration(TokenIndex $index, string $classFile, string $class, string $name): ?array
    {
        $data = $index->file($classFile);
        if ($data === null) {
            return null;
        }
        $tokens = $data['tokens'];
        foreach ($data['classes'] as $declared) {
            if (strtolower($declared['name']) !== strtolower(ltrim($class, '\\'))) {
                continue;
            }
            $depth = 0;
            for ($i = $declared['start']; $i <= $declared['end'] && isset($tokens[$i]); $i++) {
                $token = $tokens[$i];
                if (self::isChar($token, '{') || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                } elseif (self::isChar($token, '}')) {
                    $depth--;
                } elseif ($depth === 1 && $token->is(T_VARIABLE) && $token->text === '$' . $name) {
                    $static = false;
                    for ($j = $i - 1; $j > $declared['start']; $j--) {
                        //Un `(` o un `function` delante: es un parámetro de un método estático, no la propiedad.
                        if (self::isChar($tokens[$j], '(') || $tokens[$j]->is([T_FUNCTION, T_FN])) {
                            $static = false;
                            break;
                        }
                        if (self::isChar($tokens[$j], ';') || self::isChar($tokens[$j], '{') || self::isChar($tokens[$j], '}')) {
                            break;
                        }
                        $static = $static || $tokens[$j]->is(T_STATIC);
                    }
                    if (!$static) {
                        continue;
                    }
                    $next = $index->next($tokens, $i);
                    return ['equals' => $next !== null && self::isChar($tokens[$next], '=') ? $next : null, 'line' => $token->line];
                }
            }
        }
        return null;
    }

    /**
     * El archivo del índice de una clase que el índice no ubica por sus constantes ni por el uso: el que daría el cargador
     * de Composer (findFile() no carga ni ejecuta nada).
     *
     * @param TokenIndex $index
     * @param string $class
     * @return string|null
     */
    private static function autoloadFile(TokenIndex $index, string $class): ?string
    {
        if (!class_exists(\Composer\Autoload\ClassLoader::class, false)) {
            return null;
        }
        foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
            $path = $loader->findFile(ltrim($class, '\\'));
            if (!is_string($path)) {
                continue;
            }
            $relative = $index->relative((string) (realpath($path) ?: $path));
            if ($relative !== null && $index->file($relative) !== null) {
                return $relative;
            }
        }
        return null;
    }

    /**
     * Si la clase, interfaz o enum ya está cargada (sin autocargarla).
     *
     * @param string $class
     * @return bool
     * @phpstan-assert-if-true class-string $class
     */
    private static function loaded(string $class): bool
    {
        return class_exists($class, false) || interface_exists($class, false) || enum_exists($class, false);
    }

    /**
     * Las asignaciones de la variable que pueden llegar a su uso, en la función que la contiene o en las que la envuelven
     * (reachingAssignments()). Si son varias con valores distintos, o la variable se recorre en un foreach o se modifica, no
     * se resuelve.
     *
     * @param TokenIndex $index
     * @param string $file
     * @param int $position
     * @param string $text
     * @param int $depth
     * @return array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string}
     */
    private static function variable(TokenIndex $index, string $file, int $position, string $text, int $depth): array
    {
        $data = $index->file($file);
        $line = $data !== null ? $data['tokens'][$position]->line : 0;
        if ($data === null || $text === '$this') {
            return self::unresolved('variable', $text, $file, $line, 'variable sin asignación que leer');
        }
        $tokens = $data['tokens'];
        $enclosing = array_filter($data['functions'], fn(array $f): bool => $f['start'] < $position && $position <= $f['end']);
        usort($enclosing, fn(array $a, array $b): int => $b['start'] <=> $a['start']);
        foreach ($enclosing as $function) {
            $reaching = self::reachingAssignments($tokens, $text, $function['start'], $position);
            if ($reaching['reason'] !== null) {
                return self::unresolved('variable', $text, $file, $line, $reaching['reason']);
            }
            if ($reaching['assignments'] === []) {
                continue;
            }
            $results = [];
            foreach ($reaching['assignments'] as $assignment) {
                $assigned = self::evaluate($index, $file, $assignment['equals'] + 1, self::statementEnd($tokens, $assignment['equals'] + 1), $depth + 1);
                $assigned['kind'] = 'variable';
                $assigned['text'] = $text;
                if (!$assigned['resolved']) {
                    return $assigned;
                }
                if ($assigned['symbol'] === null) {
                    $assigned['at'] = ['file' => $file, 'line' => $assignment['line']];
                }
                $results[] = $assigned;
            }
            $distinct = self::branchesDiffer($results, $reaching['assignments'], $text);
            return $distinct === null ? $results[0] : self::unresolved('variable', $text, $file, $line, $distinct);
        }
        return self::unresolved('variable', $text, $file, $line, 'no se encontró su asignación en el método');
    }

    /**
     * El motivo si las asignaciones que pueden llegar dan valores distintos; null si todas dan el mismo.
     *
     * @param array<int,array{value:mixed}> $results
     * @param array<int,array{line:int}> $assignments
     * @param string $name
     * @return string|null
     */
    public static function branchesDiffer(array $results, array $assignments, string $name): ?string
    {
        foreach ($results as $result) {
            if ($result['value'] !== $results[0]['value']) {
                return "{$name} se asigna en ramas distintas con valores distintos (líneas " . implode(', ', array_reverse(array_column($assignments, 'line'))) . ')';
            }
        }
        return null;
    }

    /**
     * Las asignaciones `$variable = …` que pueden llegar a una posición, de la más cercana hacia atrás: se para en la
     * primera que se ejecuta siempre antes (en el mismo bloque o en uno que envuelve la posición, sin condición delante).
     * `reason` dice por qué la variable no tiene un valor que se lea: se recorre en un foreach (como valor o como clave),
     * se modifica (`.=`, `??=`…) o se desestructura.
     *
     * @param \PhpToken[] $tokens Con los no significativos.
     * @param string $name Con su `$`.
     * @param int $from El inicio del ámbito, sin incluir (la llave de la función, o -1).
     * @param int $position La lectura.
     * @param array<int,true> $skip Las posiciones de la variable que no son del ámbito (en una vista, las de una función).
     * @return array{assignments:array<int,array{variable:int,equals:int,line:int}>,reason:?string}
     */
    public static function reachingAssignments(array $tokens, string $name, int $from, int $position, array $skip = []): array
    {
        $bound = self::foreachBound($tokens, $from, $position);
        $assignments = [];
        for ($i = $position - 1; $i > $from; $i--) {
            if (!$tokens[$i]->is(T_VARIABLE) || $tokens[$i]->text !== $name || isset($skip[$i])) {
                continue;
            }
            $line = $tokens[$i]->line;
            if (isset($bound[$i])) {
                return ['assignments' => [], 'reason' => "{$name} se recorre en un foreach (línea {$line}): su valor cambia en cada vuelta"];
            }
            $next = TokenIndex::nextSignificant($tokens, $i);
            if ($next === null) {
                continue;
            }
            if ($tokens[$next]->is([T_CONCAT_EQUAL, T_COALESCE_EQUAL, T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_MOD_EQUAL, T_POW_EQUAL, T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL, T_SR_EQUAL])) {
                return ['assignments' => [], 'reason' => "{$name} se modifica con «{$tokens[$next]->text}» (línea {$line})"];
            }
            if (!self::isChar($tokens[$next], '=')) {
                if (self::destructured($tokens, $i)) {
                    return ['assignments' => [], 'reason' => "{$name} se desestructura (línea {$line})"];
                }
                continue;
            }
            $assignments[] = ['variable' => $i, 'equals' => $next, 'line' => $line];
            if (self::always($tokens, $i, $position)) {
                break;
            }
        }
        return ['assignments' => $assignments, 'reason' => null];
    }

    /**
     * Las variables que liga la cabecera de un foreach (`as $v`, `as $k => $v`, `as [$a, $b]`) entre $from y $to.
     *
     * @param \PhpToken[] $tokens
     * @param int $from
     * @param int $to
     * @return array<int,true>
     */
    private static function foreachBound(array $tokens, int $from, int $to): array
    {
        $bound = [];
        for ($i = max(0, $from); $i < $to; $i++) {
            if (!$tokens[$i]->is(T_FOREACH)) {
                continue;
            }
            $open = TokenIndex::nextSignificant($tokens, $i);
            if ($open === null || !self::isChar($tokens[$open], '(')) {
                continue;
            }
            $close = self::forwardClose($tokens, $open);
            $as = null;
            for ($j = $open + 1; $j < $close; $j++) {
                if ($tokens[$j]->is(T_AS)) {
                    $as = $j;
                } elseif ($as !== null && $tokens[$j]->is(T_VARIABLE)) {
                    $bound[$j] = true;
                }
            }
        }
        return $bound;
    }

    /**
     * Si la variable de $position está dentro de `[…] =` o `list(…) =` (una desestructuración).
     *
     * @param \PhpToken[] $tokens
     * @param int $position
     * @return bool
     */
    private static function destructured(array $tokens, int $position): bool
    {
        $depth = 0;
        for ($i = $position - 1; $i >= 0; $i--) {
            $char = self::char($tokens[$i]);
            if ($char === ')' || $char === ']' || $char === '}') {
                $depth++;
            } elseif ($char === '(' || $char === '[' || $char === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                if ($depth > 0) {
                    $depth--;
                    continue;
                }
                if ($char !== '[' && !($char === '(' && ($before = TokenIndex::previousSignificant($tokens, $i)) !== null && $tokens[$before]->is(T_LIST))) {
                    return false;
                }
                //`$m[$x] = …` escribe en un índice: no desestructura $x.
                $owner = $char === '[' ? TokenIndex::previousSignificant($tokens, $i) : null;
                if ($owner !== null && ($tokens[$owner]->is([T_VARIABLE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) || in_array(self::char($tokens[$owner]), [']', ')', '}'], true))) {
                    return false;
                }
                $after = TokenIndex::nextSignificant($tokens, self::forwardClose($tokens, $i));
                return $after !== null && self::isChar($tokens[$after], '=');
            } elseif ($depth === 0 && ($char === ';' || $tokens[$i]->is([T_OPEN_TAG, T_CLOSE_TAG]))) {
                return false;
            }
        }
        return false;
    }

    /**
     * Si la asignación de $assignment se ejecuta siempre antes de $position: sin condición delante (`if (…)`, `else`,
     * `&&`, `?:`, `case …:`, `if (…):`), y sin cerrar entre las dos un bloque abierto antes de ella (una llave, un
     * `endif`/`endforeach`… o un `else:`), ni pasar por otro `case`.
     *
     * @param \PhpToken[] $tokens
     * @param int $assignment La variable asignada.
     * @param int $position
     * @return bool
     */
    private static function always(array $tokens, int $assignment, int $position): bool
    {
        $before = TokenIndex::previousSignificant($tokens, $assignment);
        if ($before !== null) {
            $token = $tokens[$before];
            if ($token->is([T_ELSE, T_DO, T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR, T_COALESCE]) || self::isChar($token, '?') || self::isChar($token, ':')) {
                return false;
            }
            if (self::isChar($token, ')')) {
                $open = self::backwardOpen($tokens, $before);
                $keyword = $open !== null ? TokenIndex::previousSignificant($tokens, $open) : null;
                if ($keyword !== null && $tokens[$keyword]->is([T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH])) {
                    return false;
                }
            }
        }
        $braces = 0;
        $alternative = 0;
        for ($i = $assignment + 1; $i < $position; $i++) {
            $token = $tokens[$i];
            if (self::isChar($token, '{') || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $braces++;
            } elseif (self::isChar($token, '}')) {
                $braces--;
                if ($braces < 0) {
                    return false;
                }
            } elseif ($braces > 0) {
                continue;
            } elseif ($token->is([T_IF, T_FOREACH, T_FOR, T_WHILE, T_SWITCH, T_DECLARE]) && self::alternativeHeader($tokens, $i)) {
                $alternative++;
            } elseif ($token->is([T_ENDIF, T_ENDFOREACH, T_ENDFOR, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE])) {
                if ($alternative === 0) {
                    return false;
                }
                $alternative--;
            } elseif ($alternative === 0 && ($token->is([T_CASE, T_DEFAULT]) || ($token->is(T_ELSE) && ($next = TokenIndex::nextSignificant($tokens, $i)) !== null && self::isChar($tokens[$next], ':'))
                || ($token->is(T_ELSEIF) && self::alternativeHeader($tokens, $i)))) {
                return false;
            }
        }
        return true;
    }

    /**
     * Si la palabra de $keyword abre la sintaxis alternativa: `if (…):`.
     *
     * @param \PhpToken[] $tokens
     * @param int $keyword
     * @return bool
     */
    private static function alternativeHeader(array $tokens, int $keyword): bool
    {
        $open = TokenIndex::nextSignificant($tokens, $keyword);
        if ($open === null || !self::isChar($tokens[$open], '(')) {
            return false;
        }
        $after = TokenIndex::nextSignificant($tokens, self::forwardClose($tokens, $open));
        return $after !== null && self::isChar($tokens[$after], ':');
    }

    /**
     * El cierre del `(`, `[` o `{` de $open (o el último token si no cierra).
     *
     * @param \PhpToken[] $tokens
     * @param int $open
     * @return int
     */
    private static function forwardClose(array $tokens, int $open): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $open; $i < $count; $i++) {
            $char = self::char($tokens[$i]);
            if ($char === '(' || $char === '[' || $char === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return $count - 1;
    }

    /**
     * La apertura del `)`, `]` o `}` de $close, o null.
     *
     * @param \PhpToken[] $tokens
     * @param int $close
     * @return int|null
     */
    private static function backwardOpen(array $tokens, int $close): ?int
    {
        $depth = 0;
        for ($i = $close; $i >= 0; $i--) {
            $char = self::char($tokens[$i]);
            if ($char === ')' || $char === ']' || $char === '}') {
                $depth++;
            } elseif ($char === '(' || $char === '[' || $char === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * `$this->propiedad` (o `$objeto->propiedad` con `$objeto = new Clase(...)`): la asignación `$this->propiedad = …` de esa clase.
     *
     * @param TokenIndex $index
     * @param string $file
     * @param int $position La variable.
     * @param string $name
     * @param string $text
     * @param int $line
     * @param int $depth
     * @return array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string}
     */
    private static function property(TokenIndex $index, string $file, int $position, string $name, string $text, int $line, int $depth): array
    {
        $data = $index->file($file);
        if ($data === null) {
            return self::unresolved('propiedad', $text, $file, $line, 'archivo sin indexar');
        }
        $tokens = $data['tokens'];
        $class = null;
        if ($tokens[$position]->text === '$this') {
            $class = TokenIndex::classAt($data, $position)['name'] ?? null;
        } else {
            //La última asignación `$objeto = new Clase(` antes del uso, en la función que lo contiene.
            $function = array_filter($data['functions'], fn(array $f): bool => $f['start'] < $position && $position <= $f['end']);
            $from = $function !== [] ? max(array_column($function, 'start')) : 0;
            for ($i = $position - 1; $i > $from; $i--) {
                if (!$tokens[$i]->is(T_VARIABLE) || $tokens[$i]->text !== $tokens[$position]->text) {
                    continue;
                }
                $equals = $index->next($tokens, $i);
                $new = $equals !== null ? $index->next($tokens, $equals) : null;
                $className = $new !== null ? $index->next($tokens, $new) : null;
                if ($equals !== null && self::isChar($tokens[$equals], '=') && $new !== null && $tokens[$new]->is(T_NEW) && $className !== null) {
                    $class = $tokens[$className]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                        ? self::classOf($index, $file, $className) : null;
                    break;
                }
            }
        }
        if ($class === null) {
            return self::unresolved('propiedad', $text, $file, $line, 'no se sabe de qué clase es el objeto');
        }
        $classFile = self::classFile($index, $class, $file);
        $classData = $classFile !== null ? $index->file($classFile) : null;
        if ($classFile === null || $classData === null) {
            return self::unresolved('propiedad', $text, $file, $line, 'la clase está fuera del índice');
        }
        $classTokens = $classData['tokens'];
        $found = null;
        $count = count($classTokens);
        for ($i = 0; $i < $count; $i++) {
            if ($classTokens[$i]->text !== '$this') {
                continue;
            }
            $arrow = $index->next($classTokens, $i);
            $member = $arrow !== null ? $index->next($classTokens, $arrow) : null;
            $equals = $member !== null ? $index->next($classTokens, $member) : null;
            if ($arrow !== null && $member !== null && $equals !== null && $classTokens[$arrow]->is(T_OBJECT_OPERATOR)
                && $classTokens[$member]->text === $name && self::isChar($classTokens[$equals], '=')) {
                $found = $equals;
            }
        }
        if ($found === null) {
            return self::unresolved('propiedad', $text, $file, $line, "la clase no asigna \$this->{$name}");
        }
        $assigned = self::evaluate($index, $classFile, $found + 1, self::statementEnd($classTokens, $found + 1), $depth + 1);
        $assigned['kind'] = 'propiedad';
        $assigned['text'] = $text;
        return $assigned;
    }

    /**
     * @param TokenIndex $index
     * @param string $file
     * @param int[] $callee
     * @param int[] $argumentPositions
     * @param string $text
     * @param int $line
     * @param int $depth
     * @return array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string}
     */
    private static function call(TokenIndex $index, string $file, array $callee, array $argumentPositions, string $text, int $line, int $depth): array
    {
        $data = $index->file($file);
        if ($data === null) {
            return self::unresolved('llamada', $text, $file, $line, 'archivo sin indexar');
        }
        $tokens = $data['tokens'];
        $arguments = [];
        foreach (self::splitTopLevel($tokens, $argumentPositions, ',') as $argument) {
            $arguments[] = $argument;
        }
        //new Envoltorio($valor): el valor.
        if (count($callee) === 2 && $tokens[$callee[0]]->is(T_NEW)) {
            $class = self::classOf($index, $file, $callee[1]);
            if ($class !== null && in_array($class, self::WRAPPERS, true) && isset($arguments[0])) {
                $inner = self::evaluate($index, $file, $arguments[0][0], end($arguments[0]) + 1, $depth + 1);
                $inner['text'] = $text;
                return $inner;
            }
            return self::unresolved('llamada', $text, $file, $line, 'un objeto que no se evalúa');
        }
        $name = null;
        if (count($callee) === 1 && $tokens[$callee[0]]->is(T_STRING)) {
            $name = strtolower($tokens[$callee[0]]->text);
        } elseif (count($callee) === 3 && $tokens[$callee[1]]->is(T_DOUBLE_COLON) && $tokens[$callee[2]]->is(T_STRING)) {
            $class = self::classOf($index, $file, $callee[0]);
            $name = $class !== null ? $class . '::' . $tokens[$callee[2]]->text : null;
        }
        if ($name !== null && in_array($name, self::PURE_STATIC_CALLS, true) && $arguments === [] && self::loaded(explode('::', $name)[0])) {
            return self::resolved('llamada', $text, call_user_func($name), null, $file, $line);
        }
        if ($name === null || !in_array($name, self::PURE_FUNCTIONS, true)) {
            return self::unresolved('llamada', $text, $file, $line, 'llamada que no se ejecuta al evaluar');
        }
        $values = [];
        $symbol = null;
        foreach ($arguments as $argument) {
            $value = self::evaluate($index, $file, $argument[0], end($argument) + 1, $depth + 1);
            if (!$value['resolved'] || !is_array($value['value'])) {
                return self::unresolved('llamada', $text, $file, $line, 'un argumento no se resuelve: ' . $value['text']);
            }
            $values[] = $value['value'];
            $symbol = count($arguments) === 1 ? $value['symbol'] : null;
        }
        $result = match ($name) {
            'array_merge' => array_merge(...$values),
            'array_values' => array_values($values[0] ?? []),
            default => array_values(array_unique($values[0] ?? [], SORT_REGULAR)),
        };
        return self::resolved('llamada', $text, $result, $symbol, $file, $line);
    }

    /**
     * La clase que nombra el token de una posición (self, static, parent o un nombre).
     *
     * @param TokenIndex $index
     * @param string $file
     * @param int $position
     * @return string|null
     */
    private static function classOf(TokenIndex $index, string $file, int $position): ?string
    {
        $data = $index->file($file);
        if ($data === null) {
            return null;
        }
        $name = $data['tokens'][$position]->text;
        $lower = strtolower($name);
        $current = TokenIndex::classAt($data, $position);
        if ($lower === 'self' || $lower === 'static') {
            return $current['name'] ?? null;
        }
        if ($lower === 'parent') {
            return $current['parent'] ?? null;
        }
        return TokenIndex::resolveClass($name, $data['namespace'], $data['uses']);
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $from
     * @param bool $atComma Si también acaba en una `,` de primer nivel (`const A = 1, B = 2;`).
     * @return int El índice del `;` de primer nivel (o del final).
     */
    private static function statementEnd(array $tokens, int $from, bool $atComma = false): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            $text = self::char($tokens[$i]);
            if ($text === '(' || $text === '[' || $text === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
                if ($depth < 0) {
                    return $i;
                }
            } elseif (($text === ';' || ($atComma && $text === ',')) && $depth === 0) {
                return $i;
            }
        }
        return $count;
    }

    /**
     * Las posiciones de primer nivel (fuera de paréntesis, corchetes y llaves).
     *
     * @param \PhpToken[] $tokens
     * @param int[] $positions
     * @return int[]
     */
    private static function topLevel(array $tokens, array $positions): array
    {
        $depth = 0;
        $top = [];
        foreach ($positions as $position) {
            $text = self::char($tokens[$position]);
            if ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
            }
            if ($depth === 0) {
                $top[] = $position;
            }
            if ($text === '(' || $text === '[' || $text === '{' || $tokens[$position]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            }
        }
        return $top;
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int[] $positions
     * @param string $separator
     * @return array<int,int[]>
     */
    private static function splitTopLevel(array $tokens, array $positions, string $separator): array
    {
        $top = array_flip(self::topLevel($tokens, $positions));
        $parts = [];
        $current = [];
        foreach ($positions as $position) {
            if (isset($top[$position]) && self::isChar($tokens[$position], $separator)) {
                if ($current !== []) {
                    $parts[] = $current;
                }
                $current = [];
                continue;
            }
            $current[] = $position;
        }
        if ($current !== []) {
            $parts[] = $current;
        }
        return $parts;
    }

    /**
     * El índice (dentro de $positions) del primer token de primer nivel con ese texto.
     *
     * @param \PhpToken[] $tokens
     * @param int[] $positions
     * @param string $text
     * @return int|null
     */
    private static function firstTopLevel(array $tokens, array $positions, string $text): ?int
    {
        foreach (self::topLevel($tokens, $positions) as $position) {
            if (self::isChar($tokens[$position], $text)) {
                $found = array_search($position, $positions, true);
                return is_int($found) ? $found : null;
            }
        }
        return null;
    }

    /**
     * El índice (dentro de $positions) que cierra el que abre en $openAt.
     *
     * @param \PhpToken[] $tokens
     * @param int[] $positions
     * @param int $openAt
     * @return int|null
     */
    private static function closes(array $tokens, array $positions, int $openAt): ?int
    {
        $depth = 0;
        $count = count($positions);
        for ($k = $openAt; $k < $count; $k++) {
            $text = self::char($tokens[$positions[$k]]);
            if ($text === '(' || $text === '[' || $text === '{' || $tokens[$positions[$k]]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
                if ($depth === 0) {
                    return $k;
                }
            }
        }
        return null;
    }

    /**
     * @param int[] $element
     * @param int $position
     * @return int|null La posición siguiente a $position dentro de $element.
     */
    private static function after(array $element, int $position): ?int
    {
        $key = array_search($position, $element, true);
        return is_int($key) ? ($element[$key + 1] ?? null) : null;
    }

    /**
     * Si el token es ese signo de un carácter: por id, así un trozo de cadena interpolada que es solo «(» no cuenta.
     *
     * @param \PhpToken $token
     * @param string $char
     * @return bool
     */
    private static function isChar(\PhpToken $token, string $char): bool
    {
        return $token->id === ord($char);
    }

    /**
     * El signo de un token de un carácter, o '' si es otra cosa (un trozo de cadena incluido).
     *
     * @param \PhpToken $token
     * @return string
     */
    private static function char(\PhpToken $token): string
    {
        return $token->id >= 0 && $token->id < 256 ? chr($token->id) : '';
    }

    /**
     * @param string $literal Con sus comillas.
     * @return string
     */
    private static function unquote(string $literal): string
    {
        $quote = $literal[0];
        $inner = mb_substr($literal, 1, -1);
        return $quote === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $inner) : stripcslashes($inner);
    }

    /**
     * @param string $kind
     * @param string $text
     * @param mixed $value
     * @param string|null $symbol
     * @param string $file
     * @param int $line
     * @return array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string}
     */
    private static function resolved(string $kind, string $text, mixed $value, ?string $symbol, string $file, int $line): array
    {
        return ['kind' => $kind, 'text' => $text, 'resolved' => true, 'value' => $value, 'symbol' => $symbol, 'at' => ['file' => $file, 'line' => $line], 'reason' => null];
    }

    /**
     * @param string $kind
     * @param string $text
     * @param string $file
     * @param int $line
     * @param string $reason
     * @return array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string}
     */
    private static function unresolved(string $kind, string $text, string $file, int $line, string $reason): array
    {
        return ['kind' => $kind, 'text' => $text, 'resolved' => false, 'value' => null, 'symbol' => null, 'at' => ['file' => $file, 'line' => $line], 'reason' => $reason];
    }
}
