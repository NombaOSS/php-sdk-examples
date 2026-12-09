<?php

declare(strict_types=1);

namespace Nomba\BillsExample\Tests\Modules\Webhooks;

use Nomba\BillsExample\Common\Logger;
use Nomba\BillsExample\Database\Connection;
use Nomba\BillsExample\Modules\Webhooks\WebhooksService;
use PHPUnit\Framework\TestCase;

final class WebhooksServiceTest extends TestCase
{
    public function testLogDeliveryInsertsRowAndReturnsId(): void
    {
        $pdo = Connection::make(':memory:');
        $service = new WebhooksService($pdo, new Logger('Test'));

        $id = $service->logDelivery(
            ['event_type' => 'payment_success', 'data' => ['transaction' => ['transactionId' => 'txn-9']]],
            '{"raw":true}',
            true,
        );

        $this->assertGreaterThan(0, $id);
        $row = $pdo->query("SELECT * FROM webhook_deliveries WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('payment_success', $row['event_type']);
        $this->assertSame('txn-9', $row['transaction_id']);
        $this->assertSame(1, (int) $row['signature_valid']);
        $this->assertSame('{"raw":true}', $row['payload']);
        $this->assertSame('received', $row['status']);
    }

    public function testHandleWebhookEventUpsertsSuccessByTransactionId(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO bill_payments (biller_type, reference, transaction_id, status) VALUES ('electricity', 'ref-1', 'txn-1', 'pending')");
        $service = new WebhooksService($pdo, new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'payment_success', 'data' => ['transaction' => ['transactionId' => 'txn-1']]]);

        $row = $pdo->query("SELECT status FROM bill_payments WHERE transaction_id = 'txn-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('success', $row['status']);
    }

    public function testHandleWebhookEventUpsertsFailedByTransactionId(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO bill_payments (biller_type, reference, transaction_id, status) VALUES ('electricity', 'ref-2', 'txn-2', 'pending')");
        $service = new WebhooksService($pdo, new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'payment_failed', 'data' => ['transaction' => ['transactionId' => 'txn-2']]]);

        $row = $pdo->query("SELECT status FROM bill_payments WHERE transaction_id = 'txn-2'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('failed', $row['status']);
    }

    public function testHandleWebhookEventInsertsRowWhenNoneMatches(): void
    {
        $pdo = Connection::make(':memory:');
        $service = new WebhooksService($pdo, new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'payment_success', 'data' => ['transaction' => ['transactionId' => 'txn-new']]]);

        $row = $pdo->query("SELECT * FROM bill_payments WHERE transaction_id = 'txn-new'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'expected a new bill_payments row to be inserted');
        $this->assertSame('txn-new', $row['reference']);
        $this->assertSame('success', $row['status']);
        $this->assertNull($row['biller_type']);
    }

    public function testHandleWebhookEventIgnoresUnrecognizedEventType(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO bill_payments (biller_type, reference, transaction_id, status) VALUES ('electricity', 'ref-3', 'txn-3', 'pending')");
        $service = new WebhooksService($pdo, new Logger('Test'));

        $service->handleWebhookEvent(['event_type' => 'something_else', 'data' => ['transaction' => ['transactionId' => 'txn-3']]]);

        $row = $pdo->query("SELECT status FROM bill_payments WHERE transaction_id = 'txn-3'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('pending', $row['status']);

        $count = $pdo->query('SELECT COUNT(*) FROM bill_payments')->fetchColumn();
        $this->assertSame(1, (int) $count);
    }
}
