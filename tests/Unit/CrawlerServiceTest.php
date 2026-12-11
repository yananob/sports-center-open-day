<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CrawlerService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class CrawlerServiceTest extends TestCase
{
    public function testFetchAsMarkdownWithoutApiKey(): void
    {
        putenv('JINA_API_KEY');

        $container = [];
        $history = Middleware::history($container);
        $mock = new MockHandler([
            new Response(200, [], '# Test Content'),
        ]);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push($history);
        $client = new Client(['handler' => $handlerStack]);

        $crawler = new CrawlerService($client);
        $result = $crawler->fetchAsMarkdown('https://example.com');

        $this->assertSame('# Test Content', $result);
        $this->assertCount(1, $container);
        $request = $container[0]['request'];
        $this->assertSame('https://r.jina.ai/https://example.com', (string) $request->getUri());
        $this->assertFalse($request->hasHeader('Authorization'));
    }

    public function testFetchRetriesTemporaryErrorsWithExponentialBackoff(): void
    {
        $delays = [];
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(503),
            new Response(502),
            new Response(200, [], '# Recovered'),
        ]));
        $handler->push(Middleware::history($history));
        $crawler = new CrawlerService(
            new Client(['handler' => $handler]),
            null,
            new \App\Services\HttpRetry(static function (int $seconds) use (&$delays): void {
                $delays[] = $seconds;
            })
        );

        $this->assertSame('# Recovered', $crawler->fetchAsMarkdown('https://example.com'));
        $this->assertSame([2, 4], $delays);
        $this->assertCount(3, $history);
    }

    public function testFetchDoesNotRetryNonRetryableErrors(): void
    {
        $delays = [];
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(404),
        ]));
        $handler->push(Middleware::history($history));
        $crawler = new CrawlerService(
            new Client(['handler' => $handler]),
            null,
            new \App\Services\HttpRetry(static function (int $seconds) use (&$delays): void {
                $delays[] = $seconds;
            })
        );

        try {
            $crawler->fetchAsMarkdown('https://example.com');
            $this->fail('Expected the 404 response to be propagated.');
        } catch (\GuzzleHttp\Exception\ClientException $exception) {
            $this->assertSame(404, $exception->getResponse()->getStatusCode());
        }

        $this->assertSame([], $delays);
        $this->assertCount(1, $history);
    }

    public function testFetchUsesRetryAfterForTooManyRequests(): void
    {
        $delays = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(429, ['Retry-After' => '7']),
            new Response(200, [], '# Recovered'),
        ]));
        $crawler = new CrawlerService(
            new Client(['handler' => $handler]),
            null,
            new \App\Services\HttpRetry(static function (int $seconds) use (&$delays): void {
                $delays[] = $seconds;
            })
        );

        $this->assertSame('# Recovered', $crawler->fetchAsMarkdown('https://example.com'));
        $this->assertSame([7], $delays);
    }

    public function testConstructorSetsAuthorizationHeaderWhenApiKeyIsSet(): void
    {
        putenv('JINA_API_KEY=test_api_key_123');

        try {
            $crawler = new CrawlerService();
            $reflection = new \ReflectionClass($crawler);
            $property = $reflection->getProperty('client');
            $property->setAccessible(true);
            /** @var Client $client */
            $client = $property->getValue($crawler);

            $config = $client->getConfig();
            $this->assertArrayHasKey('headers', $config);
            $this->assertArrayHasKey('Authorization', $config['headers']);
            $this->assertSame('Bearer test_api_key_123', $config['headers']['Authorization']);
        } finally {
            putenv('JINA_API_KEY');
        }
    }
}
