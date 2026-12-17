<?php

/**
 * GuardedHttpClient.php
 */

namespace PiecesPHP\AI\Providers;

/**
 * GuardedHttpClient - Un cliente PSR-18 que pide el real a AIProviderCatalog::defaultHttpClient() al ENVIAR, no al crearse:
 * los adaptadores viejos (API\Adapters) nacen con su cliente sin tocar la red y, en una prueba, fallan cerrado al
 * enviar, con la misma guarda que los proveedores del registro.
 *
 * @package     PiecesPHP\AI\Providers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class GuardedHttpClient implements \Psr\Http\Client\ClientInterface
{
    /**
     * @param array<string,mixed> $options Las de Guzzle (timeout, connect_timeout…)
     */
    public function __construct(private array $options = [])
    {
    }

    /**
     * @return array<string,mixed>
     */
    public function options(): array
    {
        return $this->options;
    }

    /**
     * {@inheritDoc}
     *
     * @throws \LogicException en una prueba (AIProviderCatalog::inTestRun())
     */
    public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        return AIProviderCatalog::defaultHttpClient($this->options)->sendRequest($request);
    }
}
