<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Tests\Modules\Payout;

use Nomba\GlobalExample\Common\Logger;
use Nomba\GlobalExample\Database\Connection;
use Nomba\GlobalExample\Modules\Payout\PayoutService;
use Nomba\MemoryTokenStore;
use PHPUnit\Framework\TestCase;

final class PayoutServiceTest extends TestCase
{
    public function testAuthorizeTransferPersistsCompletedOnSuccess(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedResponse(['wtTransactionId' => 'wt-1', 'status' => 'COMPLETED']);
        $service = new PayoutService($nomba, $pdo, new Logger('Test'));

        $result = $service->authorizeTransfer([
            'amount' => 10, 'sourceCurrency' => 'USD', 'destinationCurrency' => 'NGN',
            'receiverName' => 'Jane Doe', 'sourceCountryIsoCode' => 'US', 'destinationCountryIsoCode' => 'NG',
            'paymentMethod' => 'BANK_TRANSFER', 'accountType' => 'INDIVIDUAL',
        ], 'idem-1');

        $this->assertSame('COMPLETED', $result['status']);
        $row = $pdo->query("SELECT * FROM payouts WHERE reference = 'idem-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('wt-1', $row['transaction_id']);
        $this->assertSame('COMPLETED', $row['status']);
    }

    public function testAuthorizeTransferPersistsFailedAndRethrows(): void
    {
        $pdo = Connection::make(':memory:');
        $nomba = $this->nombaWithQueuedErrorResponse(status: 400, code: '01', description: 'Insufficient balance');
        $service = new PayoutService($nomba, $pdo, new Logger('Test'));

        $this->expectException(\Nomba\NombaException::class);
        try {
            $service->authorizeTransfer([
                'amount' => 10, 'sourceCurrency' => 'USD', 'destinationCurrency' => 'NGN',
                'receiverName' => 'Jane Doe', 'sourceCountryIsoCode' => 'US', 'destinationCountryIsoCode' => 'NG',
                'paymentMethod' => 'BANK_TRANSFER', 'accountType' => 'INDIVIDUAL',
            ], 'idem-3');
        } finally {
            $row = $pdo->query("SELECT * FROM payouts WHERE reference = 'idem-3'")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('FAILED', $row['status']);
        }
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

    /**
     * Builds a \Nomba\Nomba whose second (post-token) call answers a rejection: any response code
     * other than "00" makes Nomba.php's send() throw \Nomba\NombaException directly (no "data" key needed).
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
