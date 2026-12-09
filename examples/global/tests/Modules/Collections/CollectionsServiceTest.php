<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Tests\Modules\Collections;

use Nomba\GlobalExample\Database\Connection;
use Nomba\GlobalExample\Modules\Collections\CollectionsService;
use Nomba\MemoryTokenStore;
use PHPUnit\Framework\TestCase;

final class CollectionsServiceTest extends TestCase
{
    public function testInitiateInflowPersistsAndReturnsResult(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['transactionReference' => 'ref-1', 'status' => 'PENDING_APPROVAL']);
        $service = new CollectionsService($nomba, $pdo);

        $result = $service->initiateInflow([
            'phoneNumber' => '0800000000', 'callbackUrl' => 'https://example.com/cb',
            'amount' => 100, 'currency' => 'CDF', 'topupVendor' => 'vendor-1', 'idempotencyKey' => 'key-1',
        ]);

        $this->assertSame('ref-1', $result['transactionReference']);
        $row = $pdo->query("SELECT * FROM inflows WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('PENDING_APPROVAL', $row['status']);
    }

    public function testGetInflowTransactionUpdatesExistingRowByReference(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['transactionReference' => 'ref-1', 'status' => 'PENDING_APPROVAL']);
        $service = new CollectionsService($nomba, $pdo);
        $service->initiateInflow([
            'phoneNumber' => '0800000000', 'callbackUrl' => 'https://example.com/cb',
            'amount' => 100, 'currency' => 'CDF', 'topupVendor' => 'vendor-1', 'idempotencyKey' => 'key-1',
        ]);

        $nomba2 = $this->nombaWithQueuedResponse(['transactionReference' => 'ref-1', 'status' => 'SUCCESSFUL']);
        $service2 = new CollectionsService($nomba2, $pdo);
        $result = $service2->getInflowTransaction('ref-1');

        $this->assertSame('SUCCESSFUL', $result['status']);
        $rows = $pdo->query("SELECT * FROM inflows")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('SUCCESSFUL', $rows[0]['status']);
    }

    /**
     * Builds a \Nomba\Nomba with a scripted transport: the first call answers a token issue, every
     * subsequent call answers {"code":"00","description":"ok","data":$data} with the given $data.
     * Copied from nomba-php-sdk's own tests/TestCase.php (self::ok()/self::token() pattern).
     */
    private function nombaWithQueuedResponse(mixed $data): \Nomba\Nomba
    {
        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $dataResponse = [200, json_encode(['code' => '00', 'description' => 'ok', 'data' => $data])];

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
}
