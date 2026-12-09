<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Tests\Modules\Transfer;

use Nomba\MemoryTokenStore;
use Nomba\WebhooksExample\Common\Logger;
use Nomba\WebhooksExample\Database\Connection;
use Nomba\WebhooksExample\Modules\Transfer\TransferService;
use PHPUnit\Framework\TestCase;

final class TransferServiceTest extends TestCase
{
    private const PARAMS = [
        'amount' => 500,
        'accountNumber' => '1234567890',
        'accountName' => 'Jane Doe',
        'bankCode' => '044',
        'merchantTxRef' => 'ref-1',
    ];

    public function testInitiateTransferPersistsSuccessAndReturnsResult(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse([
            'code' => '00',
            'id' => 'txn-1',
            'meta' => ['sessionId' => 'sess-1'],
        ]);
        $service = new TransferService($nomba, $pdo, new Logger('Test'));

        $result = $service->initiateTransfer(self::PARAMS);

        $this->assertSame('00', $result['code']);
        $row = $pdo->query("SELECT * FROM transfers WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('success', $row['status']);
        $this->assertSame('txn-1', $row['transaction_id']);
        $this->assertSame('sess-1', $row['session_id']);
    }

    public function testInitiateTransferPersistsPendingWithoutThrowing(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse([
            'code' => '201',
            'id' => 'txn-2',
            'meta' => ['sessionId' => 'sess-2'],
        ], responseCode: '201');
        $service = new TransferService($nomba, $pdo, new Logger('Test'));

        $result = $service->initiateTransfer(self::PARAMS);

        $this->assertSame('201', $result['code']);
        $row = $pdo->query("SELECT * FROM transfers WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('pending', $row['status']);
        $this->assertSame('txn-2', $row['transaction_id']);
        $this->assertSame('sess-2', $row['session_id']);
    }

    public function testInitiateTransferPersistsFailedAndRethrows(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedErrorResponse(status: 400, code: '01', description: 'Insufficient funds');
        $service = new TransferService($nomba, $pdo, new Logger('Test'));

        $this->expectException(\Nomba\NombaException::class);
        try {
            $service->initiateTransfer(self::PARAMS);
        } finally {
            $row = $pdo->query("SELECT * FROM transfers WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('failed', $row['status']);
        }
    }

    public function testInitiateTransferPersistsUnknownAndRethrowsOnOutcomeUnknown(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedServerError();
        $service = new TransferService($nomba, $pdo, new Logger('Test'));

        $this->expectException(\Nomba\OutcomeUnknownException::class);
        try {
            $service->initiateTransfer(self::PARAMS);
        } finally {
            $row = $pdo->query("SELECT * FROM transfers WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('unknown', $row['status']);
        }
    }

    public function testGetTransferDetailsUpdatesExistingRowBySessionId(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO transfers (reference, session_id, status) VALUES ('ref-1', 'sess-1', 'pending')");
        $nomba = $this->nombaWithQueuedResponse(['status' => 'success', 'id' => 'txn-1']);
        $service = new TransferService($nomba, $pdo, new Logger('Test'));

        $result = $service->getTransferDetails('sess-1');

        $this->assertSame('success', $result['status']);
        $row = $pdo->query("SELECT * FROM transfers WHERE session_id = 'sess-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('success', $row['status']);
        $this->assertStringContainsString('txn-1', (string) $row['response_payload']);
    }

    public function testGetTransferDetailsSkipsPersistenceWhenNoRowMatches(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['status' => 'success', 'id' => 'txn-1']);
        $service = new TransferService($nomba, $pdo, new Logger('Test'));

        $result = $service->getTransferDetails('unknown-session');

        $this->assertSame('success', $result['status']);
        $count = $pdo->query('SELECT COUNT(*) FROM transfers')->fetchColumn();
        $this->assertSame(0, (int) $count);
    }

    /**
     * Builds a \Nomba\Nomba with a scripted transport: the first call answers a token issue, every
     * subsequent call answers {"code":$responseCode,"description":"ok","data":$data} with the given
     * $data. Copied from nomba-php-sdk's own tests/TestCase.php (self::ok()/self::token() pattern),
     * adapted from examples/global's PayoutServiceTest.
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
     * Builds a \Nomba\Nomba whose second (post-token) call answers a 500: a mutating call (bankTransfer has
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
     * other than "00" (and not in Transfers::OK_CODES) makes Nomba.php's send() throw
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
