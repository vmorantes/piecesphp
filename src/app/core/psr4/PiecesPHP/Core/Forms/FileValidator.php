<?php

/**
 * FileValidator.php
 */
namespace PiecesPHP\Core\Forms;

/**
 * FileValidator.
 *
 * Clase para validar tipos de archivos subidos.
 *
 * @package     PiecesPHP\Core\Forms
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2019
 */
class FileValidator
{

    //Definición de constantes para los tipos de archivos permitidos
    const TYPE_ANY = 'any';
    const TYPE_ALL_IMAGES = 'image/*';
    const TYPE_ALL_AUDIOS = 'audio/*';
    const TYPE_ALL_VIDEOS = 'video/*';

    /**
     * No es un tipo: en la lista, pide que un legítimo que libmagic no reconoce valga por su contenido (matchesByContent()).
     * Solo para quien guarda y entrega: a quien lee el archivo (un importador) le deja pasar un Office cifrado.
     */
    const BY_CONTENT = 'by-content';

    //Tipos específicos de archivos permitidos (imagenes, documentos, audios, videos)
    const TYPE_JPG = 'jpg';
    const TYPE_JPEG = 'jpeg';
    const TYPE_WEBP = 'webp';
    const TYPE_GIF = 'gif';
    const TYPE_PNG = 'png';
    const TYPE_SVG = 'svg';
    const TYPE_GEOJSON = 'geojson';
    const TYPE_JSON = 'json';

    const TYPE_XLSX = 'xlsx';
    const TYPE_XLS = 'xls';
    const TYPE_CSV = 'csv';
    const TYPE_PDF = 'pdf';
    const TYPE_DOC = 'doc';
    const TYPE_DOCX = 'docx';
    //PowerPoint y ZIP (H347): opcionales; ningún campo del framework los pide. Un ZIP se guarda y se descarga, nunca se abre.
    const TYPE_PPT = 'ppt';
    const TYPE_PPTX = 'pptx';
    const TYPE_ZIP = 'zip';
    //Opcionales, como los tres de arriba: los pide quien los quiera.
    const TYPE_ODT = 'odt';
    const TYPE_ODS = 'ods';
    const TYPE_ODP = 'odp';
    const TYPE_TXT = 'txt';
    const TYPE_RAR = 'rar';
    const TYPE_7Z = '7z';

    const TYPE_MP3 = 'mp3';
    const TYPE_OGG = 'ogg';
    const TYPE_WEBM = 'webm';
    const TYPE_WAV = 'wav';
    const TYPE_AAC = 'aac';

    const TYPE_MP4 = 'mp4';
    const TYPE_AVI = 'avi';
    const TYPE_MOV = 'mov';
    const TYPE_WMV = 'wmv';
    const TYPE_FLV = 'flv';

    /**
     * Mapeo de tipos MIME permitidos para cada tipo de archivo.
     */
    const MIME_TYPES = [
        self::TYPE_ANY => [],
        self::TYPE_ALL_IMAGES => [
            'image/gif',
            'image/jpg',
            'image/jpeg',
            'image/x-icon',
            'image/svg+xml',
            'image/svg',
            'image/tiff',
            'image/webp',
            'image/png',
        ],
        self::TYPE_ALL_AUDIOS => [
            'audio/mpeg',
            'audio/mp3',
            'audio/ogg',
            'audio/wav',
            'audio/aac',
            'audio/x-wav',
            'audio/webm',
        ],
        self::TYPE_ALL_VIDEOS => [
            'video/mp4',
            'video/avi',
            'video/quicktime',
            'video/x-ms-wmv',
            'video/x-flv',
            'video/webm',
        ],
        self::TYPE_JPG => [
            'image/jpg',
            'image/jpeg',
            'image/webp',
        ],
        self::TYPE_JPEG => [
            'image/jpeg',
            'image/jpg',
            'image/webp',
        ],
        self::TYPE_WEBP => [
            'image/jpeg',
            'image/jpg',
            'image/webp',
        ],
        self::TYPE_GIF => [
            'image/gif',
        ],
        self::TYPE_PNG => [
            'image/png',
        ],
        self::TYPE_SVG => [
            'image/svg+xml',
            'image/svg',
        ],
        self::TYPE_XLSX => [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ],
        self::TYPE_XLS => [
            'application/vnd.ms-excel',
            'application/msexcel',
            'application/x-msexcel',
            'application/x-ms-excel',
            'application/vnd.ms-excel',
            'application/x-excel',
            'application/x-dos_ms_excel',
            'application/xls',
        ],
        self::TYPE_CSV => [
            'text/comma-separated-values',
            'text/csv',
            'application/csv',
            'application/excel',
            'application/vnd.ms-excel',
            'application/vnd.msexcel',
            'text/anytext',
        ],
        self::TYPE_PDF => [
            'application/pdf',
            'application/x-pdf',
            'application/acrobat',
            'applications/vnd.pdf',
            'text/pdf',
            'text/x-pdf',
        ],
        self::TYPE_DOC => [
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-word.document.macroEnabled.12',
        ],
        self::TYPE_DOCX => [
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-word.document.macroEnabled.12',
        ],
        self::TYPE_PPT => [
            'application/vnd.ms-powerpoint',
        ],
        self::TYPE_PPTX => [
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ],
        //libmagic da application/zip a cualquier archivo con el registro final de un ZIP: validate() exige además la firma.
        self::TYPE_ZIP => [
            'application/zip',
        ],
        self::TYPE_ODT => [
            'application/vnd.oasis.opendocument.text',
        ],
        self::TYPE_ODS => [
            'application/vnd.oasis.opendocument.spreadsheet',
        ],
        self::TYPE_ODP => [
            'application/vnd.oasis.opendocument.presentation',
        ],
        //text/plain lo da casi todo lo que no es binario: validate() lo ata a la extensión .txt.
        self::TYPE_TXT => [
            'text/plain',
        ],
        self::TYPE_RAR => [
            'application/vnd.rar',
            'application/x-rar',
        ],
        self::TYPE_7Z => [
            'application/x-7z-compressed',
        ],
        self::TYPE_MP3 => [
            'audio/mpeg3',
            'audio/x-mpeg-3',
            'audio/mp3',
            'audio/mpeg',
        ],
        self::TYPE_OGG => [
            'audio/ogg',
        ],
        self::TYPE_WEBM => [
            'audio/webm',
            'video/webm',
        ],
        self::TYPE_WAV => [
            'audio/wav',
            'audio/x-wav',
        ],
        self::TYPE_AAC => [
            'audio/aac',
        ],
        self::TYPE_MP4 => [
            'video/mp4',
        ],
        self::TYPE_AVI => [
            'video/avi',
        ],
        self::TYPE_MOV => [
            'video/quicktime',
        ],
        self::TYPE_WMV => [
            'video/x-ms-wmv',
        ],
        self::TYPE_FLV => [
            'video/x-flv',
        ],
        self::TYPE_GEOJSON => [
            'application/geo+json',
            'application/json',
        ],
        self::TYPE_JSON => [
            'application/json',
        ],
    ];

    /**
     * Extensiones de archivos permitidas para cada tipo.
     */
    const EXTENSIONS = [
        self::TYPE_ANY => [],
        self::TYPE_ALL_IMAGES => [
            'gif',
            'jpg',
            'jpeg',
            'ico',
            'svg',
            'tiff',
            'webp',
            'png',
        ],
        self::TYPE_ALL_AUDIOS => [
            'mp3',
            'ogg',
            'wav',
            'aac',
            'webm',
        ],
        self::TYPE_ALL_VIDEOS => [
            'mp4',
            'avi',
            'mov',
            'wmv',
            'flv',
            'webm',
        ],
        self::TYPE_JPG => [
            'jpg',
            'jpeg',
            'webp',
        ],
        self::TYPE_JPEG => [
            'jpeg',
            'jpg',
            'webp',
        ],
        self::TYPE_WEBP => [
            'jpeg',
            'jpg',
            'webp',
        ],
        self::TYPE_GIF => [
            'gif',
        ],
        self::TYPE_PNG => [
            'png',
        ],
        self::TYPE_SVG => [
            'svg',
        ],
        self::TYPE_XLSX => [
            'xlsx',
        ],
        self::TYPE_XLS => [
            'xls',
        ],
        self::TYPE_CSV => [
            'csv',
        ],
        self::TYPE_PDF => [
            'pdf',
        ],
        self::TYPE_DOC => [
            'docx',
            'doc',
            'docm',
        ],
        self::TYPE_DOCX => [
            'docx',
            'doc',
            'docm',
        ],
        self::TYPE_PPT => [
            'ppt',
        ],
        self::TYPE_PPTX => [
            'pptx',
        ],
        self::TYPE_ZIP => [
            'zip',
        ],
        self::TYPE_ODT => [
            'odt',
        ],
        self::TYPE_ODS => [
            'ods',
        ],
        self::TYPE_ODP => [
            'odp',
        ],
        self::TYPE_TXT => [
            'txt',
        ],
        self::TYPE_RAR => [
            'rar',
        ],
        self::TYPE_7Z => [
            '7z',
        ],
        self::TYPE_MP3 => [
            'mp3',
        ],
        self::TYPE_OGG => [
            'ogg',
        ],
        self::TYPE_WEBM => [
            'webm',
        ],
        self::TYPE_WAV => [
            'wav',
        ],
        self::TYPE_AAC => [
            'aac',
        ],
        self::TYPE_MP4 => [
            'mp4',
        ],
        self::TYPE_AVI => [
            'avi',
        ],
        self::TYPE_MOV => [
            'mov',
        ],
        self::TYPE_WMV => [
            'wmv',
        ],
        self::TYPE_FLV => [
            'flv',
        ],
        self::TYPE_GEOJSON => [
            'geojson',
            'json',
        ],
        self::TYPE_JSON => [
            'json',
        ],
    ];

    /**
     * Descripciones legibles de los tipos de archivo permitidos.
     */
    const DISPLAY = [
        self::TYPE_ANY => 'Cualquier archivo',
        self::TYPE_ALL_IMAGES => 'Cualquier imagen',
        self::TYPE_ALL_AUDIOS => 'Cualquier audio',
        self::TYPE_ALL_VIDEOS => 'Cualquier video',
        self::TYPE_JPG => 'Imagen JPG',
        self::TYPE_JPEG => 'Imagen JPG',
        self::TYPE_WEBP => 'Imagen WEBP',
        self::TYPE_GIF => 'Imagen GIF',
        self::TYPE_PNG => 'Imagen PNG',
        self::TYPE_SVG => 'SVG',
        self::TYPE_XLSX => 'XLSX (Excel)',
        self::TYPE_XLS => 'XLS (Excel)',
        self::TYPE_CSV => 'CSV',
        self::TYPE_PDF => 'PDF',
        self::TYPE_DOC => 'DOC (Word)',
        self::TYPE_DOCX => 'DOCX (Word)',
        self::TYPE_PPT => 'PPT (PowerPoint)',
        self::TYPE_PPTX => 'PPTX (PowerPoint)',
        self::TYPE_ZIP => 'ZIP',
        self::TYPE_ODT => 'ODT (Writer)',
        self::TYPE_ODS => 'ODS (Calc)',
        self::TYPE_ODP => 'ODP (Impress)',
        self::TYPE_TXT => 'TXT',
        self::TYPE_RAR => 'RAR',
        self::TYPE_7Z => '7Z',
        self::TYPE_MP3 => 'MP3',
        self::TYPE_OGG => 'OGG',
        self::TYPE_WEBM => 'WEBM',
        self::TYPE_WAV => 'WAV',
        self::TYPE_AAC => 'AAC',
        self::TYPE_MP4 => 'MP4',
        self::TYPE_AVI => 'AVI',
        self::TYPE_MOV => 'MOV',
        self::TYPE_WMV => 'WMV',
        self::TYPE_FLV => 'FLV',
        self::TYPE_GEOJSON => 'GEOJSON',
        self::TYPE_JSON => 'JSON',
    ];

    /**
     * Los formatos que son un ZIP por dentro, por extensión: las entradas que tienen que estar (acabada en «/», una carpeta).
     */
    const PACKAGE_ENTRIES = [
        'docx' => ['[Content_Types].xml', 'word/'],
        'docm' => ['[Content_Types].xml', 'word/'],
        'xlsx' => ['[Content_Types].xml', 'xl/'],
        'pptx' => ['[Content_Types].xml', 'ppt/'],
        'odt' => ['content.xml', 'META-INF/manifest.xml'],
        'ods' => ['content.xml', 'META-INF/manifest.xml'],
        'odp' => ['content.xml', 'META-INF/manifest.xml'],
    ];

    /**
     * Lo que da libmagic a un contenedor OLE que no sabe de qué programa es.
     */
    const OLE_MIME_TYPES = ['application/x-ole-storage', 'application/vnd.ms-office', 'application/CDFV2'];

    /**
     * Lo que se lee como mucho del índice de un ZIP y del principio de un texto o de un PDF, en bytes.
     */
    const PACKAGE_INDEX_MAX_BYTES = 8 * 1024 * 1024;
    const TEXT_HEAD_BYTES = 8192;
    const PDF_HEAD_BYTES = 1024;

    /**
     * @var array Lista de tipos de archivos aceptados.
     */
    protected $acceptedTypes = [];

    /**
     * @var string Mensaje de error en la validación.
     */
    protected $message = '';

    /**
     * @var int|float|null Tamaño máximo de archivo permitido en MB (de 1000 × 1000 bytes); null, sin límite.
     */
    protected $maxFileSizeMB = 0;

    /**
     * Grupo de lenguaje para mensajes de error.
     */
    const LANG_GROUP = 'FileValidator';

    /**
     * Constructor.
     *
     * @param string[] $accepted_types Lista de tipos de archivos aceptados.
     * @param int|null $max_size_mb Tamaño máximo permitido en MB.
     */
    public function __construct(array $accepted_types = [], ?int $max_size_mb = null)
    {

        //Definición de tipos aceptados
        $accepted_types = array_map(
            function ($item) {
                return trim($item);
            },
            array_filter($accepted_types, function ($item) {
                $is_string = is_string($item);
                if (!$is_string) {
                    throw new \TypeError(__(self::LANG_GROUP, 'El parámetro $accepted_types debe ser de tipo string[]'));
                }
                return $is_string;
            })
        );
        $this->acceptedTypes = $accepted_types;

        //Determinar el tamaño máximo permitido: sin uno explícito, el menor de los dos de PHP, en bytes.
        if (is_null($max_size_mb)) {
            $post_max = ini_get('post_max_size');
            $upload_max = ini_get('upload_max_filesize');
            $max_bytes = self::defaultMaxBytes(is_string($post_max) ? $post_max : '0', is_string($upload_max) ? $upload_max : '0');
            $this->maxFileSizeMB = $max_bytes === null ? null : $max_bytes / 1000 / 1000;
        } else {
            $this->maxFileSizeMB = $max_size_mb;
        }

    }

    /**
     * Un tamaño de php.ini («8M», «512K», «1G», «0») en bytes; null si es 0, que en PHP es sin límite.
     *
     * @param string $value
     * @return int|null
     */
    public static function iniSizeToBytes(string $value): ?int
    {
        $value = trim($value);
        $number = (int) $value;
        $unit = strtoupper(substr($value, -1));
        $bytes = match ($unit) {
            'K' => $number * 1024,
            'M' => $number * 1024 * 1024,
            'G' => $number * 1024 * 1024 * 1024,
            default => $number,
        };
        return $bytes > 0 ? $bytes : null;
    }

    /**
     * El menor de post_max_size y upload_max_filesize en bytes, sin contar el que no tiene límite; null si ninguno lo tiene.
     *
     * @param string $postMax
     * @param string $uploadMax
     * @return int|null
     */
    public static function defaultMaxBytes(string $postMax, string $uploadMax): ?int
    {
        $limits = array_filter([self::iniSizeToBytes($postMax), self::iniSizeToBytes($uploadMax)], fn (?int $bytes): bool => $bytes !== null);
        return count($limits) > 0 ? min($limits) : null;
    }

    /**
     * Las extensiones que acepta un tipo (EXTENSIONS), para quien tiene que anunciarlas sin validar (p. ej. el selector de
     * una confirmación). Un tipo que no existe lanza: no hay «ninguna» que se confunda con «cualquiera».
     *
     * @param string $type Uno de los TYPE_*, o BY_CONTENT, que no añade ninguna
     * @return list<string>
     * @throws \InvalidArgumentException si el tipo no existe
     */
    public static function extensionsFor(string $type): array
    {
        if ($type === self::BY_CONTENT) {
            return [];
        }
        if (!array_key_exists($type, self::EXTENSIONS)) {
            throw new \InvalidArgumentException('FileValidator no conoce el tipo ' . json_encode($type) . '.');
        }
        return self::EXTENSIONS[$type];
    }

    /**
     * Valida un archivo dados su ruta y nombre base.
     *
     * @param string $file Ruta del archivo.
     * @param string $basename Nombre del archivo con extensión.
     * @return bool true si el archivo es válido, false si no lo es.
     */
    public function validate(string $file, string $basename)
    {
        if (!file_exists($file)) {
            return false;
        }

        $file_info = finfo_open(\FILEINFO_MIME_TYPE);
        $mime_type = '';

        if ($file_info !== false) {
            $mime_type = finfo_file($file_info, $file);
            $mime_type = is_string($mime_type) ? $mime_type : '';
        }

        $extension = @mb_strtolower(pathinfo($basename, \PATHINFO_EXTENSION));
        $filesize = filesize($file) / 1000 / 1000; //Convertir a MB

        $valid = true;

        $this->message = '';

        //Obtener los MIME types y extensiones permitidas
        $mimes = [];
        $extensions = [];

        foreach ($this->getAcceptedTypes() as $type) {

            if (isset(self::MIME_TYPES[$type])) {
                $mimes = array_merge($mimes, self::MIME_TYPES[$type]);
            }

            if (isset(self::EXTENSIONS[$type])) {
                $extensions = array_merge($extensions, self::EXTENSIONS[$type]);
            }

        }

        //Si no se ingresó TYPE_ANY se validan los tipos
        if (!in_array(self::TYPE_ANY, $this->getAcceptedTypes())) {
            $valid_mime_type = in_array($mime_type, $mimes);
            $valid_extension = in_array($extension, $extensions);
            //Un ZIP: firma al principio (un PHP o un HTML con el registro final de un ZIP también da application/zip) y extensión .zip.
            if ($valid_mime_type && $mime_type === 'application/zip') {
                $head = (string) file_get_contents($file, false, null, 0, 4);
                $valid_mime_type = in_array($head, ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true);
                $valid_extension = $valid_extension && $extension === 'zip';
            }
            if ($valid_mime_type && $mime_type === 'text/plain') {
                $valid_mime_type = self::isPlainText($file, $mime_type);
                $valid_extension = $valid_extension && $extension === 'txt';
            }
            //Solo si la lista lo pide, y solo con la extensión propia de ese contenido.
            if ((!$valid_mime_type || !$valid_extension) && in_array(self::BY_CONTENT, $this->getAcceptedTypes(), true) && in_array($extension, $extensions, true) && self::matchesByContent($file, $extension, $mime_type)) {
                $valid_mime_type = true;
                $valid_extension = true;
            }
        } else {
            $valid_mime_type = true;
            $valid_extension = true;
        }

        $valid_size = $this->maxFileSizeMB === null || $filesize <= $this->maxFileSizeMB;
        $valid = $valid_mime_type && $valid_extension && $valid_size;

        //Mensajes de error si la validación falla
        if (!$valid) {

            if (!$valid_mime_type || !$valid_extension) {
                $this->message .= __(self::LANG_GROUP, "Tipo de archivo inválido.") . "\r\n";
            }

            if (!$valid_size) {
                $this->message .= strReplaceTemplate(__(self::LANG_GROUP, "El tamaño máximo permitido %1MB."), [
                    '%1' => round((float) $this->maxFileSizeMB, 2),
                ]) . "\r\n";
            }

        }

        return $valid;
    }

    /**
     * Si el contenido es de verdad el de esa extensión, aunque libmagic dé otro tipo: un pptx que empieza por una carpeta o
     * un ods con su «mimetype» comprimido salen como application/octet-stream o application/zip; un docx con contraseña,
     * como application/encrypted. Nunca se abre ni se descomprime nada: solo se leen firmas y el índice del ZIP.
     *
     * @param string $file
     * @param string $extension En minúsculas
     * @param string $mimeType El que da finfo
     * @return bool
     */
    private static function matchesByContent(string $file, string $extension, string $mimeType): bool
    {
        $generic = in_array($mimeType, ['application/octet-stream', 'application/zip'], true);
        return match ($extension) {
            'docx', 'docm', 'xlsx', 'pptx' => ($generic && self::isPackageOf($file, $extension)) || ($mimeType === 'application/encrypted' && self::isOle($file)),
            'odt', 'ods', 'odp' => $generic && self::isPackageOf($file, $extension),
            'doc' => $mimeType === 'text/rtf' || (in_array($mimeType, self::OLE_MIME_TYPES, true) && self::isOle($file)),
            'xls', 'ppt' => in_array($mimeType, self::OLE_MIME_TYPES, true) && self::isOle($file),
            'zip' => in_array($mimeType, ['application/octet-stream', 'application/java-archive'], true) && self::zipEntries($file) !== null,
            'pdf' => $mimeType === 'application/octet-stream' && str_contains((string) file_get_contents($file, false, null, 0, self::PDF_HEAD_BYTES), '%PDF-'),
            'txt', 'csv' => self::isPlainText($file, $mimeType),
            default => false,
        };
    }

    /**
     * La firma del contenedor OLE: el de los formatos de Office de 97 a 2003 y el de los nuevos con contraseña.
     *
     * @param string $file
     * @return bool
     */
    private static function isOle(string $file): bool
    {
        return file_get_contents($file, false, null, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    }

    /**
     * @param string $file
     * @param string $extension Una de PACKAGE_ENTRIES
     * @return bool
     */
    private static function isPackageOf(string $file, string $extension): bool
    {
        $entries = self::zipEntries($file) ?? [];
        foreach (self::PACKAGE_ENTRIES[$extension] as $expected) {
            $found = str_ends_with($expected, '/')
                ? array_filter($entries, fn (string $entry): bool => str_starts_with($entry, $expected)) !== []
                : in_array($expected, $entries, true);
            if (!$found) {
                return false;
            }
        }
        return true;
    }

    /**
     * Los nombres del índice de un ZIP que empieza por su firma, sin abrirlo; null si no lo es o el índice no está entero.
     *
     * @param string $file
     * @return list<string>|null
     */
    private static function zipEntries(string $file): ?array
    {
        if (file_get_contents($file, false, null, 0, 4) !== "PK\x03\x04") {
            return null;
        }
        $size = (int) filesize($file);
        //El registro final mide 22 bytes, con un comentario de hasta 65535 detrás.
        $tailStart = max(0, $size - 65557);
        $tail = (string) file_get_contents($file, false, null, $tailStart);
        $end = strrpos($tail, "PK\x05\x06");
        $record = $end !== false && strlen($tail) >= $end + 22 ? unpack('Vsize', substr($tail, $end + 12, 4)) : false;
        if ($record === false || $record['size'] > self::PACKAGE_INDEX_MAX_BYTES || $record['size'] > $tailStart + $end) {
            return null;
        }
        $index = (string) file_get_contents($file, false, null, $tailStart + $end - $record['size'], $record['size']);
        $names = [];
        $position = 0;
        while (substr($index, $position, 4) === "PK\x01\x02" && strlen($index) >= $position + 46) {
            $lengths = unpack('vname/vextra/vcomment', substr($index, $position + 28, 6));
            if ($lengths === false) {
                return null;
            }
            $names[] = ltrim(str_replace('\\', '/', substr($index, $position + 46, $lengths['name'])), '/');
            $position += 46 + $lengths['name'] + $lengths['extra'] + $lengths['comment'];
        }
        return $names !== [] && $position === strlen($index) && $position === $record['size'] ? $names : null;
    }

    /**
     * Si es texto de verdad, en cualquier codificación: libmagic da a un .txt o un .csv legítimos decenas de tipos (JSON, un
     * guion, un correo, text/html si una celda lleva HTML). Un PHP, y un HTML, XML o SVG desde su principio, no valen.
     *
     * @param string $file
     * @param string $mimeType El que da finfo
     * @return bool
     */
    private static function isPlainText(string $file, string $mimeType): bool
    {
        $head = (string) file_get_contents($file, false, null, 0, self::TEXT_HEAD_BYTES);
        $encoding = match (true) {
            str_starts_with($head, "\xFF\xFE") => 'UTF-16LE',
            str_starts_with($head, "\xFE\xFF") => 'UTF-16BE',
            //Sin marca: el texto latino en UTF-16 lleva un byte nulo por carácter, detrás (LE) o delante (BE).
            str_contains($head, "\0") => ($head[0] === "\0" ? 'UTF-16BE' : 'UTF-16LE'),
            default => '',
        };
        if ($encoding !== '') {
            $hasMark = str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF");
            $head = (string) mb_convert_encoding(substr($head, 0, strlen($head) - strlen($head) % 2), 'UTF-8', $encoding);
            $latin = (int) preg_match_all('/[\x{09}-\x{0D}\x{20}-\x{24F}]/u', $head);
            if (!$hasMark && $latin < 0.9 * mb_strlen($head, 'UTF-8')) {
                return false;
            }
        }
        //Se admiten los controles que un texto sí trae: tabulador, saltos, retroceso, salto de página, escape y fin de MS-DOS.
        if (preg_match('/[\x00-\x06\x0E-\x19\x1C-\x1F]/', $head) === 1) {
            return false;
        }
        $start = ltrim(str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head);
        $markup = in_array($mimeType, ['text/html', 'text/xml', 'application/xml', 'application/xhtml+xml', 'image/svg+xml'], true);
        $isTag = str_starts_with($start, '<');
        //Un guion de PHP que empieza por «#!/usr/bin/env php» sale como text/plain.
        $isPhpScript = preg_match('/^#![^\r\n]*php/i', $start) === 1;
        return !$isPhpScript && !($isTag && ($markup || str_contains($start, '<?')));
    }

    /**
     * Obtiene la lista de tipos de archivos aceptados.
     *
     * @return array
     */
    public function getAcceptedTypes()
    {
        return $this->acceptedTypes;
    }

    /**
     * Obtiene el mensaje de error generado en la última validación.
     *
     * @return string
     */
    public function getMessage()
    {
        return $this->message;
    }
}
