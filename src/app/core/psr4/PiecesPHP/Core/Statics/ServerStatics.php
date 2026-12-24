<?php

/**
 * ServerStatics.php
 */

namespace PiecesPHP\Core\Statics;

use GuzzleHttp\Psr7\LimitStream;
use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;
use Slim\Psr7\Factory\StreamFactory;
use \PiecesPHP\Core\Routing\RequestRoute as Request;
use \PiecesPHP\Core\Routing\ResponseRoute as Response;

/**
 * ServerStatics - Implementación optimizada de un servidor de archivos.
 *
 * Servidor de archivos estáticos con soporte para conversión automática de formatos,
 * compresión, cache inteligente y validación de seguridad.
 *
 * @category    Server
 * @package     PiecesPHP\Core\Statics
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 */
class ServerStatics
{
    /**
     * @var string Ruta base para archivos estáticos
     */
    public static $static_path = __DIR__ . '/../../statics';

    /**
     * Un año, en segundos: lo que guarda el navegador un estático CON versión (ADR 0034). Lo que no la lleva, no-cache.
     */
    const VERSIONED_MAX_AGE = 31536000;

    /**
     * @var string Carpeta de la caché de conversiones a WebP, relativa a basepath()
     */
    const WEBP_CACHE_DIRECTORY = 'app/cache/statics-webp';

    /**
     * @var array Configuración de delegación a servidor web
     * Archivos que se sirven directamente por Apache/Nginx sin procesamiento PHP
     */
    private const DELEGATE_TO_WEB_SERVER = [
        'extensions' => [
            //Imágenes
            'png', 'jpg', 'jpeg', 'gif', 'bmp', 'tiff', 'webp', 'svg', 'ico', 'ico',
            //Documentos
            'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'rtf', 'csv',
            //Archivos web
            'css', 'js', 'html', 'htm', 'xml', 'json',
            //Fuentes
            'woff', 'woff2', 'ttf', 'otf', 'eot',
            //Audio y video
            'mp3', 'mp4', 'avi', 'mov', 'wmv', 'flv', 'webm', 'ogg', 'wav', 'flac',
            //Comprimidos
            'zip', 'rar', '7z', 'tar', 'gz',
            //Otros
            'swf', 'fla', 'psd', 'ai', 'eps', 'css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'ico', 'svg', 'woff', 'woff2', 'ttf',
        ],
        'enable' => true, //Cambiar a false para deshabilitar delegación
    ];

    /**
     * @var array Algoritmos de compresión soportados. Gana el de índice MAYOR (selectCompressionAlgorithm): hoy, gzip
     */
    private const SUPPORTED_COMPRESSION_ALGORITHMS = [
        'deflate',
        'gzip',
    ];

    /**
     * @var string[] Texto que se comprime aunque no tenga DATA_TYPE. Lo demás sin DATA_TYPE no se comprime: ver allowCompression()
     */
    private const COMPRESSIBLE_TEXT_WITHOUT_DATA_TYPE = ['mjs', 'map', 'svg', 'txt', 'html', 'htm', 'xml'];

    /**
     * @var array Extensiones que requieren revalidación obligatoria
     */
    private const MUST_REVALIDATE_EXTENSIONS = [
        //Agregar extensiones que requieren revalidación
    ];

    //Constantes de tipos MIME
    const CONTENT_TYPE_JSON = 'application/json';
    const CONTENT_TYPE_JS = 'application/javascript';
    const CONTENT_TYPE_CSS = 'text/css';
    const CONTENT_TYPE_ICO = 'image/x-icon';
    const CONTENT_TYPE_PNG = 'image/png';
    const CONTENT_TYPE_JPG = 'image/jpeg';
    const CONTENT_TYPE_WEBP = 'image/webp';
    const CONTENT_TYPE_GIF = 'image/gif';
    const CONTENT_TYPE_SWF = 'application/x-shockwave-flash';
    const CONTENT_TYPE_MP3 = null;
    const CONTENT_TYPE_MP4 = 'video/mp4';
    const CONTENT_TYPE_CSV = 'text/csv';
    const CONTENT_TYPE_PDF = 'application/pdf';
    const CONTENT_TYPE_WOFF2 = 'font/woff2';
    const CONTENT_TYPE_WOFF = 'font/woff,application/x-font-woff';
    const CONTENT_TYPE_EOT = 'application/vnd.ms-fontobject';
    const CONTENT_TYPE_TTF = 'font/ttf,application/font-sfnt';

    //Constantes de códigos de tipo
    const TYPE_JSON = 'JSON';
    const TYPE_JS = 'JS';
    const TYPE_CSS = 'CSS';
    const TYPE_ICO = 'ICO';
    const TYPE_PNG = 'PNG';
    const TYPE_JPG = 'JPG';
    const TYPE_WEBP = 'WEBP';
    const TYPE_GIF = 'GIF';
    const TYPE_SWF = 'SWF';
    const TYPE_MP3 = 'MP3';
    const TYPE_MP4 = 'MP4';
    const TYPE_CSV = 'CSV';
    const TYPE_PDF = 'PDF';
    const TYPE_WOFF2 = 'WOFF2';
    const TYPE_WOFF = 'WOFF';
    const TYPE_EOT = 'EOT';
    const TYPE_TTF = 'TTF';

    //Configuración de tipos de datos
    const DATA_TYPE_JSON = [
        'code' => self::TYPE_JSON,
        'caching' => true,
        'compress' => true,
        'contentType' => self::CONTENT_TYPE_JSON,
        'extensions' => [
            'json',
        ],
    ];

    const DATA_TYPE_JS = [
        'code' => self::TYPE_JS,
        'caching' => true,
        'compress' => true,
        'contentType' => self::CONTENT_TYPE_JS,
        'extensions' => [
            'js',
        ],
    ];

    const DATA_TYPE_CSS = [
        'code' => self::TYPE_CSS,
        'caching' => true,
        'compress' => true,
        'contentType' => self::CONTENT_TYPE_CSS,
        'extensions' => [
            'css',
        ],
    ];

    const DATA_TYPE_ICO = [
        'code' => self::TYPE_ICO,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_ICO,
        'extensions' => [
            'ico',
        ],
    ];

    const DATA_TYPE_PNG = [
        'code' => self::TYPE_PNG,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_PNG,
        'convertTo' => self::TYPE_WEBP,
        'extensions' => [
            'png',
        ],
    ];

    const DATA_TYPE_JPG = [
        'code' => self::TYPE_JPG,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_JPG,
        'convertTo' => self::TYPE_WEBP,
        'extensions' => [
            'jpg',
            'jpeg',
        ],
    ];

    const DATA_TYPE_WEBP = [
        'code' => self::TYPE_WEBP,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_WEBP,
        'extensions' => [
            'webp',
        ],
    ];

    const DATA_TYPE_GIF = [
        'code' => self::TYPE_GIF,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_GIF,
        'convertTo' => self::TYPE_WEBP,
        'extensions' => [
            'gif',
        ],
    ];

    const DATA_TYPE_SWF = [
        'code' => self::TYPE_SWF,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_SWF,
        'extensions' => [
            'swf',
        ],
    ];

    const DATA_TYPE_MP3 = [
        'code' => self::TYPE_MP3,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_MP3,
        'extensions' => [
            'mp3',
        ],
    ];

    const DATA_TYPE_MP4 = [
        'code' => self::TYPE_MP4,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_MP4,
        'extensions' => [
            'mp4',
        ],
    ];

    const DATA_TYPE_CSV = [
        'code' => self::TYPE_CSV,
        'caching' => true,
        'compress' => true,
        'contentType' => self::CONTENT_TYPE_CSV,
        'extensions' => [
            'csv',
        ],
    ];

    const DATA_TYPE_PDF = [
        'code' => self::TYPE_PDF,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_PDF,
        'extensions' => [
            'pdf',
        ],
    ];

    const DATA_TYPE_WOFF2 = [
        'code' => self::TYPE_WOFF2,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_WOFF2,
        'extensions' => [
            'woff2',
        ],
    ];

    const DATA_TYPE_WOFF = [
        'code' => self::TYPE_WOFF,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_WOFF,
        'extensions' => [
            'woff',
        ],
    ];

    const DATA_TYPE_EOT = [
        'code' => self::TYPE_EOT,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_EOT,
        'extensions' => [
            'eot',
        ],
    ];

    const DATA_TYPE_TTF = [
        'code' => self::TYPE_TTF,
        'caching' => true,
        'compress' => false,
        'contentType' => self::CONTENT_TYPE_TTF,
        'extensions' => [
            'ttf',
        ],
    ];

    /**
     * @var array Mapeo de tipos de datos por código
     */
    const DATA_TYPES = [
        self::TYPE_JSON => self::DATA_TYPE_JSON,
        self::TYPE_JS => self::DATA_TYPE_JS,
        self::TYPE_CSS => self::DATA_TYPE_CSS,
        self::TYPE_ICO => self::DATA_TYPE_ICO,
        self::TYPE_PNG => self::DATA_TYPE_PNG,
        self::TYPE_JPG => self::DATA_TYPE_JPG,
        self::TYPE_WEBP => self::DATA_TYPE_WEBP,
        self::TYPE_GIF => self::DATA_TYPE_GIF,
        self::TYPE_SWF => self::DATA_TYPE_SWF,
        self::TYPE_MP3 => self::DATA_TYPE_MP3,
        self::TYPE_MP4 => self::DATA_TYPE_MP4,
        self::TYPE_CSV => self::DATA_TYPE_CSV,
        self::TYPE_PDF => self::DATA_TYPE_PDF,
        self::TYPE_WOFF2 => self::DATA_TYPE_WOFF2,
        self::TYPE_WOFF => self::DATA_TYPE_WOFF,
        self::TYPE_EOT => self::DATA_TYPE_EOT,
        self::TYPE_TTF => self::DATA_TYPE_TTF,
    ];

    /**
     * @var array|null Índice de búsqueda por extensión para acceso O(1)
     */
    private static $extensionIndex = null;

    /**
     * Constructor de la clase
     *
     * @param string|null $static_path Ruta personalizada para archivos estáticos
     */
    public function __construct($static_path = null)
    {
        if (is_string($static_path)) {
            self::setStaticPath($static_path);
        }

        //Inicializar índice de extensiones si no existe
        if (self::$extensionIndex === null) {
            self::initializeExtensionIndex();
        }
    }

    /**
     * Inicializa el índice de extensiones para búsquedas optimizadas
     *
     * @return void
     */
    private static function initializeExtensionIndex(): void
    {
        self::$extensionIndex = [];

        foreach (self::DATA_TYPES as $dataType) {
            foreach ($dataType['extensions'] as $extension) {
                self::$extensionIndex[$extension] = $dataType;
            }
        }
    }

    /**
     * Sirve archivos estáticos con delegación inteligente al servidor web
     *
     * @param Request $request Objeto de solicitud
     * @param Response $response Objeto de respuesta
     * @param array $args Argumentos de la ruta
     * @param string|null $path Ruta personalizada
     * @param bool $mustValidate Si debe validar cache
     * @return Response Respuesta HTTP
     */
    public function serve(Request $request, Response $response, array $args, ?string $path = null, bool $mustValidate = true)
    {
        //`{params:.*}` es OPCIONAL: tratarla como obligatoria daba 500 en las 23 rutas de estáticos a la vez.
        $resource = $args['params'] ?? '';
        if (self::pathHasTraversal($resource) || self::isStyleSource($resource)) {
            return $response->withStatus(404)->write('<h1>404 El recurso no existe.</h1>');
        }
        //Verificar si se puede delegar al servidor web
        if (self::shouldDelegateToWebServer($resource)) {
            return self::delegateToWebServer($request, $response, $resource, $path);
        }
        //Procesamiento completo en PHP
        return self::verifyFile($resource, $request, $response, $path, $mustValidate);
    }

    /**
     * Obtiene el enlace simbólico dinámico para un recurso
     *
     * @param array $args Argumentos de la ruta
     * @param string|null $path Ruta personalizada
     * @return string|null URL del enlace simbólico o null si no se puede generar
     */
    public static function getSymbolicLink(array $args, ?string $path = null): ?string
    {
        //`{params:.*}` es OPCIONAL: tratarla como obligatoria daba 500 en las 23 rutas de estáticos a la vez.
        $resource = $args['params'] ?? '';
        if (self::pathHasTraversal($resource) || self::isStyleSource($resource)) {
            return null;
        }
        $filePath = self::buildFilePath($resource, $path);
        if (file_exists($filePath)) {
            if (self::shouldDelegateToWebServer($resource)) {
                $relativePath = trim(str_replace(basepath(), '', $filePath), DIRECTORY_SEPARATOR);
                $symlinkURL = baseurl("statics/server-delegated/{$relativePath}");
                $symlinkPath = basepath("statics/server-delegated/{$relativePath}");
                return file_exists($symlinkPath) ? $symlinkURL : null;
            }
        }
        return null;
    }

    /**
     * Si el recurso pide salir de su carpeta («..») o lleva un byte nulo.
     * Va antes de delegar: la delegación no pasa por isValidResourcePath() y enlazaría cualquier archivo de basepath().
     *
     * @param string $resource Recurso a verificar
     * @return bool True si debe rechazarse
     */
    public static function pathHasTraversal(string $resource): bool
    {
        return str_contains($resource, '..') || str_contains($resource, "\0");
    }

    /**
     * Si el recurso es código de estilos (un .scss o .sass, o algo bajo una carpeta sass/): no se sirve, responde como lo
     * que no existe (P310 b). Lo que se sirve es su CSS compilado.
     *
     * @param string $resource Recurso a verificar
     * @return bool True si debe rechazarse
     */
    public static function isStyleSource(string $resource): bool
    {
        $segments = array_filter(explode('/', mb_strtolower(str_replace('\\', '/', $resource))), fn(string $s): bool => $s !== '');
        $extension = mb_strtolower(pathinfo($resource, PATHINFO_EXTENSION));
        return in_array($extension, ['scss', 'sass'], true) || in_array('sass', $segments, true);
    }

    /**
     * Determina si un archivo debe ser delegado al servidor web
     *
     * @param string $resource Recurso a verificar
     * @return bool True si debe delegarse
     */
    private static function shouldDelegateToWebServer(string $resource): bool
    {
        if (!self::isDelegationEnabled()) {
            return false;
        }

        $filePath = self::buildFilePath($resource, null);
        if (ProtectFileMiddleware::isProtected($filePath)) {
            return false;
        }

        $extension = mb_strtolower(pathinfo($resource, PATHINFO_EXTENSION));
        // Verificar si la extensión está en la lista de delegación
        return in_array($extension, self::DELEGATE_TO_WEB_SERVER['extensions']);
    }

    /**
     * Delega el archivo al servidor web (Apache/Nginx) sin leerlo en PHP
     *
     * @param Request $request Objeto de solicitud
     * @param Response $response Objeto de respuesta
     * @param string $resource Recurso a servir
     * @param string|null $path Ruta personalizada
     * @return Response Respuesta HTTP
     */
    private static function delegateToWebServer(Request $request, Response $response, string $resource, ?string $path): Response
    {
        $filePath = self::buildFilePath($resource, $path);

        if (!file_exists($filePath)) {
            return $response->withStatus(404)->write('<h1>404 El recurso no existe.</h1>');
        }

        // Configurar headers básicos para delegación
        $extension = mb_strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $mimeType = self::getMimeTypeByExtension($extension) ?? 'application/octet-stream';

        // Configurar headers de cache básicos
        $lastModification = filemtime($filePath);
        $lastModificationGMT = gmdate('D, d M Y H:i:s \G\M\T', $lastModification !== false ? $lastModification : time());
        $versioned = self::isVersionedRequest($request);

        // Headers para delegación real al servidor web
        $response = $response->withHeader('Content-Type', $mimeType);
        $servedBy = self::servedByHeader();
        if ($servedBy !== null) {
            $response = $response->withHeader('X-Served-By', $servedBy);
        }
        $response = $response->withHeader('Last-Modified', $lastModificationGMT);
        if ($versioned) {
            $response = $response->withHeader('Expires', gmdate('D, d M Y H:i:s', strtotime('+1 year')) . ' GMT');
        }
        $response = $response->withHeader('Cache-Control', self::cacheControlValue(false, false, $versioned));

        //Crear enlace simbólico dinámico y redirigir. La consulta viaja con la redirección: sin ella el enlace se pediría
        //sin cacheStamp y Apache lo serviría sin versión.
        $relativePath = trim(str_replace(basepath(), '', $filePath), DIRECTORY_SEPARATOR);
        $delegatedUrl = self::createDynamicSymlink($relativePath);
        $query = $request->getUri()->getQuery();
        $delegatedUrl .= $query !== '' ? '?' . $query : '';

        $response = $response->withHeader('Location', $delegatedUrl);
        $response = $response->withStatus(302); //Redirección temporal

        return $response;
    }

    /**
     * Valida que la ruta del recurso sea segura
     *
     * @param string $resource Ruta del recurso
     * @return bool True si la ruta es válida
     */
    private static function isValidResourcePath(string $resource): bool
    {
        //Prevenir ataques de path traversal
        if (mb_strpos($resource, '..') !== false || mb_strpos($resource, '//') !== false) {
            return false;
        }

        //Validar que solo contenga caracteres seguros
        return preg_match('/^[a-zA-Z0-9\/\-_.]+$/', $resource) === 1;
    }

    /**
     * Establece la ruta base para archivos estáticos
     *
     * @param string $path Ruta a establecer
     * @return void
     */
    public static function setStaticPath(string $path): void
    {
        if (string_compare(last_char($path), ['/', '\\'])) {
            $path = remove_last_char($path);
        }

        if (file_exists($path)) {
            $realPath = realpath($path);
            if (is_string($realPath)) {
                self::$static_path = $realPath;
            }
        } else {
            self::$static_path = $path;
        }
    }

    /**
     * Obtiene la ruta base para archivos estáticos
     *
     * @return string Ruta actual
     */
    public static function getStaticPath(): string
    {
        return self::$static_path;
    }

    /**
     * Verifica y sirve un archivo con todas las optimizaciones
     *
     * @param string $resource Recurso a servir
     * @param Request $request Objeto de solicitud
     * @param Response $response Objeto de respuesta
     * @param string|null $path Ruta personalizada
     * @param bool $mustValidate Si debe validar cache
     * @return Response Respuesta HTTP
     */
    private static function verifyFile(string $resource, Request $request, Response $response, ?string $path = null, bool $mustValidate = true)
    {
        $fileInformation = finfo_open(FILEINFO_MIME_TYPE);

        if ($fileInformation === false) {
            return $response->withStatus(500)->write('<h1>500 Error interno del servidor.</h1>');
        }

        $publicPath = self::buildFilePath($resource, $path);
        //EL SUFIJO SOLO EXISTE EN DISCO: X se sirve de X o, si es privado, de X + sufijo; pedir X + sufijo es 404 siempre.
        [$filePath, $resolved] = ProtectedUploads::resolve($publicPath);

        if ($filePath === null || !is_string($resource) || !self::isValidResourcePath($resource)) {
            return $response->withStatus(404)->write('<h1>404 El recurso no existe.</h1>');
        }

        //Validación de acceso mediante ProtectFileMiddleware
        $access = ProtectFileMiddleware::validateAccess($filePath, $request);
        if ($access === false) {
            return $response->withStatus(403)->write('<h1>403 Prohibido. El acceso a este recurso no está permitido.</h1>');
        }
        //Lo privado exige un validador: fuera de una carpeta protegida no se sirve, ni se dice que existe.
        if ($resolved === ProtectedUploads::RESOLVED_PRIVATE && $access !== true) {
            return $response->withStatus(404)->write('<h1>404 El recurso no existe.</h1>');
        }

        //El tipo sale del nombre público, no del de disco.
        $extension = mb_strtolower(pathinfo($publicPath, PATHINFO_EXTENSION));
        $mimeType = finfo_file($fileInformation, $filePath);

        //Configurar headers básicos
        $headers = self::buildBasicHeaders($mimeType, $extension);
        $headers = array_merge($headers, self::activeContentHeaders($filePath, $extension));

        //Añadir header especias si es protegido
        if ($access === true) {
            $headers['PiecesPHP-Protected-File'] = 'true';
        }

        //LO QUE SALE SE DECIDE ANTES DE LEER: sin conversión ni compresión va en streaming y admite Range.
        $isPrivate = $access === true;
        $convertTo = self::conversionTarget($extension, $request);
        $compressionAlgorithm = self::compressionAlgorithmFor($extension, $request);

        //Procesar cache
        $cacheResult = self::processCache($request, $filePath, $extension, $mustValidate, $isPrivate, $convertTo);
        $headers = array_merge($headers, $cacheResult['headers']);
        $status = $cacheResult['status'];

        //Aplicar headers a la respuesta
        foreach ($headers as $name => $values) {
            $response = $response->withHeader($name, $values);
        }

        //Si es 304, no cargar el archivo
        if ($status === 304) {
            return self::withVary($response->withStatus(304), self::varyValues($isPrivate, $convertTo !== null, $compressionAlgorithm !== null));
        }

        if ($convertTo === null && $compressionAlgorithm === null) {
            $eTag = $cacheResult['headers']['ETag'] ?? '';
            return self::withVary(self::streamFile($response, $request, $filePath, is_string($eTag) ? $eTag : ''), self::varyValues($isPrivate, false, false));
        }

        //Con conversión o compresión: en memoria, como siempre (la conversión sale de su caché en disco)
        $readingResult = self::readFile($filePath, $status, $extension, $request);

        foreach ($readingResult['headers'] as $name => $values) {
            $response = $response->withHeader($name, $values);
        }

        if ($readingResult['data'] !== null) {
            if ($readingResult['isStream']) {
                $response = $response->withBody($readingResult['data']);
            } else {
                $response = $response->write($readingResult['data']);
            }
        }

        $converted = isset($readingResult['headers']['Content-Type']);
        $compressed = isset($readingResult['headers']['Content-Encoding']);
        return self::withVary($response->withStatus($status), self::varyValues($isPrivate, $converted, $compressed));
    }

    /**
     * Construye la ruta completa del archivo
     *
     * @param string $resource Recurso
     * @param string|null $path Ruta personalizada
     * @return string Ruta completa del archivo
     */
    private static function buildFilePath(string $resource, ?string $path): string
    {
        if ($path === null) {
            return self::getStaticPath() . "/$resource";
        }

        return rtrim(rtrim($path, '\\'), '/') . "/$resource";
    }

    /**
     * Construye headers básicos para la respuesta
     *
     * @param string $mimeType Tipo MIME detectado
     * @param string $extension Extensión del archivo
     * @return array Headers básicos
     */
    private static function buildBasicHeaders(string $mimeType, string $extension): array
    {
        $headers = [
            'PiecesPHP-Custom-Statics-Serve' => [
                'true',
            ],
        ];

        //Usar tipo MIME por defecto si está disponible
        $mimeTypeDefault = self::getMimeTypeByExtension($extension);
        if ($mimeTypeDefault !== null) {
            $mimeType = $mimeTypeDefault;
        }

        $headers['Content-Type'] = [$mimeType];

        return $headers;
    }

    /**
     * Lo que el navegador ejecuta al abrirlo (SVG, HTML, XML), si está bajo la carpeta de subidas: CSP sandbox y, salvo
     * las imágenes, descarga. Los estáticos propios del framework no cambian.
     *
     * @param string $filePath Ruta en disco del archivo servido
     * @param string $extension Extensión del nombre público
     * @return array<string, string[]>
     */
    private static function activeContentHeaders(string $filePath, string $extension): array
    {
        if (!in_array($extension, ProtectedUploads::ACTIVE_CONTENT_EXTENSIONS, true)) {
            return [];
        }
        $uploads = realpath((string) get_config('upload_dir'));
        $file = realpath($filePath);
        if ($uploads === false || $file === false || !str_starts_with($file, $uploads . \DIRECTORY_SEPARATOR)) {
            return [];
        }
        $headers = ['Content-Security-Policy' => ['sandbox']];
        if (!in_array($extension, ProtectedUploads::ACTIVE_CONTENT_INLINE_EXTENSIONS, true)) {
            $headers['Content-Disposition'] = ['attachment'];
        }
        return $headers;
    }

    /**
     * Procesa la lógica de cache para el archivo
     *
     * @param Request $request Objeto de solicitud
     * @param string $filePath Ruta del archivo
     * @param string $extension Extensión del archivo
     * @param bool $mustValidate Si debe validar cache
     * @param bool $private Si se sirve tras validar el acceso
     * @param string|null $convertTo El tipo al que se convierte, o null
     * @return array Resultado del procesamiento de cache
     */
    private static function processCache(Request $request, string $filePath, string $extension, bool $mustValidate, bool $private = false, ?string $convertTo = null): array
    {
        $headers = [];
        $status = 200;

        $allowCaching = self::allowCaching($extension);

        if (self::allowConvertion($extension)) {

            $dataTypeConvertible = self::getDataTypeByExtension($extension);

            if ($dataTypeConvertible !== null) {

                $dataTypeConvertion = self::DATA_TYPES[$dataTypeConvertible['convertTo']] ?? null;

                if ($dataTypeConvertion !== null) {
                    $allowCaching = $dataTypeConvertion['caching'];
                }

            }

        }

        if ($allowCaching) {
            $cacheHeaders = self::buildCacheHeaders($request, $filePath, $extension, $mustValidate, $private, $convertTo);
            $headers = $cacheHeaders['headers'];
            $status = $cacheHeaders['status'];
        }

        return [
            'headers' => $headers,
            'status' => $status,
        ];
    }

    /**
     * Construye headers de cache
     *
     * @param Request $request Objeto de solicitud
     * @param string $filePath Ruta del archivo
     * @param string $extension Extensión del archivo
     * @param bool $mustValidate Si debe validar cache
     * @param bool $private Si se sirve tras validar el acceso
     * @param string|null $convertTo El tipo al que se convierte, o null
     * @return array Headers de cache
     */
    private static function buildCacheHeaders(Request $request, string $filePath, string $extension, bool $mustValidate, bool $private = false, ?string $convertTo = null): array
    {
        $headers = [];
        $status = 200;

        $ifModifiedSince = $request->getHeaderLine('If-Modified-Since');
        $ifNoneMatch = $request->getHeaderLine('If-None-Match');

        $lastModification = filemtime($filePath);
        $lastModificationGMT = gmdate('D, d M Y H:i:s \G\M\T', $lastModification !== false ? $lastModification : time());
        $expiresGMT = gmdate('D, d M Y H:i:s', strtotime('+1 year')) . ' GMT';

        //Con el tamaño y el tipo de salida: dos archivos de la misma fecha ya no comparten ETag, ni el PNG y su WebP.
        $eTag = self::eTagFor($lastModification, filesize($filePath), $convertTo);

        //Configurar cache control
        if (!$mustValidate) {
            $mustRevalidateExtensions = [];
        } else {
            $mustRevalidateExtensions = self::MUST_REVALIDATE_EXTENSIONS;
        }

        $versioned = self::isVersionedRequest($request);
        $headers['Cache-Control'] = self::cacheControlValue($private, in_array($extension, $mustRevalidateExtensions), $versioned);

        $headers['Last-Modified'] = $lastModificationGMT;
        $headers['ETag'] = $eTag;
        //Expires solo acompaña a lo versionado: en lo demás contradiría el no-cache.
        if ($versioned) {
            $headers['Expires'] = $expiresGMT;
        }

        //Verificar If-Modified-Since
        if (is_string($ifModifiedSince) && $ifModifiedSince !== '') {
            $status = self::checkIfModifiedSince($ifModifiedSince, $lastModification, $headers);
        }

        //Verificar If-None-Match
        if (is_string($ifNoneMatch) && $ifNoneMatch !== '') {
            $status = self::checkIfNoneMatch($ifNoneMatch, $eTag, $headers);
        }

        return [
            'headers' => $headers,
            'status' => $status,
        ];
    }

    /**
     * Verifica el header If-Modified-Since
     *
     * @param string $ifModifiedSince Valor del header
     * @param int|false $lastModification Timestamp de última modificación
     * @param array &$headers Headers de respuesta
     * @return int Código de estado HTTP
     */
    private static function checkIfModifiedSince(string $ifModifiedSince, $lastModification, array &$headers): int
    {
        try {
            $lastModificationDateTime = (new \DateTime)->setTimestamp(is_int($lastModification) ? $lastModification : 0);
            $ifModifiedSinceDateTime = new \DateTime($ifModifiedSince);

            //Si cambió, se sirve con el Cache-Control de siempre: un no-store aquí dejaba sin caché la copia nueva.
            return $lastModificationDateTime <= $ifModifiedSinceDateTime ? 304 : 200;
        } catch (\Exception) {
            return 200;
        }
    }

    /**
     * Verifica el header If-None-Match
     *
     * @param string $ifNoneMatch Valor del header
     * @param string $eTag ETag actual
     * @param array &$headers Headers de respuesta
     * @return int Código de estado HTTP
     */
    private static function checkIfNoneMatch(string $ifNoneMatch, string $eTag, array &$headers): int
    {
        return $eTag === $ifNoneMatch ? 304 : 200;
    }

    /**
     * Lee y procesa el archivo con todas las optimizaciones
     *
     * @param string $path Ruta del archivo
     * @param int $status Código de estado HTTP
     * @param string $extension Extensión del archivo
     * @param Request $request Objeto de solicitud
     * @return array Resultado del procesamiento
     */
    private static function readFile(string $path, int $status, string $extension, Request $request): array
    {
        $headers = [];
        $data = null;
        $isStream = false;

        if ($status != 304) {

            $fileData = @file_get_contents($path);

            if ($fileData === false) {
                return [
                    'headers' => [],
                    'data' => null,
                    'isStream' => false,
                ];
            }

            $preProcessedData = $fileData;

            // Procesar conversión de formato si es necesario
            $conversionResult = self::processFormatConversion($path, $extension, $request, $fileData);
            $headers = array_merge($headers, $conversionResult['headers']);
            $fileData = $conversionResult['fileData'];

            // Procesar compresión si es necesario
            $compressionResult = self::processCompression($extension, $request, $fileData);
            $headers = array_merge($headers, $compressionResult['headers']);
            $fileData = $compressionResult['fileData'];

            //Si los datos no han sido alterados por procesamiento, usamos streaming para mayor rendimiento
            if ($preProcessedData === $fileData) {

                $resource = @fopen($path, 'rb');

                if ($resource !== false) {
                    $streamFactory = new StreamFactory();
                    $data = $streamFactory->createStreamFromResource($resource);
                    $isStream = true;
                } else {
                    $data = $fileData;
                    $isStream = false;
                }

            } else {
                $data = $fileData;
                $isStream = false;
            }
        }

        return [
            'headers' => $headers,
            'data' => $data,
            'isStream' => $isStream,
        ];
    }

    /**
     * Procesa la conversión de formato de imagen
     *
     * @param string $path Ruta del archivo
     * @param string $extension Extensión del archivo
     * @param Request $request Objeto de solicitud
     * @param string $fileData Datos del archivo
     * @return array Resultado de la conversión
     */
    private static function processFormatConversion(string $path, string $extension, Request $request, string $fileData): array
    {
        $headers = [];

        if (!self::allowConvertion($extension)) {
            return ['headers' => $headers, 'fileData' => $fileData];
        }

        $dataType = self::getDataTypeByExtension($extension);
        if ($dataType === null) {
            return ['headers' => $headers, 'fileData' => $fileData];
        }

        $codeType = $dataType['code'];
        $convertTo = $dataType['convertTo'];

        if ($convertTo === self::TYPE_WEBP) {
            $acceptConvertType = self::typeIsAllowed($convertTo, $request);

            if ($acceptConvertType) {
                $conversionResult = self::convertImageToWebPCached($path, $codeType);
                if ($conversionResult !== null) {
                    $fileData = $conversionResult;
                    $headers['Content-Type'] = [self::CONTENT_TYPE_WEBP];
                }
            }
        }

        return [
            'headers' => $headers,
            'fileData' => $fileData,
        ];
    }

    /**
     * Convierte una imagen a formato WebP
     *
     * @param string $path Ruta del archivo
     * @param string $codeType Tipo de código de imagen
     * @return string|null Datos convertidos o null si falla
     */
    private static function convertImageToWebP(string $path, string $codeType): ?string
    {
        $resourceImage = null;

        switch ($codeType) {
            case self::TYPE_JPG:
                $resourceImage = imagecreatefromjpeg($path);
                break;

            case self::TYPE_PNG:
                $resourceImage = imagecreatefrompng($path);
                if ($resourceImage !== false) {
                    imagepalettetotruecolor($resourceImage);
                    imagealphablending($resourceImage, true);
                    imagesavealpha($resourceImage, true);
                }
                break;

            case self::TYPE_GIF:
                $resourceImage = imagecreatefromgif($path);
                if ($resourceImage !== false) {
                    imagepalettetotruecolor($resourceImage);
                    imagealphablending($resourceImage, true);
                    imagesavealpha($resourceImage, true);
                }
                break;
        }

        if ($resourceImage === false) {
            return null;
        }

        ob_start();
        imagewebp($resourceImage);
        $fileData = ob_get_contents();
        ob_end_clean();

        return $fileData;
    }

    /**
     * Procesa la compresión del archivo
     *
     * @param string $extension Extensión del archivo
     * @param Request $request Objeto de solicitud
     * @param string $fileData Datos del archivo
     * @return array Resultado de la compresión
     */
    private static function processCompression(string $extension, Request $request, string $fileData): array
    {
        $headers = [];

        if (!self::allowCompression($extension)) {
            return ['headers' => $headers, 'fileData' => $fileData];
        }

        $acceptEncoding = $request->getHeaderLine('Accept-Encoding');
        if (!is_string($acceptEncoding) || $acceptEncoding === '') {
            return ['headers' => $headers, 'fileData' => $fileData];
        }

        $compressionAlgorithm = self::selectCompressionAlgorithm($acceptEncoding);
        if ($compressionAlgorithm === null) {
            return ['headers' => $headers, 'fileData' => $fileData];
        }

        $compressedData = self::compressData($fileData, $compressionAlgorithm);
        if ($compressedData !== null) {
            $fileData = $compressedData;
            $headers['Content-Encoding'] = $compressionAlgorithm;
        }

        return [
            'headers' => $headers,
            'fileData' => $fileData,
        ];
    }

    /**
     * Selecciona el algoritmo de compresión: entre los que acepta el cliente, el de índice MAYOR en
     * SUPPORTED_COMPRESSION_ALGORITHMS. Con «gzip, deflate» gana gzip.
     *
     * @param string $acceptEncoding Header Accept-Encoding
     * @return string|null Algoritmo seleccionado
     */
    private static function selectCompressionAlgorithm(string $acceptEncoding): ?string
    {
        $acceptEncoding = explode(',', str_replace(' ', '', trim($acceptEncoding)));
        $supportCompressionAlgorithmsFlip = array_flip(self::SUPPORTED_COMPRESSION_ALGORITHMS);

        $indexCompressionAlgorithm = -1;
        $compressionAlgorithm = null;

        foreach ($acceptEncoding as $alg) {
            $alg = mb_strtolower($alg);

            if (in_array($alg, self::SUPPORTED_COMPRESSION_ALGORITHMS)) {
                $algIndex = (int) $supportCompressionAlgorithmsFlip[$alg];

                if ($algIndex > $indexCompressionAlgorithm) {
                    $indexCompressionAlgorithm = $algIndex;
                    $compressionAlgorithm = $alg;
                }
            }
        }

        return $compressionAlgorithm;
    }

    /**
     * Comprime datos usando el algoritmo especificado
     *
     * @param string $data Datos a comprimir
     * @param string $algorithm Algoritmo de compresión
     * @return string|null Datos comprimidos o null si falla
     */
    private static function compressData(string $data, string $algorithm): ?string
    {
        $compressed = false;

        if ($algorithm === 'deflate' && extension_loaded('zlib') && function_exists('gzdeflate')) {
            $compressed = gzdeflate($data);
        } elseif ($algorithm === 'gzip' && extension_loaded('zlib') && function_exists('gzencode')) {
            $compressed = gzencode($data);
        }

        //El docblock promete «null si falla»: el false de las nativas ES ese fallo.
        return $compressed !== false ? $compressed : null;
    }

    /**
     * Obtiene el tipo MIME por extensión usando el índice optimizado
     *
     * @param string $extension Extensión del archivo
     * @return string|null Tipo MIME o null si no se encuentra
     */
    private static function getMimeTypeByExtension(string $extension): ?string
    {
        if (self::$extensionIndex === null) {
            self::initializeExtensionIndex();
        }

        $dataType = self::$extensionIndex[$extension] ?? null;
        return $dataType ? $dataType['contentType'] : null;
    }

    /**
     * Obtiene la configuración de tipo de datos por extensión usando el índice optimizado
     *
     * @param string $extension Extensión del archivo
     * @return array|null Configuración del tipo de datos
     */
    private static function getDataTypeByExtension(string $extension): ?array
    {
        if (self::$extensionIndex === null) {
            self::initializeExtensionIndex();
        }

        return self::$extensionIndex[$extension] ?? null;
    }

    /**
     * Verifica si se permite cache para la extensión
     *
     * @param string $extension Extensión del archivo
     * @return bool True si se permite cache
     */
    private static function allowCaching(string $extension): bool
    {
        if (self::$extensionIndex === null) {
            self::initializeExtensionIndex();
        }

        $dataType = self::$extensionIndex[$extension] ?? null;
        return $dataType ? $dataType['caching'] : true;
    }

    /**
     * Verifica si se permite compresión para la extensión
     *
     * @param string $extension Extensión del archivo
     * @return bool True si se permite compresión
     */
    private static function allowCompression(string $extension): bool
    {
        if (self::$extensionIndex === null) {
            self::initializeExtensionIndex();
        }

        //SOLO TEXTO: un binario ya viene comprimido; comprimirlo gasta CPU, puede agrandarlo y le quita el streaming y el Range.
        $dataType = self::$extensionIndex[$extension] ?? null;
        return $dataType ? $dataType['compress'] : in_array($extension, self::COMPRESSIBLE_TEXT_WITHOUT_DATA_TYPE, true);
    }

    /**
     * Verifica si se permite conversión para la extensión
     *
     * @param string $extension Extensión del archivo
     * @return bool True si se permite conversión
     */
    private static function allowConvertion(string $extension): bool
    {
        if (self::$extensionIndex === null) {
            self::initializeExtensionIndex();
        }

        $dataType = self::$extensionIndex[$extension] ?? null;
        return $dataType && isset($dataType['convertTo']);
    }

    /**
     * Verifica si el tipo de conversión es permitido por el cliente
     *
     * @param string $typeCode Código del tipo
     * @param Request $request Objeto de solicitud
     * @return bool True si el tipo es permitido
     */
    private static function typeIsAllowed(string $typeCode, Request $request): bool
    {
        $dataType = self::DATA_TYPES[$typeCode] ?? null;

        if ($dataType !== null && isset($dataType['contentType']) && is_string($dataType['contentType'])) {
            $acceptTypes = $request->getHeaderLine('Accept');
            return mb_strpos($acceptTypes, $dataType['contentType']) !== false;
        }

        return false;

    }

    /**
     * Verifica si la delegación al servidor web está habilitada
     *
     * @return bool True si está habilitada
     */
    public static function isDelegationEnabled(): bool
    {
        return self::DELEGATE_TO_WEB_SERVER['enable'];
    }

    /**
     * Obtiene las extensiones que se delegan al servidor web
     *
     * @return array Lista de extensiones
     */
    public static function getDelegatedExtensions(): array
    {
        return self::DELEGATE_TO_WEB_SERVER['extensions'];
    }

    /**
     * El tramo pedido en una cabecera Range, para un archivo de $size bytes.
     *
     * Un solo tramo: «bytes=a-b», «a-» o «-n». Varios tramos, una unidad que no es bytes o ninguna
     * cabecera dan null: va el archivo entero (200).
     *
     * @param string $rangeHeader
     * @param int $size
     * @return array{0: int, 1: int}|false|null [inicio, fin] inclusivos; false si el tramo es inválido o cae fuera (416)
     */
    public static function resolveRange(string $rangeHeader, int $size): array|false|null
    {
        $rangeHeader = trim($rangeHeader);
        if ($rangeHeader === '' || stripos($rangeHeader, 'bytes=') !== 0) {
            return null;
        }
        $spec = trim(substr($rangeHeader, 6));
        if (str_contains($spec, ',')) {
            return null;
        }
        if ($size <= 0 || preg_match('/^(\d*)-(\d*)$/', $spec, $parts) !== 1 || ($parts[1] === '' && $parts[2] === '')) {
            return false;
        }
        if ($parts[1] === '') {
            //Sufijo: los últimos n bytes.
            $suffix = (int) $parts[2];
            return $suffix > 0 ? [max(0, $size - $suffix), $size - 1] : false;
        }
        $start = (int) $parts[1];
        $end = $parts[2] === '' ? $size - 1 : min((int) $parts[2], $size - 1);
        if ($start >= $size || $start > $end) {
            return false;
        }
        return [$start, $end];
    }

    /**
     * El Cache-Control de lo servido por PHP (ADR 0034), la misma regla que src/.htaccess para lo que sirve Apache: con
     * versión (cacheStamp), un año e immutable; sin ella, no-cache, que revalida con el ETag y recibe un 304. Lo validado
     * es privado y nunca public: una caché compartida no lo guarda.
     *
     * @param bool $private Si se sirve tras validar el acceso
     * @param bool $mustRevalidate Sin efecto desde el ADR 0034: sin versión ya se revalida siempre. Se conserva la firma.
     * @param bool $versioned Si la URL pedida lleva cacheStamp
     * @return string
     */
    public static function cacheControlValue(bool $private, bool $mustRevalidate, bool $versioned = false): string
    {
        if ($versioned) {
            return ($private ? 'private' : 'public') . ', max-age=' . self::VERSIONED_MAX_AGE . ', immutable';
        }
        return $private ? 'private, no-cache' : 'no-cache';
    }

    /**
     * El valor de X-Served-By, que ayuda a depurar quién sirvió un estático. Solo en local: fuera es una huella gratis
     * del framework para quien busca fallos conocidos.
     *
     * @return string|null
     */
    public static function servedByHeader(): ?string
    {
        return is_local() ? 'Web-Server-Delegated' : null;
    }

    /**
     * Si la URL pedida lleva cacheStamp, que es lo que la versiona (static_file_version()).
     *
     * @param Request $request
     * @return bool
     */
    public static function isVersionedRequest(Request $request): bool
    {
        $stamp = $request->getQueryParams()['cacheStamp'] ?? null;
        return is_string($stamp) && trim($stamp) !== '';
    }

    /**
     * De qué depende la respuesta, para una caché intermedia.
     *
     * @param bool $private Si se sirve tras validar el acceso (depende de la sesión)
     * @param bool $converted Si se convirtió según Accept
     * @param bool $compressed Si se comprimió según Accept-Encoding
     * @return string[]
     */
    public static function varyValues(bool $private, bool $converted, bool $compressed): array
    {
        $vary = $private ? ['Cookie', 'Authorization'] : [];
        if ($converted) {
            $vary[] = 'Accept';
        }
        if ($compressed) {
            $vary[] = 'Accept-Encoding';
        }
        return $vary;
    }

    /**
     * @param int|false $lastModification
     * @param int|false $size
     * @param string|null $outputType El tipo de salida si hay conversión
     * @return string
     */
    public static function eTagFor(int|false $lastModification, int|false $size, ?string $outputType = null): string
    {
        $mtime = $lastModification !== false ? (string) $lastModification : '...';
        $bytes = $size !== false ? (string) $size : '...';
        return 'PCSPHP_' . sha1("{$mtime}|{$bytes}|" . ($outputType ?? ''));
    }

    /**
     * Añade los Vary sin quitar los que ya traiga la respuesta (el de CORS, Origin).
     *
     * @param Response $response
     * @param string[] $values
     * @return Response
     */
    private static function withVary(Response $response, array $values): Response
    {
        foreach ($values as $value) {
            $response = $response->withAddedHeader('Vary', $value);
        }
        return $response;
    }

    /**
     * Sirve el archivo en streaming, sin cargarlo en memoria, con Range de un solo tramo.
     * Un If-Range con otro ETag da el archivo entero.
     *
     * @param Response $response
     * @param Request $request
     * @param string $filePath
     * @param string $eTag
     * @return Response
     */
    private static function streamFile(Response $response, Request $request, string $filePath, string $eTag): Response
    {
        $size = filesize($filePath);
        $resource = @fopen($filePath, 'rb');
        if ($resource === false || $size === false) {
            return $response->withStatus(500)->write('<h1>500 Error interno del servidor.</h1>');
        }
        $stream = (new StreamFactory())->createStreamFromResource($resource);
        $response = $response->withHeader('Accept-Ranges', 'bytes');
        $ifRange = $request->getHeaderLine('If-Range');
        $range = $ifRange === '' || $ifRange === $eTag ? self::resolveRange($request->getHeaderLine('Range'), $size) : null;
        if ($range === false) {
            $stream->close();
            return $response->withHeader('Content-Range', "bytes */{$size}")->withStatus(416);
        }
        if ($range === null) {
            return $response->withHeader('Content-Length', (string) $size)->withBody($stream)->withStatus(200);
        }
        [$start, $end] = $range;
        $length = $end - $start + 1;
        //LimitStream: el emisor de Slim rebobina el cuerpo antes de enviarlo, y así rebobina al inicio del tramo.
        return $response
            ->withHeader('Content-Range', "bytes {$start}-{$end}/{$size}")
            ->withHeader('Content-Length', (string) $length)
            ->withBody(new LimitStream($stream, $length, $start))
            ->withStatus(206);
    }

    /**
     * El tipo al que se convierte según la extensión y el Accept de la petición, o null.
     *
     * @param string $extension
     * @param Request $request
     * @return string|null
     */
    private static function conversionTarget(string $extension, Request $request): ?string
    {
        if (!self::allowConvertion($extension)) {
            return null;
        }
        $dataType = self::getDataTypeByExtension($extension);
        $convertTo = $dataType['convertTo'] ?? null;
        return is_string($convertTo) && self::typeIsAllowed($convertTo, $request) ? $convertTo : null;
    }

    /**
     * El algoritmo de compresión según la extensión y el Accept-Encoding de la petición, o null.
     *
     * @param string $extension
     * @param Request $request
     * @return string|null
     */
    private static function compressionAlgorithmFor(string $extension, Request $request): ?string
    {
        if (!self::allowCompression($extension)) {
            return null;
        }
        $acceptEncoding = $request->getHeaderLine('Accept-Encoding');
        return $acceptEncoding !== '' ? self::selectCompressionAlgorithm($acceptEncoding) : null;
    }

    /**
     * La conversión a WebP, guardada en disco por ruta real, fecha y tamaño. Si no se puede guardar, se sirve
     * la de memoria, como antes, con una línea en el log.
     *
     * @param string $path Ruta del archivo
     * @param string $codeType Tipo de código de imagen
     * @return string|null Datos convertidos o null si falla
     */
    private static function convertImageToWebPCached(string $path, string $codeType): ?string
    {
        $realPath = realpath($path);
        $key = sha1(($realPath !== false ? $realPath : $path) . '|' . filemtime($path) . '|' . filesize($path));
        $directory = basepath(self::WEBP_CACHE_DIRECTORY);
        $cached = append_to_path_system($directory, "{$key}.webp");
        if (is_file($cached)) {
            $data = file_get_contents($cached);
            if (is_string($data) && $data !== '') {
                return $data;
            }
        }
        $data = self::convertImageToWebP($path, $codeType);
        if (!is_string($data) || $data === '') {
            return null;
        }
        if (!self::writeAtomically($directory, $cached, $data)) {
            log_exception(new \RuntimeException("statics: no se pudo guardar la conversión a WebP en {$cached}; se sirve la de memoria."));
        }
        return $data;
    }

    /**
     * Escribe con un temporal y rename(): quien lee ve el archivo entero o ninguno.
     *
     * @param string $directory
     * @param string $target
     * @param string $data
     * @return bool
     */
    private static function writeAtomically(string $directory, string $target, string $data): bool
    {
        //umask 0002: archivos 0664 del grupo heredado (app/cache es setgid); la carpeta copia el modo de la que la contiene.
        //Con el 0755 de Apache, la CLI no podía borrar la caché; con esto, sí, si su usuario es del grupo.
        $oldUmask = umask(0002);
        try {
            if (!InheritedDirectory::createOrWarn($directory)) {
                return false;
            }
            $temporary = $target . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (file_put_contents($temporary, $data) === false) {
                return false;
            }
            if (!rename($temporary, $target)) {
                //RETORNO-IGNORADO: el temporal que no se pudo renombrar se retira si se puede; el fallo ya lo dice el rename.
                @unlink($temporary);
                return false;
            }
            return true;
        } finally {
            umask($oldUmask);
        }
    }

    /**
     * Crea o actualiza el enlace simbólico delegado de un recurso, SIN ventana.
     *
     * La sustitución es atómica: se crea con nombre temporal y `rename(2)` lo pone encima
     * del definitivo. La ruta final apunta al enlace viejo o al nuevo, nunca a nada. Ver T108.
     *
     * @param string $relativePath Ruta relativa del archivo
     * @return string URL del enlace simbólico
     */
    private static function createDynamicSymlink(string $relativePath): string
    {
        $oldUmask = umask(0);
        $finalPath = baseurl("statics/server-delegated/{$relativePath}");
        $absoluteSourcePath = realpath(append_to_path_system(basepath(), $relativePath));
        if ($absoluteSourcePath === false) {
            umask($oldUmask);
            return $finalPath;
        }
        try {
            //Reprocesar la ruta relativa, para evitar ../
            $relativePath = str_replace(basepath(), '', $absoluteSourcePath);
            $delegatedDir = basepath('statics/server-delegated');
            $symlinkPath = append_to_path_system($delegatedDir, $relativePath);
            $symlinkDir = dirname($symlinkPath);
            $targetPath = basepath($relativePath);

            // Crear directorios si no existen
            //RETORNO-IGNORADO: si no se pudo, avisa, y el enlace falla abajo.
            InheritedDirectory::createOrWarn($symlinkDir);
            if (!file_exists($targetPath)) {
                return $finalPath;
            }

            //`rename()` sustituiría un archivo REAL sin dejar rastro: ese se aparta, no se pisa.
            //`is_link()` primero, porque `file_exists()` sigue el enlace y da false si está roto.
            if (!is_link($symlinkPath) && file_exists($symlinkPath)) {
                rename($symlinkPath, $symlinkPath . '.backup');
            }

            $temporaryPath = $symlinkPath . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (symlink($targetPath, $temporaryPath) && !rename($temporaryPath, $symlinkPath)) {
                unlink($temporaryPath);
            }
        } finally {
            umask($oldUmask);
        }
        return $finalPath;
    }

}
