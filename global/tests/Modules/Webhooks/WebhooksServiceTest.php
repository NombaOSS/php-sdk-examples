<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Tests\Modules\Webhooks;

use Nomba\GlobalExample\Common\Logger;
use Nomba\GlobalExample\Database\Connection;
use Nomba\GlobalExample\Modules\Collections\CollectionsService;
use Nomba\GlobalExample\Modules\Webhooks\WebhooksService;
use Nomba\MemoryTokenStore;
use PHPUnit\Framework\TestCase;

final class WebhooksServiceTest extends TestCase
{
    public function testHandleWebhookEventUpdatesMatchingPayoutToCompleted(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO payouts (reference, transaction_id, type, status) VALUES ('ref-1', 'wt-1', 'transfer', 'PENDING')");
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo), new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'payout_success', 'data' => ['transaction' => ['transactionId' => 'wt-1']]]);

        $row = $pdo->query("SELECT status FROM payouts WHERE transaction_id = 'wt-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('COMPLETED', $row['status']);
    }

    public function testHandleWebhookEventUpdatesMatchingPayoutToRefunded(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO payouts (reference, transaction_id, type, status) VALUES ('ref-2', 'wt-2', 'transfer', 'COMPLETED')");
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo), new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'payout_refund', 'data' => ['transaction' => ['transactionId' => 'wt-2']]]);

        $row = $pdo->query("SELECT status FROM payouts WHERE transaction_id = 'wt-2'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('REFUNDED', $row['status']);
    }

    public function testHandleWebhookEventIgnoresUnhandledEventType(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO payouts (reference, transaction_id, type, status) VALUES ('ref-3', 'wt-3', 'transfer', 'PENDING')");
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo), new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'something_else', 'data' => ['transaction' => ['transactionId' => 'wt-3']]]);

        $row = $pdo->query("SELECT status FROM payouts WHERE transaction_id = 'wt-3'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('PENDING', $row['status']);
    }

    public function testLogDeliveryInsertsRowAndReturnsId(): void
    {
        $pdo = Connection::make(':memory:');
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo), new Logger('Test'));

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
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo), new Logger('Test'));

        $id = $service->logDelivery(null, '{}', false);

        $row = $pdo->query("SELECT * FROM webhook_deliveries WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('rejected', $row['status']);
        $this->assertNull($row['event_type']);
        $this->assertSame(0, (int) $row['signature_valid']);
    }

    public function testMarkDeliveryProcessedAndFailedUpdateStatus(): void
    {
        $pdo = Connection::make(':memory:');
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo), new Logger('Test'));
        $id = $service->logDelivery(null, '{}', true);

        $service->markDeliveryProcessed($id);
        $row = $pdo->query("SELECT status, error FROM webhook_deliveries WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('processed', $row['status']);

        $service->markDeliveryFailed($id, 'boom');
        $row = $pdo->query("SELECT status, error FROM webhook_deliveries WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('boom', $row['error']);
    }

    /**
     * Confirms the documented security rationale: the untrusted callback body's own "status" is
     * never trusted. The only thing pulled out of it is the reference, used solely to trigger a
     * direct requery of Nomba, whose real status is what ends up persisted.
     */
    public function testHandleCollectionCallbackRequeriesTransactionByReferenceIgnoringBodyStatus(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO inflows (reference, status) VALUES ('ref-123', 'pending')");
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo, queriedStatus: 'SUCCESSFUL'), new Logger('Test'));

        $service->handleCollectionCallback(json_encode(['transactionReference' => 'ref-123', 'status' => 'FAKE_STATUS_FROM_UNTRUSTED_BODY']));

        $row = $pdo->query("SELECT status FROM inflows WHERE reference = 'ref-123'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('SUCCESSFUL', $row['status']);
    }

    public function testHandleCollectionCallbackLogsAndReturnsOnInvalidJson(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO inflows (reference, status) VALUES ('ref-123', 'pending')");
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo, queriedStatus: 'SUCCESSFUL'), new Logger('Test'));

        $service->handleCollectionCallback('not json');

        $row = $pdo->query("SELECT status FROM inflows WHERE reference = 'ref-123'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('pending', $row['status']);
    }

    public function testHandleCollectionCallbackLogsAndReturnsWhenReferenceMissing(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO inflows (reference, status) VALUES ('ref-123', 'pending')");
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo, queriedStatus: 'SUCCESSFUL'), new Logger('Test'));

        $service->handleCollectionCallback(json_encode(['foo' => 'bar']));

        $row = $pdo->query("SELECT status FROM inflows WHERE reference = 'ref-123'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('pending', $row['status']);
    }

    private function collectionsServiceStub(\PDO $pdo, string $queriedStatus = 'SUCCESSFUL'): CollectionsService
    {
        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $dataResponse = [200, json_encode(['code' => '00', 'description' => 'ok', 'data' => [
            'transactionReference' => 'ref-123',
            'status' => $queriedStatus,
        ]])];
        $queue = [$tokenResponse];

        $nomba = new \Nomba\Nomba(
            clientId: 'cid',
            clientSecret: 'secret',
            accountId: 'acc-1',
            tokenStore: new MemoryTokenStore(),
            retryDelayMs: 0,
            transport: function () use (&$queue, $dataResponse): array {
                return $queue ? array_shift($queue) : $dataResponse;
            },
        );

        return new CollectionsService($nomba, $pdo);
    }
}
