<?php

/**
 * RouteDeclarations.php
 */

namespace PiecesPHP\Core\Atlas;

use PiecesPHP\Core\Roles;

/**
 * RouteDeclarations - Une cada ruta registrada con su `new Route(` en el código (ADR 0091, R1).
 *
 * Tres vías, en este orden: por el nombre evaluado; por el controlador evaluado; por el método del controlador y el
 * final literal del patrón. Toda unión se verifica por valor: los roles de la declaración, evaluados y filtrados con
 * Roles::roleExists() como hace register_route(), tienen que ser los registrados. La unión por nombre exacto vale sin
 * esa verificación solo si los roles no se pudieron evaluar (y lo dice); una por las otras vías, nunca.
 *
 * La constante de los roles se verifica además por SÍMBOLO (R2b): tiene que ser la única que los tokens de la
 * declaración nombran, siguiendo sus variables y `$this->propiedad`; otra con el mismo valor deja la unión sin verificar.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class RouteDeclarations
{
    /**
     * @var array<string,array{file:string,line:int,class:?string,via:string,verified:bool,roles:array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string},declaredRoles:bool,symbolVerified:?bool,symbolNote:?string}>
     */
    private array $located = [];

    /**
     * @var array<string,string> nombre => motivo
     */
    private array $notLocated = [];

    /**
     * @var array<string,array<string,mixed>>
     */
    private array $registry;

    /**
     * @var self|null
     */
    private static ?self $instance = null;

    private function __construct()
    {
        $registry = get_routes();
        $this->registry = is_array($registry) ? $registry : [];
        $index = TokenIndex::get();
        $claimed = [];
        $mismatched = [];
        foreach ($index->routes() as $declaration) {
            $result = $this->join($index, $declaration);
            if ($result === null) {
                continue;
            }
            [$name, $entry] = $result;
            if ($entry === null) {
                $claimed[$name] ??= 'la declaración de ' . $declaration['file'] . ':' . $declaration['line'] . ' no cuadra por valor con la registrada';
                $mismatched[$name] = $declaration['file'] . ':' . $declaration['line'];
                continue;
            }
            if (isset($this->located[$name])) {
                $this->notLocated[$name] = 'dos declaraciones la reclaman: ' . $this->located[$name]['file'] . ':' . $this->located[$name]['line'] . ' y ' . $entry['file'] . ':' . $entry['line'];
                continue;
            }
            $this->located[$name] = $entry;
        }
        //Una que cuadra junto a otra que la reclama sin cuadrar: no se sabe cuál registra la ruta.
        foreach ($mismatched as $name => $at) {
            if (isset($this->located[$name])) {
                $this->notLocated[$name] = 'dos declaraciones la reclaman: ' . $this->located[$name]['file'] . ':' . $this->located[$name]['line'] . ' (cuadra) y ' . $at . ' (no cuadra por valor)';
            }
        }
        foreach ($this->notLocated as $name => $reason) {
            unset($this->located[$name]);
        }
        foreach (array_keys($this->registry) as $name) {
            if (!isset($this->located[$name]) && !isset($this->notLocated[$name])) {
                $this->notLocated[$name] = $claimed[$name] ?? 'ninguna declaración new Route( la produce de forma única';
            }
        }
        ksort($this->notLocated);
    }

    /**
     * @return self
     */
    public static function get(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * @return void
     */
    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * La declaración unida de una ruta, o null.
     *
     * @param string $name
     * @return array{file:string,line:int,class:?string,via:string,verified:bool,roles:array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string},declaredRoles:bool,symbolVerified:?bool,symbolNote:?string}|null
     */
    public function located(string $name): ?array
    {
        return $this->located[$name] ?? null;
    }

    /**
     * @return array<string,array{file:string,line:int,class:?string,via:string,verified:bool,roles:array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string},declaredRoles:bool,symbolVerified:?bool,symbolNote:?string}>
     */
    public function allLocated(): array
    {
        return $this->located;
    }

    /**
     * @return array<string,string> nombre => por qué no se localizó
     */
    public function notLocated(): array
    {
        return $this->notLocated;
    }

    /**
     * La cobertura: N de M localizadas; K con roles resueltos; J sin roles declarados; X no localizadas.
     *
     * @return array{located:int,total:int,resolvedRoles:int,withoutRoles:int,notLocated:string[]}
     */
    public function coverage(): array
    {
        $resolved = count(array_filter($this->located, fn(array $e): bool => $e['declaredRoles'] && $e['roles']['resolved']));
        $without = count(array_filter($this->located, fn(array $e): bool => !$e['declaredRoles']));
        return ['located' => count($this->located), 'total' => count($this->registry), 'resolvedRoles' => $resolved, 'withoutRoles' => $without, 'notLocated' => array_keys($this->notLocated)];
    }

    /**
     * Los roles de una lista evaluada, filtrados como register_route() (AppHelpers.php, Roles::roleExists) y ordenados.
     *
     * @param mixed $value
     * @return int[]|null null si no es una lista de códigos.
     */
    public static function filteredRoles(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $codes = [];
        foreach ($value as $role) {
            if (!is_int($role) && !(is_string($role) && ctype_digit($role))) {
                return null;
            }
            if (Roles::roleExists((int) $role)) {
                $codes[] = (int) $role;
            }
        }
        $codes = array_values(array_unique($codes));
        sort($codes);
        return $codes;
    }

    /**
     * Une una declaración: [nombre, entrada] si cuadra; [nombre, null] si se unió pero no cuadra por valor; null si no
     * se pudo unir con ninguna ruta.
     *
     * @param TokenIndex $index
     * @param array{file:string,line:int,class:?string,arguments:array<string,array{start:int,end:int}>} $declaration
     * @return array{0:string,1:array{file:string,line:int,class:?string,via:string,verified:bool,roles:array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string},declaredRoles:bool,symbolVerified:?bool,symbolNote:?string}|null}|null
     */
    private function join(TokenIndex $index, array $declaration): ?array
    {
        $file = $declaration['file'];
        $arguments = $declaration['arguments'];
        $evaluate = fn(string $argument): ?array => isset($arguments[$argument])
            ? Expression::evaluate($index, $file, $arguments[$argument]['start'], $arguments[$argument]['end']) : null;

        $declaredRoles = isset($arguments['rolesAllowed']);
        $roles = $evaluate('rolesAllowed') ?? ['kind' => 'sin', 'text' => '', 'resolved' => true, 'value' => [], 'symbol' => null, 'at' => ['file' => $file, 'line' => $declaration['line']], 'reason' => null];

        $candidates = [];
        $via = '';
        $name = $evaluate('name');
        if ($name !== null && $name['resolved'] && is_string($name['value']) && isset($this->registry[$name['value']])) {
            $candidates = [$name['value']];
            $via = 'nombre';
        }
        $controllerClass = null;
        if ($candidates === []) {
            $controller = $evaluate('controller');
            if ($controller !== null && $controller['resolved'] && is_string($controller['value'])) {
                $candidates = array_keys(array_filter($this->registry, fn(array $route): bool => ($route['controller'] ?? null) === $controller['value']));
                $via = 'controlador';
                $controllerClass = (string) preg_replace('/:{1,2}[^:]+$/', '', $controller['value']);
            }
        }
        if ($candidates === [] || count($candidates) > 1) {
            $byPattern = $this->byPattern($index, $file, $arguments, $candidates, $controllerClass);
            if ($byPattern !== null) {
                $candidates = [$byPattern];
                $via = 'patrón y método';
            }
        }
        if (count($candidates) !== 1) {
            return null;
        }
        $routeName = $candidates[0];
        $registered = self::filteredRoles($this->registry[$routeName]['roles_allowed'] ?? []);
        $verified = false;
        if ($roles['resolved']) {
            $evaluated = self::filteredRoles($roles['value']);
            if ($evaluated === null || $evaluated !== $registered) {
                return [$routeName, null];
            }
            $verified = true;
        } elseif ($via !== 'nombre') {
            return [$routeName, null];
        }
        $symbolCheck = isset($arguments['rolesAllowed']) ? self::checkSymbol($index, $file, $arguments['rolesAllowed'], $roles) : ['roles' => $roles, 'verified' => null, 'note' => null];
        return [$routeName, [
            'file' => $file,
            'line' => $declaration['line'],
            'class' => $declaration['class'],
            'via' => $via,
            'verified' => $verified,
            'roles' => $symbolCheck['roles'],
            'declaredRoles' => $declaredRoles,
            'symbolVerified' => $symbolCheck['verified'],
            'symbolNote' => $symbolCheck['note'],
        ]];
    }

    /**
     * La verificación por símbolo: la constante que da la evaluación tiene que ser la única que los tokens del argumento
     * nombran. Si no lo es, el símbolo y su sitio se retiran (no se manda a editar otra constante) y queda el motivo.
     *
     * @param TokenIndex $index
     * @param string $file
     * @param array{start:int,end:int} $argument El tramo de rolesAllowed.
     * @param array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string} $roles
     * @return array{roles:array{kind:string,text:string,resolved:bool,value:mixed,symbol:?string,at:array{file:string,line:int},reason:?string},verified:?bool,note:?string}
     */
    private static function checkSymbol(TokenIndex $index, string $file, array $argument, array $roles): array
    {
        $claimed = $roles['symbol'];
        if ($claimed === null) {
            return ['roles' => $roles, 'verified' => null, 'note' => null];
        }
        $named = [];
        foreach (self::namedConstants($index, $file, $argument['start'], $argument['end'], 0) as $written) {
            $named[self::declaringConstant($index, $written)] = true;
        }
        $named = array_keys($named);
        if ($named === [$claimed]) {
            return ['roles' => $roles, 'verified' => true, 'note' => null];
        }
        $note = match (true) {
            $named === [] => "la evaluación da {$claimed}, pero los tokens de la declaración no nombran ninguna constante",
            !in_array($claimed, $named, true) => "la evaluación da {$claimed}, pero la declaración nombra " . implode(', ', $named) . ' (pueden valer lo mismo: no se sabe cuál editar)',
            default => "la evaluación da {$claimed}, pero la declaración nombra varias constantes: " . implode(', ', $named),
        };
        $data = $index->file($file);
        $first = $data !== null ? TokenIndex::nextSignificant($data['tokens'], $argument['start'] - 1) : null;
        $roles['symbol'] = null;
        $roles['at'] = ['file' => $file, 'line' => $first !== null && $data !== null ? $data['tokens'][$first]->line : $roles['at']['line']];
        return ['roles' => $roles, 'verified' => false, 'note' => $note];
    }

    /**
     * Las constantes `Clase::NOMBRE` que nombra un tramo de tokens, tal como se escribieron (resueltas con namespace,
     * `use`, self, static y parent), siguiendo la última asignación de cada variable y de cada `$this->propiedad`.
     *
     * @param TokenIndex $index
     * @param string $file
     * @param int $start
     * @param int $end Excluido.
     * @param int $depth
     * @return string[]
     */
    private static function namedConstants(TokenIndex $index, string $file, int $start, int $end, int $depth): array
    {
        $data = $index->file($file);
        if ($data === null || $depth > Expression::MAX_DEPTH) {
            return [];
        }
        $tokens = $data['tokens'];
        $found = [];
        for ($i = $start; $i < $end; $i++) {
            $token = $tokens[$i];
            if ($token->is(T_DOUBLE_COLON)) {
                $left = TokenIndex::previousSignificant($tokens, $i);
                $right = TokenIndex::nextSignificant($tokens, $i);
                $after = $right !== null ? TokenIndex::nextSignificant($tokens, $right) : null;
                if ($left === null || $right === null || !$tokens[$right]->is(T_STRING) || strtolower($tokens[$right]->text) === 'class'
                    || ($after !== null && $tokens[$after]->text === '(') || !$tokens[$left]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC])) {
                    continue;
                }
                $class = self::writtenClass($data, $left);
                if ($class !== null) {
                    $found[] = $class . '::' . $tokens[$right]->text;
                }
                continue;
            }
            if (!$token->is(T_VARIABLE)) {
                continue;
            }
            $previous = TokenIndex::previousSignificant($tokens, $i);
            $next = TokenIndex::nextSignificant($tokens, $i);
            if ($previous !== null && $tokens[$previous]->is(T_DOUBLE_COLON)) {
                continue;
            }
            $assigned = null;
            if ($token->text === '$this') {
                $member = $next !== null && $tokens[$next]->is(T_OBJECT_OPERATOR) ? TokenIndex::nextSignificant($tokens, $next) : null;
                if ($member !== null && $tokens[$member]->is(T_STRING)) {
                    $assigned = self::propertyAssignment($data, $i, $tokens[$member]->text);
                }
            } elseif ($next === null || !$tokens[$next]->is(T_OBJECT_OPERATOR)) {
                $assigned = self::variableAssignment($data, $i);
            }
            if ($assigned !== null) {
                array_push($found, ...self::namedConstants($index, $file, $assigned, self::statementEnd($tokens, $assigned), $depth + 1));
            }
        }
        return $found;
    }

    /**
     * La clase escrita a la izquierda de `::`, como la resuelve PHP en ese archivo.
     *
     * @param array{tokens:\PhpToken[],namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>} $data
     * @param int $position
     * @return string|null
     */
    private static function writtenClass(array $data, int $position): ?string
    {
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
     * La constante que declara de verdad la escrita: ella misma si el índice la tiene; si no, la heredada, por reflexión
     * y solo de una clase ya cargada (no se autocarga un nombre leído).
     *
     * @param TokenIndex $index
     * @param string $written
     * @return string
     */
    private static function declaringConstant(TokenIndex $index, string $written): string
    {
        if ($index->constant($written) !== null) {
            return $written;
        }
        [$class, $name] = explode('::', $written, 2);
        if (!class_exists($class, false) && !interface_exists($class, false) && !enum_exists($class, false)) {
            return $written;
        }
        try {
            return (new \ReflectionClassConstant($class, $name))->getDeclaringClass()->getName() . '::' . $name;
        } catch (\ReflectionException) {
            return $written;
        }
    }

    /**
     * El primer token del valor de la última asignación `$variable =` antes de $position, en la función que la contiene
     * o en las que la envuelven; null si no hay.
     *
     * @param array{tokens:\PhpToken[],functions:array<int,array{start:int,end:int}>} $data
     * @param int $position
     * @return int|null
     */
    private static function variableAssignment(array $data, int $position): ?int
    {
        $tokens = $data['tokens'];
        $name = $tokens[$position]->text;
        $enclosing = array_filter($data['functions'], fn(array $f): bool => $f['start'] < $position && $position <= $f['end']);
        usort($enclosing, fn(array $a, array $b): int => $b['start'] <=> $a['start']);
        foreach ($enclosing as $function) {
            for ($i = $position - 1; $i > $function['start']; $i--) {
                if (!$tokens[$i]->is(T_VARIABLE) || $tokens[$i]->text !== $name) {
                    continue;
                }
                $equals = TokenIndex::nextSignificant($tokens, $i);
                if ($equals !== null && $tokens[$equals]->text === '=') {
                    return $equals + 1;
                }
            }
        }
        return null;
    }

    /**
     * El primer token del valor de la última asignación `$this->propiedad =` de la clase que contiene $position, en
     * este archivo; null si no hay.
     *
     * @param array{tokens:\PhpToken[],classes:array<int,array{name:string,start:int,end:int,parent:?string}>} $data
     * @param int $position
     * @param string $property
     * @return int|null
     */
    private static function propertyAssignment(array $data, int $position, string $property): ?int
    {
        $tokens = $data['tokens'];
        $class = TokenIndex::classAt($data, $position);
        if ($class === null) {
            return null;
        }
        $found = null;
        for ($i = $class['start']; $i < $class['end']; $i++) {
            if ($tokens[$i]->text !== '$this') {
                continue;
            }
            $arrow = TokenIndex::nextSignificant($tokens, $i);
            $member = $arrow !== null ? TokenIndex::nextSignificant($tokens, $arrow) : null;
            $equals = $member !== null ? TokenIndex::nextSignificant($tokens, $member) : null;
            if ($arrow !== null && $member !== null && $equals !== null && $tokens[$arrow]->is(T_OBJECT_OPERATOR)
                && $tokens[$member]->text === $property && $tokens[$equals]->text === '=') {
                $found = $equals + 1;
            }
        }
        return $found;
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $from
     * @return int El índice del `;` (o del cierre) de primer nivel que termina la sentencia.
     */
    private static function statementEnd(array $tokens, int $from): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($text === '(' || $text === '[' || $text === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
                if ($depth < 0) {
                    return $i;
                }
            } elseif (($text === ';' || $text === ',') && $depth === 0) {
                return $i;
            }
        }
        return $count;
    }

    /**
     * Por el método del controlador y el final literal del patrón, entre los candidatos (o entre todas si no hay).
     *
     * @param TokenIndex $index
     * @param string $file
     * @param array<string,array{start:int,end:int}> $arguments
     * @param string[] $candidates
     * @param string|null $controllerClass Si el controlador se evaluó, solo rutas de esa clase.
     * @return string|null
     */
    private function byPattern(TokenIndex $index, string $file, array $arguments, array $candidates, ?string $controllerClass): ?string
    {
        $data = $index->file($file);
        if ($data === null || !isset($arguments['route'], $arguments['controller'])) {
            return null;
        }
        $raw = function (string $argument) use ($data, $arguments): string {
            $text = '';
            for ($i = $arguments[$argument]['start']; $i < $arguments[$argument]['end']; $i++) {
                $text .= $data['tokens'][$i]->text;
            }
            return trim($text);
        };
        $pattern = $raw('route');
        //El final literal: lo que queda tras la última interpolación o variable, sin comillas.
        if (preg_match('/([^}\'"$.]*)[\'"]\s*$/', $pattern, $match) !== 1 || trim($match[1]) === '') {
            return null;
        }
        $suffix = $match[1];
        if (preg_match('/:{1,2}(\w+)[\'"]\s*$/', $raw('controller'), $method) !== 1) {
            return null;
        }
        $httpMethod = null;
        if (isset($arguments['method'])) {
            $evaluated = Expression::evaluate($index, $file, $arguments['method']['start'], $arguments['method']['end']);
            $httpMethod = $evaluated['resolved'] && is_string($evaluated['value']) ? strtoupper($evaluated['value']) : null;
        }
        $pool = $candidates !== [] ? array_intersect_key($this->registry, array_flip($candidates)) : $this->registry;
        $found = [];
        foreach ($pool as $name => $route) {
            $controller = $route['controller'] ?? null;
            $routePattern = $route['route'] ?? null;
            if (!is_string($controller) || !is_string($routePattern)) {
                continue;
            }
            if (!str_ends_with($routePattern, $suffix) || preg_match('/:{1,2}' . preg_quote($method[1], '/') . '$/', $controller) !== 1) {
                continue;
            }
            if ($controllerClass !== null && preg_replace('/:{1,2}[^:]+$/', '', $controller) !== $controllerClass) {
                continue;
            }
            $registeredMethod = $route['method'] ?? null;
            $registeredMethod = is_array($registeredMethod) ? strtoupper(implode('|', $registeredMethod)) : strtoupper((string) $registeredMethod);
            if ($httpMethod !== null && $registeredMethod !== $httpMethod) {
                continue;
            }
            $found[] = (string) $name;
        }
        return count($found) === 1 ? $found[0] : null;
    }
}
