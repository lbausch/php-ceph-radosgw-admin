<?php

namespace LBausch\CephRadosgwAdmin;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;

class ApiRequest
{
    /**
     * HTTP client.
     */
    protected ClientInterface $httpClient;

    /**
     * Headers sent with every request.
     *
     * @var array<string, mixed>
     */
    protected array $headers;

    /**
     * Constructor.
     *
     * @param array<string, mixed> $headers
     */
    protected function __construct(ClientInterface $httpClient, array $headers = [])
    {
        $this->httpClient = $httpClient;
        $this->headers = $headers;
    }

    /**
     * Factory method.
     *
     * @param array<string, mixed> $headers
     */
    public static function make(ClientInterface $httpClient, array $headers = []): self
    {
        return new self($httpClient, $headers);
    }

    /**
     * Perform request, wrapper around Guzzle.
     *
     * Headers are passed as request option instead of relying on the client defaults,
     * since Guzzle applies default headers only after the request was created
     * and thus would not override the Host header derived from the URI.
     *
     * @param array<mixed, mixed> $options
     */
    public function request(string $method, string $uri, array $options = []): ResponseInterface
    {
        $options[RequestOptions::HEADERS] = array_merge($this->headers, $options[RequestOptions::HEADERS] ?? []);

        return $this->httpClient->request($method, $uri, $options);
    }

    /**
     * Perform GET request.
     *
     * @param array<mixed, mixed> $options
     */
    public function get(string $uri, array $options = []): ApiResponse
    {
        $response = $this->request('GET', $uri, $options);

        return ApiResponse::fromResponse($response);
    }

    /**
     * Perform PUT request.
     *
     * @param array<mixed, mixed> $options
     */
    public function put(string $uri, array $options = []): ApiResponse
    {
        $response = $this->request('PUT', $uri, $options);

        return ApiResponse::fromResponse($response);
    }

    /**
     * Perform POST request.
     *
     * @param array<mixed, mixed> $options
     */
    public function post(string $uri, array $options = []): ApiResponse
    {
        $response = $this->request('POST', $uri, $options);

        return ApiResponse::fromResponse($response);
    }

    /**
     * Perform DELETE request.
     *
     * @param array<mixed, mixed> $options
     */
    public function delete(string $uri, array $options = []): ApiResponse
    {
        $response = $this->request('DELETE', $uri, $options);

        return ApiResponse::fromResponse($response);
    }
}
