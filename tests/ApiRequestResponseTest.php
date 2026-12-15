<?php

namespace Tests;

use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use LBausch\CephRadosgwAdmin\ApiException;
use LBausch\CephRadosgwAdmin\Client;
use LBausch\CephRadosgwAdmin\Config;
use LBausch\CephRadosgwAdmin\Resources\AbstractResource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use Psr\Http\Message\RequestInterface;

#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiRequest::class, '__construct')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiRequest::class, 'delete')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiRequest::class, 'get')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiRequest::class, 'make')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiRequest::class, 'request')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiResponse::class, '__construct')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiResponse::class, 'failed')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiResponse::class, 'fromResponse')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiResponse::class, 'get')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiResponse::class, 'getResponse')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiResponse::class, 'has')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiResponse::class, 'shouldThrowException')]
#[CoversMethod(\LBausch\CephRadosgwAdmin\ApiResponse::class, 'succeeded')]
#[CoversClass(Client::class)]
#[CoversClass(Config::class)]
#[CoversClass(\LBausch\CephRadosgwAdmin\Middlewares\SignatureMiddleware::class)]
#[CoversClass(AbstractResource::class)]
#[CoversClass(\LBausch\CephRadosgwAdmin\Resources\User::class)]
#[CoversClass(\LBausch\CephRadosgwAdmin\Signature\SignatureV4::class)]
final class ApiRequestResponseTest extends TestCase
{
    public function testRequestAndResponse(): void
    {
        $transactions = [];

        $config = $this->getConfigWithMockedHandlers($transactions, [
            new Response(200, [], '{"foo":"bar"}'),
        ]);

        $client = Client::make('http://gateway:8000', 'accesskey', 'secretkey', $config);

        $response = $client->user()->list();

        $this->assertInstanceOf(Response::class, $response->getResponse());
        $this->assertTrue($response->has('foo'));
        $this->assertFalse($response->failed());

        $this->assertSame(['foo' => 'bar'], $response->get());
        $this->assertSame('bar', $response->get('foo'));
        $this->assertSame('baz', $response->get('foobar', 'baz'));
    }

    public function testExceptionIsThrown(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('NoSuchUser');

        $transactions = [];

        $config = $this->getConfigWithMockedHandlers($transactions, [
            new Response(404, [], '{"Code":"NoSuchUser","RequestId":"foo","HostId":"bar"}'),
        ]);
        $config->set('httpClientConfig', ['http_errors' => false]);

        $client = Client::make('http://gateway:8000', 'accesskey', 'secretkey', $config);

        // Trigger the exception
        $client->user()->remove('foobar');
    }

    public function testConfiguredHostHeaderIsSentAndSigned(): void
    {
        $request = $this->sendRequestWithConfiguredHeaders(
            ['Host' => 'rgw.example.com'],
            fn (Client $client) => $client->user()->info('foo'),
        );

        $this->assertSame('gateway:8000', $request->getUri()->getAuthority());
        $this->assertSame('rgw.example.com', $request->getHeaderLine('Host'));
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));
        $this->assertSignedWithV4($request, 'accesskey', 'secretkey');
    }

    public function testRequestHeadersOverrideConfiguredHeaders(): void
    {
        $request = $this->sendRequestWithConfiguredHeaders(
            ['Host' => 'rgw.example.com'],
            function (Client $client): void {
                $resource = new class($client) extends AbstractResource {
                    public function info(): void
                    {
                        $this->api->get('user', [
                            RequestOptions::HEADERS => ['Host' => 'other.example.com'],
                        ]);
                    }
                };

                $resource->info();
            },
        );

        $this->assertSame('other.example.com', $request->getHeaderLine('Host'));
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));
        $this->assertSignedWithV4($request, 'accesskey', 'secretkey');
    }

    /**
     * Perform a request with additional configured headers and return the request as sent by the handler.
     *
     * @param array<string, string> $headers
     */
    private function sendRequestWithConfiguredHeaders(array $headers, callable $callback): RequestInterface
    {
        $transactions = [];

        $handler = $this->getMockHandler([
            new Response(200, [], '{}'),
        ]);

        $config = Config::make([
            'httpClientHandlerStack' => $this->getHandlerStack($transactions),
            'httpClientHandler' => $handler,
        ]);
        $config->set('httpClientHeaders', array_merge($config->get('httpClientHeaders'), $headers));

        $callback(Client::make('http://gateway:8000', 'accesskey', 'secretkey', $config));

        $request = $handler->getLastRequest();

        $this->assertInstanceOf(RequestInterface::class, $request);

        return $request;
    }

    /**
     * Assert the request carries a valid V4 signature covering the Host header it is sent with.
     *
     * @see https://docs.aws.amazon.com/IAM/latest/UserGuide/create-signed-request.html
     */
    private function assertSignedWithV4(RequestInterface $request, string $key, string $secret): void
    {
        $authorization = $request->getHeaderLine('Authorization');

        if (1 !== preg_match('/^AWS4-HMAC-SHA256 Credential=([^\/]+)\/([^,]+), SignedHeaders=([^,]+), Signature=([0-9a-f]{64})$/', $authorization, $matches)) {
            $this->fail('Request is not signed with V4 signature: '.$authorization);
        }

        [, $accessKey, $scope, $signedHeaders, $signature] = $matches;

        $signedHeaderNames = explode(';', $signedHeaders);

        $this->assertContains('host', $signedHeaderNames);

        [$date, $region, $service] = explode('/', $scope);

        $this->assertSame($key, $accessKey);

        $query = Query::parse($request->getUri()->getQuery());
        ksort($query);

        $canonicalRequest = implode("\n", [
            $request->getMethod(),
            $request->getUri()->getPath(),
            http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            implode('', array_map(
                fn (string $name): string => $name.':'.trim($request->getHeaderLine($name))."\n",
                $signedHeaderNames,
            )),
            $signedHeaders,
            hash('sha256', (string) $request->getBody()),
        ]);

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $request->getHeaderLine('X-Amz-Date'),
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $signingKey = 'AWS4'.$secret;

        foreach ([$date, $region, $service, 'aws4_request'] as $part) {
            $signingKey = hash_hmac('sha256', $part, $signingKey, true);
        }

        $this->assertSame(hash_hmac('sha256', $stringToSign, $signingKey), $signature);
    }
}
