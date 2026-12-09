<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Tests\Modules\Webhooks;

use Nomba\MemoryTokenStore;
use Nomba\WebhooksExample\Common\Logger;
use Nomba\WebhooksExample\Database\Connection;
use Nomba\WebhooksExample\Modules\Webhooks\WebhooksService;
use PHPUnit\Framework\TestCase;

final class WebhooksServiceTest extends TestCase
{
    /**
     * The Review Focus case: a payout event for a transfer this app never initiated locally (no
     * row exists yet). It carries a transactionId but no merchantTxRef (payout_success events
     * don't carry merchantTxRef in data.transaction per the Node reference), so matching falls
     * back to transaction_id, finds nothing, and a new row must be INSERTed rather than dropped.
     */
    public function testHandleWebhookEventInsertsNewRowWhenNoLocalTransferExists(): void
    {
        $pdo = Connection::make(':memory:');
        $service = new WebhooksService($pdo, $this->nombaStub(), new Logger('Test'));

        $event = ['event_type' => 'payout_success', 'data' => ['transaction' => ['transactionId' => 'wt-new']]];
        $service->handleWebhookEvent($event);

        $row = $pdo->query("SELECT * FROM transfers WHERE transaction_id = 'wt-new'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'expected a new transfers row to be inserted');
        $this->assertSame('wt-new', $row['reference']);
        $this->assertSame('success', $row['status']);
    }

    /**
     * A transfer row already exists keyed by reference = the event's merchantTxRef. The webhook
     * must UPDATE it, matched on reference first (not transaction_id), mirroring Node's
     * upsertFromWebhook match-order rationale.
     */
    public function testHandleWebhookEventUpdatesExistingRowMatchedByReference(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO transfers (reference, status) VALUES ('ref-1', 'pending')");
        $service = new WebhooksService($pdo, $this->nombaStub(), new Logger('Test'));

        $event = ['event_type' => 'payout_success', 'data' => ['transaction' => [
            'transactionId' => 'wt-1',
            'merchantTxRef' => 'ref-1',
        ]]];
        $service->handleWebhookEvent($event);

        $rows = $pdo->query('SELECT * FROM transfers')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows, 'must update the existing row, not insert a duplicate');
        $this->assertSame('success', $rows[0]['status']);
        $this->assertSame('wt-1', $rows[0]['transaction_id']);
    }

    public function testHandleWebhookEventMarksFailedForPayoutRefund(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO transfers (reference, transaction_id, status) VALUES ('ref-2', 'wt-2', 'success')");
        $service = new WebhooksService($pdo, $this->nombaStub(), new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'payout_refund', 'data' => ['transaction' => ['transactionId' => 'wt-2']]]);

        $row = $pdo->query("SELECT status FROM transfers WHERE transaction_id = 'wt-2'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('failed', $row['status']);
    }

    public function testHandleWebhookEventIgnoresUnhandledEventType(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO transfers (reference, transaction_id, status) VALUES ('ref-3', 'wt-3', 'pending')");
        $service = new WebhooksService($pdo, $this->nombaStub(), new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'something_else', 'data' => ['transaction' => ['transactionId' => 'wt-3']]]);

        $row = $pdo->query("SELECT status FROM transfers WHERE transaction_id = 'wt-3'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('pending', $row['status']);
    }

    public function testHandleWebhookEventWithNoTransactionIdOrMerchantTxRefDoesNothing(): void
    {
        $pdo = Connection::make(':memory:');
        $service = new WebhooksService($pdo, $this->nombaStub(), new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'payout_success', 'data' => ['transaction' => []]]);

        $count = $pdo->query('SELECT COUNT(*) FROM transfers')->fetchColumn();
        $this->assertSame(0, (int) $count);
    }

    public function testLogDeliveryInsertsRowAndReturnsId(): void
    {
        $pdo = Connection::make(':memory:');
        $service = new WebhooksService($pdo, $this->nombaStub(), new Logger('Test'));

        $id = $service->logDelivery(
            ['event_type' => 'payout_success', 'data' => ['transaction' => ['transactionId' => 'wt-9']]],
            '{"raw":true}',
            true,
        );

        $this->assertGreaterThan(0, $id);
        $row = $pdo->query("SELECT * FROM webhook_deliveries WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('payout_success', $row['event_type']);
        $this->assertSame('wt-9', $row['transaction_id']);
        $this->assertSame(1, (int) $row['signature_valid']);
        $this->assertSame('{"raw":true}', $row['payload']);
        $this->assertSame('received', $row['status']);
    }

    public function testLogDeliveryRecordsRejectedStatusWhenSignatureInvalid(): void
    {
        $pdo = Connection::make(':memory:');
        $service = new WebhooksService($pdo, $this->nombaStub(), new Logger('Test'));

        $id = $service->logDelivery(null, '{}', false);

        $row = $pdo->query("SELECT * FROM webhook_deliveries WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('rejected', $row['status']);
        $this->assertNull($row['event_type']);
        $this->assertSame(0, (int) $row['signature_valid']);
    }

    public function testMarkDeliveryProcessedAndFailedUpdateStatus(): void
    {
        $pdo = Connection::make(':memory:');
        $service = new WebhooksService($pdo, $this->nombaStub(), new Logger('Test'));
        $id = $service->logDelivery(null, '{}', true);

        $service->markDeliveryProcessed($id);
        $row = $pdo->query("SELECT status, error FROM webhook_deliveries WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('processed', $row['status']);

        $service->markDeliveryFailed($id, 'boom');
        $row = $pdo->query("SELECT status, error FROM webhook_deliveries WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('boom', $row['error']);
    }

    public function testRepushCallsSdkWithHookRequestId(): void
    {
        $pdo = Connection::make(':memory:');
        $calls = [];
        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $okResponse = [200, json_encode(['code' => '00', 'description' => 'ok'])];
        $queue = [$tokenResponse];

        $nomba = new \Nomba\Nomba(
            clientId: 'cid',
            clientSecret: 'secret',
            accountId: 'acc-1',
            tokenStore: new MemoryTokenStore(),
            retryDelayMs: 0,
            transport: function (string $method, string $url, array $headers, ?string $body) use (&$queue, $okResponse, &$calls): array {
                $calls[] = [$method, $url, $body];
                return $queue ? array_shift($queue) : $okResponse;
            },
        );
        $service = new WebhooksService($pdo, $nomba, new Logger('Test'));

        $service->repush('hook-123');

        [$method, $url, $body] = $calls[1];
        $this->assertStringEndsWith('/v1/webhooks/re-push', $url);
        $decodedBody = json_decode((string) $body, true);
        $this->assertSame('hook-123', $decodedBody['hooksRequestId']);
    }

    private function nombaStub(): \Nomba\Nomba
    {
        return new \Nomba\Nomba(
            clientId: 'cid',
            clientSecret: 'secret',
            accountId: 'acc-1',
            tokenStore: new MemoryTokenStore(),
            retryDelayMs: 0,
            transport: fn (): array => [200, json_encode(['code' => '00', 'description' => 'ok'])],
        );
    }
}
