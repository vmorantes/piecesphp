<?php

/**
 * JsTexts.php
 */

namespace PiecesPHP\Core\Atlas;

use Terminal\Shell;

/**
 * JsTexts - Los textos del JS para el mapa del código (ADR 0091, R5): qué pide cada `_i18n(grupo, clave)` y qué
 * diccionarios registra el JS propio, cada uno con su archivo:línea. Lanza `node/js-texts.cjs`, que ANALIZA el JS con el
 * parser de TypeScript de `node_modules` de la raíz del repositorio (no ejecuta el JS del árbol), y valida su JSON.
 *
 * API:
 *  - scan(?string $src = null, string $node = 'node', ?string $typescript = null, float $timeout = self::TIMEOUT,
 *    ?string $script = null, array $roots = self::ROOTS): array. `$src` es la carpeta src/ (por omisión, la de la app);
 *    `$typescript`, la carpeta del paquete (por omisión `<raíz>/node_modules/typescript`); `$roots`, las carpetas que se
 *    recorren, que el escáner recibe por argv (sin ninguna, NO APLICA). `$node`, `$typescript`, `$timeout`, `$script` y
 *    `$roots` se inyectan en las pruebas. Nunca lanza: devuelve
 *    - status: STATUS_APPLIES; STATUS_NOT_APPLICABLE (sin proc_open, sin node o sin typescript: `reason` dice cuál), o
 *      STATUS_ERROR (el escáner pasó el tope, salió con error o su JSON no es válido: `reason`). Lo que no es
 *      STATUS_APPLIES trae las listas vacías.
 *    - universe: {count, files: [ruta], excluded: [{file, reason}]}; las rutas, relativas a src/.
 *    - requests: [{file, line, group, key, precision, groupVia, groupAt, wrapperAt, reason}]; `precision` en PRECISIONS.
 *      `groupVia`: literal, variable, llamada o «llamada y variable». Por un envoltorio (`const t = (x) => _i18n('g', x)`)
 *      hay una petición por cada llamada a `t()`, en su archivo:línea, y `wrapperAt` es el del `_i18n`.
 *    - entries: [{file, line, lang, group, key, value, form, via}]; `form` en FORMS; `value` es null si no es un literal
 *      (un objeto como semantic_form).
 *    - duplicates: [{lang, group, key, sites: ['archivo:línea'], values}]: la misma clave registrada más de una vez.
 *    - serverGroups: [{file, line, group, precision, groupVia, wrapperAt, reason}]: los grupos que el JS pide al servidor
 *      con registerDynamicLocalizationMessages(); sus claves viven en PHP.
 *    - notSeen: [{file, line, what, reason}]; counts: {requests: {precisión: n}, entries: {forma: {idioma: n}}};
 *      versions: {node, typescript}; ms (lo que tardó el escáner, medido por él).
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class JsTexts
{
    const STATUS_APPLIES = 'aplica';
    const STATUS_NOT_APPLICABLE = 'NO APLICA';
    const STATUS_ERROR = 'error';

    const EXACT = 'exacta';
    const WRAPPER = 'por envoltorio';
    const GROUP_DYNAMIC = 'grupo dinámico';
    const KEY_DYNAMIC = 'clave dinámica';
    const DYNAMIC = 'dinámica';

    const PRECISIONS = [self::EXACT, self::WRAPPER, self::GROUP_DYNAMIC, self::KEY_DYNAMIC, self::DYNAMIC];

    const FORM_STATIC = 'translations';
    const FORM_LOOP = 'registro por bucle';
    const FORM_ASSIGN = 'asignación';

    const FORMS = [self::FORM_STATIC, self::FORM_LOOP, self::FORM_ASSIGN];

    const PRECISION = 'R5 (JS): el JS propio de src (statics/core/js, statics/core/own-plugins y app/classes/**/Statics/js, sin *.min.js ni lo que compila gulp ts-vendor) leído con el parser de TypeScript, sin ejecutarlo. Una petición es «exacta» si grupo y clave son literales o una variable del mismo archivo con un único valor literal; «por envoltorio» si salen de las llamadas a una función del mismo archivo que pasa su parámetro a _i18n (un nivel); «grupo dinámico», «clave dinámica» o «dinámica» si no. Los diccionarios: translations/<idioma>.js, las asignaciones a pcsphpGlobals.messages con objeto literal y los bucles for…in sobre un objeto literal local; el grupo de un parámetro se resuelve por las llamadas del mismo archivo. Lo que llega del servidor en ejecución (registerDynamicLocalizationMessages) solo se ve como grupo pedido.';

    /**
     * Segundos que puede tardar el escáner (mide ~1 s sobre el árbol).
     */
    const TIMEOUT = 60.0;

    const SCRIPT = __DIR__ . '/node/js-texts.cjs';

    /**
     * Las carpetas que recorre el escáner, relativas a src/: su única fuente; se le pasan por argv. Las mira también la
     * huella de Atlas::jsTexts().
     */
    const ROOTS = ['statics/core/js', 'statics/core/own-plugins', 'app/classes'];

    /**
     * @param string|null $src
     * @param string $node
     * @param string|null $typescript
     * @param float $timeout
     * @param string|null $script
     * @param string[] $roots
     * @return array<string,mixed>
     */
    public static function scan(?string $src = null, string $node = 'node', ?string $typescript = null, float $timeout = self::TIMEOUT, ?string $script = null, array $roots = self::ROOTS): array
    {
        $src = rtrim(str_replace('\\', '/', $src ?? basepath('')), '/');
        $typescript = $typescript ?? dirname($src) . '/node_modules/typescript';
        $script = $script ?? self::SCRIPT;

        if (!Shell::available('proc_open')) {
            return self::result(self::STATUS_NOT_APPLICABLE, Shell::reason('proc_open'));
        }
        $binary = self::findBinary($node);
        if ($binary === null) {
            return self::result(self::STATUS_NOT_APPLICABLE, "no se encuentra «{$node}» (Node.js) en el PATH ni como ejecutable");
        }
        if (!is_file($typescript . '/package.json')) {
            return self::result(self::STATUS_NOT_APPLICABLE, "no hay typescript en {$typescript}");
        }
        if (!is_file($script)) {
            return self::result(self::STATUS_ERROR, "no existe el escáner {$script}");
        }

        $run = self::run(array_merge([$binary, $script, $src, $typescript], array_values($roots)), $timeout);
        if ($run['error'] !== null) {
            return self::result(self::STATUS_ERROR, $run['error']);
        }
        $data = json_decode($run['stdout'], true);
        if (!is_array($data)) {
            return self::result(self::STATUS_ERROR, 'el escáner no devolvió JSON: ' . mb_substr(trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']), 0, 300));
        }
        if (($data['status'] ?? null) === 'no-aplica') {
            return self::result(self::STATUS_NOT_APPLICABLE, is_string($data['reason'] ?? null) ? $data['reason'] : 'el escáner no aplica');
        }
        $invalid = self::invalid($data);
        if ($invalid !== null) {
            return self::result(self::STATUS_ERROR, 'JSON del escáner no válido: ' . $invalid);
        }

        $counts = ['requests' => array_fill_keys(self::PRECISIONS, 0), 'entries' => []];
        foreach ($data['requests'] as $request) {
            $counts['requests'][$request['precision']]++;
        }
        foreach ($data['entries'] as $entry) {
            $counts['entries'][$entry['form']][$entry['lang']] = ($counts['entries'][$entry['form']][$entry['lang']] ?? 0) + 1;
        }

        return [
            'status' => self::STATUS_APPLIES,
            'reason' => null,
            'precision' => self::PRECISION,
            'universe' => ['count' => count($data['universe']['files']), 'files' => $data['universe']['files'], 'excluded' => $data['universe']['excluded']],
            'requests' => $data['requests'],
            'entries' => $data['entries'],
            'duplicates' => $data['duplicates'],
            'serverGroups' => $data['serverGroups'],
            'notSeen' => $data['notSeen'],
            'counts' => $counts,
            'versions' => $data['versions'],
            'ms' => $data['ms'],
        ];
    }

    /**
     * @param string $status
     * @param string $reason
     * @return array<string,mixed>
     */
    private static function result(string $status, string $reason): array
    {
        return [
            'status' => $status,
            'reason' => $reason,
            'precision' => self::PRECISION,
            'universe' => ['count' => 0, 'files' => [], 'excluded' => []],
            'requests' => [],
            'entries' => [],
            'duplicates' => [],
            'serverGroups' => [],
            'notSeen' => [],
            'counts' => ['requests' => array_fill_keys(self::PRECISIONS, 0), 'entries' => []],
            'versions' => null,
            'ms' => null,
        ];
    }

    /**
     * La ruta del ejecutable: tal cual si lleva barra, o buscado en el PATH.
     *
     * @param string $node
     * @return string|null
     */
    private static function findBinary(string $node): ?string
    {
        if ($node === '') {
            return null;
        }
        if (str_contains($node, '/')) {
            return is_file($node) && is_executable($node) ? $node : null;
        }
        foreach (explode(\PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $candidate = rtrim($dir, '/') . '/' . $node;
            if ($dir !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Lanza el proceso sin shell, lee sus dos salidas a la vez y lo mata si pasa del tope.
     *
     * @param list<string> $command
     * @param float $timeout
     * @return array{stdout:string,stderr:string,error:?string}
     */
    private static function run(array $command, float $timeout): array
    {
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return ['stdout' => '', 'stderr' => '', 'error' => 'proc_open() no pudo lanzar ' . $command[0]];
        }
        //RETORNO-IGNORADO: el escáner no lee la entrada; cerrarla solo le avisa del fin.
        fclose($pipes[0]);
        //RETORNO-IGNORADO: sin bloqueo, para leer las dos tuberías con stream_select() sin atascarse en una.
        stream_set_blocking($pipes[1], false);
        //RETORNO-IGNORADO: ídem, la del error.
        stream_set_blocking($pipes[2], false);

        $output = [1 => '', 2 => ''];
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $deadline = microtime(true) + $timeout;
        $timedOut = false;
        $failed = false;
        while ($open !== []) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                $timedOut = true;
                break;
            }
            $read = array_values($open);
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, (int) floor($left), (int) (($left - floor($left)) * 1000000));
            if ($ready === false) {
                //Salir sin matarlo dejaría a proc_close() esperando sin tope.
                $failed = true;
                break;
            }
            foreach ($open as $index => $pipe) {
                $chunk = fread($pipe, 65536);
                if (is_string($chunk) && $chunk !== '') {
                    $output[$index] .= $chunk;
                }
                if (feof($pipe)) {
                    unset($open[$index]);
                }
            }
        }
        if ($timedOut || $failed) {
            //RETORNO-IGNORADO: matar es lo que toca; si ya había terminado, proc_close() lo recoge igual.
            proc_terminate($process, 9);
        }
        foreach ([1, 2] as $index) {
            //RETORNO-IGNORADO: cerrar la tubería ya leída no cambia el resultado; decide proc_close().
            fclose($pipes[$index]);
        }
        $status = proc_close($process);
        if ($timedOut) {
            return ['stdout' => '', 'stderr' => '', 'error' => 'el escáner pasó el tope de ' . $timeout . ' s y se mató'];
        }
        if ($failed) {
            return ['stdout' => '', 'stderr' => '', 'error' => 'stream_select() falló leyendo al escáner: se mató'];
        }
        if ($status !== 0) {
            return ['stdout' => $output[1], 'stderr' => $output[2], 'error' => "el escáner salió con {$status}: " . mb_substr(trim($output[2]), 0, 300)];
        }
        return ['stdout' => $output[1], 'stderr' => $output[2], 'error' => null];
    }

    /**
     * Qué falla en la forma del JSON, o null si vale.
     *
     * @param array<mixed> $data
     * @return string|null
     */
    private static function invalid(array $data): ?string
    {
        if (($data['status'] ?? null) !== 'aplica') {
            return 'status';
        }
        foreach (['requests', 'entries', 'duplicates', 'serverGroups', 'notSeen'] as $list) {
            if (!isset($data[$list]) || !is_array($data[$list]) || !array_is_list($data[$list])) {
                return $list;
            }
        }
        if (!is_array($data['universe'] ?? null) || !is_array($data['universe']['files'] ?? null) || !is_array($data['universe']['excluded'] ?? null)) {
            return 'universe';
        }
        if (!is_array($data['versions'] ?? null) || !is_int($data['ms'] ?? null)) {
            return 'versions o ms';
        }
        foreach ($data['requests'] as $index => $request) {
            if (!self::isSite($request) || !in_array($request['precision'] ?? null, self::PRECISIONS, true) || !self::isNullableString($request['group'] ?? null) || !self::isNullableString($request['key'] ?? null)) {
                return "requests[{$index}]";
            }
            $resolvedGroup = in_array($request['precision'], [self::EXACT, self::WRAPPER, self::KEY_DYNAMIC], true);
            $resolvedKey = in_array($request['precision'], [self::EXACT, self::WRAPPER, self::GROUP_DYNAMIC], true);
            if ($resolvedGroup !== is_string($request['group']) || $resolvedKey !== is_string($request['key'])) {
                return "requests[{$index}]: la precisión no casa con lo resuelto";
            }
        }
        foreach ($data['entries'] as $index => $entry) {
            if (!self::isSite($entry) || !in_array($entry['form'] ?? null, self::FORMS, true) || !is_string($entry['lang'] ?? null) || !is_string($entry['group'] ?? null) || !is_string($entry['key'] ?? null) || !self::isNullableString($entry['value'] ?? null)) {
                return "entries[{$index}]";
            }
        }
        foreach (['serverGroups', 'notSeen'] as $list) {
            foreach ($data[$list] as $index => $item) {
                if (!self::isSite($item)) {
                    return "{$list}[{$index}]";
                }
            }
        }
        foreach ($data['universe']['files'] as $file) {
            if (!is_string($file)) {
                return 'universe.files';
            }
        }
        return null;
    }

    /**
     * Si un elemento del JSON lleva archivo y línea.
     *
     * @param mixed $item
     * @return bool
     */
    private static function isSite(mixed $item): bool
    {
        return is_array($item) && is_string($item['file'] ?? null) && is_int($item['line'] ?? null);
    }

    /**
     * @param mixed $value
     * @return bool
     */
    private static function isNullableString(mixed $value): bool
    {
        return $value === null || is_string($value);
    }
}
