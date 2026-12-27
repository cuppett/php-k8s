<?php

namespace RenokiCo\PhpK8s\Traits\Cluster;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use RenokiCo\PhpK8s\Exceptions\KubernetesAPIException;
use RenokiCo\PhpK8s\ResourcesList;

trait MakesHttpCalls
{
    /**
     * Used with both HTTP and WS calls.
     *
     * Bounded by default: without it, a proxy or API server that accepts the TCP
     * connection but never answers blocks the call forever (observed in CI through
     * kubectl proxy). Override with withTimeout() for legitimately long requests.
     */
    private ?float $timeout = 60.0;

    /**
     * Only used with HTTP calls.
     */
    private ?float $readTimeout = 60.0;

    /**
     * Only used with HTTP calls.
     */
    private ?float $connectTimeout = 10.0;

    public function withTimeout(float $timeout): static
    {
        $this->timeout = $timeout;

        return $this;
    }

    public function withReadTimeout(float $readTimeout): static
    {
        $this->readTimeout = $readTimeout;

        return $this;
    }

    public function withConnectTimeout(float $connectTimeout): static
    {
        $this->connectTimeout = $connectTimeout;

        return $this;
    }

    /**
     * Get the callable URL for a specific path.
     */
    public function getCallableUrl(string $path, array $query = ['pretty' => 1]): string
    {
        /**
         * Replace any name[<number>]=value occurences with name=value
         * to support argv input.
         */
        $query = urldecode(preg_replace('/%5B(?:[0-9]|[1-9][0-9]+)%5D=/', '=', http_build_query($query)));

        return "{$this->url}{$path}?{$query}";
    }

    /**
     * Get the Guzzle Client to perform requests on.
     */
    public function getClient(): Client
    {
        $options = [
            RequestOptions::HEADERS => [
                'Content-Type' => 'application/json',
                'Accept-Encoding' => 'gzip, deflate',
            ],
            RequestOptions::VERIFY => true,
        ];

        if (is_bool($this->verify) || is_string($this->verify)) {
            $options[RequestOptions::VERIFY] = $this->verify;
        }

        $authToken = $this->getAuthToken();
        if ($authToken) {
            $options[RequestOptions::HEADERS]['authorization'] = "Bearer {$authToken}";
        }

        if ($this->auth) {
            $options[RequestOptions::AUTH] = $this->auth;
        }

        if ($this->cert) {
            $options[RequestOptions::CERT] = $this->cert;
        }

        if ($this->sslKey) {
            $options[RequestOptions::SSL_KEY] = $this->sslKey;
        }

        return new Client($options);
    }

    /**
     * Make a HTTP call to a given path with a method and payload.
     *
     *
     * @throws KubernetesAPIException
     */
    public function call(string $method, string $path, string $payload = '', array $query = ['pretty' => 1], array $options = []): ResponseInterface
    {
        try {
            $requestOptions = [
                RequestOptions::BODY => $payload,
            ];

            if (isset($options['headers'])) {
                $requestOptions[RequestOptions::HEADERS] = $options['headers'];
            }

            if ($this->timeout) {
                $requestOptions[RequestOptions::TIMEOUT] = $this->timeout;
            }

            if ($this->readTimeout) {
                $requestOptions[RequestOptions::READ_TIMEOUT] = $this->readTimeout;
            }

            if ($this->connectTimeout) {
                $requestOptions[RequestOptions::CONNECT_TIMEOUT] = $this->connectTimeout;
            }

            $response = $this->getClient()->request($method, $this->getCallableUrl($path, $query), $requestOptions);
        } catch (ClientException $e) {
            $errorPayload = json_decode((string) $e->getResponse()->getBody(), true);

            throw new KubernetesAPIException(
                $e->getMessage(),
                $errorPayload['code'] ?? 0,
                $errorPayload
            );
        } catch (ConnectException $e) {
            // Connection failures and request timeouts (cURL error 28) surface here.
            throw new KubernetesAPIException(
                $e->getMessage(),
                0,
                ['timeout' => $this->timeout, 'connect_timeout' => $this->connectTimeout]
            );
        }

        return $response;
    }

    /**
     * Call the API with the specified method and path.
     *
     *
     * @throws KubernetesAPIException
     */
    protected function makeRequest(string $method, string $path, string $payload = '', array $query = ['pretty' => 1], array $options = []): mixed
    {
        $resourceClass = $this->resourceClass;

        $response = $this->call($method, $path, $payload, $query, $options);

        $json = @json_decode($response->getBody(), true);

        // If the output is not JSONable, return the response itself.
        // This can be encountered in case of a pod log request, for example,
        // where the data returned are just console logs.

        if (! $json) {
            return (string) $response->getBody();
        }

        // If the kind is a list, transform into a ResourcesList
        // collection of instances for the same class.

        if (isset($json['items'])) {
            $results = [];

            foreach ($json['items'] as $item) {
                $results[] = (new $resourceClass($this, $item))->synced();
            }

            return new ResourcesList($results);
        }

        // If the items does not exist, it means the Kind
        // is the same as the current class, so pass it
        // for the payload.

        return (new $resourceClass($this, $json))->synced();
    }

    /**
     * Make a request using a specific token.
     *
     * WARNING: This method temporarily mutates instance authentication state and is NOT safe
     * for concurrent or async use (e.g., ReactPHP, Amp, Swoole). Only use in synchronous,
     * single-threaded contexts. Internal use only.
     *
     *
     * @throws KubernetesAPIException
     */
    public function callWithToken(string $token, string $method, string $path, string $payload = '', array $query = ['pretty' => 1], array $options = []): ResponseInterface
    {
        // Temporarily store current authentication state
        $originalToken = $this->token;
        $originalTokenProvider = $this->tokenProvider;

        try {
            // Override with bootstrap token
            $this->token = $token;
            $this->tokenProvider = null;

            // Make the request
            return $this->call($method, $path, $payload, $query, $options);
        } finally {
            // Restore original state
            $this->token = $originalToken;
            $this->tokenProvider = $originalTokenProvider;
        }
    }
}
