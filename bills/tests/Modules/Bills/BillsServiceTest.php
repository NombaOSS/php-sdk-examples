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
