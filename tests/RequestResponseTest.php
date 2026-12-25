<?php

declare(strict_types = 1);

namespace Inane\Http\Tests;

use Inane\Http\Client;
use Inane\Http\Request;
use Inane\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use ReflectionMethod;

/**
 * Covers content negotiation, bandwidth reporting and PSR-7 requests.
 */
final class RequestResponseTest extends TestCase {
    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptHeaders(): array {
        return [
            'none'            => ['', 'text/html'],
            'anything'        => ['*/*', 'application/json'],
            'json'            => ['application/json', 'application/json'],
            'xml'             => ['application/xml', 'application/xml'],
            'browser'         => ['text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'text/html'],
            'weighted'        => ['text/html;q=0.5, application/json', 'application/json'],
            'refused'         => ['application/json;q=0, application/xml', 'application/xml'],
            'unknown only'    => ['image/png', 'text/html'],
        ];
    }

    #[DataProvider('acceptHeaders')]
    public function testAcceptHeaderSelectsTheType(string $accept, string $expected): void {
        $request = new Request('GET', 'http://localhost/', $accept === '' ? [] : ['Accept' => $accept]);

        self::assertSame($expected, $request->getAccept());
    }

    public function testAcceptFallsBackToTheServerVariable(): void {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';

        try {
            self::assertSame('application/json', new Request('GET', 'http://localhost/')->getAccept());
        } finally {
            unset($_SERVER['HTTP_ACCEPT']);
        }
    }

    public function testUnthrottledBandwidthIsZero(): void {
        self::assertSame(0, new Response()->getBandwidth());
    }

    public function testThrottledBandwidthIsReported(): void {
        $response = new Response();
        new ReflectionMethod($response, 'setBandwidth')->invoke($response, 300);

        self::assertEqualsWithDelta(300, $response->getBandwidth(), 1);
    }

    public function testSendRequestAcceptsAnyPsrRequest(): void {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('__toString')->willReturn('http://localhost/item');
        $body = $this->createStub(StreamInterface::class);
        $body->method('__toString')->willReturn('payload');
        $request = $this->createStub(RequestInterface::class);
        $request->method('getUri')->willReturn($uri);
        $request->method('getBody')->willReturn($body);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getHeaders')->willReturn(['X-Test' => ['yes']]);

        // Stands in for the network.
        $client = new class() extends Client {
            protected function curlRequest(string $url, string $method = 'GET', array $headers = [], mixed $bodyOrFile = null, bool $verifySsl = true): array {
                return ['status' => 201, 'body' => "$method $url $bodyOrFile", 'headers' => ['X-Reply' => 'ok']];
            }
        };

        $response = $client->sendRequest($request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('POST http://localhost/item payload', (string)$response);
        self::assertSame('ok', $response->getHeaderLine('X-Reply'));
    }
}
