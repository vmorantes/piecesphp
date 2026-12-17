<?php

/**
 * SpeechToTextGroqAdapter.php
 */

namespace API\Adapters;

use API\APILang;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use PiecesPHP\AI\Providers\AIProviderCatalog;
use Psr\Http\Message\RequestInterface;

/**
 * SpeechToTextGroqAdapter.
 *
 * EN DESUSO hasta la 11.0.0: usa AIGateway::speechProvider(). El framework no lo usa; un clon puede.
 *
 * Adaptador para convertir audio a texto usando Groq API.
 *
 * @package     API\Adapters
 */
class SpeechToTextGroqAdapter
{
    /**
     * @var string
     */
    protected string $apiKey = '';
    /**
     * @var string
     */
    protected string $language = 'es';
    /**
     * @var string ID de modelo
     */
    protected string $model = 'whisper-large-v3-turbo';
    /**
     * @var Client
     */
    protected Client $httpClient;
    /**
     * @var string
     */
    public static $BASE_API_KEY = '';

    /**
     * @param string|null $apiKey Clave de API de Groq
     * @param string $language Código de idioma (ej: es, en)
     * @param string $model Modelo a utilizar (whisper-large-v3, whisper-large-v3-turbo, distil-whisper-large-v3-en)
     */
    public function __construct(?string $apiKey = null, string $language = 'es', string $model = 'whisper-large-v3-turbo')
    {
        $this->apiKey = $apiKey ?? self::$BASE_API_KEY;
        $this->language = $language;
        $this->model = $model;
        //El último eslabón es el cliente de la guarda de red (AIProviderCatalog::defaultHttpClient()): en una prueba falla
        //cerrado al enviar. Los middlewares de Guzzle (http_errors, redirecciones) siguen delante, como antes.
        $handler = HandlerStack::create(fn(RequestInterface $request, array $options): PromiseInterface => Create::promiseFor(AIProviderCatalog::defaultHttpClient(['timeout' => 30.0])->sendRequest($request)));
        $this->httpClient = new Client([
            'base_uri' => "https://api.groq.com/openai/v1/",
            'timeout' => 30.0,
            'handler' => $handler,
        ]);
    }

    /**
     * Convierte un archivo de audio a texto usando Groq
     *
     * @param string $audioFilePath Ruta del archivo de audio
     * @return string|null Transcripción del audio o null en caso de error
     */
    public function transcribe(string $audioFilePath): ?string
    {
        try {
            if (!file_exists($audioFilePath)) {
                throw new \Exception(__(APILang::LANG_GROUP, "El archivo de audio no existe."));
            }

            $multipart = [
                [
                    'name' => 'model',
                    'contents' => $this->model,
                ],
                [
                    'name' => 'response_format',
                    'contents' => 'json',
                ],
                [
                    'name' => 'file',
                    'contents' => fopen($audioFilePath, 'r'),
                    'filename' => basename($audioFilePath),
                ],
            ];

            if (!empty($this->language)) {
                $multipart[] = [
                    'name' => 'language',
                    'contents' => $this->language,
                ];
            }

            $response = $this->httpClient->post("audio/transcriptions", [
                'headers' => [
                    'Authorization' => "Bearer {$this->apiKey}",
                ],
                'multipart' => $multipart,
            ]);

            $result = json_decode($response->getBody()->getContents(), true);
            return $result['text'] ?? null;
        } catch (RequestException $e) {
            $errorResponse = $e->getResponse();
            $errorBody = $errorResponse !== null ? $errorResponse->getBody()->getContents() : $e->getMessage();
            throw new Exception(strReplaceTemplate(__(APILang::LANG_GROUP, "Error en la transcripción: %1"), [
                '%1' => $errorBody,
            ]));
        }
    }

    /**
     * Inicializa valores base desde la configuración global
     *
     * @return void
     */
    public static function init()
    {
        $key = get_config('GroqAPIKey');
        SpeechToTextGroqAdapter::$BASE_API_KEY = is_string($key) ? $key : '';
    }
}
