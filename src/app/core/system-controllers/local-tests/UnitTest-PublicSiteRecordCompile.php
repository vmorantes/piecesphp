<?php

//La ficha de un recurso en el sitio por marcas, del lado del compilador y de la importación: la meta pcs-record, el molde
//data-pcs-record, el campo html, records.json, PCS_RECORDS en parts.js y el formato 3 de rules.json.
//@areas nucleo

use PiecesPHP\PublicSite\CompiledView;
use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/record-compile', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteRecordCompile] La ficha de un recurso: compilador, importación, records.json y parts.js\e[39m");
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

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-record-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-record';
    $page = fn (string $body, string $head = ''): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title>{$head}<script src=\".pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n";
    $meta = fn (string $resource): string => "<meta name=\"pcs-record\" content=\"{$resource}\">";
    $mold = '<article class="zz-ficha" data-pcs-record="zz-rec"><template><h1>{{title}}</h1><img src="{{image}}" alt=""><div class="zz-cuerpo">{{content}}</div></template></article>';

    //Un paquete: páginas (nombre => HTML entero), partes (nombre => HTML) y su pcs.json con el formato pedido.
    $makePackage = function (string $name, array $pages, array $parts = [], int $format = 4) use ($root): string {
        $folder = "{$root}/{$name}";
        foreach ($pages as $file => $html) {
            SiteImporter::write("{$folder}/site/{$file}.html", $html);
        }
        SiteImporter::write("{$folder}/site/parts/vacia.html", "<p>ZZ</p>\n");
        foreach ($parts as $file => $html) {
            SiteImporter::write("{$folder}/site/parts/{$file}.html", $html);
        }
        SiteImporter::write("{$folder}/pcs.json", '{"name":"zz-record","formatVersion":' . $format . ',"files":{}}');
        foreach (DesignerKit::dataScripts() as $relative => $content) {
            SiteImporter::write("{$folder}/site/{$relative}", $content);
        }
        return $folder;
    };
    $importer = fn (string $folder, string $name = 'zz-record'): SiteImporter => new SiteImporter($folder, $name, "{$root}/view", "{$root}/statics", "{$root}/backups");
    //Los errores, como los ve el diseñador: archivo, texto y qué hacer.
    $errors = fn (array $problems): array => array_values(array_map(fn (array $p): string => "{$p['file']} | {$p['message']} | {$p['fix']}", array_filter($problems, fn (array $p): bool => $p['level'] === 'error')));
    $has = fn (array $errors, string $expected): bool => in_array($expected, $errors, true);
    $dump = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = SiteContract::swapForTesting(null);
    try {
        $fields = [
            'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Título ZZ'],
            'url' => ['type' => ResourceContract::TYPE_URL, 'example' => '#'],
            'image' => ['type' => ResourceContract::TYPE_IMAGE, 'example' => 'https://example.com/zz.png'],
            'content' => ['type' => ResourceContract::TYPE_HTML, 'example' => '<p>ZZ cuerpo</p>'],
        ];
        ResourceRegistry::register(new ResourceContract('zz-rec', $fields, fn (int $count): array => []));
        ResourceRegistry::register(new ResourceContract('zz-otro', $fields, fn (int $count): array => []));
        $index = $page('<p>ZZ portada</p>');

        echoTerminal('[1/4] Una ficha buena: se importa y su molde se compila a la operación que lo pinta');
        $good = $makePackage('buena', ['index' => $index, 'ficha' => $page($mold, $meta('zz-rec'))], [], 2);
        $import = $importer($good)->import();
        $check($import['ok'] && $errors($import['problems']) === [], 'a1 un paquete de formato 2 con una ficha se importa sin errores', $dump($import['problems']));
        $recordsFile = "{$root}/view/{$site}/" . PublicSite::RECORDS_FILE;
        $check(is_file($recordsFile) && file_get_contents($recordsFile) === "{\n    \"zz-rec\": \"ficha\"\n}\n", 'a2 records.json queda en app/view/<sitio>/ con {"recurso": "página"}', $dump(@file_get_contents($recordsFile)));
        $partsJs = (string) @file_get_contents("{$root}/view/{$site}/parts/parts.js");
        $check(preg_match('/\nwindow\.PCS_RESOURCES = [^\n]*\nwindow\.PCS_RECORDS = \{\n\t"zz-rec": "ficha"\n\}\n/', $partsJs) === 1, 'a3 parts.js lleva window.PCS_RECORDS justo después de PCS_RESOURCES', $partsJs);
        $check(str_contains(DesignerKit::partsScript([], ['index']), "\nwindow.PCS_RECORDS = {}\n") && DesignerKit::literal(['zz-rec' => 'ficha']) === "{\n\t\"zz-rec\": \"ficha\"\n}", 'a4 sin fichas, window.PCS_RECORDS = {}; con fichas, el literal() de siempre');
        $manifest = json_decode((string) @file_get_contents("{$root}/view/{$site}/pcs.json"), true);
        $check(MarkRules::formatVersion() === 4 && is_array($manifest) && ($manifest['formatVersion'] ?? null) === 4, 'a5 rules.json está en el formato 4 y la importación lo escribe en pcs.json', $dump($manifest));
        $empty = $makePackage('sin-fichas', ['index' => $index]);
        $emptyImport = $importer($empty, 'zz-record-vacio')->import();
        $check($emptyImport['ok'] && file_get_contents("{$root}/view/zz-record-vacio/" . PublicSite::RECORDS_FILE) === "{}\n", 'a6 sin fichas, records.json es {}');

        $compiled = (new Compiler($site, ['index', 'ficha'], ['vacia'], ['zz-rec' => 'ficha']))->compile($page($mold, $meta('zz-rec')), Compiler::KIND_PAGE, 'ficha');
        $text = CompiledView::describe($compiled['pieces']);
        $check($compiled['problems'] === [] && str_contains($text, "«record 'zz-rec', [") && str_contains($text, '<div class="zz-cuerpo">{{!content}}</div>') && str_contains($text, '{{@image}}') && str_contains($text, '<h1>{{title}}</h1>'), 'a7 el molde pasa a la operación record, con {{!content}} (único contenido), {{@image}} y {{title}}', $dump([$compiled['problems'], $text]));
        $check(!str_contains($text, '<template') && str_contains($text, '<article class="zz-ficha" data-pcs-record="zz-rec">') && !str_contains($text, 'name="pcs-record"'), 'a8 el contenedor se queda; la <template> y la meta no salen al servir');
        $spaced = (new Compiler($site, ['ficha'], [], []))->compile($page('<div data-pcs-record="zz-rec"><template><section>' . "\n  {{ content }}\n" . '</section></template></div>', $meta('zz-rec')), Compiler::KIND_PAGE, 'ficha');
        $check($spaced['problems'] === [] && str_contains(CompiledView::describe($spaced['pieces']), "<section>\n  {{!content}}\n</section>"), 'a9 con espacios alrededor sigue siendo el único contenido', $dump($spaced));
        $inPart = (new Compiler($site, ['ficha'], ['zz'], []))->compile($meta('zz-rec') . '<p>ZZ</p>', Compiler::KIND_PART, 'zz');
        $check(count($inPart['problems']) === 1 && ($inPart['problems'][0]['fix'] ?? '') === 'Llévala a la página de la ficha.' && !str_contains(CompiledView::describe($inPart['pieces']), 'pcs-record'), 'a10 una meta pcs-record en una parte es error (T16) y no sale al servir', $dump($inPart));
        $alone = (new Compiler($site, ['ficha'], [], []))->compile($page('<div class="zz-solo" data-pcs-record="zz-rec"><template>' . "\n  {{ content }}\n" . '</template></div>', $meta('zz-rec')), Compiler::KIND_PAGE, 'ficha');
        $check($alone['problems'] === [] && str_contains(CompiledView::describe($alone['pieces']), "\n  {{!content}}\n") && !str_contains(CompiledView::describe($alone['pieces']), '<template'), 'a11 S6: <template>{{content}}</template> se admite y pasa a {{!content}}', $dump($alone));
        $anchors = (new Compiler($site, ['index', 'ficha'], [], []))->compile($page('<a href="#zz-page">ZZ</a><div data-pcs-record="zz-rec"><template><a href="#zz-mold">ZZ</a></template></div>', $meta('zz-rec')), Compiler::KIND_PAGE, 'ficha');
        $anchorPart = (new Compiler($site, ['index', 'ficha'], ['zz'], []))->compile('<a href="#zz-part">ZZ</a>', Compiler::KIND_PART, 'zz');
        $check($anchors['problems'] === [] && $anchorPart['problems'] === [] && substr_count(CompiledView::describe($anchors['pieces']), "«here '#zz-") === 2 && substr_count(CompiledView::describe($anchorPart['pieces']), "«here '#zz-") === 1 && !str_contains(CompiledView::describe($anchors['pieces']) . CompiledView::describe($anchorPart['pieces']), '«page '), 'a14 «#x» se compila a la dirección de lo que se pinta, escapada: en la página, en el molde y en una parte', $dump([$anchors, $anchorPart]));
        $bodyMeta = $page('<p>ZZ</p>' . $meta('zz-rec') . $mold);
        $inBody = (new Compiler($site, ['ficha'], [], []))->compile($bodyMeta, Compiler::KIND_PAGE, 'ficha');
        $check($inBody['problems'] === [] && str_contains(CompiledView::describe($inBody['pieces']), "«record 'zz-rec'") && !str_contains(CompiledView::describe($inBody['pieces']), 'name="pcs-record"') && Compiler::declaredRecords($bodyMeta) === ['zz-rec'], 'a12 una meta pcs-record en el <body> cuenta como si estuviera en el <head> y no sale al servir', $dump($inBody));
        $bodyImport = $importer($makePackage('meta-en-body', ['index' => $index, 'ficha' => $bodyMeta]), 'zz-record-body')->import();
        $check($bodyImport['ok'] && file_get_contents("{$root}/view/zz-record-body/" . PublicSite::RECORDS_FILE) === "{\n    \"zz-rec\": \"ficha\"\n}\n", 'a13 y la importación la lleva a records.json', $dump($bodyImport['problems']));
        echoTerminal(' ');

        echoTerminal('[2/4] Cada error, con su texto y su «qué hacer» tal como sale al importar');
        $cases = [
            'T1' => [['index' => $index, 'ficha' => $page($mold, $meta('zz-rec') . $meta('zz-rec'))], [], 'site/ficha.html | Esta página declara dos veces de qué recurso es la ficha. | Deja una sola <meta name="pcs-record">.'],
            'T2' => [['index' => $index, 'ficha-a' => $page($mold, $meta('zz-rec')), 'ficha-b' => $page($mold, $meta('zz-rec'))], [], 'site/ficha-b.html | Dos páginas son la ficha de «zz-rec»: «ficha-a» y «ficha-b». | Deja la meta pcs-record en una sola.'],
            'T3' => [['index' => $index, 'ficha' => $page('<p>ZZ</p>', $meta('zz-nada'))], [], 'site/ficha.html | La ficha pcs-record="zz-nada" pide un recurso que no existe (' . implode(', ', array_keys(ResourceRegistry::all())) . '). | Ese recurso no está registrado en el proyecto: lo registra el equipo del proyecto en el routes() de uno de sus módulos (ResourceRegistry). Pídeselo o corrige el nombre.'],
            'T4' => [['index' => $page($mold, $meta('zz-rec'))], [], 'site/index.html | La portada y la página de contacto no pueden ser la ficha de un recurso. | Pon la meta pcs-record en una página propia.'],
            'T4-contacto' => [['index' => $index, 'contact' => $page($mold, $meta('zz-rec'))], [], 'site/contact.html | La portada y la página de contacto no pueden ser la ficha de un recurso. | Pon la meta pcs-record en una página propia.'],
            'T5' => [['index' => $index, 'ficha' => $page('<p>ZZ</p>', $meta('zz-rec'))], [], 'site/ficha.html | Esta página es la ficha de «zz-rec», pero no tiene ningún elemento con data-pcs-record. | Marca dónde van los datos: <article data-pcs-record="zz-rec"><template>…</template></article>.'],
            'T6' => [['index' => $page($mold)], [], 'site/index.html | data-pcs-record="zz-rec" solo puede ir en la página que es la ficha de «zz-rec». | Añade <meta name="pcs-record" content="zz-rec"> en su <head>, o quita el atributo.'],
            'T6-otro' => [['index' => $index, 'ficha' => $page($mold . str_replace('"zz-rec"', '"zz-otro"', $mold), $meta('zz-rec'))], [], 'site/ficha.html | data-pcs-record="zz-otro" solo puede ir en la página que es la ficha de «zz-otro». | Añade <meta name="pcs-record" content="zz-otro"> en su <head>, o quita el atributo.'],
            'T7' => [['index' => $page('<pcs-part name="zz"></pcs-part>'), 'ficha' => $page($mold, $meta('zz-rec'))], ['zz' => $mold], 'site/parts/zz.html | data-pcs-record no puede ir en una parte: una parte se pinta en todas las páginas. | Llévalo a la página de la ficha.'],
            'T8-marca' => [['index' => $page('<pcs-link page="ficha">ZZ</pcs-link>'), 'ficha' => $page($mold, $meta('zz-rec'))], [], 'site/index.html | Un enlace a la ficha de un recurso no lleva a ningún registro. | Enlaza la ficha desde una lista, con {{url}}.'],
            'T8-enlace' => [['index' => $page('<a href="ficha.html">ZZ</a>'), 'ficha' => $page($mold, $meta('zz-rec'))], [], 'site/index.html | Un enlace a la ficha de un recurso no lleva a ningún registro. | Enlaza la ficha desde una lista, con {{url}}.'],
            'T9-atributo' => [['index' => $index, 'ficha' => $page('<div data-pcs-record="zz-rec"><template><a href="#" title="{{content}}">ZZ</a></template></div>', $meta('zz-rec'))], [], 'site/ficha.html | El campo «{{content}}» lleva HTML: solo puede ser el único contenido de un elemento. | Ponlo solo dentro de un elemento: <div>{{content}}</div>.'],
            'T9-mezclado' => [['index' => $index, 'ficha' => $page('<div data-pcs-record="zz-rec"><template><p>ZZ {{content}}</p></template></div>', $meta('zz-rec'))], [], 'site/ficha.html | El campo «{{content}}» lleva HTML: solo puede ser el único contenido de un elemento. | Ponlo solo dentro de un elemento: <div>{{content}}</div>.'],
            'T9-junto-a-otro' => [['index' => $index, 'ficha' => $page('<div data-pcs-record="zz-rec"><template><p><b>ZZ</b>{{content}}</p></template></div>', $meta('zz-rec'))], [], 'site/ficha.html | El campo «{{content}}» lleva HTML: solo puede ser el único contenido de un elemento. | Ponlo solo dentro de un elemento: <div>{{content}}</div>.'],
            'T10-atributo' => [['index' => $page('<div data-pcs-list="zz-rec"><template><div>{{content}}</div></template></div>')], [], 'site/index.html | El campo «{{content}}» lleva HTML y no se pinta en una lista. | Úsalo en la ficha, no en el molde de la lista.'],
            'T10-marca' => [['index' => $page('<pcs-list resource="zz-rec"><template><div>{{content}}</div></template></pcs-list>')], [], 'site/index.html | El campo «{{content}}» lleva HTML y no se pinta en una lista. | Úsalo en la ficha, no en el molde de la lista.'],
        ];
        $folders = [];
        foreach ($cases as $name => [$pages, $parts, $expected]) {
            $folders[$name] = $makePackage(strtolower($name), $pages, $parts);
            $found = $errors($importer($folders[$name])->check());
            $check($has($found, $expected), "b-{$name}: «{$expected}»", $dump($found));
        }
        //Los del anexo: el único error de su paquete, sin otro texto repetido ni de lista.
        $inner = fn (string $html): string => '<article data-pcs-record="zz-rec"><template><h1>{{title}}</h1>' . $html . '</template></article>';
        $only = [
            'T11' => [['index' => $index, 'ficha' => $page('<article data-pcs-record="zz-rec"><h1>ZZ</h1></article>', $meta('zz-rec'))], [], 'site/ficha.html | El elemento data-pcs-record="zz-rec" no tiene una <template> dentro: es el molde con el que se pinta la ficha. | Pon dentro una <template> con los {{campos}}.'],
            'T12-atributo' => [['index' => $index, 'ficha' => $page($inner('<ul data-pcs-list="zz-rec"><template><li>{{title}}</li></template></ul>'), $meta('zz-rec'))], [], 'site/ficha.html | Hay una lista dentro del molde de una ficha: el molde pinta un solo registro. | Saca la lista del molde.'],
            'T12-marca' => [['index' => $index, 'ficha' => $page($inner('<pcs-list resource="zz-rec"><template><li>{{title}}</li></template></pcs-list>'), $meta('zz-rec'))], [], 'site/ficha.html | Hay una lista dentro del molde de una ficha: el molde pinta un solo registro. | Saca la lista del molde.'],
            'T13-lista' => [['index' => $page('<div data-pcs-list="zz-rec"><template><div data-pcs-record="zz-rec">{{title}}</div></template></div>')], [], 'site/index.html | data-pcs-record no puede ir dentro del molde de una lista ni de otra ficha. | Sácalo del molde.'],
            'T13-marca' => [['index' => $page('<pcs-list resource="zz-rec"><template><div data-pcs-record="zz-rec">{{title}}</div></template></pcs-list>')], [], 'site/index.html | data-pcs-record no puede ir dentro del molde de una lista ni de otra ficha. | Sácalo del molde.'],
            'T13-ficha' => [['index' => $index, 'ficha' => $page($inner('<div data-pcs-record="zz-rec"><template>{{title}}</template></div>'), $meta('zz-rec'))], [], 'site/ficha.html | data-pcs-record no puede ir dentro del molde de una lista ni de otra ficha. | Sácalo del molde.'],
            'T14' => [['index' => $index, 'ficha' => $page($mold . '<div data-pcs-list="zz-rec" data-pcs-record="zz-rec"><template><p>{{title}}</p></template></div>', $meta('zz-rec'))], [], 'site/ficha.html | Un elemento no puede ser lista y ficha a la vez. | Usa data-pcs-list o data-pcs-record, no los dos.'],
            'T15' => [['index' => $index, 'ficha' => $page('<p>ZZ</p>', '<meta name="pcs-record" content=" ">')], [], 'site/ficha.html | La meta pcs-record no dice de qué recurso es la ficha. | Escribe el recurso: <meta name="pcs-record" content="publications">.'],
            'T16' => [['index' => $page('<pcs-part name="zz"></pcs-part>'), 'ficha' => $page($mold, $meta('zz-rec'))], ['zz' => $meta('zz-rec') . '<p>ZZ</p>'], 'site/parts/zz.html | La meta pcs-record no puede ir en una parte. | Llévala a la página de la ficha.'],
            'S6-mezclado' => [['index' => $index, 'ficha' => $page('<div data-pcs-record="zz-rec"><template>ZZ {{content}}</template></div>', $meta('zz-rec'))], [], 'site/ficha.html | El campo «{{content}}» lleva HTML: solo puede ser el único contenido de un elemento. | Ponlo solo dentro de un elemento: <div>{{content}}</div>.'],
            'S5-noscript' => [['index' => $index, 'ficha' => $page($inner('<noscript>ZZ</noscript>'), $meta('zz-rec'))], [], 'site/ficha.html | Un <noscript> no puede ir en el molde de una ficha: el navegador lo lee distinto que la importación; sácalo. | Corrígelo y vuelve a abrir CHECK.html antes de importar.'],
        ];
        foreach ($only as $name => [$pages, $parts, $expected]) {
            $found = $errors($importer($makePackage(strtolower($name), $pages, $parts))->check());
            $check($found === [$expected], "b-{$name}: «{$expected}», y solo ese", $dump($found));
        }
        $listMold = $errors($importer($makePackage('lista-en-lista', ['index' => $page('<pcs-list resource="zz-rec"><template><li>{{title}}<pcs-list resource="zz-rec"><template>{{title}}</template></pcs-list></li></template></pcs-list>')]))->check());
        $check($listMold !== [] && !str_contains($dump($listMold), 'molde de una ficha'), 'b-lista-en-lista: en una lista, una lista dentro sigue con su texto de siempre (no T12)', $dump($listMold));
        //La revisión de JTL, con las mismas páginas que f13 de la suite del kit: los mismos errores que check.js.
        $t17 = fn (string $attribute, string $where): string => "site/r.html | {$attribute} está dentro de <{$where}>: el navegador lo lee distinto que la importación. | Sácalo de ahí.";
        $reviewPage = $page('<article data-pcs-record="zz-rec"><template data-pcs-empty>v</template><template><h1>{{title}}</h1></template></article>' . "\n"
            . '<svg><g data-pcs-record="zz-rec"><template><text>{{title}}</text></template></g></svg>' . "\n"
            . '<noscript><ul data-pcs-list="zz-rec"><template><li>x</li></template></ul></noscript>' . "\n"
            . '<math><mrow data-pcs-list="zz-rec"><template><mi>{{title}}</mi></template></mrow></math>', $meta('zz-rec'));
        $reviewFound = $errors($importer($makePackage('revision', ['index' => $index, 'r' => $reviewPage]))->check());
        sort($reviewFound);
        $reviewWant = [$t17('data-pcs-record', 'svg'), $t17('data-pcs-list', 'noscript'), $t17('data-pcs-list', 'math')];
        sort($reviewWant);
        $check($reviewFound === $reviewWant, 'b-T17: data-pcs-record y data-pcs-list dentro de <svg>, <math> o <noscript> son error, con el texto de check.js, y nada más (la <template> del vacío no es el molde: M2)', $dump($reviewFound));
        $badName = $errors($importer($makePackage('nombre-malo', ['index' => $index, 's' => $page('<p>s</p>', '<meta name="pcs-record" content="A B">')]))->check());
        $check(count($badName) === 2 && str_contains($badName[0] . $badName[1], 'pcs-record="A B" pide un recurso que no existe') && $has($badName, 'site/s.html | Esta página es la ficha de «A B», pero no tiene ningún elemento con data-pcs-record. | Marca dónde van los datos: <article data-pcs-record="A B"><template>…</template></article>.'), 'b-B2: un recurso con un nombre no válido da error, como en check.js (que no tiene datos de ejemplo)', $dump($badName));
        $spacedMeta = $page($mold, '<meta name="pcs-record" content=" zz-rec ">');
        $check($errors($importer($makePackage('meta-con-espacios', ['index' => $index, 'ficha' => $spacedMeta]))->check()) === [] && Compiler::declaredRecords($spacedMeta) === ['zz-rec'], 'b-B1: la meta con espacios alrededor del recurso vale, como en check.js, y records.json lleva el nombre sin ellos');
        $only3 = [
            'T4-solo' => [['index' => $page($mold, $meta('zz-rec'))], 'site/index.html | La portada y la página de contacto no pueden ser la ficha de un recurso. | Pon la meta pcs-record en una página propia.'],
            'T4-recurso-malo' => [['index' => $page(str_replace('"zz-rec"', '"zz-nada"', $mold), $meta('zz-nada'))], 'site/index.html | La portada y la página de contacto no pueden ser la ficha de un recurso. | Pon la meta pcs-record en una página propia.'],
            'T14-solo' => [['index' => $index, 'ficha' => $page('<div data-pcs-list="zz-rec" data-pcs-record="zz-rec"><template><p>{{title}}</p></template></div>', $meta('zz-rec'))], 'site/ficha.html | Un elemento no puede ser lista y ficha a la vez. | Usa data-pcs-list o data-pcs-record, no los dos.'],
        ];
        foreach ($only3 as $name => [$pages, $expected]) {
            $found = $errors($importer($makePackage(strtolower($name), $pages))->check());
            $check($found === [$expected], "b-B3-{$name}: «{$expected}», y solo ese, como en check.js", $dump($found));
        }
        //H1: un {{campo}} que rewriteUrl() guarda en su marca («assets/…», «#…») se comprueba como los demás.
        foreach (['src-assets' => '<img src="assets/{{!content}}.png" alt="">', 'href-ancla' => '<a href="#{{!content}}">x</a>', 'srcset' => '<img srcset="assets/{{!content}} 1x" alt="">'] as $name => $html) {
            $found = $errors($importer($makePackage("h1-{$name}", ['index' => $index, 'ficha' => $page('<div data-pcs-record="zz-rec"><template>' . $html . '<div>{{content}}</div></template></div>', $meta('zz-rec'))]))->check());
            $check(str_contains($dump($found), '{{!content}} no es un campo del recurso «zz-rec»'), "b-H1-{$name}: un {{!campo}} escondido en una URL reescrita es error", $dump($found));
        }
        $hiddenHtml = $errors($importer($makePackage('h1-html-en-ancla', ['index' => $index, 'ficha' => $page('<div data-pcs-record="zz-rec"><template><a href="#{{content}}">x</a></template></div>', $meta('zz-rec'))]))->check());
        $check($has($hiddenHtml, 'site/ficha.html | El campo «{{content}}» lleva HTML: solo puede ser el único contenido de un elemento. | Ponlo solo dentro de un elemento: <div>{{content}}</div>.'), 'b-H1-html: un campo html en una URL reescrita («#{{content}}») es T9', $dump($hiddenHtml));
        $emptyFirst = (new Compiler($site, ['ficha'], [], []))->compile($page('<article data-pcs-record="zz-rec"><template data-pcs-empty>ZZ vacío</template><template><h1>{{title}}</h1></template></article>', $meta('zz-rec')), Compiler::KIND_PAGE, 'ficha');
        $check($emptyFirst['problems'] === [] && str_contains(CompiledView::describe($emptyFirst['pieces']), "«record 'zz-rec', [<h1>{{title}}</h1>]»"), 'b-M2: con una <template data-pcs-empty> delante, el molde es la otra, como en check.js y pcs.js', $dump($emptyFirst));
        echoTerminal(' ');

        echoTerminal('[3/4] El formato: un paquete 2 se importa; uno más nuevo que el lector falla diciendo por qué');
        //El mismo mecanismo que hace fallar un paquete de formato 3 en un framework que lee el 2: aquí, el 4 en el lector 3.
        $future = $makePackage('formato-futuro', ['index' => $index], [], MarkRules::formatVersion() + 1);
        $futureErrors = $errors($importer($future, 'zz-record-futuro')->check());
        $check($has($futureErrors, 'pcs.json | El sitio usa una versión del formato (' . (MarkRules::formatVersion() + 1) . ') que este proyecto no conoce (' . MarkRules::formatVersion() . '). | Actualiza el framework del proyecto, o exporta de nuevo el sitio desde él.'), 'c1 un formato mayor que el del lector se rechaza con su motivo', $dump($futureErrors));
        $check($import['ok'], 'c2 y el de formato 2 se importó (a1)');
        echoTerminal(' ');

        echoTerminal('[4/4] Lo que no es error');
        $listOk = $makePackage('lista-sin-html', ['index' => $page('<div data-pcs-list="zz-rec"><template><a href="{{url}}">{{title}}</a></template></div>'), 'ficha' => $page($mold, $meta('zz-rec'))]);
        $check($errors($importer($listOk)->check()) === [], 'd1 una lista del mismo recurso sin el campo html no da error, ni enlazando con {{url}}', $dump($errors($importer($listOk)->check())));
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La ficha de un recurso en el sitio por marcas: meta pcs-record, molde data-pcs-record, campo html, records.json y parts.js.')->setEffects([CliActions::EFFECT_NONE])->register();
