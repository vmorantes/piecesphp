<?php

//Los filtros de las listas del sitio público: el contrato, la ruta de datos, la primera página desde la dirección, las
//opciones, el JavaScript y el mismo veredicto en la importación y en CHECK.html; y SiteContract::requireList().
//@areas nucleo

use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteLists;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\PublicSite\SiteSearch;
use PiecesPHP\PublicSite\SiteSearchIndex;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/public-site-filters', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteFilters] Los filtros de las listas y la dirección de la página\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
        return $condition;
    };
    $dump = fn (mixed $value): string => (string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);

    $kit = basepath('app/classes/PiecesPHP/PublicSite/kit/pcs');
    $checkJs = (string) @file_get_contents("{$kit}/check.js");
    $listsJs = (string) @file_get_contents("{$kit}/pcs-lists.js");
    $pcsJs = (string) @file_get_contents("{$kit}/pcs.js");
    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-filters-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-filters';

    //Un guion de node que recibe $input por la entrada estándar (variable a) y escribe JSON.
    $node = function (string $script, array $input): mixed {
        $process = proc_open('node -e ' . escapeshellarg('let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s);' . $script . '})'), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con ese texto.
        fwrite($pipes[0], (string) json_encode($input, \JSON_UNESCAPED_UNICODE));
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con ese texto.
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con ese texto.
        fclose($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con ese texto.
        fclose($pipes[2]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con ese texto.
        proc_close($process);
        return json_decode($output, true) ?? $output;
    };

    $page = fn (string $body): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n";
    $makePackage = function (string $name, string $body, int $format = 4) use ($root, $page, $site): string {
        $folder = "{$root}/{$name}";
        SiteImporter::write("{$folder}/site/index.html", $page($body));
        SiteImporter::write("{$folder}/pcs.json", (string) json_encode(['name' => $site, 'formatVersion' => $format, 'files' => new \stdClass()]));
        foreach (DesignerKit::dataScripts() as $relative => $content) {
            SiteImporter::write("{$folder}/site/{$relative}", $content);
        }
        return $folder;
    };
    $phpProblems = fn (string $folder): array => (new SiteImporter($folder, $site, "{$root}/view", "{$root}/statics", "{$root}/backups"))->check();
    $jsProblems = function (string $folder, string $source) use ($node): mixed {
        $files = [];
        foreach (PublicSite::filesIn("{$folder}/site") as $relative) {
            $files["site/{$relative}"] = ['text' => (string) file_get_contents("{$folder}/site/{$relative}")];
        }
        return $node('const m={exports:{}};new Function("module",a.check)(m);process.stdout.write(JSON.stringify(m.exports.run(a.files,a.rules).problems))', ['check' => $source, 'files' => $files, 'rules' => MarkRules::rules()]);
    };
    //Los problemas de la página, enteros (nivel, línea, texto y qué hacer) y en orden: iguales en las dos puertas.
    $said = function (mixed $problems): array {
        $found = [];
        foreach (is_array($problems) ? $problems : [['level' => 'error', 'file' => 'site/index.html', 'line' => 0, 'message' => (string) $problems, 'fix' => '']] as $problem) {
            if ($problem['file'] === 'site/index.html') {
                $found[] = "{$problem['level']}:{$problem['line']} {$problem['message']} | {$problem['fix']}";
            }
        }
        sort($found);
        return $found;
    };

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = SiteContract::swapForTesting(null);
    $previousGet = $_GET;
    try {
        //─── Doce filas: el tipo se alterna (a, b, c) y el año cambia a mitad. El paginador anota lo que recibe. ───
        $fields = [
            'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Título ZZ'],
            'url' => ['type' => ResourceContract::TYPE_URL, 'example' => '#'],
            'kind' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'a'],
            'year' => ['type' => ResourceContract::TYPE_TEXT, 'example' => '2025'],
        ];
        $rows = array_map(fn (int $i): array => ['title' => "Fila {$i}", 'url' => "/zz/fila-{$i}", 'kind' => ['a', 'b', 'c'][$i % 3], 'year' => $i < 6 ? '2025' : '2026'], range(0, 11));
        $log = (object) ['filters' => null];
        $got = fn (): mixed => $log->filters;
        $select = fn (string $query, array $filters): array => array_values(array_filter($rows, fn (array $row): bool => ($query === '' || str_contains($row['title'], $query)) && array_filter($filters, fn (string $value, string $name): bool => ($row[$name] ?? null) !== $value, \ARRAY_FILTER_USE_BOTH) === []));
        $evilLabel = '"><img src=x onerror=zz(1)>{{title}}<?php echo 6*7; ?>';
        $filters = [
            'kind' => ['field' => 'kind', 'options' => fn (MarkContext $context): array => ['a' => 'Tipo A', 'b' => 'Tipo B', '"><b>' => $evilLabel]],
            'year' => ['field' => 'year', 'match' => 'contains'],
        ];
        ResourceRegistry::register(new ResourceContract('zz-rows', $fields, fn (int $count): array => array_slice($rows, 0, $count), $rows, function (int $offset, int $limit, string $query, MarkContext $context, array $filters) use ($select, $log): array {
            $log->filters = $filters;
            return array_slice($select($query, $filters), $offset, $limit);
        }, $filters));
        ResourceRegistry::register(new ResourceContract('zz-flat', $fields, fn (int $count): array => array_slice($rows, 0, $count), [], null, $filters));
        ResourceRegistry::register(new ResourceContract('zz-plain', $fields, fn (int $count): array => array_slice($rows, 0, $count), [], fn (int $offset, int $limit, string $query, MarkContext $context): array => array_slice($select($query, []), $offset, $limit)));
        //Un buscador: sin texto no da filas, y busca todas las palabras en dos campos.
        $hostile = '<script>zz(3)</script> "\' {{url}} {{@kind}}';
        $needed = [['title' => 'Informe de Gestión', 'url' => '/zz/1', 'kind' => 'a', 'year' => 'anual'], ['title' => 'Gestión del agua', 'url' => '/zz/2', 'kind' => 'b', 'year' => 'Informe técnico'], ['title' => 'Ñandú', 'url' => '/zz/3', 'kind' => 'b', 'year' => 'ÁRBOL'], ['title' => $hostile, 'url' => 'javascript:zz(4)', 'kind' => 'a', 'year' => $hostile]];
        ResourceRegistry::register(new ResourceContract('zz-needs', $fields, fn (int $count): array => [], array_map(fn (array $row): array => ['url' => '#'] + $row, $needed), fn (int $offset, int $limit, string $query, MarkContext $context, array $filters): array => array_slice(array_values(array_filter($needed, fn (array $row): bool => SiteSearch::matches($query, $row['title'], $row['year']) && ($filters['kind'] ?? $row['kind']) === $row['kind'])), $offset, $limit), ['kind' => ['field' => 'kind']], ['fields' => ['title', 'year'], 'required' => true]));
        $context = new MarkContext($site, 'site-lists', null, 'https://zz.invalid/zz/otra', null, '', []);

        echoTerminal('[1/6] El contrato: los filtros que un recurso declara');
        $rejected = [];
        $bad = [
            'nombre reservado' => ['offset' => ['field' => 'kind']],
            'nombre con mayúsculas' => ['Tipo' => ['field' => 'kind']],
            'nombre que es un número' => [['field' => 'kind']],
            'campo que no existe' => ['tipo' => ['field' => 'zz']],
            'sin campo' => ['tipo' => []],
            'match que no existe' => ['tipo' => ['field' => 'kind', 'match' => 'like']],
            'options que no es una función' => ['tipo' => ['field' => 'kind', 'options' => ['a' => 'A']]],
        ];
        $declare = fn (mixed $definition): ResourceContract => new ResourceContract('zz-mal', $fields, fn (): array => [], [], null, $definition);
        foreach ($bad as $name => $definition) {
            try {
                $declare($definition);
            } catch (\InvalidArgumentException $e) {
                $rejected[] = $name;
            }
        }
        $check($rejected === array_keys($bad), 'a1 un filtro mal declarado se rechaza al registrarlo: ' . implode(', ', array_keys($bad)), $dump($rejected));
        $plain = SiteLists::data('zz-plain', ['limit' => '2', 'kind' => 'b'], $context);
        $check(array_column($plain['body']['items'], 'title') === ['Fila 0', 'Fila 1'], 'a2 un paginador de cuatro argumentos sigue funcionando, y sin filtros declarados la dirección no filtra', $dump($plain));
        $numeric = new ResourceContract('zz-num', $fields, fn (): array => [], [], null, ['tipo' => ['field' => 'kind', 'options' => fn (): array => [3 => 'Tres', 'x' => 'Equis']]]);
        $check(MarkRegistry::renderFilterOptions('zz-nada', 'tipo', $context) === '' && array_keys($numeric->filterOptions('tipo', $context)) === [3, 'x'] && $numeric->filterOptions('zz', $context) === [], 'a3 las opciones de un filtro, también con claves que son números; un filtro o un recurso que no existe no da ninguna', $dump($numeric->filterOptions('tipo', $context)));
        $failing = new ResourceContract('zz-falla', $fields, fn (): array => [], [], null, ['tipo' => ['field' => 'kind', 'options' => fn (): array => throw new \LogicException('zz')]]);
        try {
            $failed1 = $failing->filterOptions('tipo', $context) === [] ? 'vacío' : 'algo';
        } catch (\RuntimeException $e) {
            $failed1 = str_contains($e->getMessage(), '«zz-falla»') && is_local() ? 'vacío' : $e->getMessage();
        }
        $check($failed1 === 'vacío', 'a4 si la función de las opciones lanza, se trata como el fallo de un lector (en local se relanza nombrando el recurso; fuera, vacío)', $failed1);
        $script = fn (ResourceContract $contract): array => (array) json_decode(rtrim((string) preg_replace('/^.*?\] = /s', '', $contract->exampleScript()), ";\n"), true);
        $rowsContract = ResourceRegistry::get('zz-rows');
        $exported = $rowsContract !== null ? ($script($rowsContract)['filters'] ?? null) : null;
        $option = fn (string $value): array => ['value' => $value, 'label' => $value];
        $check($exported === ['kind' => ['field' => 'kind', 'match' => 'equals', 'options' => array_map($option, ['a', 'b', 'c'])], 'year' => ['field' => 'year', 'match' => 'contains']], 'a5 data/<recurso>.js lleva los filtros: con opciones, los valores distintos del campo en los ejemplos; sin opciones, sin la clave `options`', $dump($exported));
        $estimated = ResourceContract::estimated('zz-estimado', $fields, $rows, ['tipo' => ['field' => 'kind', 'examples' => [7 => 'Siete']], 'anio' => ['field' => 'year']]);
        $check(($script($estimated)['filters'] ?? null) === ['tipo' => ['field' => 'kind', 'match' => 'equals', 'options' => [['value' => '7', 'label' => 'Siete']]], 'anio' => ['field' => 'year', 'match' => 'equals', 'options' => array_map($option, ['2025', '2026'])]] && !array_key_exists('filters', $script(ResourceContract::estimated('zz-e', $fields, $rows))), 'a6 un recurso estimado da opciones en la vista previa (`examples`, o los valores de sus ejemplos); sin filtros, sin la clave `filters`', $dump($script($estimated)['filters'] ?? null));
        echoTerminal(' ');

        echoTerminal('[2/6] La ruta de datos');
        $titles = fn (array $data): array => array_map(fn (string $title): int => (int) substr($title, 5), array_column($data['body']['items'], 'title'));
        $one = SiteLists::data('zz-rows', ['offset' => '0', 'limit' => '3', 'kind' => 'b'], $context);
        $two = SiteLists::data('zz-rows', ['offset' => (string) ($one['body']['next'] ?? -1), 'limit' => '3', 'kind' => 'b'], $context);
        $check($titles($one) === [1, 4, 7] && $one['body']['isFinal'] === false && ($one['body']['next'] ?? null) === 3 && $titles($two) === [10] && $two['body']['isFinal'] === true, 'b1 un filtro, en dos páginas: next y isFinal son los de las filas filtradas', $dump([$one['body'], $two['body']]));
        $exact = SiteLists::data('zz-rows', ['offset' => '0', 'limit' => '2', 'kind' => 'b', 'year' => '2025', 'q' => 'Fila', 'exclude' => '/zz/fila-1'], $context);
        $check($titles($exact) === [4] && $exact['body']['isFinal'] === true && ($exact['body']['next'] ?? null) === 2, 'b2 texto, dos filtros y la ficha excluida, juntos', $dump($exact['body']));
        $log->filters = null;
        $unknown = SiteLists::data('zz-rows', ['limit' => '2', 'kind' => 'a', 'zz-otro' => 'x', 'status' => '1', 'title' => 'Fila 9'], $context);
        $check($got() === ['kind' => 'a'] && $titles($unknown) === [0, 3], 'b3 al paginador solo le llegan los filtros declarados que traen valor', $dump($got()));
        SiteLists::data('zz-rows', ['kind' => ['b'], 'year' => "  20\x0025\n "], $context);
        $check($got() === ['year' => '2025'], 'b4 un filtro que no es una cadena se ignora, y el valor llega sin controles ni blancos alrededor', $dump($got()));
        SiteLists::data('zz-rows', ['kind' => str_repeat('ñ', 300), 'year' => ' '], $context);
        $check($got() === ['kind' => str_repeat('ñ', SiteLists::MAX_QUERY_LENGTH)], 'b5 un valor largo se corta en ' . SiteLists::MAX_QUERY_LENGTH . ' caracteres, y uno en blanco no filtra', $dump(array_map('mb_strlen', (array) $got())));
        $log->filters = null;
        $broken = SiteLists::data('zz-rows', ['kind' => "\xC3\x28"], $context);
        $check($broken === ['status' => 200, 'body' => ['items' => [], 'isFinal' => true, 'next' => 0]] && $got() === null, 'b6 un valor que no es UTF-8: 200 sin resultados, sin llamar al paginador', $dump($broken));
        echoTerminal(' ');

        echoTerminal('[3/6] El mismo veredicto y los mismos textos en la importación y en CHECK.html');
        $list = '<div id="zz-l" data-pcs-list="zz-rows" data-pcs-url><template><b>{{title}}</b></template></div>';
        $flat = str_replace('zz-rows', 'zz-flat', $list);
        $noFilters = str_replace('zz-rows', 'zz-plain', $list);
        $select1 = '<select name="kind" data-pcs-filter="zz-l" data-pcs-options><option value="">Todos</option></select>';
        $cases = [
            'bueno' => ["<form data-pcs-search=\"zz-l\"><input name=\"q\">{$select1}</form>{$list}<input type=\"text\" name=\"year\" data-pcs-filter=\"zz-l\"><button type=\"button\" name=\"kind\" value=\"\" data-pcs-filter=\"zz-l\">Todos</button>", 0, ''],
            'form-sin-action' => ["<form>{$select1}</form><form action=\"\"><p>{$select1}</p></form>{$list}", 0, ''],
            'form-con-almohadilla' => ["<form action=\"#\">{$select1}</form>{$list}", 1, 'aviso: no envía a ninguna parte'],
            'form-sin-filtros' => ["<form><input name=\"x\"></form>{$list}", 1, 'aviso: no envía a ninguna parte'],
            'id-que-no-existe' => ['<select name="kind" data-pcs-filter="zz-otra" data-pcs-options></select>' . $list, 1, 'error: apunta a un id que no es una lista'],
            'elemento' => ['<div name="kind" data-pcs-filter="zz-l">x</div>' . $list, 1, 'error: está en un <div>'],
            'marca' => ['<pcs-link page="index" data-pcs-filter="zz-l">x</pcs-link>' . $list, 1, 'error: está en un <pcs-link>'],
            'sin-name' => ['<select data-pcs-filter="zz-l"></select>' . $list, 1, 'error: le falta el atributo name'],
            'filtro-que-no-existe' => ['<select name="tipo" data-pcs-filter="zz-l"></select>' . $list, 1, 'error: no tiene un filtro «tipo»'],
            'recurso-sin-filtros' => ['<select name="tipo" data-pcs-filter="zz-l"></select>' . $noFilters, 1, 'error: no tiene un filtro «tipo»'],
            'input-submit' => ['<input type="submit" name="kind" value="a" data-pcs-filter="zz-l">' . $list, 1, 'error: El <input type="submit">'],
            'input-hidden' => ['<input type=" HIDDEN " name="kind" value="a" data-pcs-filter="zz-l">' . $list, 1, 'error: El <input type="hidden">'],
            'button-sin-type' => ['<button name="kind" value="a" data-pcs-filter="zz-l">A</button>' . $list, 1, 'error: no lleva type="button"'],
            'button-submit' => ['<button type="submit" name="kind" value="a" data-pcs-filter="zz-l">A</button>' . $list, 1, 'error: no lleva type="button"'],
            'options-sin-filtro' => ['<select name="kind" data-pcs-options></select>' . $list, 1, 'error: solo va en un <select>'],
            'options-en-input' => ['<input name="kind" data-pcs-filter="zz-l" data-pcs-options>' . $list, 1, 'error: solo va en un <select>'],
            'options-sin-opciones' => ['<select name="year" data-pcs-filter="zz-l" data-pcs-options></select>' . $list, 1, 'error: no da opciones'],
            'sin-paginador' => [$select1 . $flat, 1, 'aviso: no se puede paginar'],
            'initial' => [str_replace(['zz-rows', '</div>'], ['zz-needs', '<template data-pcs-initial><p>Escribe algo</p></template><template data-pcs-empty><p>Nada</p></template></div>'], $list), 0, ''],
            'initial-delante' => [str_replace(['zz-rows', '<template><b>'], ['zz-needs', '<template data-pcs-initial><p>Escribe algo</p></template><template><b>'], $list), 0, ''],
            'initial-sin-molde' => ['<div id="zz-l" data-pcs-list="zz-needs" data-pcs-url><template data-pcs-initial><p>Escribe algo</p></template></div>', -1, 'error: hija directa'],
            'initial-que-no-se-vería' => [str_replace('</div>', '<template data-pcs-initial><p>Escribe algo</p></template></div>', $list), 1, 'aviso: La lista de «zz-rows» lleva una <template data-pcs-initial>, pero «zz-rows» da resultados sin buscar nada: no se verá nunca. | Quítala'],
            'initial-con-una-lista' => [str_replace(['zz-rows', '</div>'], ['zz-needs', '<template data-pcs-initial><ul data-pcs-list="zz-needs"><template><li>{{title}}</li></template></ul></template></div>'], $list), -1, 'error: '],
            'initial-con-una-ficha' => [str_replace(['zz-rows', '</div>'], ['zz-needs', '<template data-pcs-initial><p data-pcs-record="zz-needs"></p></template></div>'], $list), -1, 'error: '],
            //Cada fila del buscador lleva a una página o al registro de otro recurso: no le falta ninguna ficha. A los demás sí, también a
            //uno del proyecto que necesita un texto.
            'enlaza-sin-ficha' => [str_replace('<b>{{title}}</b>', '<a href="{{url}}">{{title}}</a>', $list), 1, 'aviso: no trae la ficha de «zz-rows»'],
            'required-que-enlaza' => [str_replace(['zz-rows', '<b>{{title}}</b>'], ['zz-needs', '<a href="{{url}}">{{title}}</a>'], $list), 1, 'aviso: no trae la ficha de «zz-needs»'],
            'buscador-que-enlaza' => [str_replace(['zz-rows', '<b>{{title}}</b>'], ['search', '<a href="{{url}}">{{title}}</a>'], $list) . '<pcs-list resource="search"><template><a href="{{url}}">{{title}}</a></template></pcs-list>', 1, 'aviso: A la lista de «search» no le llega ningún texto'],
            'url-con-valor' => [str_replace('data-pcs-url', 'data-pcs-url="si"', $list), -1, 'error: data-pcs-url'],
        ];
        $folders = [];
        foreach ($cases as $name => [$body, $count, $text]) {
            $folders[$name] = $makePackage($name, $body);
            $php = $said($phpProblems($folders[$name]));
            $js = $said($jsProblems($folders[$name], $checkJs));
            [$level, $words] = $text !== '' ? explode(': ', $text, 2) : ['', ''];
            $mentions = fn (array $found): bool => $text === '' || array_filter($found, fn (string $one): bool => str_starts_with($one, "{$level}:") && str_contains($one, $words)) !== [];
            //Los textos de los atributos de una lista ya eran distintos en cada puerta: ahí (-1), solo el veredicto.
            $same = $count === -1 ? count($php) === 1 && count($js) === 1 : $php === $js && count($php) === $count;
            $check($same && $mentions($php) && $mentions($js), "c-{$name}: " . ($text !== '' ? $text : 'bien') . ', igual en las dos', $dump(['php' => $php, 'js' => $js]));
        }
        $old = (new SiteImporter($makePackage('formato-3', $list . $select1, 3), 'zz-filters', "{$root}/view-3", "{$root}/statics-3", "{$root}/backups-3"))->import();
        $check($old['ok'] && MarkRules::formatVersion() === 4, 'c1 un paquete con formato 3 se sigue importando', $dump($old['problems']));

        //La ficha del buscador, y la lista que necesita un texto y no puede recibirlo: de todo el paquete, iguales en las dos.
        $everywhere = function (string $folder) use ($phpProblems, $jsProblems, $checkJs): array {
            $brief = function (mixed $problems): array {
                $found = array_map(fn (array $p): string => "{$p['level']}:{$p['file']}:{$p['line']} {$p['message']} | {$p['fix']}", array_filter(is_array($problems) ? $problems : [], fn (array $p): bool => preg_match('/no tiene ficha|ningún texto|es la ficha de|no trae la ficha/', $p['message']) === 1));
                sort($found);
                return $found;
            };
            return [$brief($phpProblems($folder)), $brief($jsProblems($folder, $checkJs))];
        };
        $needing = '<div id="zz-l" data-pcs-list="zz-needs"><template><b>{{title}}</b></template></div>';
        $field = '<form data-pcs-search="zz-l"><input name="q"></form>';
        $silent = fn (string $file, int $line = 5): array => ["aviso:site/{$file}:{$line} A la lista de «zz-needs» no le llega ningún texto: se queda siempre como antes de buscar. | Pon un formulario con data-pcs-search=\"<id de la lista>\" y un <input name=\"q\">, o data-pcs-url en la lista si el texto llega en la dirección de la página."];
        $silentMark = fn (string $file, int $line = 5): array => ["aviso:site/{$file}:{$line} A la lista de «zz-needs» no le llega ningún texto: se queda siempre como antes de buscar. | Cámbiala por un contenedor con data-pcs-list, y ponle data-pcs-url o un formulario con data-pcs-search=\"<id de la lista>\" y un <input name=\"q\">: <pcs-list> no puede llevar un buscador."];
        $oldForm = '<pcs-list resource="zz-needs" id="zz-l" data-pcs-url><template><b>{{title}}</b></template></pcs-list>';
        $part = fn (string $name): string => "<pcs-part name=\"{$name}\"></pcs-part>";
        MarkRegistry::register('pcs-zz-caja', fn (array $attributes, string $content): string => $content, ['attributes' => ['name' => []], 'content' => 'any', 'attribute' => ['on' => ['div'], 'value' => 'name']]);
        $textCases = [
            'nada' => [$needing, [], $silent('index.html')],
            'nada, con un campo para otra' => [$needing . '<form data-pcs-search="zz-otra"><input name="q"></form>', [], $silent('index.html')],
            'sin id' => [str_replace(' id="zz-l"', '', $needing) . '<form data-pcs-search=""><input name="q"></form>', [], $silent('index.html')],
            'solo un filtro' => [$needing . '<input name="kind" data-pcs-filter="zz-l">', [], $silent('index.html')],
            'un formulario a otra página' => [$needing . '<form action="index.html"><input name="q"></form>', [], $silent('index.html')],
            'el campo delante' => [$field . $needing, [], []],
            'el campo dentro' => [str_replace('<template>', "{$field}<template>", $needing), [], []],
            'data-pcs-url' => [str_replace(' id=', ' data-pcs-url id=', $needing), [], []],
            'el campo en una parte' => [$needing . $part('zz-a'), ['parts/zz-a.html' => $field], []],
            'el campo en una parte de una parte' => [$needing . $part('zz-a'), ['parts/zz-a.html' => $part('zz-b'), 'parts/zz-b.html' => $part('zz-a') . $field], []],
            'partes sin el campo' => [$needing . $part('zz-a'), ['parts/zz-a.html' => $part('zz-b'), 'parts/zz-b.html' => $part('zz-a')], $silent('index.html')],
            'el campo en una parte que la página no usa' => [$needing, ['parts/zz-a.html' => $field], $silent('index.html')],
            'la lista en una parte y el campo en la página' => [$part('zz-a') . $field, ['parts/zz-a.html' => $needing], []],
            'la lista en una parte y el campo en una de sus páginas' => [$part('zz-a'), ['parts/zz-a.html' => $needing, 'otra.html' => $page($part('zz-a') . $field)], []],
            'la lista en una parte y el campo en otra página' => [$part('zz-a'), ['parts/zz-a.html' => $needing, 'otra.html' => $page($field)], $silent('parts/zz-a.html', 1)],
            'la lista en una parte que nadie usa' => ['', ['parts/zz-a.html' => $needing], []],
            'una marca del proyecto' => [$needing . '<pcs-zz-caja>x</pcs-zz-caja>', [], []],
            'una marca del proyecto por atributo, en una parte' => [$needing . $part('zz-a'), ['parts/zz-a.html' => '<div data-pcs-zz-caja="a">x</div>'], []],
            'una parte que no existe' => [$needing . $part('zz-falta'), [], []],
            '<pcs-list>' => [$oldForm, [], $silentMark('index.html')],
            '<pcs-list> con un campo, con una marca del proyecto y con una parte que no existe' => [$oldForm . $field . '<pcs-zz-caja>x</pcs-zz-caja>' . $part('zz-falta'), [], $silentMark('index.html')],
            '<pcs-list> en una parte que nadie usa' => ['', ['parts/zz-a.html' => $oldForm], $silentMark('parts/zz-a.html', 1)],
            '<pcs-list> de un recurso que da filas sin texto' => [str_replace('zz-needs', 'zz-rows', $oldForm), [], []],
            'una lista que da filas sin texto' => [str_replace('zz-needs', 'zz-rows', $needing), [], []],
        ];
        $wrongText = [];
        foreach ($textCases as $name => [$body, $others, $expected]) {
            $folder = $makePackage('texto-' . md5($name), $body);
            foreach ($others as $file => $content) {
                SiteImporter::write("{$folder}/site/{$file}", $content);
            }
            $found = $everywhere($folder);
            if ($found !== [$expected, $expected]) {
                $wrongText[$name] = $found;
            }
        }
        $check($wrongText === [], 'c3 una lista que necesita un texto y no puede recibirlo avisa, y solo entonces (' . count($textCases) . ' casos, iguales en las dos)', $dump($wrongText));
        MarkRegistry::remove('pcs-zz-caja');
        $kitMarks = preg_match('/var KIT_MARKS = \[([^\]]+)\]/', $checkJs, $match) === 1 ? explode(', ', str_replace("'", '', $match[1])) : [];
        $check($kitMarks === array_keys(MarkRules::kitRules()['marks']), 'c3b las marcas del kit que conoce check.js son las de rules.json', $dump($kitMarks));

        $recordFor = function (string $name, string $resource) use ($makePackage, $page, $everywhere): array {
            $folder = $makePackage($name, '');
            SiteImporter::write("{$folder}/site/ficha.html", str_replace('<title>', "<meta name=\"pcs-record\" content=\"{$resource}\"><title>", $page("<article data-pcs-record=\"{$resource}\"><template><h1>{{title}}</h1></template></article>")));
            return $everywhere($folder);
        };
        $noRecord = ['error:site/ficha.html:3 El buscador no tiene ficha: cada resultado ya lleva a su propia página. | Quita la <meta name="pcs-record" content="search">.'];
        $factoryRecord = $recordFor('ficha-buscador', 'search');
        $requiredRecord = $recordFor('ficha-required', 'zz-needs');
        $withoutMeta = fn (string $name, string $resource): array => $everywhere($makePackage($name, "<article data-pcs-record=\"{$resource}\"><template><h1>{{title}}</h1></template></article>"));
        $noMeta = [$withoutMeta('sin-meta-buscador', 'search'), $withoutMeta('sin-meta-required', 'zz-needs')];
        $factory = ResourceRegistry::get('search');
        ResourceRegistry::register(new ResourceContract('search', $fields, fn (): array => [], $rows, fn (): array => []));
        $ownRecord = $recordFor('ficha-search-propio', 'search');
        $noMeta[] = $withoutMeta('sin-meta-search-propio', 'search');
        $ownList = $everywhere($makePackage('search-propio', str_replace(['zz-needs', '<b>{{title}}</b>'], ['search', '<a href="{{url}}">{{title}}</a>'], $needing)));
        if ($factory !== null) {
            ResourceRegistry::replace($factory);
        }
        $check([$factoryRecord, $requiredRecord, $ownRecord] === [[$noRecord, $noRecord], [[], []], [[], []]], 'c4 una ficha del buscador es un error; la de un recurso del proyecto que necesita un texto, y la de un «search» del proyecto que no, valen', $dump([$factoryRecord, $requiredRecord, $ownRecord]));
        $noElement = ['error:site/index.html:5 El buscador no tiene ficha: cada resultado ya lleva a su propia página. | Quita data-pcs-record="search".'];
        $asksMeta = fn (string $resource): array => ["error:site/index.html:5 data-pcs-record=\"{$resource}\" solo puede ir en la página que es la ficha de «{$resource}». | Añade <meta name=\"pcs-record\" content=\"{$resource}\"> en su <head>, o quita el atributo."];
        $check($noMeta === [[$noElement, $noElement], [$asksMeta('zz-needs'), $asksMeta('zz-needs')], [$asksMeta('search'), $asksMeta('search')]], 'c4b a data-pcs-record="search" sin la meta no se le pide la meta, que tampoco valdría: se quita; en los demás se sigue pidiendo', $dump($noMeta));
        $check(count($ownList[0]) === 1 && str_contains($ownList[0][0], 'no trae la ficha de «search»') && $ownList[0] === $ownList[1], 'c5 y a ese «search» sí le falta la ficha si enlaza, y no necesita ningún texto', $dump($ownList));
        $withoutName = str_replace("names.indexOf(filter) === -1", 'false', $checkJs);
        $check($withoutName !== $checkJs && $said($jsProblems((string) ($folders['filtro-que-no-existe'] ?? ''), $withoutName)) !== $said($phpProblems((string) ($folders['filtro-que-no-existe'] ?? ''))), 'c2 CANARIO: un check.js que no mira si el filtro existe ya no dice lo mismo que la importación');
        echoTerminal(' ');

        echoTerminal('[4/6] La página servida: las opciones y la dirección');
        $import = (new SiteImporter($makePackage('servida', $select1 . str_replace('data-pcs-url', 'data-pcs-url data-pcs-count="3" data-pcs-skip="1"', str_replace('</template></div>', '</template><template data-pcs-empty><i>vacía</i></template></div>', $list))), $site, "{$root}/view", "{$root}/statics", "{$root}/backups"))->import();
        $serve = function (array $query) use ($site, $root): string {
            $_GET = $query;
            return (new SiteRenderer($site, "{$root}/view/{$site}", "{$root}/cache"))->renderPage('index');
        };
        $shown = function (string $html): array {
            //RETORNO-IGNORADO: sin filas, la comparación de cada caso cae.
            preg_match_all('/<b data-pcs-item="">Fila (\d+)<\/b>/', $html, $found);
            $state = preg_match('/data-pcs-next="(\d+)" data-pcs-final="([01])"/', $html, $match) === 1 ? [(int) $match[1], $match[2]] : [];
            return [array_map('intval', $found[1]), ...$state];
        };
        $whole = $import['ok'] ? $serve([]) : '';
        $options = preg_match('/<select [^>]*>(.*?)<\/select>/s', $whole, $match) === 1 ? $match[1] : '';
        $wanted = '<option value="">Todos</option><option value="a">Tipo A</option><option value="b">Tipo B</option><option value="' . escape_html('"><b>') . '">' . escape_html($evilLabel) . '</option>';
        $check($options === $wanted && !str_contains($whole, '<img src=x'), 'd1 las opciones del recurso, detrás de las del diseñador y escapadas (ni etiquetas, ni {{campo}}, ni código de servidor), con la lista después del control', $dump([$import['problems'], $options]));
        $check($shown($whole) === [[1, 2, 3], 4, '0'] && str_contains($whole, ' data-pcs-params="q kind year"'), 'd2 sin nada en la dirección, la primera página de siempre (con su salto), y el molde dice qué parámetros se leen', $dump($shown($whole)));
        $byKind = $serve(['kind' => 'b', 'zz-otro' => 'x']);
        $check($shown($byKind) === [[1, 4, 7], 3, '0'], 'd3 con un filtro en la dirección, la primera página ya sale filtrada, sin el salto y con su next', $dump($shown($byKind)));
        $byBoth = $serve(['kind' => 'b', 'q' => 'Fila 1']);
        $check($shown($byBoth) === [[1, 10], 2, '1'], 'd4 con texto y filtro, los dos', $dump($shown($byBoth)));
        $nothing = $serve(['q' => '{{title}}"><script>zz(2)</script><?php echo 1;']);
        $check($shown($nothing)[0] === [] && str_contains($nothing, '<i data-pcs-item="">vacía</i>') && !str_contains($nothing, 'zz(2)'), 'd5 sin resultados sale el estado vacío, y lo que trae la dirección no se pinta en la página', $dump([$shown($nothing), str_contains($nothing, 'vacía'), substr($nothing, (int) strpos($nothing, 'zz(2)') - 200, 400)]));
        $bytes = $serve(['kind' => "\xC3\x28"]);
        $check(str_contains($bytes, '<i data-pcs-item="">vacía</i>'), 'd6 un valor que no es UTF-8 en la dirección es una página sin resultados', substr($bytes, -300));
        $_GET = [];
        $compiled = SiteRenderer::compilations();
        $serve([]);
        $again = SiteRenderer::compilations() - $compiled;
        $rows = ResourceRegistry::get('zz-rows');
        if ($rows !== null) {
            ResourceRegistry::replace(new ResourceContract('zz-rows', $rows->fields, fn (): array => [], $rows->examples, fn (): array => [], $rows->filters + ['zz-nuevo' => ['field' => 'title']]));
            $serve([]);
            ResourceRegistry::replace($rows);
        }
        $check($again === 0 && SiteRenderer::compilations() === $compiled + 1, 'd6b un filtro nuevo en el recurso, sin tocar campos ni página, recompila; sin cambios, no', (string) (SiteRenderer::compilations() - $compiled));
        //─── Los controles, según la dirección ───
        $address = str_replace('<div id="zz-l"', '<div id="zz-l" data-pcs-count="3"', $list);
        $written = '<form data-pcs-search="zz-l"><input name="q" value=\'de "fábrica" & <más>\' id="q"></form><form data-pcs-search="zz-l"><input name="q" type="search" id="q2"></form>'
            . '<select id="s" name="kind" data-pcs-filter="zz-l" data-pcs-options><option value="">Todos</option><option value="c" selected class="zz">C</option></select>'
            . '<select id="s2" name="kind" data-pcs-filter="zz-l"><option value="">Todos</option><option>  b </option><option value="b">B2</option><optgroup label="x"><option value="c">C</option></optgroup><option data-pcs-text="zz-a">a</option></select>'
            . '<button type="button" name="kind" value="" data-pcs-filter="zz-l" aria-pressed="true" id="b0">Todos</button><button type="button" name="kind" aria-pressed="false" value="b" data-pcs-filter="zz-l" id="b1">B</button><button type="button" name="kind" value="a" data-pcs-filter="zz-l" id="b2">A</button>'
            . '<input type="radio" name="year" value="2025" checked data-pcs-filter="zz-l" id="r1"><input type="radio" name="year" value="2026" data-pcs-filter="zz-l" id="r2"><input type="text" name="year" data-pcs-filter="zz-l" id="y">'
            . '<form data-pcs-search="zz-m"><input name="q" value="M" id="m"></form><select id="sm" name="kind" data-pcs-filter="zz-m" data-pcs-options></select><button type="button" id="more" data-pcs-more="zz-l">Más</button>'
            . $address . '<div id="zz-m" data-pcs-list="zz-rows"><template><u>{{title}}</u></template></div><pcs-part name="zz-caja"></pcs-part>';
        $boxed = '<form data-pcs-search="zz-p"><input name="q" id="p"></form><div id="zz-p" data-pcs-list="zz-rows" data-pcs-url><template><u>{{title}}</u></template></div>';
        SiteImporter::write("{$root}/controles/site/parts/zz-caja.html", $boxed);
        $controls = (new SiteImporter($makePackage('controles', $written), $site, "{$root}/view-c", "{$root}/statics-c", "{$root}/backups-c"))->import();
        $serveRaw = function (array $query) use ($site, $root): string {
            $_GET = $query;
            $html = (new SiteRenderer($site, "{$root}/view-c/{$site}", "{$root}/cache-c"))->renderPage('index');
            $_GET = [];
            return $html;
        };
        $serveControls = function (array $query) use ($serveRaw): array {
            $document = \Dom\HTMLDocument::createFromString($serveRaw($query), \LIBXML_NOERROR);
            $state = ['otros' => ''];
            foreach ($document->querySelectorAll('input[id], button[id], option') as $element) {
                $name = $element->localName === 'option' ? "{$element->closest('select')?->id}:" . trim((string) $element->textContent) : $element->id;
                $on = $element->localName === 'option' ? $element->hasAttribute('selected') : ($element->getAttribute('type') === 'radio' ? $element->hasAttribute('checked') : ($element->localName === 'button' ? (string) $element->getAttribute('aria-pressed') : (string) $element->getAttribute('value')));
                if ($on !== false && $on !== '' && $on !== 'false') {
                    $state[$name] = $on === 'true' ? true : $on;
                }
                //Lo que nadie escribió: un atributo de más saldría de lo que trae la dirección.
                $state['otros'] .= implode('', array_diff($element->getAttributeNames(), ['name', 'value', 'id', 'type', 'data-pcs-filter', 'aria-pressed', 'selected', 'checked', 'class', 'data-pcs-default', 'data-pcs-more', 'hidden', 'data-pcs-hidden', 'style']));
            }
            ksort($state);
            return $state;
        };
        $factoryState = ['b0' => true, 'm' => 'M', 'otros' => '', 'q' => 'de "fábrica" & <más>', 'r1' => true, 's:C' => true];
        $without = $serveRaw([]);
        $check($controls['ok'] && $serveControls([]) === $factoryState && !str_contains($without, 'data-pcs-default') && str_contains($without, '<input name="q" value="de &quot;fábrica&quot; &amp; <más>" id="q">') && str_contains($without, '<option value="c" selected="" class="zz">C</option>'), 'd8b sin nada en la dirección, los controles salen como los escribió el diseñador, cada atributo en su sitio', $dump([$controls['problems'], $serveControls([])]));
        $chosen = $serveControls(['kind' => 'b', 'year' => '2026', 'zz-otro' => 'x']);
        $check($chosen === ['b1' => true, 'm' => 'M', 'otros' => '', 'q' => 'de "fábrica" & <más>', 'r2' => true, 's2:b' => true, 's:Tipo B' => true, 'y' => '2026'], 'd8c con filtros en la dirección, su opción (escrita o del recurso), su botón y su radio salen elegidos, y se quita lo que venía elegido', $dump($chosen));
        $marks = preg_match_all('/<[a-z]+[^>]* data-pcs-default="[^>]*>/', $serveRaw(['kind' => 'b', 'year' => '2026']), $found) > 0 ? $found[0] : [];
        $check($marks === ['<option value="c" data-pcs-default="1" class="zz">', '<option value="b" selected="" data-pcs-default="0">', '<option selected="" data-pcs-default="0">', '<button type="button" name="kind" value="" data-pcs-filter="zz-l" aria-pressed="false" data-pcs-default="1" id="b0">', '<button type="button" name="kind" aria-pressed="true" data-pcs-default="0" value="b" data-pcs-filter="zz-l" id="b1">', '<input type="radio" name="year" value="2025" data-pcs-default="1" data-pcs-filter="zz-l" id="r1">', '<input type="radio" name="year" value="2026" data-pcs-filter="zz-l" id="r2" checked="" data-pcs-default="0">', '<input type="text" name="year" data-pcs-filter="zz-l" id="y" value="2026" data-pcs-default="">'], 'd8d y solo en lo que cambia queda dicho cómo venía del diseño', $dump($marks));
        $stays = array_filter([['kind' => 'zz-no'], ['kind' => ''], ['kind' => ['b']], ['kind' => "\xC3\x28"], ['q' => ['x']], ['q' => "\x01 "]], fn (array $query): bool => $serveControls($query) !== $factoryState);
        $check($stays === [], 'd8e un valor que no es de ninguna opción, vacío, que no es un texto o que no es UTF-8 no cambia ningún control', $dump(array_keys($stays)));
        $wrongTexts = [];
        foreach (['"', "'", '<b>"\'>', '&quot;&amp;', '{{title}}{{@url}}', '" onfocus="zz(1)', "a\u{A0}ñ", str_repeat('ñ', 150)] as $text) {
            $state = $serveControls(['q' => " {$text}\x07 "]);
            $wanted = mb_substr($text, 0, SiteLists::MAX_QUERY_LENGTH);
            if ($state !== ['b0' => true, 'm' => 'M', 'otros' => '', 'p' => $wanted, 'q' => $wanted, 'q2' => $wanted, 'r1' => true, 's:C' => true]) {
                $wrongTexts[$text] = $state;
            }
        }
        $braces = $serveRaw(['q' => '{{title}}']);
        $check($wrongTexts === [] && str_contains($braces, ' value="&#123;&#123;title}}" data-pcs-default="de &quot;fábrica&quot; &amp; <más>"'), 'd8f el texto buscado sale en todos los campos de su lista, también en los de una parte con la suya, escapado, sin controles y con el tope de la búsqueda; en el de una lista sin data-pcs-url, no', $dump([$wrongTexts, strstr($braces, '<form')]));
        $check(preg_match('/<button type="button" id="more" data-pcs-more="zz-l" hidden="" data-pcs-hidden="" style=";display:none!important">/', $without) === 1, 'd8g «Cargar más» sale oculto: lo enseña su JavaScript', $dump(strstr($without, 'id="more"')));
        $asked = new MarkContext($site, 'zz', null, 'https://zz.invalid/x', null, '', ['q' => 'zz', 'kind' => 'b']);
        $unread = [MarkRegistry::renderAddressValue('zz-flat', 'q', '', $asked), MarkRegistry::renderAddressChoice('zz-flat', 'kind', 'selected', 'b', '', [], false, $asked), MarkRegistry::renderFilterOptions('zz-flat', 'kind', $asked, []) === MarkRegistry::renderFilterOptions('zz-flat', 'kind', $asked), MarkRegistry::renderAddressValue('zz-rows', 'q', '', $asked)];
        $check($unread === ['', '', true, ' value="zz" data-pcs-default=""'], 'd8h los controles de un recurso sin paginador no cambian: su lista no lee la dirección', $dump($unread));

        $searcher = '<div id="zz-l" data-pcs-list="zz-needs" data-pcs-url>' . "<template data-pcs-initial><i class=\"zz-antes\"><img src=\"assets/a.svg\" alt=\"\"></i></template><template><b title=\"{{year}}\">{{title}}</b></template><template data-pcs-empty><i>vacía</i></template></div>";
        $searchImport = (new SiteImporter($makePackage('buscador', $searcher . '<img src="assets/a.svg" alt="">'), $site, "{$root}/view-n", "{$root}/statics-n", "{$root}/backups-n"));
        SiteImporter::write("{$root}/buscador/site/assets/a.svg", '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $imported = $searchImport->import();
        $serveSearch = function (array $query) use ($site, $root): string {
            $_GET = $query;
            $html = (new SiteRenderer($site, "{$root}/view-n/{$site}", "{$root}/cache-n"))->renderPage('index');
            return preg_match('/<div id="zz-l"[^>]*>(.*)<\/div>/s', $html, $match) === 1 ? $match[1] : $html;
        };
        $asset = escape_html(baseurl("statics/{$site}/a.svg"));
        $kept = "<template data-pcs-initial=\"\"><i class=\"zz-antes\" data-pcs-item=\"\"><img src=\"{$asset}\" alt=\"\"></i></template>";
        $painted = array_map(fn (array $query): string => explode('<template data-pcs-next', $serveSearch($query))[0], [[], ['kind' => 'b'], ['q' => 'informe gestion'], ['q' => 'zz-nada'], ['q' => 'zz(3)']]);
        $safe = escape_html($hostile);
        $check($imported['ok'] && $painted === ["{$kept}<i class=\"zz-antes\" data-pcs-item=\"\"><img src=\"{$asset}\" alt=\"\"></i>", "{$kept}<i class=\"zz-antes\" data-pcs-item=\"\"><img src=\"{$asset}\" alt=\"\"></i>", $kept . '<b title="anual" data-pcs-item="">Informe de Gestión</b><b title="Informe técnico" data-pcs-item="">Gestión del agua</b>', "{$kept}<i data-pcs-item=\"\">vacía</i>", "{$kept}<b title=\"{$safe}\" data-pcs-item=\"\">{$safe}</b>"], 'd9 servida: sin texto, aunque haya un filtro, su <template data-pcs-initial> con sus rutas; con texto, las filas, o el vacío; y un dato con <script>, comillas y {{campo}} sale como texto', $dump([$imported['problems'], $painted]));
        $child = (new MarkContext($site, 'zz', null, 'https://zz.invalid/x', null, '', ['kind' => 'c']))->withParent('index');
        $paint = fn (string $resource, array $attributes, MarkContext $where): string => MarkRegistry::renderAttributeList($resource, $attributes + ['data-pcs-count' => '2'], '{{title}};', '-', '', 'zz-key', $where);
        $check($paint('zz-rows', ['data-pcs-url' => ''], $child) === 'Fila 2;Fila 5;' && $paint('zz-rows', [], $child) === 'Fila 0;Fila 1;' && $paint('zz-flat', ['data-pcs-url' => ''], $child) === 'Fila 0;Fila 1;' && SiteLists::addressParameters('zz-flat') === [], 'd7 withParent() conserva los parámetros; sin data-pcs-url, o sin paginador, la dirección no se lee', $paint('zz-rows', ['data-pcs-url' => ''], $child));
        $mine = new MarkContext($site, 'zz', null, 'https://zz.invalid/zz/fila-4', null, '', ['kind' => 'b']);
        $check($paint('zz-rows', ['data-pcs-url' => '', 'data-pcs-exclude-current' => ''], $mine) === 'Fila 1;Fila 7;' && MarkRegistry::listState('zz-key') === ['next' => 3, 'final' => false], 'd8 filtrada y sin la ficha abierta: la salta y next la cuenta', $dump(MarkRegistry::listState('zz-key')));
        echoTerminal(' ');

        echoTerminal('[5/6] El navegador: los controles, la dirección y la vista previa');
        //pcs-lists.js entero sobre una página de mentira: un select, dos botones, radios, búsqueda y «Cargar más». Las respuestas
        //las da un «servidor» que anota lo que le piden.
        $browser = <<<'JS'
            //Con los descriptores: Object.assign() dejaría el `value` del select fijo en el de ahora.
            const el = (tag, attrs, extra) => Object.defineProperties({
                localName: tag, attrs: Object.assign({}, attrs), listeners: {}, style: {}, children: [], hidden: true, form: null,
                getAttribute(n) { return n in this.attrs ? this.attrs[n] : null }, setAttribute(n, v) { this.attrs[n] = String(v) },
                removeAttribute(n) { delete this.attrs[n] }, hasAttribute(n) { return n in this.attrs },
                addEventListener(n, f) { (this.listeners[n] = this.listeners[n] || []).push(f) },
                fire(n) { const e = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true } }; (this.listeners[n] || []).forEach((f) => f(e)); return e.defaultPrevented },
                remove() {},
            }, Object.getOwnPropertyDescriptors(extra || {}));
            const select = (attrs, values) => el('select', attrs, { options: values.map((value) => ({ value })), selectedIndex: 0, get value() { return this.selectedIndex === -1 ? '' : this.options[this.selectedIndex].value }, set value(v) { this.selectedIndex = this.options.findIndex((o) => o.value === v) } });
            const wait = () => new Promise((r) => setTimeout(r, 5));
            const open = (search, setup) => {
                const search1 = el('form', { 'data-pcs-search': 'l' }), only = el('form', {});
                const input = el('input', { name: 'q' }, { value: '', form: search1 });
                search1.querySelector = () => input;
                const f = (attrs) => Object.assign({ 'data-pcs-filter': 'l' }, attrs);
                const kind = Object.assign(select(f({ name: 'kind' }), ['', 'a', 'b']), { form: search1 });
                const buttons = ['', 'a', 'b'].map((value) => el('button', f({ name: 'kind', value }), { value, form: only }));
                const years = ['2025', '2026'].map((value) => el('input', f({ name: 'year' }), { type: 'checkbox', value, checked: false, form: only }));
                const mold = el('template', { 'data-pcs-next': '4', 'data-pcs-final': '0', 'data-pcs-source': '/datos', 'data-pcs-params': 'q kind year' }, { content: {} });
                const list = el('ul', { 'data-pcs-list': 'zz', 'data-pcs-count': '3', 'data-pcs-skip': '1' }, { children: [mold], dispatchEvent() {}, insertBefore() {} });
                const more = el('button', { 'data-pcs-more': 'l', 'data-pcs-hidden': '' });
                const found = { '[data-pcs-more]': [more], 'form[data-pcs-search]': [search1], '[data-pcs-filter]': [kind, ...buttons, ...years] };
                const document = { readyState: 'complete', baseURI: 'https://zz.invalid/', getElementById: (id) => id === 'l' ? list : null, querySelectorAll: (s) => found[s] || [], importNode: () => ({ children: [] }), createTreeWalker: (root) => ({ currentNode: root, nextNode: () => null }) };
                const location = { pathname: '/zz', search, hash: '#h', get href() { return 'https://zz.invalid/zz' + this.search + this.hash } };
                const window = { listeners: {}, addEventListener(n, h) { this.listeners[n] = h }, history: { state: { zz: 1 }, replaceState(state, title, url) { location.search = new URL(url).search; p.replaced.push(state.zz + new URL(url).search + new URL(url).hash) } } };
                const p = { found, asked: [], replaced: [], fail: false, search1, only, input, kind, buttons, years, more, list };
                const fetchStub = (url) => { p.asked.push(new URL(url).search); return Promise.resolve(p.fail ? { ok: false, status: 500 } : { ok: true, json: () => Promise.resolve({ items: [{}, {}], isFinal: false, next: Number(new URL(url).searchParams.get('offset')) + 2 }) }) };
                p.pageshow = () => window.listeners.pageshow();
                p.take = () => p.asked.splice(0);
                p.pressed = () => buttons.map((b) => b.attrs['aria-pressed']).join();
                (setup || (() => {}))(p);
                new Function('window', 'document', 'NodeFilter', 'CustomEvent', 'fetch', 'location', 'URL', a.source)(window, document, {}, class {}, fetchStub, location, URL);
                return p;
            };
            (async () => {
                const out = {};
                {
                    const p = open('?zz=1&b'), log = [];
                    await wait(); p.pageshow(); await wait(); log.push(p.take(), p.pressed());
                    p.kind.value = 'b'; p.kind.fire('change'); await wait(); log.push(p.take(), p.pressed(), p.replaced.splice(0));
                    p.input.value = ' hola '; p.search1.fire('submit'); await wait(); log.push(p.take());
                    p.more.fire('click'); await wait(); log.push(p.take(), p.replaced.splice(0));
                    p.buttons[2].fire('click'); await wait(); log.push(p.take());
                    p.buttons[1].fire('click'); await wait(); log.push(p.take(), p.kind.value, p.pressed());
                    p.years[0].checked = true; p.years[0].fire('change'); await wait(); p.years[1].checked = true; p.years[1].fire('change'); await wait();
                    log.push(p.take(), p.years.map((y) => y.checked)); p.years[1].checked = false; p.years[1].fire('change'); await wait(); log.push(p.take());
                    p.input.value = ''; p.kind.value = ''; p.search1.fire('reset'); await wait(); log.push(p.take(), p.pressed(), p.replaced.pop());
                    out.controls = log;
                }
                {
                    const p = open('?kind=a&kind=b&q=x%20y&year=2025'), log = [];
                    await wait(); p.pageshow(); await wait(); log.push(p.take(), p.kind.value, p.pressed(), p.input.value, p.years.map((y) => y.checked));
                    p.more.fire('click'); await wait(); log.push(p.take()); out.address = log;
                }
                {
                    const p = open('?kind=zz'), log = [];
                    await wait(); p.pageshow(); await wait(); log.push(p.take(), p.kind.selectedIndex, p.pressed(), p.replaced); out.unknown = log;
                }
                {
                    //El botón «b» no está: el select tiene un valor que los botones no.
                    const p = open('', (p) => { p.buttons[2].value = 'otro' }), log = [];
                    p.kind.value = 'b'; p.kind.fire('change'); await wait(); log.push(p.take(), p.pressed());
                    p.buttons[0].fire('click'); await wait(); log.push(p.take(), p.kind.selectedIndex, p.pressed());
                    p.buttons[2].fire('click'); await wait(); log.push(p.take(), p.kind.selectedIndex);
                    p.kind.selectedIndex = 0; p.kind.fire('change'); await wait(); log.push(p.take(), p.pressed()); out.partial = log;
                }
                {
                    const p = open('', (p) => { p.kind.value = 'a' }), log = [];
                    await wait(); log.push(p.take()); p.kind.value = 'b'; p.pageshow(); p.pageshow(); await wait(); log.push(p.take(), p.pressed()); out.restored = log;
                }
                {
                    const p = open(''), log = [];
                    p.fail = true; p.buttons[1].fire('click'); await wait(); p.pageshow(); await wait(); log.push(p.take()); p.more.fire('click'); await wait(); log.push(p.take());
                    p.fail = false; p.buttons[1].fire('click'); await wait(); log.push(p.take()); p.fail = true; p.buttons[2].fire('click'); await wait(); p.buttons[2].fire('click'); await wait(); log.push(p.take()); out.failed = log;
                }
                {
                    //Como lo pinta el servidor: todo puesto ya según la dirección, y lo del diseño en data-pcs-default.
                    let focused = 0;
                    const painted = (p) => {
                        const all = [p.input, p.kind.options[1], p.kind.options[2], p.buttons[0], p.buttons[2], p.years[0], p.years[1]];
                        [p.input, p.kind, ...p.buttons, ...p.years].forEach((e) => { e.focus = () => focused++ });
                        p.kind.options.forEach((o) => Object.assign(o, { localName: 'option', attrs: {}, getAttribute: p.input.getAttribute, removeAttribute: p.input.removeAttribute, closest: () => p.kind }));
                        p.input.value = 'hola'; p.kind.value = 'b'; p.buttons[2].attrs['aria-pressed'] = 'true'; p.buttons[0].attrs['aria-pressed'] = 'false'; p.years[1].checked = true;
                        ['fábrica', '1', '0', '1', '0', '1', '0'].forEach((value, i) => { all[i].attrs['data-pcs-default'] = value });
                        p.found['[data-pcs-default]'] = all; p.all = all;
                        //Como un navegador: sin que nadie haya tocado el control, cambiar su valor de fábrica cambia lo que se ve.
                        const drag = (e, from, to) => { let original; Object.defineProperty(e, from, { get: () => original, set(v) { original = v; e[to] = v } }) };
                        drag(p.input, 'defaultValue', 'value'); p.years.forEach((y) => drag(y, 'defaultChecked', 'checked'));
                        p.kind.options.forEach((o, i) => { let original = null; Object.defineProperty(o, 'defaultSelected', { get: () => original, set(v) { original = v; p.kind.selectedIndex = v ? i : 0 } }) });
                    };
                    const p = open('?kind=b&q=hola&year=2026', painted), log = [];
                    await wait(); p.pageshow(); await wait();
                    log.push(p.take(), p.input.value, p.kind.value, p.pressed(), p.years.map((y) => y.checked), focused, p.all.filter((e) => 'data-pcs-default' in e.attrs).length, p.more.hidden);
                    log.push(p.input.defaultValue, p.kind.options.map((o) => o.defaultSelected), p.years.map((y) => y.defaultChecked));
                    //Lo que hace el navegador al vaciar un formulario.
                    p.input.value = p.input.defaultValue; p.kind.selectedIndex = 1; p.years[0].checked = true; p.years[1].checked = false;
                    p.search1.fire('reset'); await wait(); log.push(p.take()); out.painted = log;
                    //PHP quita el espacio de delante de un nombre y el navegador no: el JavaScript no encuentra lo que el servidor pintó.
                    const q = open('?+q=hola&+kind=b&+year=2026', painted);
                    await wait(); out.unread = [q.take(), q.input.value, q.kind.value, q.years.map((y) => y.checked)];
                }
                {
                    const p = open('');
                    out.form = [p.only.fire('submit'), (p.only.listeners.submit || []).length]; await wait(); out.form.push(p.take());
                }
                process.stdout.write(JSON.stringify(out));
            })();
            JS;
        $ran = $node($browser, ['source' => $listsJs]);
        $ran = is_array($ran) ? $ran : ['error' => $ran];
        $first = fn (string $rest): array => ["?offset=0&limit=3{$rest}"];
        $check(($ran['controls'] ?? null) === [
            [], 'true,false,false',
            $first('&kind=b'), 'false,false,true', ['1?zz=1&b&kind=b#h'],
            $first('&q=hola&kind=b'),
            ['?offset=2&limit=3&q=hola&kind=b'], ['1?zz=1&b&q=hola&kind=b#h'],
            [],
            $first('&q=hola&kind=a'), 'a', 'false,true,false',
            [...$first('&q=hola&kind=a&year=2025'), ...$first('&q=hola&kind=a&year=2026')], [false, true], $first('&q=hola&kind=a'),
            ['?offset=1&limit=3'], 'true,false,false', '1?zz=1&b#h',
        ], 'e1 select, botones y casillas: cada petición lleva el texto y los filtros, sin el salto; el botón elegido no repite; los controles del mismo filtro se siguen; «Cargar más» los conserva; vaciar el formulario recarga; y la dirección cambia sin tocar lo demás', $dump($ran['controls'] ?? $ran));
        $check(($ran['address'] ?? null) === [[], 'b', 'false,false,true', 'x y', [true, false], ['?offset=4&limit=3&q=x+y&kind=b&year=2025']], 'e2 los controles se ponen según la dirección (de un parámetro repetido, el último) sin pedir nada, y «Cargar más» sigue con ella', $dump($ran['address'] ?? $ran));
        $check(($ran['painted'] ?? null) === [[], 'hola', 'b', 'false,false,true', [false, true], 0, 0, false, 'fábrica', [null, true, false], [true, false], $first('&q=f%C3%A1brica&kind=a&year=2025')], 'e2b con los controles ya puestos por el servidor no pide nada ni mueve el foco, «Cargar más» se ve, y vaciar el formulario vuelve a lo del diseño', $dump($ran['painted'] ?? $ran));
        $check(($ran['unread'] ?? null) === [$first('&q=hola&kind=b&year=2026'), 'hola', 'b', [false, true]], 'e2c y si no lee en la dirección lo que el servidor pintó, se queda lo que se ve, no lo del diseño', $dump($ran['unread'] ?? $ran));
        $check(($ran['unknown'] ?? null) === [['?offset=1&limit=3'], 0, 'true,false,false', ['1#h']], 'e3 un valor de la dirección que ningún control tiene: se recarga una vez y el select dice «Todos», no se queda en blanco', $dump($ran['unknown'] ?? $ran));
        $check(($ran['partial'] ?? null) === [$first('&kind=b'), 'false,false,false', ['?offset=1&limit=3'], 0, 'true,false,false', $first('&kind=otro'), -1, ['?offset=1&limit=3'], 'true,false,false'], 'e3b dos controles del mismo filtro con valores distintos: manda el que se toca, también al volver a «Todos»', $dump($ran['partial'] ?? $ran));
        $check(($ran['restored'] ?? null) === [$first('&kind=a'), $first('&kind=b'), 'false,false,true'], 'e4 lo que trae elegido el diseño, y lo que el navegador restaura al volver atrás, recarga una sola vez', $dump($ran['restored'] ?? $ran));
        $check(($ran['failed'] ?? null) === [$first('&kind=a'), ['?offset=4&limit=3'], $first('&kind=a'), [...$first('&kind=b'), ...$first('&kind=b')]], 'e5 si el filtro falla, «Cargar más» sigue con las filas que se ven, volver a la página no insiste y pulsar otra vez el mismo botón lo reintenta', $dump($ran['failed'] ?? $ran));
        $check(($ran['form'] ?? null) === [true, 1, []], 'e6 un formulario que solo lleva filtros y no tiene action no navega al enviarlo', $dump($ran['form'] ?? $ran));
        $forgets = str_replace("reset ? filters : self.filters", 'reset ? filters : {}', $listsJs);
        $ranForgets = $node($browser, ['source' => $forgets]);
        $check($forgets !== $listsJs && is_array($ranForgets) && ($ranForgets['controls'] ?? null) !== ($ran['controls'] ?? null), 'e7 CANARIO: si «Cargar más» perdiera los filtros, e1 caería');

        //listRows() de la vista previa y SiteLists::data(), con los mismos datos: las mismas filas, next y final.
        $functions = '';
        foreach (['emptyRequested', 'exampleItems', 'valueOf', 'normalized', 'searchField', 'recordPageOf', 'withRecordUrls', 'needsText', 'searchWords', 'searchTest', 'activeFilters', 'listRows', 'addressCriteria'] as $name) {
            $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $pcsJs, $match) === 1 ? $match[0] : '';
        }
        $asks = [[0, 3, '', ['kind' => 'b']], [3, 3, '', ['kind' => 'b']], [0, 5, 'fila 1', ['kind' => 'b', 'year' => '2026']], [0, 5, '', ['kind' => 'B']], [0, 2, '', ['kind' => 'a', 'zz-otro' => 'x']]];
        $preview = $node('const w={PCS_DATA:{"zz-rows":a.data},location:{search:a.search}};const f=new Function("window","PREVIEW_LIST_ROWS",a.functions+";return [listRows,addressCriteria]")(w,20);'
            . 'process.stdout.write(JSON.stringify([a.asks.map(x=>{const p=f[0]("zz-rows",x[0],x[1],x[2],false,x[3]);return [p.items.map(i=>Number(i.title.slice(5))),p.next,p.isFinal]}),f[1]("zz-rows")]))', ['functions' => $functions, 'data' => $rowsContract !== null ? $script($rowsContract) : [], 'asks' => $asks, 'search' => '?kind=a&kind=%20b%00&zz=1&q=x+y&year=']);
        $server = array_map(function (array $ask) use ($context, $titles): array {
            $data = SiteLists::data('zz-rows', ['offset' => $ask[0], 'limit' => $ask[1], 'q' => ucfirst($ask[2])] + $ask[3], $context);
            return [$titles($data), $data['body']['next'] ?? null, $data['body']['isFinal']];
        }, $asks);
        $check(is_array($preview) && ($preview[0] ?? null) === $server, 'e8 la vista previa y la ruta de datos dan las mismas filas con los mismos filtros', $dump([$preview, $server]));
        $check(is_array($preview) && ($preview[1] ?? null) === ['params' => ['q', 'kind', 'year'], 'query' => 'x y', 'filters' => ['kind' => 'b']], 'e9 y la vista previa lee la dirección como el servidor', $dump($preview));
        echoTerminal(' ');

        //La regla de palabras: la del servidor y la de la vista previa, con los mismos textos.
        $texts = ['', '   ', 'Informe', "  informe\tGESTIÓN\nanual ", 'informe informe INFORME', 'uno dos tres cuatro cinco seis siete ocho nueve diez', 'ñandú ÑANDÚ', "n\u{0303}andu\u{0301}", 'ÁÉÍÓÚÜ àèìòù âêîôû ãõ ç Ÿ', "a\u{00A0}b\u{2003}c\u{3000}d\u{202F}e\u{0085}f\u{1680}g", "a\u{200B}b a\u{FEFF}b in\u{00AD}for\u{2060}me", "\u{0301}", "a\u{0301}\u{0308}", 'straße İstanbul ΣΊΣΥΦΟΣ Привет', '«hola», ¿qué? — 100%', '漢字 かな', '<script>zz(1)</script> "\' {{title}}', "x\u{180E}y\u{2028}z\u{205F}w"];
        $rowTexts = [['Informe de gestión anual', 'Ñandú'], ['uno dos tres cuatro cinco seis siete ocho', 'à b c'], ['<script>zz(1)</script> "', '\' {{title}} straße']];
        $words = $node('const f=new Function("window",a.functions+";return {searchWords,searchTest}")({});'
            . 'process.stdout.write(JSON.stringify(a.texts.map(t=>[f.searchWords(t),a.rows.map(r=>f.searchTest({fields:["x","y"]},{},t)({x:r[0],y:r[1]}))])))', ['functions' => $functions, 'texts' => $texts, 'rows' => $rowTexts]);
        $serverWords = array_map(fn (string $text): array => [SiteSearchIndex::words($text), array_map(fn (array $row): bool => SiteSearch::matches($text, ...$row), $rowTexts)], $texts);
        $differing = array_filter($serverWords, fn (array $one, int $index): bool => $one !== (is_array($words) ? $words[$index] ?? null : null), \ARRAY_FILTER_USE_BOTH);
        $check($differing === [] && $serverWords[3] === [['informe', 'gestion', 'anual'], [true, false, false]] && count($serverWords[5][0]) === 8 && $serverWords[5][1] === [false, true, false] && $serverWords[11] === [[], [false, false, false]], 'e10 las palabras de ' . count($texts) . ' búsquedas, y qué filas casan, son las mismas en el servidor y en la vista previa', $dump([$differing, $words]));
        $needs = ResourceRegistry::get('zz-needs');
        $needsAsks = [[0, 10, '', []], [3, 10, '  ', ['kind' => 'b']], [0, 10, 'GESTION informe', []], [0, 1, 'gestión', []], [1, 1, 'gestión', []], [0, 10, 'gestión', ['kind' => 'b']], [0, 10, 'arbol ñandu', []], [0, 10, 'informe nada', []], [0, 10, $hostile, []]];
        $needsPreview = $node('const f=new Function("window","PREVIEW_LIST_ROWS",a.functions+";return listRows")({PCS_DATA:{"zz-needs":a.data},location:{search:a.search}},20);'
            . 'process.stdout.write(JSON.stringify(a.asks.map(x=>{const p=f("zz-needs",x[0],x[1],x[2],false,x[3]);return [p.items.map(i=>i.title),p.next,p.isFinal,p.initial===true]})))', $needsInput = ['functions' => $functions, 'data' => $needs !== null ? $script($needs) : [], 'asks' => $needsAsks, 'search' => '']);
        $needsServer = array_map(function (array $ask) use ($context): array {
            $body = SiteLists::data('zz-needs', ['offset' => $ask[0], 'limit' => $ask[1], 'q' => $ask[2]] + $ask[3], $context)['body'];
            return [array_column($body['items'], 'title'), $body['next'] ?? null, $body['isFinal'], $body['initial'] ?? false];
        }, $needsAsks);
        $check($needsPreview === $needsServer && $needsServer[0] === [[], 0, true, true] && $needsServer[2][0] === ['Informe de Gestión', 'Gestión del agua'] && $needsServer[8][0] === [$hostile], 'e11 un buscador da lo mismo en la vista previa y en la ruta de datos: nada sin texto, y todas las palabras en cualquiera de sus campos', $dump([$needsPreview, $needsServer]));
        $forced = $node('const f=new Function("window","PREVIEW_LIST_ROWS",a.functions+";return listRows")({PCS_DATA:{"zz-needs":a.data},location:{search:"?pcs-vacio"}},20)("zz-needs",0,3,"",false,{});process.stdout.write(JSON.stringify([f.items,f.initial===true]))', $needsInput);
        $check($forced === [[], false], 'e12 ?pcs-vacio enseña su estado vacío', $dump($forced));

        //Lo que pinta la vista previa: paintList() sobre un contenedor de mentira con los tres moldes, y una <pcs-list>.
        $paintFunctions = $functions;
        foreach (['childTemplate', 'listNumber', 'paintList', 'renderList'] as $name) {
            $paintFunctions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $pcsJs, $match) === 1 ? $match[0] : '';
        }
        $paintedPreview = $node(<<<'JS'
            const out = a.searches.map((search) => {
                const shown = [];
                const template = (name) => ({ localName: 'template', content: { name, children: [] }, attrs: {}, hasAttribute: (n) => n === 'data-pcs-' + name, setAttribute(n, v) { this.attrs[n] = v } });
                const mold = template('');
                const box = { localName: 'div', children: [template('initial'), mold, template('empty')], insertBefore: (copy) => shown.push(copy.name), getAttribute: (n) => ({ 'data-pcs-list': 'zz-needs', 'data-pcs-url': '' })[n] ?? null, hasAttribute: (n) => n === 'data-pcs-url' };
                const document = { importNode: (content) => content, createDocumentFragment: () => ({ childNodes: [], appendChild() { shown.push('pcs-list') } }) };
                const f = new Function('window', 'document', 'URLSearchParams', 'PREVIEW_LIST_ROWS', 'paintedLists', 'rules', 'unsafePlaceholder', 'problemBox', 'listRow', 'renderSync', 'markInTemplate', 'fillNode', a.functions + ';return {paintList,renderList}')({ PCS_DATA: { 'zz-needs': a.data }, location: { search } }, document, URLSearchParams, 20, new WeakSet(), () => null, () => '', (e, text) => shown.push(text), (t, row) => ({ name: row.title, childNodes: [] }), () => { }, () => { }, () => { });
                f.paintList(box);
                f.renderList({ children: [mold], getAttribute: (n) => ({ resource: 'zz-needs', count: '2' })[n] ?? null, closest: () => null, replaceWith() { } }, 0);
                return [shown, mold.attrs['data-pcs-next'], mold.attrs['data-pcs-final'], mold.attrs['data-pcs-params']];
            });
            process.stdout.write(JSON.stringify(out));
            JS, ['functions' => $paintFunctions, 'searches' => ['', '?kind=b', '?q=informe+gestion', '?q=zz-nada', '?q='], 'data' => $needsInput['data']]);
        $check($paintedPreview === [[['initial'], '0', '1', 'q kind'], [['initial'], '0', '1', 'q kind'], [['Informe de Gestión', 'Gestión del agua'], '2', '1', 'q kind'], [['empty'], '0', '1', 'q kind'], [['initial'], '0', '1', 'q kind']], 'e13 y la pinta igual que el servidor: lo de antes de buscar, las filas o el vacío; una <pcs-list>, sin filas', $dump($paintedPreview));

        //Un dato con <script>, comillas o {{campo}}: los dos JavaScript lo ponen como texto y no lo vuelven a rellenar.
        $filled = [];
        foreach (['pcs.js' => $pcsJs, 'pcs-lists.js' => $listsJs] as $name => $source) {
            $code = '';
            foreach (['PLACEHOLDER', 'URL_ATTRIBUTES'] as $constant) {
                $code .= preg_match('/\tvar ' . $constant . ' = [^\n]+\n/', $source, $match) === 1 ? $match[0] : '';
            }
            foreach (['safeUrl', 'valueOf', 'fill', 'fillNode'] as $function) {
                $code .= preg_match('/\tfunction ' . $function . '\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
            }
            $filled[$name] = $node(<<<'JS'
                const text = (value) => ({ nodeType: 3, nodeValue: value, set textContent(v) { this.nodeValue = v }, set innerHTML(v) { throw new Error('innerHTML') } });
                const link = { nodeType: 1, attributes: [{ name: 'href', value: '{{url}}' }, { name: 'title', value: '{{year}}' }], setAttribute(n, v) { this.attributes.find((one) => one.name === n).value = v }, set innerHTML(v) { throw new Error('innerHTML') } };
                const nodes = [{ nodeType: 11 }, link, text('{{title}}'), text('{{ year }} fijo')];
                const document = { createTreeWalker: () => { let at = 0; return { currentNode: nodes[0], nextNode: () => nodes[++at] || null } } };
                new Function('document', 'NodeFilter', a.code + ';return fillNode')(document, {})(nodes[0], a.item, a.fields, 'zz-needs');
                process.stdout.write(JSON.stringify([...link.attributes.map((one) => one.value), nodes[2].nodeValue, nodes[3].nodeValue]));
                JS, ['code' => $code, 'item' => $needed[3], 'fields' => $fields]);
        }
        $asText = fn (string $href): array => [$href, $hostile, $hostile, "{$hostile} fijo"];
        $check($filled === ['pcs.js' => $asText(''), 'pcs-lists.js' => $asText('')], 'e14 el título, el resumen y el texto buscado salen tal cual, como texto y en un atributo, en los dos JavaScript; una dirección con javascript:, vacía', $dump($filled));
        echoTerminal(' ');

        echoTerminal('[6/6] El contrato del proyecto: una lista en cualquiera de sus formas');
        $refused = 0;
        foreach ([['*', 'Mal'], ['../x', 'zz-rows']] as [$target, $resource]) {
            try {
                SiteContract::requireList($target, $resource);
            } catch (\InvalidArgumentException $e) {
                $refused++;
            }
        }
        SiteContract::requireElement('index', '#zz-l');
        SiteContract::requireList('index', 'zz-rows', 1, 2);
        [$single, $several] = SiteContract::all();
        $check($refused === 2 && array_keys($single) === ['type', 'target', 'selector', 'match', 'min', 'message'] && array_keys($several) === ['type', 'target', 'selector', 'matches', 'min', 'max', 'message'] && $several['type'] === SiteContract::TYPE_ELEMENT, 'f1 requireList() viaja como una exigencia de elemento con varias coincidencias (`matches`); la de una sola, con su forma de siempre; un recurso o un destino que no valen se rechazan', $dump([$single, $several]));
        $mark = '<pcs-list resource="zz-rows"><template><b>{{title}}</b></template></pcs-list>';
        foreach (['atributo' => [$list, true], 'marca' => ["<p id=\"zz-l\"></p>{$mark}", true], 'las-dos' => [$list . $mark, true], 'ninguna' => ['<p id="zz-l"></p>', false], 'otro-recurso' => [$flat, false], 'tres' => [$list . $mark . $mark, false]] as $name => [$body, $isFine]) {
            $folder = $makePackage("lista-{$name}", $body);
            $php = array_values(array_filter($said($phpProblems($folder)), fn (string $one): bool => str_contains($one, SiteContract::FIX_SUFFIX)));
            $js = array_values(array_filter($said($jsProblems($folder, $checkJs)), fn (string $one): bool => str_contains($one, SiteContract::FIX_SUFFIX)));
            $check($php === $js && ($php === []) === $isFine, "f-{$name}: " . ($isFine ? 'cumple' : 'no cumple') . ', con el mismo texto en las dos', $dump(['php' => $php, 'js' => $js]));
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        $_GET = $previousGet;
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró y los registros vuelven a como estaban', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Los filtros de las listas del sitio público: contrato, ruta de datos, dirección, opciones, JavaScript y las dos puertas; y SiteContract::requireList().')->setEffects([CliActions::EFFECT_NONE])->register();
