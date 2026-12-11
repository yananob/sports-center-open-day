<?php

declare(strict_types=1);

namespace App\Services;

use App\AppConfig;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Jina Reader APIを経由して指定WebページをMarkdown形式で取得するサービス。
 */
class CrawlerService
{
    private Client $client;
    private LoggerInterface $logger;
    private HttpRetry $httpRetry;

    public const BASE_URL = 'https://r.jina.ai/';

    public function __construct(
        ?Client $client = null,
        ?LoggerInterface $logger = null,
        ?HttpRetry $httpRetry = null
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->httpRetry = $httpRetry ?? new HttpRetry();

        if ($client !== null) {
            $this->client = $client;
            return;
        }

        $headers = [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/149.0.0.0 Safari/537.36',
        ];

        $jinaApiKey = AppConfig::getJinaApiKey();
        if ($jinaApiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $jinaApiKey;
        }

        $this->client = new Client([
            'timeout' => 30.0,
            'headers' => $headers,
        ]);
    }

    /**
     * 指定されたURLのコンテンツをMarkdownテキストとして取得します。
     *
     * @param string $url 取得対象URL
     * @return string Markdown文字列
     */
    public function fetchAsMarkdown(string $url): string
    {
        try {
            $response = $this->httpRetry->execute(
                fn () => $this->client->get(self::BASE_URL . $url),
                $this->logger,
                'Jina Reader'
            );
            return (string) $response->getBody();
        } catch (GuzzleException $exception) {
            $errorResponse = $exception instanceof RequestException ? $exception->getResponse() : null;
            $this->logger->error('Jina Reader request failed.', [
                'request_target' => 'Jina Reader',
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
                'http_status' => $errorResponse?->getStatusCode(),
            ]);
            throw $exception;
        }
    }
}
