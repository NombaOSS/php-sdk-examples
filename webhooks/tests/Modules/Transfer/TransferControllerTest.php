<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Tests\Modules\Transfer;

use Nomba\MemoryTokenStore;
use Nomba\WebhooksExample\Common\HttpException;
use Nomba\WebhooksExample\Common\Logger;
use Nomba\WebhooksExample\Database\Connection;
use Nomba\WebhooksExample\Modules\Transfer\TransferController;
use Nomba\WebhooksExample\Modules\Transfer\TransferService;
use PHPUnit\Framework\TestCase;

final class TransferControllerTest extends TestCase
{
    private const VALID_LOOKUP = ['accountNumber' => '1234567890', 'bankCode' => '044'];

    private const VALID_TRANSFER = [
        'amount' => 500,
        'accountNumber' => '1234567890',
        'accountName' => 'Jane Doe',
        'bankCode' => '044',
        'merchantTxRef' => 'ref-1',
    ];

    public function testLookupBankAccountRejectsShortAccountNumber(): void
    {
        $controller = $this->controllerWithBody(['accountNumber' => '123', 'bankCode' => '044']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/accountNumber/');
        $controller->lookupBankAccount([]);
    }

    public function testLookupBankAccountRejectsInvalidBankCode(): void
    {
        $controller = $this->controllerWithBody(['accountNumber' => '1234567890', 'bankCode' => '1']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/bankCode/');
        $controller->lookupBankAccount([]);
    }

    public function testLookupBankAccountReachesServiceWhenValid(): void
    {
        $service = $this->serviceWithQueuedResponse(['accountName' => 'Jane Doe']);
        $controller = new TransferController($service, fn (): string => json_encode(self::VALID_LOOKUP));

        $result = $controller->lookupBankAccount([]);

        $this->assertSame(['accountName' => 'Jane Doe'], $result);
    }

    public function testInitiateTransferRejectsNonPositiveAmount(): void
    {
        $body = self::VALID_TRANSFER;
        $body['amount'] = 0;
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/amount/');
        $controller->initiateTransfer([]);
    }

    public function testInitiateTransferRejectsShortAccountNumber(): void
    {
        $body = self::VALID_TRANSFER;
        $body['accountNumber'] = '123';
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/accountNumber/');
        $controller->initiateTransfer([]);
    }

    public function testInitiateTransferRejectsMissingAccountName(): void
    {
        $body = self::VALID_TRANSFER;
        unset($body['accountName']);
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/accountName/');
        $controller->initiateTransfer([]);
    }

    public function testInitiateTransferRejectsInvalidBankCode(): void
    {
        $body = self::VALID_TRANSFER;
        $body['bankCode'] = 'ab1234567';
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/bankCode/');
        $controller->initiateTransfer([]);
    }

    public function testInitiateTransferRejectsMissingMerchantTxRef(): void
    {
        $body = self::VALID_TRANSFER;
        unset($body['merchantTxRef']);
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/merchantTxRef/');
        $controller->initiateTransfer([]);
    }

    public function testInitiateTransferReachesServiceWithOptionalFieldsPassedThrough(): void
    {
        $body = self::VALID_TRANSFER;
        $body['senderName'] = 'Acme Corp';
        $body['narration'] = 'Invoice payment';

        $pdo = Connection::make(':memory:');
        $service = $this->serviceWithQueuedResponse(['id' => 'txn-1', 'meta' => ['sessionId' => 'sess-1']], $pdo);
        $controller = new TransferController($service, fn (): string => json_encode($body));

        $result = $controller->initiateTransfer([]);

        $this->assertSame('txn-1', $result['id']);
        $row = $pdo->query("SELECT * FROM transfers WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringContainsString('Acme Corp', (string) $row['request_payload']);
        $this->assertStringContainsString('Invoice payment', (string) $row['request_payload']);
    }

    public function testGetTransferDetailsUsesTransferIdAsSessionId(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO transfers (reference, session_id, status) VALUES ('ref-1', 'sess-1', 'pending')");
        $service = $this->serviceWithQueuedResponse(['status' => 'success'], $pdo);
        $controller = new TransferController($service);

        $result = $controller->getTransferDetails(['transfer_id' => 'sess-1']);

        $this->assertSame(['status' => 'success'], $result);
        $row = $pdo->query("SELECT status FROM transfers WHERE session_id = 'sess-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('success', $row['status']);
    }

    private function controllerWithBody(array $body): TransferController
    {
        return new TransferController($this->serviceWithQueuedResponse(['accountName' => 'Jane Doe']), fn (): string => json_encode($body));
    }

    /**
     * TransferService is final (can't be mocked), so controller tests that need to reach the
     * service use a real TransferService backed by a scripted Nomba transport -- same mechanism
     * as TransferServiceTest's nombaWithQueuedResponse, copied here rather than shared since each
     * test file keeps its own fixtures in this codebase's style (see PayoutServiceTest).
     */
    private function serviceWithQueuedResponse(mixed $data, ?\PDO $pdo = null): TransferService
    {
        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $dataResponse = [200, json_encode(['code' => '00', 'description' => 'ok', 'data' => $data])];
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

        return new TransferService($nomba, $pdo ?? Connection::make(':memory:'), new Logger('Test'));
    }
}
