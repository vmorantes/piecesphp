<?php

/**
 * Test.php
 */

namespace PiecesPHP\Core;

use PiecesPHP\Core\Helpers\Directories\DirectoryObject;
use PiecesPHP\Core\Route as PiecesRoute;
use PiecesPHP\Core\RouteGroup as PiecesRouteGroup;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\LoadFailures;
use \PiecesPHP\Core\Routing\RequestRoute as Request;
use \PiecesPHP\Core\Routing\ResponseRoute as Response;

/**
 * Test.
 *
 * Controlador de pruebas para generar imágenes de placeholder.
 *
 * @package     App\Controller
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 * @version     2.0.0
 */
class Test
{
    /** @ignore */
    public function __construct()
    {}

    /** Tope de ancho y de alto de img-gen: la ruta es pública y cada imagen se genera en memoria. */
    public const MAX_DIMENSION = 4000;

    /** Si se incluyen las suites de local-tests/: solo en terminal o en una instalación local (P432). */
    public static function shouldLoadLocalTests(bool $isTerminal, bool $isLocal): bool
    {
        return $isTerminal || $isLocal;
    }

    /**
     * Genera una imagen de placeholder con las dimensiones especificadas
     *
     * @param Request $request Objeto de solicitud HTTP
     * @param Response $response Objeto de respuesta HTTP
     * @param array $args Argumentos de la ruta (w: ancho, h: alto)
     * @return Response Respuesta HTTP con la imagen generada o error
     *
     * @throws \Exception Si hay errores en la generación de la imagen
     */
    public function generateImage(Request $request, Response $response, array $args): Response
    {
        // Validar que se proporcionen las dimensiones requeridas
        if (!isset($args['w']) || !isset($args['h'])) {
            return $this->generateErrorResponse($response, 'Dimensiones no especificadas');
        }

        $width = self::parseDimension($args['w']);
        $height = self::parseDimension($args['h']);
        if ($width === null || $height === null) {
            return $this->generateErrorResponse($response, 'Dimensiones inválidas: cada una debe ser un entero entre 1 y ' . self::MAX_DIMENSION);
        }

        try {
            // Generar la imagen de placeholder
            $imageData = $this->createPlaceholderImage($width, $height);

            return $response
                ->write($imageData)
                ->withHeader('Content-Type', 'image/jpeg')
                ->withHeader('Cache-Control', 'public, max-age=' . 3600 * 24 * 7 * 4 * 12); // Cache por 1 año

        } catch (\Exception $e) {
            log_exception($e);
            return $this->generateErrorResponse($response, 'Error interno del servidor');
        }
    }

    /**
     * Dimensión de img-gen: solo dígitos y entre 1 y MAX_DIMENSION; si no, null (y la ruta responde 400).
     *
     * @param mixed $value
     * @return int<1, 4000>|null
     */
    public static function parseDimension(mixed $value): ?int
    {
        //La longitud se mira antes del cast: un número enorme desborda el entero y daría otro valor.
        if (!is_string($value) || preg_match('/^[0-9]{1,4}\z/', $value) !== 1) {
            return null;
        }
        $number = (int) $value;
        return $number >= 1 && $number <= self::MAX_DIMENSION ? $number : null;
    }

    /**
     * Crea una imagen de placeholder con texto centrado
     *
     * @param int<1, 4000> $width Ancho de la imagen
     * @param int<1, 4000> $height Alto de la imagen
     * @return string Datos binarios de la imagen JPEG
     * @throws \Exception Si hay errores en la creación de la imagen
     */
    private function createPlaceholderImage(int $width, int $height): string
    {
        // Iniciar buffer de salida para capturar la imagen
        ob_start();

        // Crear la imagen base
        $image = imagecreate($width, $height);

        if (!$image) {
            throw new \Exception('No se pudo crear la imagen');
        }

        // Definir colores
        $backgroundColor = imagecolorallocate($image, 183, 183, 183); // Gris claro
        $textColor = imagecolorallocate($image, 0, 0, 0); // Negro

        // Rellenar el fondo
        imagefill($image, 0, 0, $backgroundColor);

        // Configurar el texto
        $text = "{$width}x{$height}";
        $fontPath = $this->getFontPath();
        $fontSize = $this->calculateFontSize($width, $height);

        // Calcular posición del texto centrado
        $textPosition = $this->calculateTextPosition($image, $text, $fontPath, $fontSize);

        // Dibujar el texto
        imagettftext(
            $image,
            $fontSize,
            0,
            $textPosition['x'],
            $textPosition['y'],
            $textColor,
            $fontPath,
            $text
        );

        // Generar imagen JPEG
        imagejpeg($image, null, 90); // Calidad 90%

        // Obtener datos de la imagen
        $imageData = ob_get_contents();
        ob_end_clean();

        return $imageData;
    }

    /**
     * Obtiene la ruta del archivo de fuente
     *
     * @return string Ruta absoluta del archivo de fuente
     * @throws \Exception Si no se encuentra el archivo de fuente
     */
    private function getFontPath(): string
    {
        $fontPath = realpath(__DIR__ . "/../system-views/Oswald-ExtraLight.ttf");

        if (!$fontPath || !file_exists($fontPath)) {
            throw new \Exception('Archivo de fuente no encontrado');
        }

        return $fontPath;
    }

    /**
     * Calcula el tamaño de fuente apropiado para la imagen
     *
     * @param int $width Ancho de la imagen
     * @param int $height Alto de la imagen
     * @return float Tamaño de fuente calculado
     */
    private function calculateFontSize(int $width, int $height): float
    {
        // Usar la dimensión más pequeña para calcular el tamaño de fuente
        $minDimension = min($width, $height);
        return max(8, $minDimension * 0.1); // Mínimo 8px, máximo 10% de la dimensión menor
    }

    /**
     * Calcula la posición centrada del texto en la imagen
     *
     * @param mixed $image Recurso de imagen GD
     * @param string $text Texto a centrar
     * @param string $fontPath Ruta del archivo de fuente
     * @param float $fontSize Tamaño de la fuente
     * @return array Coordenadas x, y para centrar el texto
     */
    private function calculateTextPosition($image, string $text, string $fontPath, float $fontSize): array
    {
        // Obtener dimensiones de la imagen
        $imageWidth = imagesx($image);
        $imageHeight = imagesy($image);

        // Calcular dimensiones del texto
        $textBox = imagettfbbox($fontSize, 0, $fontPath, $text);
        $textWidth = abs($textBox[4] - $textBox[0]);
        $textHeight = abs($textBox[5] - $textBox[1]);

        // Calcular posición centrada
        $x = (int) round(($imageWidth - $textWidth) / 2);
        $y = (int) round(($imageHeight + $textHeight) / 2);

        return [
            'x' => $x,
            'y' => $y,
        ];
    }

    /**
     * Genera una respuesta de error HTTP
     *
     * @param Response $response Objeto de respuesta HTTP
     * @param string $message Mensaje de error
     * @return Response Respuesta HTTP con error
     */
    private function generateErrorResponse(Response $response, string $message): Response
    {
        $errorHtml = sprintf(
            '<!DOCTYPE html>
            <html>
            <head>
                <title>Error - Imagen no disponible</title>
                <style>
                    body { font-family: Arial, sans-serif; text-align: center; padding: 50px; }
                    .error { color: #721c24; background-color: #f8d7da; border: 1px solid #f5c6cb; padding: 20px; border-radius: 5px; }
                </style>
            </head>
            <body>
                <div class="error">
                    <h1>Error</h1>
                    <p>%s</p>
                </div>
            </body>
            </html>',
            htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
        );

        return $response
            ->withStatus(400)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->write($errorHtml);
    }

    /**
     * Registra las rutas del controlador
     * @param string $prefixLang Prefijo de la ruta
     * @return void
     */
    public static function registerRoutes(string $prefixLang): void
    {
        $testingGroup = new PiecesRouteGroup($prefixLang . '/pcsphp-testing');
        $generateImageGroup = new PiecesRouteGroup($prefixLang . '/img-gen'); //Generación de imágenes
        $testingGroup->active(true);
        $generateImageGroup->active(true);
        $generateImageGroup->register([
            new PiecesRoute('{w}/{h}[/]', Test::class . ':generateImage', 'img-gen'),
        ]);
        //Solo en local: sin esto se registran también en producción, públicas y sin login.
        if (is_local()) {
            $testingGroup->register([
                new PiecesRoute('queue-request[/]', TestQueueRequest::class . ':form', 'pcsphp-testing-queue-request', 'GET', false),
                new PiecesRoute('queue-request/handle[/]', TestQueueRequest::class . ':handle', 'pcsphp-testing-queue-request-handle', 'POST', false),
            ]);
        }

        //Solo en terminal o en local (P432): en producción, una petición web no incluye ninguna suite.
        if (self::shouldLoadLocalTests(TerminalData::getInstance()->isTerminal() === true, is_local())) {
            //Incluye archivos que sirven para pruebas locales
            $localTestsDirectory = new DirectoryObject(append_to_path_system(dirname(__FILE__), 'local-tests'));
            $localTestsDirectory->process();
            $localTestsFiles = $localTestsDirectory->getFiles();
            if (!empty($localTestsFiles)) {
                foreach ($localTestsFiles as $localTestsFile) {
                    if ($localTestsFile->getExists()) {
                        if (mb_strtolower($localTestsFile->getExtension()) == 'php') {
                            //Una suite rota no tumba bin/cli, pero queda anotada: gates la cuenta como fallo.
                            LoadFailures::includeFile($localTestsFile->getPath(), LoadFailures::TYPE_SUITE);
                        }
                    }
                }
            }
        }
    }
}
