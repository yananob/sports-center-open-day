<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\Carbon;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

class HttpRetry
{
    private const MAX_ATTEMPTS = 4;
    private const BASE_DELAY_SECONDS = 2;

    private Closure $sleeper;

    public function __construct(?callable $sleeper = null)
    {
        $this->sleeper = Closure::fromCallable($sleeper ?? static function (int $seconds): void {
            sleep($seconds);
        });
    }

    /**
     * @param callable(): ResponseInterface $request
     */
    public function execute(callable $request, LoggerInterface $logger, string $target): ResponseInterface
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                return $request();
            } catch (GuzzleException $exception) {
                $response = $exception instanceof RequestException ? $exception->getResponse() : null;
                $statusCode = $response?->getStatusCode();

                if (!$this->isRetryable($exception, $statusCode) || $attempt === self::MAX_ATTEMPTS) {
                    throw $exception;
                }

                $delaySeconds = $this->getDelaySeconds($response, $attempt);
                $logger->warning('Retrying external HTTP request.', [
                    'request_target' => $target,
                    'attempt' => $attempt,
                    'max_attempts' => self::MAX_ATTEMPTS,
                    'delay_seconds' => $delaySeconds,
                    'http_status' => $statusCode,
                    'exception_class' => $exception::class,
                ]);
                ($this->sleeper)($delaySeconds);
            }
        }

        throw new \LogicException('HTTP retry loop exited unexpectedly.');
    }

    private function isRetryable(GuzzleException $exception, ?int $statusCode): bool
    {
        if ($exception instanceof ConnectException) {
            return true;
        }

        if (!$exception instanceof RequestException) {
            return false;
        }

        if ($statusCode === null) {
            return true;
        }

        return $statusCode === 429 || ($statusCode >= 500 && $statusCode <= 599);
    }

    private function getDelaySeconds(?ResponseInterface $response, int $attempt): int
    {
        if ($response?->getStatusCode() === 429) {
            $retryAfter = trim($response->getHeaderLine('Retry-After'));
            if ($retryAfter !== '') {
                if (ctype_digit($retryAfter)) {
                    return (int) $retryAfter;
                }

                try {
                    return max(0, Carbon::parse($retryAfter)->getTimestamp() - Carbon::now()->getTimestamp());
                } catch (\Throwable) {
                    // Retry-Afterが不正な場合は指数バックオフにフォールバックします。
                }
            }
        }

        return self::BASE_DELAY_SECONDS * (2 ** ($attempt - 1));
    }
}
