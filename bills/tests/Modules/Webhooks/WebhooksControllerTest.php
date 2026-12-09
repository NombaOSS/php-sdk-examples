<?php

declare(strict_types=1);

namespace Nomba\BillsExample\Tests\Modules\Webhooks;

use Nomba\BillsExample\Common\HttpException;
use Nomba\BillsExample\Common\Logger;
use Nomba\BillsExample\Database\Connection;
use Nomba\BillsExample\Modules\Webhooks\WebhooksController;
use Nomba\BillsExample\Modules\Webhooks\WebhooksService;
use PHPUnit\Framework\TestCase;

final class WebhooksControllerTest extends TestCase
{
    private const SECRET = 'top-secret';

    public function testHandleNombaWebhookRejectsInvalidSignature(): void
    {
        $controller = $this->controllerWithHeaders(['nomba-signature' => 'wrong', 'nomba-timestamp' => '123'], rawBody: '{}');
        $this->expectException(HttpException::class);
        try {
            $controller->handleNombaWebhook();
        } catch (HttpException $e) {
            $this->assertSame(401, $e->statusCode);
            throw $e;
        }
    }

    public function testHandleNombaWebhookProcessesValidSignature(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO bill_payments (biller_type, reference, transaction_id, status) VALUES ('electricity', 'ref-1', 'txn-1', 'pending')");
        $event = ['event_type' => 'payment_success', 'data' => ['transaction' => ['transactionId' => 'txn-1']]];
        $rawBody = json_encode($event);
        $timestamp = '123';
        $signature = $this->validSignature($event, $timestamp);

        $controller = $this->controllerWithHeaders(
            ['nomba-signature' => $signature, 'nomba-timestamp' => $timestamp],
            rawBody: $rawBody,
            pdo: $pdo,
        );

        $result = $controller->handleNombaWebhook();

        $this->assertSame(['received' => true], $result);
        $row = $pdo->query('SELECT status FROM webhook_deliveries ORDER BY id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('processed', $row['status']);
        $billRow = $pdo->query("SELECT status FROM bill_payments WHERE transaction_id = 'txn-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('success', $billRow['status']);
    }

    private function controllerWithHeaders(array $headers, string $rawBody, ?\PDO $pdo = null): WebhooksController
    {
        $pdo ??= Connection::make(':memory:');
        $logger = new Logger('Test');
        $service = new WebhooksService($pdo, $logger);

        return new WebhooksController(
            $service,
            self::SECRET,
            $logger,
            readHeaders: fn (): array => $headers,
            readRawBody: fn (): string => $rawBody,
        );
    }

    private function validSignature(array $event, string $timestamp): string
    {
        $merchant = $event['data']['merchant'] ?? [];
        $tx = $event['data']['transaction'] ?? [];
        $fields = [
            $event['event_type'] ?? '',
            $event['requestId'] ?? '',
            $merchant['userId'] ?? '',
            $merchant['walletId'] ?? '',
            $tx['transactionId'] ?? '',
            $tx['type'] ?? '',
            $tx['time'] ?? '',
            ($tx['responseCode'] ?? null) === 'null' ? '' : ($tx['responseCode'] ?? ''),
            $timestamp,
        ];
        $signed = implode(':', array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $fields));

        return base64_encode(hash_hmac('sha256', $signed, self::SECRET, true));
    }
}
