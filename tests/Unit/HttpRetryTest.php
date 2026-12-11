<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\HttpRetry;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class HttpRetryTest extends TestCase
{
    public function testRetriesAtMostFourTimesWithExponentialBackoff(): void
    {
        $delays = [];
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(500),
            new Response(502),
            new Response(504),
            new Response(503),
            new Response(200),
        ]));
        $handler->push(Middleware::history($history));

        try {
            (new HttpRetry(static function (int $seconds) use (&$delays): void {
                $delays[] = $seconds;
            }))->execute(
                fn () => (new Client(['handler' => $handler]))->get('https://example.com'),
                new NullLogger(),
                'test service'
            );
            $this->fail('Expected the final 503 response to be propagated.');
        } catch (\GuzzleHttp\Exception\ServerException $exception) {
            $this->assertSame(503, $exception->getResponse()->getStatusCode());
        }

        $this->assertSame([2, 4, 8], $delays);
        $this->assertCount(4, $history);
    }

    public function testRetriesConnectionErrors(): void
    {
        $delays = [];
        $handler = HandlerStack::create(new MockHandler([
            new \GuzzleHttp\Exception\ConnectException(
                'Connection timed out',
                new \GuzzleHttp\Psr7\Request('GET', 'https://example.com')
            ),
            new Response(200),
        ]));

        $response = (new HttpRetry(static function (int $seconds) use (&$delays): void {
            $delays[] = $seconds;
        }))->execute(
            fn () => (new Client(['handler' => $handler]))->get('https://example.com'),
            new NullLogger(),
            'test service'
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([2], $delays);
    }

    public function testUsesRetryAfterHttpDate(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'UTC'));
        $delays = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(429, ['Retry-After' => Carbon::now()->addSeconds(13)->toRfc7231String()]),
            new Response(200),
        ]));

        try {
            $response = (new HttpRetry(static function (int $seconds) use (&$delays): void {
                $delays[] = $seconds;
            }))->execute(
                fn () => (new Client(['handler' => $handler]))->get('https://example.com'),
                new NullLogger(),
                'test service'
            );

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame([13], $delays);
        } finally {
            Carbon::setTestNow();
        }
    }
}
