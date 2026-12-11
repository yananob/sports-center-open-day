<?php

declare(strict_types=1);

namespace App\Services;

use App\AppConfig;
use App\Models\OpenDaySchedule;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Carbon\Carbon;
use Psr\Log\LoggerInterface;

/**
 * MarkdownテキストからAI (Gemini API) を使用して開放デーのスケジュール情報を解析・抽出するサービス。
 */
class AiParserService
{
    private const API_MODEL = 'gemini-3.5-flash-lite';
    private const API_ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/' . self::API_MODEL . ':generateContent';

    private Client $client;
    private string $apiKey;
    private HttpRetry $httpRetry;

    public function __construct(
        private LoggerInterface $logger,
        ?Client $client = null,
        ?HttpRetry $httpRetry = null
    ) {
        $this->client = $client ?? new Client([
            'timeout' => 60.0,
        ]);
        $this->httpRetry = $httpRetry ?? new HttpRetry();
        $this->apiKey = AppConfig::getGeminiApiKey();
    }

    /**
     * Markdownテキストからスケジュールを抽出します。
     *
     * @param string $centerId スポーツセンターID
     * @param string $centerName スポーツセンター名称
     * @param string $markdown Markdownテキスト
     * @param string $centerUrl スポーツセンターURL
     * @return OpenDaySchedule[] 抽出されたスケジュールのリスト
     * @throws \Exception APIキー未設定やリクエスト失敗時
     */
    public function parseSchedules(string $centerId, string $centerName, string $markdown, string $centerUrl): array
    {
        if (empty($this->apiKey)) {
            $this->logger->error("Gemini API key is not configured.", [
                'environment_variable' => 'GEMINI_API_KEY_SPORTS_CENTER_OPEN_DAY',
                'api_key_configured' => false,
            ]);
            throw new \Exception("Gemini API key is not set.");
        }

        if (trim($markdown) === '') {
            $this->logger->info("Empty markdown provided for {$centerName}, returning empty schedules.");
            return [];
        }

        $year = Carbon::now('Asia/Tokyo')->year;
        $prompt = <<<EOT
あなたはスポーツセンターの開放デー情報を抽出するアシスタントです。
提供されたMarkdown形式のテキストから、開放デーのスケジュール情報を全て抽出してください。
表形式の部分だけでなく、テキスト全体をくまなく解析して、開催予定を漏れなく抽出してください。

出力は以下のJSON形式の配列にしてください。
{
    "schedules": [
        {
            "date": "YYYY-MM-DD",
            "timeSlot": "時間帯（例：09:00～13:00、17:30～21:00。時刻は常に2桁・前ゼロ詰めで）",
            "location": "開催場所",
            "activities": "内容（バドミントン、卓球など）"
        }
    ]
}

※日付は現在の年を想定してください。現在は {$year} 年です。
※Markdown内の情報が「6月13日(土)」のような形式の場合、適切な日付（YYYY-MM-DD）に変換してください。
※「毎週◯曜日」といった記述がある場合は、指定された月の該当するすべての日付を抽出してください。
※「開放DAY開催日の夜」といった記述からも、該当する日程と時間を正確に抽出してください。
※情報が見つからない場合は空の配列を返してください。
※JSON以外のテキストは出力しないでください。

Markdownテキスト:
$markdown
EOT;

        $requestBody = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => 'You are a helpful assistant.'],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $prompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
            ],
        ];

        $this->logger->info("Sending Gemini API request.", [
            'api_key_configured' => true,
            'method' => 'POST',
            'endpoint' => self::API_ENDPOINT,
            'model' => self::API_MODEL,
            'authentication_header' => 'x-goog-api-key',
            'system_instruction' => $requestBody['systemInstruction'],
            'contents_roles' => array_column($requestBody['contents'], 'role'),
            'contents_part_counts' => array_map(
                static fn (array $content): int => count($content['parts']),
                $requestBody['contents']
            ),
            'generation_config' => $requestBody['generationConfig'],
            'prompt_bytes' => strlen($prompt),
            'prompt_sha256' => hash('sha256', $prompt),
        ]);

        try {
            $response = $this->httpRetry->execute(
                fn () => $this->client->post(self::API_ENDPOINT, [
                    'headers' => [
                        'x-goog-api-key' => $this->apiKey,
                        'Content-Type'  => 'application/json',
                    ],
                    'json' => $requestBody,
                ]),
                $this->logger,
                'Gemini API'
            );
        } catch (GuzzleException $exception) {
            $errorResponse = $exception instanceof RequestException ? $exception->getResponse() : null;
            $this->logger->error("Gemini API request failed.", [
                'model' => self::API_MODEL,
                'api_key_configured' => true,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
                'http_status' => $errorResponse?->getStatusCode(),
                'request_id' => $errorResponse?->getHeaderLine('x-goog-request-id') ?: null,
                'response_body' => $errorResponse === null
                    ? null
                    : substr((string) $errorResponse->getBody(), 0, 2048),
            ]);
            throw $exception;
        }

        $responseBody = (string) $response->getBody();
        $body = json_decode($responseBody, true);
        $this->logger->info("Gemini API response received.", [
            'model' => self::API_MODEL,
            'http_status' => $response->getStatusCode(),
            'response_bytes' => strlen($responseBody),
            'candidate_count' => count($body['candidates'] ?? []),
            'finish_reason' => $body['candidates'][0]['finishReason'] ?? null,
            'prompt_block_reason' => $body['promptFeedback']['blockReason'] ?? null,
        ]);
        $content = $body['candidates'][0]['content']['parts'][0]['text'] ?? '[]';
        $this->logger->info("AI Parser Response: " . $content);

        return $this->parseResponseContent($content, $centerId, $centerName, $centerUrl);
    }

    /**
     * AIのレスポンステキストからOpenDayScheduleモデルの配列をパースします。
     *
     * @param string $content
     * @param string $centerId
     * @param string $centerName
     * @param string $centerUrl
     * @return OpenDaySchedule[]
     */
    public function parseResponseContent(string $content, string $centerId, string $centerName, string $centerUrl): array
    {
        $cleanedContent = $this->extractJsonString($content);
        $data = json_decode($cleanedContent, true);

        if (!is_array($data)) {
            $this->logger->warning("Failed to decode JSON from AI response: " . $content);
            return [];
        }

        // キーが入れ子になっている可能性を考慮（json_object指定時）
        if (isset($data['schedules']) && is_array($data['schedules'])) {
            $data = $data['schedules'];
        } elseif (!isset($data[0]) && !empty($data)) {
            // 単一のオブジェクトとして返ってきた場合
            $data = [$data];
        }

        $schedules = [];
        $now = Carbon::now('Asia/Tokyo')->toDateTimeString();
        foreach ($data as $item) {
            if (!is_array($item)) {
                continue;
            }

            $date = trim((string) ($item['date'] ?? ''));
            $timeSlot = $this->normalizeTimeSlot((string) ($item['timeSlot'] ?? ''));
            $location = trim((string) ($item['location'] ?? ''));
            $activities = trim((string) ($item['activities'] ?? ''));

            // 必須項目（日付または内容）が完全に欠落している不正レコードはスキップ
            if ($date === '' && $activities === '') {
                continue;
            }

            $schedules[] = new OpenDaySchedule(
                $centerId,
                $centerName,
                $date,
                $timeSlot,
                $location,
                $activities,
                $now,
                $centerUrl
            );
        }

        return $schedules;
    }

    /**
     * マークダウンのコードブロックなどを除去して純粋なJSON文字列を抽出します。
     */
    private function extractJsonString(string $content): string
    {
        $trimmed = trim($content);
        if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/', $trimmed, $matches)) {
            return trim($matches[1]);
        }
        return $trimmed;
    }

    /**
     * 時刻の値を時間・分ともに2桁、前ゼロ詰めに正規化します。
     * 例：9:00～13:00 -> 09:00～13:00
     */
    public function normalizeTimeSlot(string $timeSlot): string
    {
        return (string) preg_replace_callback('/(\d{1,2}):(\d{2})/', function (array $matches): string {
            return sprintf('%02d:%02d', (int) $matches[1], (int) $matches[2]);
        }, trim($timeSlot));
    }
}
