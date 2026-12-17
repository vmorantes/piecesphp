<?php

/**
 * MistralGuardedHttpClient.php
 */

namespace API\Adapters;

use PiecesPHP\AI\Providers\AIProviderCatalog;
use PiecesPHP\Core\Http\HttpClient;

/**
 * MistralGuardedHttpClient - El HttpClient del adaptador viejo de Mistral, con el transporte de la guarda de red
 * (AIProviderCatalog::defaultHttpClient()) en vez de file_get_contents(): nace sin tocar la red y, en una prueba,
 * request() falla cerrado antes de abrir nada. Un 4xx o 5xx falla como file_get_contents() sin ignore_errors.
 *
 * @package     API\Adapters
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class MistralGuardedHttpClient extends HttpClient
{
    private ?\Psr\Http\Client\ClientInterface $transport = null;

    /**
     * @var string[]|null
     */
    private ?array $transportHeaders = null;

    public function request(string $request_uri, string $method, array $contents = [], array $headers = [], bool $shared_cookies = false, bool $override_defaults = true): string|false
    {
        //Fuera de parent::request(): su try se tragaría la \LogicException de la guarda.
        //Sin tiempo propio, el de file_get_contents() de antes: sin él, un proveedor colgado deja colgado al proceso.
        $timeout = $this->timeout(null);
        $timeout = is_int($timeout) ? $timeout : (int) ini_get('default_socket_timeout');
        $this->transport = AIProviderCatalog::defaultHttpClient($timeout > 0 ? ['timeout' => $timeout] : []);
        return parent::request($request_uri, $method, $contents, $headers, $shared_cookies, $override_defaults);
    }

    /**
     * @param string $url
     * @param resource $context
     * @return string|false
     */
    protected function openURL(string $url, $context): string|false
    {
        $this->transportHeaders = null;
        $http = stream_context_get_options($context)['http'] ?? [];
        $http = is_array($http) ? $http : [];
        $requestHeaders = [];
        foreach (explode("\r\n", is_string($http['header'] ?? null) ? $http['header'] : '') as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2 && trim($parts[0]) !== '') {
                $requestHeaders[trim($parts[0])][] = trim($parts[1]);
            }
        }
        $method = is_string($http['method'] ?? null) ? $http['method'] : 'GET';
        $content = is_string($http['content'] ?? null) ? $http['content'] : null;
        if ($this->transport === null) {
            throw new \LogicException('El transporte se pide en request().');
        }
        try {
            $response = $this->transport->sendRequest(new \GuzzleHttp\Psr7\Request($method, $url, $requestHeaders, $content));
        } catch (\Psr\Http\Client\ClientExceptionInterface) {
            return $this->failLikeStreamError($url, 'operation failed');
        }
        $statusLine = 'HTTP/' . $response->getProtocolVersion() . ' ' . $response->getStatusCode() . ' ' . $response->getReasonPhrase();
        $this->transportHeaders = [$statusLine];
        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $this->transportHeaders[] = "{$name}: {$value}";
            }
        }
        if ($response->getStatusCode() >= 400) {
            return $this->failLikeStreamError($url, "HTTP request failed! {$statusLine}");
        }
        return (string) $response->getBody();
    }

    /**
     * @return string[]|null
     */
    protected function lastResponseHeaders(): ?array
    {
        return $this->transportHeaders;
    }
}
