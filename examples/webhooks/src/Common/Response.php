<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Common;

final class Response
{
    // Only the codes this app returns; add more when a new one is used.
    private const REASON_PHRASES = [
        200 => 'OK',
        202 => 'Accepted',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        404 => 'Not Found',
        500 => 'Internal Server Error',
    ];

    /**
     * @return array{status:int, body:array<string, mixed>}
     */
    public static function success(mixed $data, int $statusCode = 200): array
    {
        return [
            'status' => $statusCode,
            'body' => [
                'message' => 'Request successful',
                'timestamp' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
                'status' => 'success',
                'data' => $data,
            ],
        ];
    }

    /**
     * @param string|array<mixed> $message
     * @return array{status:int, body:array<string, mixed>}
     */
    public static function error(int $statusCode, string|array $message): array
    {
        return [
            'status' => $statusCode,
            'body' => [
                'statusCode' => $statusCode,
                'message' => $message,
                'error' => self::REASON_PHRASES[$statusCode] ?? 'Unknown Error',
            ],
        ];
    }
}
