<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\OpenDaySchedule;
use App\Models\TargetCenter;
use App\Repositories\FirestoreRepository;
use App\Services\AiParserService;
use App\Services\CrawlerService;
use App\UseCases\CollectionUseCase;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CollectionUseCaseTest extends TestCase
{
    public function testExecuteClearsExistingSchedulesBeforeRecreatingThem(): void
    {
        $calls = [];
        $repository = $this->createMock(FirestoreRepository::class);
        $target = TargetCenter::fromArray('target1', [
            'id' => 'target1',
            'name' => 'Test Center',
            'url' => 'https://example.com/target1'
        ]);
        $schedule = new OpenDaySchedule('target1', 'Test Center', '2026-12-10', '09:00～12:00', '', '卓球', '');

        $repository->expects($this->once())
            ->method('clearSchedules')
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'clear';
            });
        $repository->expects($this->once())
            ->method('getTargets')
            ->willReturnCallback(static function () use (&$calls, $target): array {
                $calls[] = 'getTargets';
                return [$target];
            });
        $repository->expects($this->once())
            ->method('saveSchedules')
            ->with('target1', [$schedule])
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'saveSchedules';
            });

        $crawler = $this->createMock(CrawlerService::class);
        $crawler->expects($this->once())
            ->method('fetchAsMarkdown')
            ->with('https://example.com/target1')
            ->willReturnCallback(static function () use (&$calls): string {
                $calls[] = 'fetch';
                return 'markdown';
            });

        $aiParser = $this->createMock(AiParserService::class);
        $aiParser->expects($this->once())
            ->method('parseSchedules')
            ->with('target1', 'Test Center', 'markdown', 'https://example.com/target1')
            ->willReturnCallback(static function () use (&$calls, $schedule): array {
                $calls[] = 'parse';
                return [$schedule];
            });

        $useCase = new CollectionUseCase($repository, $crawler, $aiParser, new NullLogger());
        $useCase->execute();

        $this->assertSame(['clear', 'getTargets', 'fetch', 'parse', 'saveSchedules'], $calls);
    }

    public function testExecuteThrowsExceptionWhenCrawlerFails(): void
    {
        $repository = $this->createMock(FirestoreRepository::class);
        $target = TargetCenter::fromArray('target1', [
            'id' => 'target1',
            'name' => 'Test Center',
            'url' => 'https://example.com/target1'
        ]);
        $repository->expects($this->once())
            ->method('getTargets')
            ->willReturn([$target]);

        $crawler = $this->createMock(CrawlerService::class);
        $crawler->expects($this->once())
            ->method('fetchAsMarkdown')
            ->with('https://example.com/target1')
            ->willThrowException(new \RuntimeException('403 Forbidden'));

        $aiParser = $this->createMock(AiParserService::class);
        $logger = new NullLogger();

        $useCase = new CollectionUseCase($repository, $crawler, $aiParser, $logger);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('403 Forbidden');

        $useCase->execute();
    }
}
