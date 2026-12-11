<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AiParserService;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class AiParserServiceTest extends TestCase
{
    private AiParserService $service;

    protected function setUp(): void
    {
        $this->service = new AiParserService(new NullLogger());
    }

    public function testParseResponseContentWithCleanJson(): void
    {
        $json = json_encode([
            'schedules' => [
                [
                    'date' => '2026-11-15',
                    'timeSlot' => '9:00～12:00',
                    'location' => '体育館',
                    'activities' => '卓球',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $results = $this->service->parseResponseContent($json, 'center1', 'Center One', 'https://example.com');

        $this->assertCount(1, $results);
        $this->assertSame('2026-11-15', $results[0]->date);
        $this->assertSame('09:00～12:00', $results[0]->timeSlot);
        $this->assertSame('体育館', $results[0]->location);
        $this->assertSame('卓球', $results[0]->activities);
        $this->assertSame('https://example.com', $results[0]->centerUrl);
    }

    public function testParseResponseContentStoresUpdatedAtInJapanStandardTime(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 06:03:49', 'UTC'));

        try {
            $results = $this->service->parseResponseContent(
                '{"schedules":[{"date":"2026-12-10","activities":"卓球"}]}',
                'center1',
                'Center One',
                'https://example.com'
            );

            $this->assertSame('2026-12-05 15:03:49', $results[0]->updatedAt);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testParseResponseContentWithMarkdownCodeBlock(): void
    {
        $content = "```json\n" . json_encode([
            'schedules' => [
                [
                    'date' => '2026-11-20',
                    'timeSlot' => '13:00～17:00',
                    'location' => '小体育室',
                    'activities' => 'バドミントン',
                ],
            ],
        ]) . "\n```";

        $results = $this->service->parseResponseContent($content, 'center2', 'Center Two', 'https://example.com');

        $this->assertCount(1, $results);
        $this->assertSame('2026-11-20', $results[0]->date);
        $this->assertSame('13:00～17:00', $results[0]->timeSlot);
    }

    public function testParseResponseContentWithSingleObject(): void
    {
        $content = json_encode([
            'date' => '2026-11-22',
            'timeSlot' => '17:30～21:00',
            'location' => '本館',
            'activities' => '卓球',
        ], JSON_THROW_ON_ERROR);

        $results = $this->service->parseResponseContent($content, 'center3', 'Center Three', 'https://example.com');

        $this->assertCount(1, $results);
        $this->assertSame('2026-11-22', $results[0]->date);
    }

    public function testParseResponseContentWithInvalidJsonReturnsEmpty(): void
    {
        $content = "Not a json string";
        $results = $this->service->parseResponseContent($content, 'c', 'C', '');
        $this->assertSame([], $results);
    }

    public function testNormalizeTimeSlot(): void
    {
        $this->assertSame('09:00～13:00', $this->service->normalizeTimeSlot('9:00～13:00'));
        $this->assertSame('09:30～11:45', $this->service->normalizeTimeSlot('9:30～11:45'));
        $this->assertSame('17:00～21:00', $this->service->normalizeTimeSlot('17:00～21:00'));
    }

    public function testParseSchedulesUsesGeminiApi(): void
    {
        $environmentVariable = 'GEMINI_API_KEY_SPORTS_CENTER_OPEN_DAY';
        $previousApiKey = getenv($environmentVariable);
        putenv($environmentVariable . '=test-gemini-api-key');

        $infoLogs = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(3))
            ->method('info')
            ->willReturnCallback(function ($message, array $context) use (&$infoLogs): void {
                $infoLogs[] = ['message' => (string) $message, 'context' => $context];
            });

        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => '{"schedules":[{"date":"2026-12-10","timeSlot":"09:00～12:00","location":"体育館","activities":"卓球"}]}'],
                            ],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]));
        $handler->push(Middleware::history($history));

        try {
            $service = new AiParserService($logger, new Client(['handler' => $handler]));
            $schedules = $service->parseSchedules('center1', 'Center One', '開放デー情報', 'https://example.com');

            $request = $history[0]['request'];
            $this->assertSame('/v1beta/models/gemini-3.5-flash-lite:generateContent', $request->getUri()->getPath());
            $this->assertSame('test-gemini-api-key', $request->getHeaderLine('x-goog-api-key'));
            $this->assertArrayNotHasKey('Authorization', $request->getHeaders());

            $requestBody = json_decode((string) $request->getBody(), true);
            $this->assertSame('application/json', $requestBody['generationConfig']['responseMimeType']);
            $this->assertSame('user', $requestBody['contents'][0]['role']);
            $this->assertCount(1, $schedules);
            $this->assertSame('2026-12-10', $schedules[0]->date);

            $requestLog = $infoLogs[0]['context'];
            $this->assertTrue($requestLog['api_key_configured']);
            $this->assertSame('gemini-3.5-flash-lite', $requestLog['model']);
            $this->assertSame('x-goog-api-key', $requestLog['authentication_header']);
            $this->assertSame(strlen($requestBody['contents'][0]['parts'][0]['text']), $requestLog['prompt_bytes']);
            $this->assertSame(hash('sha256', $requestBody['contents'][0]['parts'][0]['text']), $requestLog['prompt_sha256']);
            $this->assertArrayNotHasKey('x-goog-api-key', $requestLog);
            $this->assertSame(200, $infoLogs[1]['context']['http_status']);
        } finally {
            if ($previousApiKey === false) {
                putenv($environmentVariable);
            } else {
                putenv($environmentVariable . '=' . $previousApiKey);
            }
        }
    }

    public function testParseSchedulesRetriesTemporaryGeminiErrors(): void
    {
        $environmentVariable = 'GEMINI_API_KEY_SPORTS_CENTER_OPEN_DAY';
        $previousApiKey = getenv($environmentVariable);
        putenv($environmentVariable . '=test-gemini-api-key');

        $delays = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(503),
            new Response(200, [], json_encode([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => '{"schedules":[{"date":"2026-12-10","activities":"卓球"}]}'],
                            ],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]));

        try {
            $service = new AiParserService(
                new NullLogger(),
                new Client(['handler' => $handler]),
                new \App\Services\HttpRetry(static function (int $seconds) use (&$delays): void {
                    $delays[] = $seconds;
                })
            );
            $schedules = $service->parseSchedules('center1', 'Center One', '開放デー情報', 'https://example.com');

            $this->assertCount(1, $schedules);
            $this->assertSame([2], $delays);
        } finally {
            if ($previousApiKey === false) {
                putenv($environmentVariable);
            } else {
                putenv($environmentVariable . '=' . $previousApiKey);
            }
        }
    }

    public function testParseSchedulesLogsWhenGeminiApiKeyIsMissing(): void
    {
        $environmentVariable = 'GEMINI_API_KEY_SPORTS_CENTER_OPEN_DAY';
        $previousApiKey = getenv($environmentVariable);
        putenv($environmentVariable);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Gemini API key is not configured.',
                [
                    'environment_variable' => $environmentVariable,
                    'api_key_configured' => false,
                ]
            );

        try {
            $service = new AiParserService($logger);
            $this->expectException(\Exception::class);
            $this->expectExceptionMessage('Gemini API key is not set.');
            $service->parseSchedules('center1', 'Center One', '開放デー情報', 'https://example.com');
        } finally {
            if ($previousApiKey === false) {
                putenv($environmentVariable);
            } else {
                putenv($environmentVariable . '=' . $previousApiKey);
            }
        }
    }

    public function testParseSchedulesLogsGeminiApiErrors(): void
    {
        $environmentVariable = 'GEMINI_API_KEY_SPORTS_CENTER_OPEN_DAY';
        $previousApiKey = getenv($environmentVariable);
        putenv($environmentVariable . '=test-gemini-api-key');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Gemini API request failed.',
                $this->callback(function (array $context): bool {
                    $this->assertSame('gemini-3.5-flash-lite', $context['model']);
                    $this->assertTrue($context['api_key_configured']);
                    $this->assertSame(400, $context['http_status']);
                    $this->assertStringContainsString('API key not valid', $context['response_body']);
                    $this->assertArrayNotHasKey('x-goog-api-key', $context);
                    return true;
                })
            );

        $handler = HandlerStack::create(new MockHandler([
            new Response(400, [], '{"error":{"message":"API key not valid"}}'),
        ]));

        try {
            $service = new AiParserService($logger, new Client(['handler' => $handler]));
            $this->expectException(\GuzzleHttp\Exception\ClientException::class);
            $service->parseSchedules('center1', 'Center One', '開放デー情報', 'https://example.com');
        } finally {
            if ($previousApiKey === false) {
                putenv($environmentVariable);
            } else {
                putenv($environmentVariable . '=' . $previousApiKey);
            }
        }
    }
}
