<?php

declare(strict_types=1);

namespace Nomba\BillsExample\Tests\Modules\Bills;

use Nomba\BillsExample\Common\Logger;
use Nomba\BillsExample\Database\Connection;
use Nomba\BillsExample\Modules\Bills\BillsService;
use Nomba\MemoryTokenStore;
use PHPUnit\Framework\TestCase;

final class BillsServiceTest extends TestCase
{
    private const PARAMS = [
        'disco' => 'ikedc',
        'customerId' => 'cust-1',
        'amount' => 500,
        'payerName' => 'Jane Doe',
        'meterType' => 'prepaid',
        'merchantTxRef' => 'ref-1',
    ];

    private const CABLE_PARAMS = [
        'cableTvType' => 'dstv',
        'customerId' => 'cust-1',
        'amount' => 500,
        'payerName' => 'Jane Doe',
        'merchantTxRef' => 'ref-1',
    ];

    private const BETTING_PARAMS = [
        'bettingProvider' => 'bet9ja',
        'customerId' => 'cust-1',
        'phoneNumber' => '08010000000',
        'amount' => 500,
        'payerName' => 'Jane Doe',
        'merchantTxRef' => 'ref-1',
    ];

    private const AIRTIME_PARAMS = [
        'phoneNumber' => '08010000000',
        'network' => 'mtn',
        'amount' => 500,
        'merchantTxRef' => 'ref-1',
    ];

    private const DATA_PARAMS = [
        'productId' => 'plan-1',
        'phoneNumber' => '08010000000',
        'network' => 'mtn',
        'merchantTxRef' => 'ref-1',
    ];

    public function testPayElectricityBillPersistsSuccessAndReturnsResult(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-1', 'status' => 'SUCCESS'], responseCode: '00');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->payElectricityBill(self::PARAMS);

        $this->assertSame('txn-1', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('electricity', $row['biller_type']);
        $this->assertSame('success', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);
    }

    public function testPayElectricityBillPersistsPendingWithoutThrowing(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-2', 'status' => 'PENDING_BILLING'], responseCode: '201');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->payElectricityBill(['merchantTxRef' => 'ref-2'] + self::PARAMS);

        $this->assertSame('txn-2', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-2'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('txn-2', $row['transaction_id']);
    }

    public function testPayElectricityBillPersistsFailedAndRethrows(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedErrorResponse(status: 400, code: '01', description: 'Invalid meter number');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $this->expectException(\Nomba\NombaException::class);
        try {
            $service->payElectricityBill(self::PARAMS);
        } finally {
            $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('failed', $row['status']);
            $this->assertNull($row['transaction_id']);
        }
    }

    public function testPayElectricityBillPersistsUnknownAndRethrowsOnOutcomeUnknown(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedServerError();
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $this->expectException(\Nomba\OutcomeUnknownException::class);
        try {
            $service->payElectricityBill(self::PARAMS);
        } finally {
            $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('unknown', $row['status']);
        }
    }

    public function testUpsertBillPaymentNormalPendingToSuccessTransitionStillUpdates(): void
    {
        $pdo = Connection::make(':memory:');

        $pendingNomba = $this->nombaWithQueuedResponse(['id' => 'txn-1', 'status' => 'PENDING_BILLING'], responseCode: '201');
        (new BillsService($pendingNomba, $pdo, new Logger('Test')))->payElectricityBill(self::PARAMS);

        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);

        $successNomba = $this->nombaWithQueuedResponse(['id' => 'txn-1', 'status' => 'SUCCESS'], responseCode: '00');
        (new BillsService($successNomba, $pdo, new Logger('Test')))->payElectricityBill(self::PARAMS);

        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('success', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);
    }

    public function testUpsertBillPaymentDoesNotDowngradeAnAlreadySuccessfulRowOnDuplicateRetry(): void
    {
        $pdo = Connection::make(':memory:');

        $successNomba = $this->nombaWithQueuedResponse(['id' => 'txn-1', 'status' => 'SUCCESS'], responseCode: '00');
        (new BillsService($successNomba, $pdo, new Logger('Test')))->payElectricityBill(self::PARAMS);

        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('success', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);

        // A retry of the same merchantTxRef that Nomba now rejects as a duplicate -- this maps to a
        // NombaException, i.e. upsertBillPayment is called again with status = 'failed' and
        // transaction_id = null. The already-settled success row must survive that untouched: a
        // retry can never discover more truth than the original success, so it must not be allowed
        // to downgrade the row or erase its transaction_id (which the webhook matches on).
        $failedNomba = $this->nombaWithQueuedErrorResponse(status: 409, code: '09', description: 'Duplicate reference');
        try {
            (new BillsService($failedNomba, $pdo, new Logger('Test')))->payElectricityBill(self::PARAMS);
            $this->fail('expected a NombaException');
        } catch (\Nomba\NombaException) {
            // expected
        }

        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('success', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);
    }

    public function testPayCableBillPersistsSuccessAndReturnsResult(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-1', 'status' => 'SUCCESS'], responseCode: '00');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->payCableBill(self::CABLE_PARAMS);

        $this->assertSame('txn-1', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('cable', $row['biller_type']);
        $this->assertSame('success', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);
    }

    public function testPayCableBillPersistsPendingWithoutThrowing(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-2', 'status' => 'PENDING_BILLING'], responseCode: '201');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->payCableBill(['merchantTxRef' => 'ref-2'] + self::CABLE_PARAMS);

        $this->assertSame('txn-2', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-2'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('cable', $row['biller_type']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('txn-2', $row['transaction_id']);
    }

    public function testPayCableBillPersistsFailedAndRethrows(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedErrorResponse(status: 400, code: '01', description: 'Invalid smartcard number');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $this->expectException(\Nomba\NombaException::class);
        try {
            $service->payCableBill(self::CABLE_PARAMS);
        } finally {
            $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('cable', $row['biller_type']);
            $this->assertSame('failed', $row['status']);
            $this->assertNull($row['transaction_id']);
        }
    }

    public function testPayBettingBillPersistsSuccessAndReturnsResult(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-1', 'status' => 'SUCCESS'], responseCode: '00');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->payBettingBill(self::BETTING_PARAMS);

        $this->assertSame('txn-1', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('betting', $row['biller_type']);
        $this->assertSame('success', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);
    }

    public function testPayBettingBillPersistsPendingWithoutThrowing(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-2', 'status' => 'PENDING_BILLING'], responseCode: '201');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->payBettingBill(['merchantTxRef' => 'ref-2'] + self::BETTING_PARAMS);

        $this->assertSame('txn-2', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-2'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('betting', $row['biller_type']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('txn-2', $row['transaction_id']);
    }

    public function testPayBettingBillPersistsFailedAndRethrows(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedErrorResponse(status: 400, code: '01', description: 'Invalid customer id');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $this->expectException(\Nomba\NombaException::class);
        try {
            $service->payBettingBill(self::BETTING_PARAMS);
        } finally {
            $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('betting', $row['biller_type']);
            $this->assertSame('failed', $row['status']);
            $this->assertNull($row['transaction_id']);
        }
    }

    public function testBuyAirtimePersistsSuccessAndReturnsResult(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-1', 'status' => 'SUCCESS'], responseCode: '00');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->buyAirtime(self::AIRTIME_PARAMS);

        $this->assertSame('txn-1', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('airtime', $row['biller_type']);
        $this->assertSame('success', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);
    }

    public function testBuyAirtimePersistsPendingWithoutThrowing(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-2', 'status' => 'PENDING_BILLING'], responseCode: '201');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->buyAirtime(['merchantTxRef' => 'ref-2'] + self::AIRTIME_PARAMS);

        $this->assertSame('txn-2', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-2'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('airtime', $row['biller_type']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('txn-2', $row['transaction_id']);
    }

    public function testBuyAirtimePersistsFailedAndRethrows(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedErrorResponse(status: 400, code: '01', description: 'Invalid phone number');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $this->expectException(\Nomba\NombaException::class);
        try {
            $service->buyAirtime(self::AIRTIME_PARAMS);
        } finally {
            $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('airtime', $row['biller_type']);
            $this->assertSame('failed', $row['status']);
            $this->assertNull($row['transaction_id']);
        }
    }

    public function testBuyDataPersistsSuccessAndReturnsResult(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-1', 'status' => 'SUCCESS'], responseCode: '00');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->buyData(self::DATA_PARAMS);

        $this->assertSame('txn-1', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('data', $row['biller_type']);
        $this->assertSame('success', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);
        $this->assertNull($row['amount']);
    }

    public function testBuyDataPersistsPendingWithoutThrowing(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['id' => 'txn-2', 'status' => 'PENDING_BILLING'], responseCode: '201');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->buyData(['merchantTxRef' => 'ref-2'] + self::DATA_PARAMS);

        $this->assertSame('txn-2', $result['id']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-2'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('data', $row['biller_type']);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('txn-2', $row['transaction_id']);
        $this->assertNull($row['amount']);
    }

    public function testBuyDataPersistsFailedAndRethrows(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedErrorResponse(status: 400, code: '01', description: 'Invalid productId');
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $this->expectException(\Nomba\NombaException::class);
        try {
            $service->buyData(self::DATA_PARAMS);
        } finally {
            $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('data', $row['biller_type']);
            $this->assertSame('failed', $row['status']);
            $this->assertNull($row['transaction_id']);
            $this->assertNull($row['amount']);
        }
    }

    public function testGetBillDetailsRefreshesExistingRowAndReturnsResult(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO bill_payments (biller_type, reference, status) VALUES ('electricity', 'bill-001', 'pending')");
        $nomba = $this->nombaWithQueuedResponse(['status' => 'SUCCESS', 'id' => 'txn-1']);
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->getBillDetails('bill-001');

        $this->assertSame('SUCCESS', $result['status']);
        $row = $pdo->query("SELECT * FROM bill_payments WHERE reference = 'bill-001'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('pending', $row['status']);
        $this->assertStringContainsString('txn-1', (string) $row['response_payload']);
    }

    public function testGetBillDetailsReturnsResultWhenNoLocalRowMatches(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['status' => 'SUCCESS', 'id' => 'txn-1']);
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->getBillDetails('unknown-ref');

        $this->assertSame('SUCCESS', $result['status']);
        $count = $pdo->query('SELECT COUNT(*) FROM bill_payments')->fetchColumn();
        $this->assertSame(0, (int) $count);
    }

    public function testGetCustomerSubscriptionHistoryReturnsMatchingTransactions(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse([
            'results' => [
                ['customerBillerId' => 'meter-123', 'id' => 'txn-1'],
                ['customerBillerId' => 'meter-999', 'id' => 'txn-2'],
                ['customerBillerId' => 'meter-123', 'id' => 'txn-3'],
            ],
            'cursor' => '',
        ]);
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->getCustomerSubscriptionHistory('meter-123');

        $this->assertCount(2, $result);
        $this->assertSame('txn-1', $result[0]['id']);
        $this->assertSame('txn-3', $result[1]['id']);
    }

    public function testGetCustomerSubscriptionHistoryStopsAtMaxResults(): void
    {
        $pdo = Connection::make(':memory:');
        $results = array_fill(0, 10, ['customerBillerId' => 'x']);
        $nomba = $this->nombaWithQueuedResponse(['results' => $results, 'cursor' => '']);
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->getCustomerSubscriptionHistory('x', maxResults: 2);

        $this->assertCount(2, $result);
    }

    public function testGetCustomerSubscriptionHistoryStopsAtScanLimit(): void
    {
        $pdo = Connection::make(':memory:');
        // Two pages of 300 non-matching rows each (600 total), BOTH with a non-empty cursor, so
        // the SDK generator would happily fetch a third page on its own if nothing stopped it
        // first. No third page is queued. SCAN_LIMIT = 500 must break the loop partway through
        // page 2 (300 + 200 scanned) -- before page 2's results are even fully consumed, so the
        // generator never advances to request a (missing) page 3. If the cap were missing or
        // broken, the loop would exhaust page 2, follow its cursor, and the transport stub would
        // be invoked a 4th time with an empty queue, raising instead of returning cleanly -- that
        // is what actually proves the cap works: removing SCAN_LIMIT (or raising it past 600) makes
        // this test fail with an "empty queue" error from the transport stub below, rather than
        // just changing an assertion -- so a regression that reintroduces unbounded scanning can't
        // slip through by coincidentally keeping the result count the same.
        $page1 = array_fill(0, 300, ['customerBillerId' => 'no-match']);
        $page2 = array_fill(0, 300, ['customerBillerId' => 'no-match']);

        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $page1Response = [200, json_encode(['code' => '00', 'description' => 'ok', 'data' => ['results' => $page1, 'cursor' => 'page-2-token']])];
        $page2Response = [200, json_encode(['code' => '00', 'description' => 'ok', 'data' => ['results' => $page2, 'cursor' => 'page-3-token']])];

        $queue = [$tokenResponse, $page1Response, $page2Response];
        $callCount = 0;
        $nomba = new \Nomba\Nomba(
            clientId: 'cid',
            clientSecret: 'secret',
            accountId: 'acc-1',
            tokenStore: new MemoryTokenStore(),
            retryDelayMs: 0,
            transport: function () use (&$queue, &$callCount): array {
                $callCount++;
                if (!$queue) {
                    throw new \RuntimeException('transport called more times than expected (queue exhausted) -- scan was not capped');
                }
                return array_shift($queue);
            },
        );
        $service = new BillsService($nomba, $pdo, new Logger('Test'));

        $result = $service->getCustomerSubscriptionHistory('meter-123');

        $this->assertSame([], $result);
        // 1 token call + page 1 + page 2, and no more: the cap must stop the scan before the
        // generator follows page 2's cursor, even though a (uncalled) page 3 was never queued.
        $this->assertSame(3, $callCount);
    }

    /**
     * Builds a \Nomba\Nomba with a scripted transport: the first call answers a token issue, every
     * subsequent call answers {"code":$responseCode,"description":"ok","data":$data} with the given
     * $data. Copied from webhooks' TransferServiceTest, itself copied from nomba-php-sdk's own
     * tests/TestCase.php (self::ok()/self::token() pattern).
     */
    private function nombaWithQueuedResponse(mixed $data, string $responseCode = '00'): \Nomba\Nomba
    {
        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $dataResponse = [200, json_encode(['code' => $responseCode, 'description' => 'ok', 'data' => $data])];

        $queue = [$tokenResponse];

        return new \Nomba\Nomba(
            clientId: 'cid',
            clientSecret: 'secret',
            accountId: 'acc-1',
            tokenStore: new MemoryTokenStore(),
            retryDelayMs: 0,
            transport: function () use (&$queue, $dataResponse): array {
                return $queue ? array_shift($queue) : $dataResponse;
            },
        );
    }

    /**
     * Builds a \Nomba\Nomba whose second (post-token) call answers a 500: a mutating call (payElectricity has
     * an idempotencyKey) is never auto-retried on a 5xx, so Nomba.php's send() throws OutcomeUnknownException
     * directly after this one attempt -- same pattern nomba-php-sdk's own tests/IdempotencyTest.php uses.
     */
    private function nombaWithQueuedServerError(): \Nomba\Nomba
    {
        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $serverErrorResponse = [500, json_encode(['code' => '99', 'description' => 'Internal Server Error'])];

        $queue = [$tokenResponse];

        return new \Nomba\Nomba(
            clientId: 'cid',
            clientSecret: 'secret',
            accountId: 'acc-1',
            tokenStore: new MemoryTokenStore(),
            retryDelayMs: 0,
            transport: function () use (&$queue, $serverErrorResponse): array {
                return $queue ? array_shift($queue) : $serverErrorResponse;
            },
        );
    }

    /**
     * Builds a \Nomba\Nomba whose second (post-token) call answers a rejection: any response code
     * other than "00" (and not in Electricity::OK_CODES) makes Nomba.php's send() throw
     * \Nomba\NombaException directly (no "data" key needed).
     */
    private function nombaWithQueuedErrorResponse(int $status, string $code, string $description): \Nomba\Nomba
    {
        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $errorResponse = [$status, json_encode(['code' => $code, 'description' => $description])];

        $queue = [$tokenResponse];

        return new \Nomba\Nomba(
            clientId: 'cid',
            clientSecret: 'secret',
            accountId: 'acc-1',
            tokenStore: new MemoryTokenStore(),
            retryDelayMs: 0,
            transport: function () use (&$queue, $errorResponse): array {
                return $queue ? array_shift($queue) : $errorResponse;
            },
        );
    }
}
