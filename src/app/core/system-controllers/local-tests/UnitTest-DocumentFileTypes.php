<?php

//Los tipos de archivo de Documentos (documents_allowed_types): la lista, sus muestras por contenido, y los tres caminos por
//HTTP con un servidor propio. Escribe la opción, un usuario, un tipo y documentos zz-agente-dft-*, y lo retira en el finally.
//@areas src/app/classes/Documents/
//@requires-module Documents\DocumentsRoutes

use Documents\Controllers\DocumentsController;
use Documents\DocumentsMcp;
use Documents\Mappers\DocumentsMapper;
use Documents\Util\DocumentFileTypes;
use EventsLog\Mappers\LogsMapper;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Mcp\McpRouteDispatcher;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/document-file-types', function ($args) {

    echoTerminal("\e[33m[TEST:DocumentFileTypes] Los tipos de archivo que admite Documentos\e[39m");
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
    $balance = function () use (&$passed, &$failed): array {
        $total = $passed + $failed;
        echoTerminal(' ');
        echoTerminal($failed === 0
            ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
            : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
        return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];
    };

    $database = (new BaseModel())->getDatabase();
    if (!$check($database !== null, 'c0 hay conexión a la base')) {
        return $balance();
    }

    $option = DocumentFileTypes::CONFIG_NAME;
    $familia = 'zz-agente-dft-';
    $prefijo = $familia . bin2hex(random_bytes(3));
    $temporal = sys_get_temp_dir() . '/' . $prefijo;
    $lang = (string) get_config('default_lang');
    $ahora = date('Y-m-d H:i:s');
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $enMemoria = get_config($option);
    $enLaBase = SettingsModel::readFromDatabase($option);
    $avisado = new \ReflectionProperty(DocumentFileTypes::class, 'invalidLogged');
    $avisadoAntes = $avisado->getValue();
    $usuario = null;
    $tipo = null;
    $proceso = null;
    $puerto = 0;
    $raizDocumentos = append_to_path_system((string) get_config('upload_dir'), DocumentsController::UPLOAD_DIR);

    //Las entradas del registro que avisan de esta opción.
    $avisos = function () use ($option): int {
        $file = rtrim((string) constant('LOG_ERRORS_PATH'), '/\\') . '/' . GenericHandler::FILE_ENTRIES;
        $lines = is_file($file) ? (array) file($file, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) : [];
        return count(array_filter($lines, fn ($line): bool => is_string($line) && str_contains($line, "«{$option}»")));
    };
    //La lista se pone en la fila de la opción: el servidor propio la lee en cada petición.
    $ponLista = function (array $types) use ($option): void {
        if (!SettingsModel::setConfigValue($option, $types)) {
            throw new \RuntimeException('No se pudo escribir la opción de la prueba.');
        }
    };

    try {
        if (!mkdir("{$temporal}/sesiones", 0700, true)) {
            throw new \RuntimeException('No se pudo crear el temporal.');
        }
        $escribe = function (string $nombre, string $contenido) use ($temporal): string {
            if (file_put_contents("{$temporal}/{$nombre}", $contenido) === false) {
                throw new \RuntimeException("No se pudo escribir {$nombre}.");
            }
            return "{$temporal}/{$nombre}";
        };
        $empaqueta = function (string $nombre, array $entradas, ?string $sinComprimir = null) use ($temporal): string {
            $zip = new \ZipArchive();
            if ($zip->open("{$temporal}/{$nombre}", \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException("No se pudo crear {$nombre}.");
            }
            foreach ($entradas as $entrada => $contenido) {
                if (str_ends_with($entrada, '/')) {
                    $zip->addEmptyDir(rtrim($entrada, '/'));
                    continue;
                }
                $zip->addFromString($entrada, $contenido);
                if ($entrada === $sinComprimir) {
                    $zip->setCompressionName($entrada, \ZipArchive::CM_STORE);
                }
            }
            if (!$zip->close()) {
                throw new \RuntimeException("No se pudo cerrar {$nombre}.");
            }
            return "{$temporal}/{$nombre}";
        };
        $mime = fn (string $archivo): string => (string) (new \finfo(\FILEINFO_MIME_TYPE))->file($archivo);
        $vale = fn (string $archivo, ?string $nombre = null, ?array $tipos = null, bool $porContenido = true): bool => (new FileValidator(array_merge($tipos ?? DocumentFileTypes::DEFAULT_TYPES, $porContenido ? [FileValidator::BY_CONTENT] : []), 50))->validate($archivo, $nombre ?? basename($archivo));

        echoTerminal('[a] La opción: declarada, y de fábrica la misma lista en config.php y en el código');
        $check(ConfigOptions::isDeclared($option) && (ConfigOptions::all()[$option] ?? null) === ['owner' => DocumentFileTypes::class, 'shape' => ConfigOptions::SHAPE_JSON], 'a1 está declarada en el catálogo, de su clase y con forma JSON');
        $config = [];
        $configFuente = (string) file_get_contents(basepath('app/config/config.php'));
        if (preg_match('/^\$config\[\'documents_allowed_types\'\] = (\[.*?\]);/ms', $configFuente, $m) === 1) {
            $config = preg_match_all("/'([^']+)'/", $m[1], $claves) > 0 ? $claves[1] : [];
        }
        if (\Terminal\Distribution::isDistribution()) {
            $check($config !== [], 'a2 config.php trae la opción (en un clon, la lista es del proyecto)');
        } else {
            $check($config === DocumentFileTypes::DEFAULT_TYPES, 'a2 config.php trae la misma lista que rige sin él', (string) json_encode($config));
        }
        $pedidas = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'txt', 'csv', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'zip', 'rar', '7z'];
        set_config($option, DocumentFileTypes::DEFAULT_TYPES);
        $check(array_diff($pedidas, DocumentFileTypes::extensions()) === [] && array_intersect(['svg', 'html', 'htm', 'php', 'xml', 'js'], DocumentFileTypes::extensions()) === [], 'a3 entran los formatos de oficina, texto, imagen y archivo comprimido; ni SVG ni HTML', implode(', ', DocumentFileTypes::extensions()));
        echoTerminal('');

        echoTerminal('[b] Sin lista que valga rigen los de fábrica, con un aviso');
        $avisado->setValue(null, false);
        $antes = $avisos();
        set_config($option, false);
        $check(DocumentFileTypes::allowed() === DocumentFileTypes::DEFAULT_TYPES && $avisos() === $antes, 'b1 sin la opción (un config.php de antes), los de fábrica y sin aviso');
        $malas = ['vacía' => [], 'una clave desconocida entre buenas' => ['pdf', 'zz-no-existe'], 'no es una lista' => ['a' => 'pdf'], 'un texto' => 'pdf', 'no son textos' => [1, 2]];
        foreach ($malas as $caso => $mala) {
            $avisado->setValue(null, false);
            $antes = $avisos();
            set_config($option, $mala);
            $primera = DocumentFileTypes::allowed();
            $segunda = DocumentFileTypes::allowed();
            $check($primera === DocumentFileTypes::DEFAULT_TYPES && $segunda === $primera && $avisos() === $antes + 1, "b2 {$caso}: los de fábrica, y un solo aviso", 'avisos ' . ($avisos() - $antes));
        }
        set_config($option, ['pdf', 'png', 'pdf']);
        $check(DocumentFileTypes::allowed() === ['pdf', 'png'] && DocumentFileTypes::acceptAttribute() === '.pdf,.png' && DocumentFileTypes::extensionsText() === '.pdf, .png', 'b3 una lista buena manda, sin repetidos', (string) DocumentFileTypes::acceptAttribute());
        set_config($option, ['pdf', FileValidator::TYPE_ANY]);
        $check(DocumentFileTypes::extensions() === [] && DocumentFileTypes::acceptAttribute() === null && DocumentFileTypes::extensionsText() === null, 'b4 con TYPE_ANY, cualquiera: el campo no limita ni enumera');
        set_config($option, DocumentFileTypes::DEFAULT_TYPES);
        echoTerminal('');

        echoTerminal('[c] Los documentos legítimos, por contenido');
        $imagen = imagecreatetruecolor(4, 4);
        foreach (['jpg' => 'imagejpeg', 'png' => 'imagepng', 'gif' => 'imagegif', 'webp' => 'imagewebp'] as $extension => $funcion) {
            if (function_exists($funcion)) {
                $funcion($imagen, "{$temporal}/zz.{$extension}");
            }
        }
        $tipos = '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>';
        $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 16) . "\x3E\0\x03\0\xFE\xFF\x09\0\x06\0" . str_repeat("\0", 10) . "\x01\0\0\0\x01\0\0\0\0\0\0\0\0\x10\0\0\x02\0\0\0\x01\0\0\0\xFE\xFF\xFF\xFF\0\0\0\0\0\0\0\0" . str_repeat("\xFF", 436) . str_repeat("\0", 1024);
        //Un Office con contraseña y un OLE que no dice de qué programa es: los de LibreOffice, con lo que no mira libmagic a cero.
        $cifrado = (string) gzdecode((string) base64_decode('H4sIAAAAAAACA+3ZOwrCUBBG4d/4jC8UO0u3YW3vFkTFQhAJNu7AbbgEV6JL0IV4xxFuQG20jHA+OAl3IIQwZS7n/vV4Gt70YayygqWqvcxKXjc/9KQkzoKZ5WPDX7nHe4hVfYfPnde9hpd6Ta/ltb1O3HeIzwkAAAAAAAAAAAAACmKijebKtNdWOy210FQzn6z9uvLzNyMlb/+8f3lnxTsMivH9D7Qkz8gAIAAA'));
        $oleOffice = (string) gzdecode((string) base64_decode('H4sIAAAAAAACA+2au0oDQRiFjxs3yXpNmhD0ERRrwcYiCJaamBjvIgoWiRDWwuewsLHxBQTfwBcQbdJr6SNYZMcz2VkJUQu10Mj54GNmz+4Uu/8wzb8P9/nHq5upJ/SxgBQiEyDdkw3RXHLBieeyyBiTxEYMFB032hoOs34+tTXP0CwN6AgdpWN0nE7QSVf3vBu/C4QQYkBZoau0TCt0jVZpja7TOt2gm3SLbtMdd2bu/fDs1PkphBBCCCGEEEIIIYQQQvxPImN78N673CZe+659OTedO7/IYmb25brEzO/LbE+iiLiPn/T37drnzue5EAkF+G//fNh9kg7ivXgb3176aE2KLhb17cTv46OEExzgFA0cookQ5e68gX20cIZlZkd8otVNQhxz3uxZP89T8av92F0a/pH3fwVgswE3ACYAAA=='));
        $texto = "Informe: la señora Peña pidió información.\nCamión.\n";
        $utf16 = (string) mb_convert_encoding($texto, 'UTF-16LE', 'UTF-8');
        $buenos = [
            'pdf' => $escribe('zz.pdf', "%PDF-1.4\nzz\n"),
            'pdf con basura delante' => $escribe('zz-basura.pdf', "\x00\x01\x02\x80\x90 HTTP\r\n%PDF-1.4\nzz\n"),
            'docx' => $empaqueta('zz.docx', ['[Content_Types].xml' => $tipos, '_rels/.rels' => '<a/>', 'word/document.xml' => '<a/>']),
            'docx con customXml delante' => $empaqueta('zz-custom.docx', ['[Content_Types].xml' => $tipos, '_rels/.rels' => '<a/>', 'customXml/item1.xml' => str_repeat('<a/>', 10), 'customXml/_rels/item1.xml.rels' => '<a/>', 'customXml/itemProps1.xml' => '<a/>', 'docProps/app.xml' => '<a/>', 'word/document.xml' => '<a/>']),
            'xlsx' => $empaqueta('zz.xlsx', ['[Content_Types].xml' => $tipos, '_rels/.rels' => '<a/>', 'xl/workbook.xml' => '<a/>']),
            'pptx' => $empaqueta('zz.pptx', ['[Content_Types].xml' => $tipos, '_rels/.rels' => '<a/>', 'ppt/presentation.xml' => '<a/>']),
            'pptx que empieza por una carpeta' => $empaqueta('zz-carpeta.pptx', ['docProps/' => '', 'docProps/app.xml' => '<a/>', 'docProps/core.xml' => '<a/>', 'docProps/thumbnail.jpeg' => random_bytes(20000), 'ppt/' => '', 'ppt/presentation.xml' => '<a/>', 'ppt/presProps.xml' => '<a/>', '[Content_Types].xml' => $tipos]),
            'doc OLE' => $escribe('zz.doc', $ole),
            'xls OLE' => $escribe('zz.xls', $ole),
            'ppt OLE' => $escribe('zz.ppt', $ole),
            'docx con contraseña' => $escribe('zz-clave.docx', $cifrado),
            'xlsx con contraseña' => $escribe('zz-clave.xlsx', $cifrado),
            'pptx con contraseña' => $escribe('zz-clave.pptx', $cifrado),
            'doc OLE sin su programa' => $escribe('zz-office.doc', $oleOffice),
            'ppt OLE sin su programa' => $escribe('zz-office.ppt', $oleOffice),
            'xls OLE sin su programa' => $escribe('zz-office.xls', $oleOffice),
            'doc en RTF' => $escribe('zz-rtf.doc', "{\\rtf1\\ansi zz}"),
            'txt UTF-8' => $escribe('zz.txt', $texto),
            'txt con BOM' => $escribe('zz-bom.txt', "\xEF\xBB\xBF{$texto}"),
            'txt latin1' => $escribe('zz-latin1.txt', (string) mb_convert_encoding($texto, 'ISO-8859-1', 'UTF-8')),
            'txt UTF-16 con marca' => $escribe('zz-utf16.txt', "\xFF\xFE{$utf16}"),
            'txt UTF-16 sin marca' => $escribe('zz-utf16-sin.txt', $utf16),
            'txt vacío' => $escribe('zz-vacio.txt', ''),
            'txt de un byte' => $escribe('zz-un-byte.txt', 'a'),
            'txt con el fin de MS-DOS' => $escribe('zz-dos.txt', "hola\r\n\x1A"),
            'txt que es JSON' => $escribe('zz-json.txt', "{\"a\":1}\n"),
            'txt que es un guion' => $escribe('zz-sh.txt', "#!/bin/bash\necho 1\n"),
            'csv con comas' => $escribe('zz.csv', "a,b\nuno,dos\ntres,cuatro\n"),
            'csv con punto y coma' => $escribe('zz-pyc.csv', "a;b\n1;2\n"),
            'csv de una columna' => $escribe('zz-una.csv', "nombre\nAna\n"),
            'csv con HTML en una celda' => $escribe('zz-html-dentro.csv', "id,texto\n1,\"<p>hola</p><html><body>zz</body></html>\"\n"),
            'zip' => $empaqueta('zz.zip', ['a.txt' => 'zz']),
            'zip vacío' => $escribe('zz-vacio.zip', "PK\x05\x06" . str_repeat("\0", 18)),
            'zip que lleva dentro un documento' => $empaqueta('zz-custom.zip', ['[Content_Types].xml' => $tipos, '_rels/.rels' => '<a/>', 'customXml/item1.xml' => str_repeat('<a/>', 10), 'customXml/_rels/item1.xml.rels' => '<a/>', 'customXml/itemProps1.xml' => '<a/>', 'zz/a.txt' => 'zz']),
            'rar 4' => $escribe('zz-4.rar', (string) hex2bin('526172211a0700cf907300000d00000000000000')),
            'rar 5' => $escribe('zz-5.rar', (string) hex2bin('526172211a0701003392b5e50a01050600050101808000')),
            '7z' => $escribe('zz.7z', (string) hex2bin('377abcaf271c00048d9bd50f') . str_repeat("\0", 20)),
        ];
        foreach (['odt' => 'text', 'ods' => 'spreadsheet', 'odp' => 'presentation'] as $extension => $clase) {
            $entradas = ['mimetype' => "application/vnd.oasis.opendocument.{$clase}", 'content.xml' => '<a/>', 'META-INF/manifest.xml' => '<a/>'];
            $buenos[$extension] = $empaqueta("zz.{$extension}", $entradas, 'mimetype');
            $buenos["{$extension} con las entradas en otro orden"] = $empaqueta("zz-orden.{$extension}", array_reverse($entradas, true));
        }
        foreach (['jpg', 'png', 'gif', 'webp'] as $extension) {
            if (is_file("{$temporal}/zz.{$extension}")) {
                $buenos[$extension] = "{$temporal}/zz.{$extension}";
            }
        }
        foreach ($buenos as $caso => $archivo) {
            $propio = pathinfo($archivo, \PATHINFO_EXTENSION);
            $check($vale($archivo) && $vale($archivo, null, [$propio]), "c {$caso} se admite, con la lista entera y con su tipo solo ({$mime($archivo)})");
        }
        $sinReconocer = array_intersect_key($buenos, array_flip(['xlsx con contraseña', 'doc OLE sin su programa', 'pdf con basura delante', 'docx con customXml delante', 'pptx que empieza por una carpeta', 'ods con las entradas en otro orden', 'doc OLE', 'txt UTF-16 sin marca', 'zip que lleva dentro un documento', 'csv con HTML en una celda']));
        $check(count($sinReconocer) === 10 && array_filter($sinReconocer, fn (string $archivo): bool => $vale($archivo, null, null, false)) === [], 'c.0 CANARIO: esas muestras son de las que libmagic no reconoce: sin mirar el contenido se rechazan', implode(', ', array_map($mime, $sinReconocer)));
        echoTerminal('');

        echoTerminal('[d] Lo que no es lo que dice su nombre, fuera');
        $php = $escribe('zz-codigo', "<?php echo 'zz';\n");
        $html = $escribe('zz-pagina', "<!DOCTYPE html>\n<html><head><title>zz</title></head><body><script>1</script></body></html>\n");
        $htmlConPhp = $escribe('zz-mezcla', "<b>zz</b>\n<?php echo 1;\n");
        $svg = $escribe('zz-dibujo', '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>');
        $guionPhp = $escribe('zz-guion', "#!/usr/bin/env php\n<?php echo 1;\n");
        $guionDirecto = $escribe('zz-guion-directo', "#!/usr/bin/php\n\$a = 1;\n");
        foreach (['PHP' => $php, 'guion de PHP' => $guionPhp, 'guion de PHP sin su etiqueta' => $guionDirecto, 'HTML' => $html, 'HTML con PHP' => $htmlConPhp, 'SVG' => $svg] as $caso => $archivo) {
            $colados = array_values(array_filter(array_merge(DocumentFileTypes::extensions(), ['php', 'html', 'svg']), fn (string $extension): bool => $vale($archivo, "zz.{$extension}")));
            $check($colados === [], "d1 un {$caso} no se admite con ningún nombre", implode(', ', $colados));
        }
        $check(!$vale($buenos['txt UTF-8'], 'zz.pdf') && !$vale($buenos['csv con punto y coma'], 'zz.docx'), 'd2 un texto corriente solo vale como .txt o .csv, no con el nombre de otro formato de la lista');
        $check(!$vale($buenos['pdf con basura delante'], 'zz.txt'), 'd3 un binario llamado .txt se rechaza');
        $binario = $escribe('zz-binario', "\x01\x02\x80\x90\xA7" . str_repeat("\x03\x9F\xE1\x07", 64));
        $coladosBinario = array_values(array_filter(DocumentFileTypes::extensions(), fn (string $extension): bool => $vale($binario, "zz.{$extension}")));
        $check($mime($binario) === 'application/octet-stream' && $coladosBinario === [], 'd3b un binario que libmagic no reconoce no se admite con ningún nombre', $mime($binario) . ': ' . implode(', ', $coladosBinario));
        $check(!$vale($buenos['zip'], 'zz.docx') && !$vale($buenos['zip'], 'zz.odt') && !$vale($buenos['zip que lleva dentro un documento'], 'zz.docx'), 'd4 un ZIP cualquiera llamado .docx o .odt se rechaza: le faltan sus entradas');
        $check(!$vale($buenos['docx'], 'zz.pptx') && !$vale($buenos['doc OLE'], 'zz.docx'), 'd5 lo que vale por su contenido, solo con su extensión (uno que libmagic reconoce se mira por separado: su tipo y su extensión, cada uno en la lista)');
        $cortado = $escribe('zz-cortado.docx', substr((string) file_get_contents($buenos['docx']), 0, -40));
        $check(!$vale($cortado), 'd6 ni un paquete sin su índice entero');
        //La última entrada del índice dice medir más de lo que mide: el recorrido no acaba en su final.
        $descuadrado = (string) file_get_contents($buenos['docx']);
        $descuadrado = substr_replace($descuadrado, pack('v', 5), (int) strrpos($descuadrado, "PK\x01\x02") + 32, 2);
        $archivoDescuadrado = $escribe('zz-descuadrado.docx', $descuadrado);
        $check($mime($archivoDescuadrado) === 'application/zip' && !$vale($archivoDescuadrado), 'd7 ni uno cuyo índice no termina donde dice', $mime($archivoDescuadrado));
        $porContenido = new \ReflectionMethod(FileValidator::class, 'matchesByContent');
        $ole2 = array_map(fn (string $extension): bool => $porContenido->invoke(null, $buenos['doc OLE'], $extension, 'application/CDFV2') && !$porContenido->invoke(null, $buenos['txt UTF-8'], $extension, 'application/CDFV2'), ['doc', 'xls', 'ppt']);
        $check($ole2 === [true, true, true] && in_array('application/x-rar', FileValidator::MIME_TYPES[FileValidator::TYPE_RAR], true), 'd8 application/CDFV2 vale como OLE solo con su firma, y application/x-rar como RAR (libmagic no los da aquí: por el código)');
        echoTerminal('');

        echoTerminal('[g] Quien no lo pide no cambia: las listas de los demás, con lo que daban antes de existir esta opción');
        $nativo = fn (string $extension, string $documento): string => $empaqueta("zz-nativo.{$extension}", ['[Content_Types].xml' => $tipos, '_rels/.rels' => '<a/>', 'customXml/item1.xml' => str_repeat('<a/>', 10), 'customXml/_rels/item1.xml.rels' => '<a/>', $documento => '<a/>']);
        $buenos['docx reconocido'] = $nativo('docx', 'word/document.xml');
        $buenos['xlsx reconocido'] = $nativo('xlsx', 'xl/workbook.xml');
        $listas = [\Publications\Util\PublicationAttachmentStore::ALLOWED_TYPES, \Organizations\Controllers\OrganizationsController::RUT_ALLOWED_TYPES, [FileValidator::TYPE_XLSX]];
        //Adjuntos de Publicaciones, RUT de Organizaciones, importador de hojas de cálculo.
        $deAntes = [
            'xlsx con contraseña' => [false, false, false],
            'docx con contraseña' => [false, false, false],
            'doc OLE' => [false, false, false],
            'xls OLE' => [false, false, false],
            'doc OLE sin su programa' => [false, false, false],
            'doc en RTF' => [false, false, false],
            'pdf con basura delante' => [false, false, false],
            'xlsx' => [false, false, false],
            'docx con customXml delante' => [false, false, false],
            'txt UTF-8' => [false, false, false],
            'csv con comas' => [false, false, false],
            'zip' => [false, false, false],
            'pdf' => [true, true, false],
            'docx reconocido' => [true, false, false],
            'xlsx reconocido' => [true, false, true],
            'png' => [true, true, false],
        ];
        foreach ($deAntes as $caso => $esperado) {
            $muestra = $buenos[$caso] ?? '';
            $resultado = array_map(fn (array $lista): bool => $vale($muestra, null, $lista, false), $listas);
            $check($resultado === $esperado, "g {$caso} ({$mime($muestra)}): Publicaciones " . ($esperado[0] ? 'sí' : 'no') . ', RUT ' . ($esperado[1] ? 'sí' : 'no') . ', importador ' . ($esperado[2] ? 'sí' : 'no'), (string) json_encode($resultado));
        }
        $check(!array_key_exists(FileValidator::BY_CONTENT, FileValidator::EXTENSIONS) && FileValidator::extensionsFor(FileValidator::BY_CONTENT) === [] && !in_array(FileValidator::BY_CONTENT, array_merge(...$listas), true), 'g2 pedirlo no es un tipo: no añade extensiones, y ninguna de esas listas lo pide');
        echoTerminal('');

        echoTerminal('[e] La puerta MCP y el rechazo dicen los tipos');
        $check(DocumentFileTypes::explainRejection(__(FileValidator::LANG_GROUP, 'Tipo de archivo inválido.') . "\r\n") === __(FileValidator::LANG_GROUP, 'Tipo de archivo inválido.') . ' ' . sprintf(__(DocumentsMcp::LANG_GROUP, 'Tipos de archivo admitidos: %s.'), DocumentFileTypes::extensionsText()) && DocumentFileTypes::explainRejection('zz otro motivo') === 'zz otro motivo', 'e1 el rechazo por el tipo los enumera; por otro motivo, no');
        DocumentsMcp::refreshFileTypes();
        $campo = fn (): array => array_column(McpToolRegistry::get(DocumentsMcp::TOOL_CREATE)?->fileFields() ?? [], null, 'name')['document'] ?? [];
        $check(($campo()['accept'] ?? null) === array_map(fn (string $e): string => ".{$e}", DocumentFileTypes::extensions()), 'e2 documents_create declara en su campo los tipos que rigen', (string) json_encode($campo()));
        $deFabrica = McpToolRegistry::get(DocumentsMcp::TOOL_CREATE);
        $enFiles = fn (string $archivo, string $nombre): array => ['document' => ['name' => $nombre, 'type' => '', 'tmp_name' => $archivo, 'error' => \UPLOAD_ERR_OK, 'size' => (int) filesize($archivo)]];
        $rechazados = array_values(array_filter(['docx con contraseña', 'xlsx con contraseña', 'xlsx', 'doc OLE', 'txt con BOM', 'csv con punto y coma'], fn (string $caso): bool => $deFabrica === null || McpRouteDispatcher::filesRejection($deFabrica, $enFiles($buenos[$caso], basename($buenos[$caso]))) !== null));
        $check($rechazados === [], 'e2b y pide que valgan por su contenido: los que libmagic no reconoce pasan la puerta', implode(', ', $rechazados));
        $check(str_contains(DocumentsMcp::externalInstructions(), (string) DocumentFileTypes::extensionsText()) && !str_contains(DocumentsMcp::externalInstructions(), '${'), 'e3 y las instrucciones para programas, también');
        set_config($option, ['pdf']);
        DocumentsMcp::refreshFileTypes();
        $herramienta = McpToolRegistry::get(DocumentsMcp::TOOL_CREATE);
        $check(($campo()['accept'] ?? null) === ['.pdf'] && $herramienta !== null && McpRouteDispatcher::filesRejection($herramienta, $enFiles($buenos['pdf'], 'zz.pdf')) === null && str_contains((string) (McpRouteDispatcher::filesRejection($herramienta, $enFiles($buenos['txt UTF-8'], 'zz.txt'))['message'] ?? ''), '(.pdf)'), 'e4 con otra lista, la puerta se rehace: admite el PDF y rechaza el TXT antes de gastar el ticket', (string) json_encode($campo()));
        set_config($option, [FileValidator::TYPE_ANY]);
        DocumentsMcp::refreshFileTypes();
        $check(($campo()['accept'] ?? null) === [] && str_contains(DocumentsMcp::externalInstructions(), __(DocumentsMcp::LANG_GROUP, 'cualquier tipo salvo los que el servidor ejecutaría, como .php, .phtml o .htaccess')), 'e5 con TYPE_ANY no limita, y lo dice');
        set_config($option, $enMemoria);
        DocumentsMcp::refreshFileTypes();
        $delModulo = McpToolRegistry::get(DocumentsMcp::TOOL_CREATE);
        if ($delModulo !== null) {
            $delClon = DocumentsMcp::createTool()->withArgumentCheck([DocumentsMcp::class, 'createCheck']);
            McpToolRegistry::replace($delClon);
            set_config($option, ['pdf']);
            DocumentsMcp::refreshFileTypes();
            $trasRefrescar = McpToolRegistry::get(DocumentsMcp::TOOL_CREATE);
            set_config($option, $enMemoria);
            McpToolRegistry::replace($delModulo);
            $check($trasRefrescar === $delClon, 'e6 la puerta que puso un clon no se rehace, aunque conserve el resumen de fábrica');
        }
        echoTerminal('');

        echoTerminal('[f] Por HTTP, con un servidor propio: alta, edición y formulario');
        $u = new UsersModel();
        $u->username = "{$prefijo}-root";
        $u->email = "{$prefijo}-root@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Tipos';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_ROOT;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuario = (int) $u->id;
        $meta = json_encode(['baseLang' => $lang, 'langData' => new \stdClass]);
        $database->prepare('INSERT INTO `' . DocumentTypesMapper::TABLE . '` (documentTypeName, folder, status, createdAt, createdBy, meta) VALUES (?, ?, 1, ?, ?, ?)')->execute(["{$prefijo}-tipo", "{$prefijo}-tipo", $ahora, $usuario, $meta]);
        $tipo = (int) $database->lastInsertId();

        $sonda = stream_socket_server('tcp://127.0.0.1:0');
        if ($sonda === false) {
            throw new \RuntimeException('Sin puerto libre.');
        }
        $puerto = (int) substr((string) strrchr((string) stream_socket_get_name($sonda, false), ':'), 1);
        //RETORNO-IGNORADO: la sonda solo servía para que el sistema diera un puerto.
        fclose($sonda);
        $raiz = rtrim(str_replace('\\', '/', basepath('')), '/');
        //Con ARRAY, sin shell intermedio: proc_terminate() mata al servidor. Las subidas quedan de este usuario.
        $proceso = proc_open([PHP_BINARY, '-d', "session.save_path={$temporal}/sesiones", '-S', "127.0.0.1:{$puerto}", '-t', $raiz, "{$raiz}/index.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias);
        $vivo = false;
        for ($espera = 0; $espera < 100 && !$vivo; $espera++) {
            $conexion = @fsockopen('127.0.0.1', $puerto, $errno, $errstr, 0.2);
            $vivo = $conexion !== false;
            if ($conexion === false) {
                usleep(50000);
            } else {
                //RETORNO-IGNORADO: solo se preguntaba si el puerto responde.
                fclose($conexion);
            }
        }
        if (!$check($vivo, "f0 CANARIO: el servidor propio escucha en 127.0.0.1:{$puerto}")) {
            throw new \RuntimeException('Sin servidor propio no hay subida real.');
        }
        set_config('current_user', (object) ['id' => $usuario]);
        set_config('pcsphp_current_user_stored', null);
        //RETORNO-IGNORADO: fija el usuario de la prueba, el que da permiso a routeName().
        getLoggedFrameworkUser(true);
        $token = UserSessions::issueToken($usuario);
        $peticion = function (string $url, ?array $campos = null) use ($puerto, $token): array {
            $prefijoCli = rtrim((string) parse_url(baseurl(), \PHP_URL_PATH), '/');
            $ruta = (string) parse_url($url, \PHP_URL_PATH);
            $ruta = '/' . ltrim($prefijoCli !== '' && str_starts_with($ruta, $prefijoCli) ? substr($ruta, strlen($prefijoCli)) : $ruta, '/');
            $handle = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($handle, [
                CURLOPT_URL => "http://127.0.0.1:{$puerto}{$ruta}",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => array_merge([SessionToken::headerName() . ": {$token}"], $campos !== null ? ['X-Requested-With: XMLHttpRequest'] : []),
            ] + ($campos !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $campos] : []));
            $body = curl_exec($handle);
            $body = is_string($body) ? $body : '';
            $json = json_decode($body, true);
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'json' => is_array($json) ? $json : []];
        };
        $cuerpo = fn (string $nombre, array $mas = []): array => ['lang' => $lang, 'documentType' => $tipo, 'documentName' => "{$prefijo}-{$nombre}"] + $mas;
        $sube = fn (string $archivo, string $nombre): \CURLFile => new \CURLFile($archivo, 'application/pdf', "{$prefijo}-{$nombre}");
        $filas = fn (string $nombre): array => $database->query('SELECT id, document, folder FROM `' . DocumentsMapper::TABLE . '` WHERE documentName = ' . $database->quote("{$prefijo}-{$nombre}"))->fetchAll(\PDO::FETCH_ASSOC);
        $enDisco = fn (string $nombre): array => glob("{$raizDocumentos}/*/{$prefijo}-{$nombre}*") ?: [];
        $rutaAlta = DocumentsController::routeName('actions-add', [], true);
        $rutaEdicion = DocumentsController::routeName('actions-edit', [], true);

        $ponLista(DocumentFileTypes::DEFAULT_TYPES);
        $r = $peticion($rutaAlta, $cuerpo('bueno', ['document' => $sube($buenos['pptx que empieza por una carpeta'], 'bueno.pptx')]));
        $creado = $filas('bueno')[0] ?? [];
        $check(($r['json']['success'] ?? null) === true && $creado !== [] && count($enDisco('bueno')) === 1, 'f1 el alta con un tipo admitido crea la fila y su archivo', mb_substr($r['body'], 0, 300));
        $rechazos = ['php.pdf' => $php, 'pagina.txt' => $html, 'pagina.html' => $html, 'dibujo.svg' => $svg, 'video.mp4' => $buenos['zip']];
        foreach ($rechazos as $nombre => $archivo) {
            $r = $peticion($rutaAlta, $cuerpo("malo-{$nombre}", ['document' => $sube($archivo, "malo-{$nombre}")]));
            $check(($r['json']['success'] ?? null) === false && str_contains((string) ($r['json']['message'] ?? ''), (string) DocumentFileTypes::extensionsText()) && $filas("malo-{$nombre}") === [] && $enDisco('malo-') === [], "f2 el alta con {$nombre} se rechaza diciendo los que valen, y no queda ni fila ni archivo", mb_substr((string) ($r['json']['message'] ?? $r['body']), 0, 200));
        }

        $id = (int) ($creado['id'] ?? 0);
        $original = $enDisco('bueno')[0] ?? '';
        $huella = is_file($original) ? md5_file($original) : '';
        $r = $peticion($rutaEdicion, $cuerpo('bueno', ['id' => $id, 'description' => 'zz', 'document' => $sube($html, 'nuevo.txt')]));
        $check(($r['json']['success'] ?? null) === false && str_contains((string) ($r['json']['message'] ?? ''), (string) DocumentFileTypes::extensionsText()) && ($filas('bueno')[0] ?? []) === $creado && $enDisco('nuevo') === [] && is_file($original) && md5_file($original) === $huella, 'f3 editar CON un archivo no admitido se rechaza: la fila y el archivo de antes, intactos', mb_substr((string) ($r['json']['message'] ?? $r['body']), 0, 200));

        $ponLista([FileValidator::TYPE_PDF]);
        $r = $peticion($rutaEdicion, $cuerpo('bueno', ['id' => $id, 'description' => 'zz editado']));
        $descripcion = (string) $database->query('SELECT description FROM `' . DocumentsMapper::TABLE . "` WHERE id = {$id}")->fetchColumn();
        $check(($r['json']['success'] ?? null) === true && $descripcion === 'zz editado' && ($filas('bueno')[0]['document'] ?? null) === ($creado['document'] ?? '') && is_file($original) && md5_file($original) === $huella, 'f4 con su tipo ya fuera de la lista, editar SIN cambiar el archivo guarda y lo conserva', mb_substr($r['body'], 0, 300));
        $r = $peticion($rutaAlta, $cuerpo('solo-pdf', ['document' => $sube($buenos['pptx que empieza por una carpeta'], 'solo-pdf.pptx')]));
        $check(($r['json']['success'] ?? null) === false && str_contains((string) ($r['json']['message'] ?? ''), ' .pdf.') && $filas('solo-pdf') === [] && $enDisco('solo-pdf') === [], 'f5 y el alta con ese tipo se rechaza: manda la lista del proyecto', mb_substr((string) ($r['json']['message'] ?? $r['body']), 0, 200));

        $formularios = ['alta' => DocumentsController::routeName('forms-add', [], true), 'edición' => DocumentsController::routeName('forms-edit', ['id' => $id, 'lang' => $lang], true)];
        foreach ($formularios as $caso => $url) {
            $r = $peticion($url);
            $check($r['status'] === 200 && preg_match('/<input type="file" name="document"[^>]*accept=\'\.pdf\'/', $r['body']) === 1 && str_contains($r['body'], sprintf(__(DocumentsMcp::LANG_GROUP, 'Tipos de archivo admitidos: %s.'), '.pdf')), "f6 el formulario de {$caso} limita el campo y dice los tipos", "HTTP {$r['status']}");
        }
        $ponLista([FileValidator::TYPE_ANY]);
        foreach ($formularios as $caso => $url) {
            $r = $peticion($url);
            $check($r['status'] === 200 && preg_match('/<input type="file" name="document"[^>]*accept=/', $r['body']) === 0 && str_contains($r['body'], 'name="document"') && !str_contains($r['body'], 'document-file-types'), "f7 con TYPE_ANY, el de {$caso} no limita ni enumera", "HTTP {$r['status']}");
        }
        $r = $peticion($rutaAlta, $cuerpo('cualquiera', ['document' => $sube($buenos['zip'], 'cualquiera.mp4')]));
        $check(($r['json']['success'] ?? null) === true && count($filas('cualquiera')) === 1, 'f8 y el alta admite cualquiera', mb_substr($r['body'], 0, 300));

        $ponLista(DocumentFileTypes::DEFAULT_TYPES);
        $r = $peticion($rutaAlta, $cuerpo('clave', ['document' => $sube($buenos['docx con contraseña'], 'clave.docx')]));
        $check(($r['json']['success'] ?? null) === true && count($filas('clave')) === 1 && count($enDisco('clave')) === 1, 'f9 el alta admite un docx con contraseña', mb_substr($r['body'], 0, 300));
        $r = $peticion($rutaEdicion, $cuerpo('bueno', ['id' => $id, 'description' => 'zz', 'document' => $sube($buenos['xlsx con contraseña'], 'cambio.xlsx')]));
        $check(($r['json']['success'] ?? null) === true && count($enDisco('cambio')) === 1 && md5_file($enDisco('cambio')[0]) === md5_file($buenos['xlsx con contraseña']), 'f10 y la edición, cambiar el archivo por un xlsx con contraseña', mb_substr($r['body'], 0, 300));
        echoTerminal('');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        echoTerminal('[z] Limpieza');
        if (is_resource($proceso)) {
            //RETORNO-IGNORADO: si no muere, z2 lo delata con el temporal ocupado o el puerto abierto.
            proc_terminate($proceso);
            //RETORNO-IGNORADO: tras proc_terminate() el código de salida es el de la señal.
            proc_close($proceso);
        }
        set_config($option, $enMemoria);
        $avisado->setValue(null, $avisadoAntes);
        $repuesta = $enLaBase === null ? SettingsModel::deleteConfigValue($option) : SettingsModel::setConfigValue($option, $enLaBase);
        DocumentsMcp::refreshFileTypes();
        set_config('current_user', false);
        set_config('pcsphp_current_user_stored', null);
        $carpetas = [];
        //Por familia de prefijo: barre también lo que dejara una corrida anterior cortada.
        foreach ($database->query('SELECT id, folder FROM `' . DocumentsMapper::TABLE . '` WHERE documentName LIKE ' . $database->quote("{$familia}%"))->fetchAll(\PDO::FETCH_ASSOC) as $fila) {
            if (preg_match('/^[a-z0-9]+$/', (string) $fila['folder']) === 1) {
                $carpetas[] = "{$raizDocumentos}/{$fila['folder']}";
            }
            $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([DocumentsMapper::TABLE, (string) $fila['id']]);
            $database->prepare('DELETE FROM `' . DocumentsMapper::TABLE . '` WHERE id = ?')->execute([(int) $fila['id']]);
        }
        foreach (glob("{$raizDocumentos}/*/{$familia}*") ?: [] as $suelto) {
            $carpetas[] = dirname($suelto);
        }
        if ($tipo !== null) {
            $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([DocumentTypesMapper::TABLE, (string) $tipo]);
            $database->prepare('DELETE FROM `' . DocumentTypesMapper::TABLE . '` WHERE id = ?')->execute([$tipo]);
        }
        if ($usuario !== null) {
            $database->prepare('DELETE FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND (createdBy = ? OR textMessageVariables LIKE ?)')->execute([$maxLog, $usuario, "%{$prefijo}%"]);
            $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $usuario]);
            $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$usuario]);
            $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$usuario]);
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$usuario]);
        }
        foreach (array_merge(array_unique($carpetas), ["{$temporal}/sesiones", $temporal]) as $carpeta) {
            foreach (glob("{$carpeta}/*") ?: [] as $archivo) {
                if (is_file($archivo)) {
                    //RETORNO-IGNORADO: lo comprueba z2.
                    unlink($archivo);
                }
            }
            if (is_dir($carpeta)) {
                //RETORNO-IGNORADO: lo comprueba z2.
                @rmdir($carpeta);
            }
        }
        $restos = 0;
        foreach ([[DocumentsMapper::TABLE, 'documentName'], [DocumentTypesMapper::TABLE, 'documentTypeName'], [UsersModel::TABLE, 'username']] as [$tabla, $columna]) {
            $restos += (int) $database->query("SELECT COUNT(*) FROM `{$tabla}` WHERE `{$columna}` LIKE " . $database->quote("{$prefijo}%"))->fetchColumn();
        }
        $check($restos === 0 && $repuesta && SettingsModel::readFromDatabase($option) == $enLaBase, 'z1 no queda ninguna fila de la prueba y la opción está como estaba', "quedan {$restos}");
        $check(array_filter(array_merge($carpetas, [$temporal]), 'file_exists') === [] && (glob("{$raizDocumentos}/*/{$prefijo}*") ?: []) === [], 'z2 ni sus archivos ni el temporal');
    }

    return $balance();

})->setDescription('Los tipos de archivo que admite Documentos: la opción documents_allowed_types, las muestras de cada formato por su contenido, y el alta, la edición, el formulario y la puerta MCP con la misma lista.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES, CliActions::EFFECT_NETWORK])->register();
