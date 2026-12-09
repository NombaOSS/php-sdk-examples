<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Tests\Modules\Webhooks;

use Nomba\GlobalExample\Common\HttpException;
use Nomba\GlobalExample\Common\Logger;
use Nomba\GlobalExample\Database\Connection;
use Nomba\GlobalExample\Modules\Collections\CollectionsService;
use Nomba\GlobalExample\Modules\Webhooks\WebhooksController;
use Nomba\GlobalExample\Modules\Webhooks\WebhooksService;
use Nomba\MemoryTokenStore;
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

    public function testHandleNombaWebhookRejectsInvalidSignatureAndLogsRejectedDelivery(): void
    {
        $pdo = Connection::make(':memory:');
        $controller = $this->controllerWithHeaders(
            ['nomba-signature' => 'wrong', 'nomba-timestamp' => '123'],
            rawBody: '{"event_type":"payout_success"}',
            pdo: $pdo,
        );

        try {
            $controller->handleNombaWebhook();
            $this->fail('Expected HttpException');
        } catch (HttpException $e) {
            // expected
        }

        $row = $pdo->query('SELECT status FROM webhook_deliveries ORDER BY id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('rejected', $row['status']);
    }

    /**
     * \Nomba\Webhook::verify() can't distinguish a malformed body from a bad signature -- a
     * non-JSON body simply fails its own json_decode and returns false -- so this must come out
     * the same 401 path as any other invalid signature, regardless of what the headers say.
     */
    public function testHandleNombaWebhookRejectsMalformedJsonBody(): void
    {
        $pdo = Connection::make(':memory:');
        $controller = $this->controllerWithHeaders(
            ['nomba-signature' => 'irrelevant', 'nomba-timestamp' => '123'],
            rawBody: 'not json',
            pdo: $pdo,
        );

        try {
            $controller->handleNombaWebhook();
            $this->fail('Expected HttpException');
        } catch (HttpException $e) {
            $this->assertSame(401, $e->statusCode);
        }

        $row = $pdo->query('SELECT status FROM webhook_deliveries ORDER BY id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('rejected', $row['status']);
    }

    public function testHandleNombaWebhookAcceptsValidSignatureAndMarksDeliveryProcessed(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO payouts (reference, transaction_id, type, status) VALUES ('ref-1', 'wt-1', 'transfer', 'PENDING')");
        $event = ['event_type' => 'payout_success', 'data' => ['transaction' => ['transactionId' => 'wt-1']]];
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
        $payoutRow = $pdo->query("SELECT status FROM payouts WHERE transaction_id = 'wt-1'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('COMPLETED', $payoutRow['status']);
    }

    public function testHandleCollectionCallbackSkipsSignatureVerificationAndRequeriesTransaction(): void
    {
        $pdo = Connection::make(':memory:');
        $pdo->exec("INSERT INTO inflows (reference, status) VALUES ('ref-123', 'pending')");
        $logger = new Logger('Test');
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo), $logger);
        $controller = new WebhooksController(
            $service,
            self::SECRET,
            $logger,
            readHeaders: fn (): array => [],
            readRawBody: fn (): string => json_encode(['transactionReference' => 'ref-123', 'status' => 'FAKE_FROM_UNTRUSTED_BODY']),
        );

        $result = $controller->handleCollectionCallback();

        $this->assertSame(['received' => true], $result);
        $row = $pdo->query("SELECT status FROM inflows WHERE reference = 'ref-123'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('SUCCESSFUL', $row['status']);
    }

    private function controllerWithHeaders(array $headers, string $rawBody, ?\PDO $pdo = null): WebhooksController
    {
        $pdo ??= Connection::make(':memory:');
        $logger = new Logger('Test');
        $service = new WebhooksService($pdo, $this->collectionsServiceStub($pdo), $logger);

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

    private function collectionsServiceStub(\PDO $pdo): CollectionsService
    {
        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $dataResponse = [200, json_encode(['code' => '00', 'description' => 'ok', 'data' => [
            'transactionReference' => 'ref-123',
            'status' => 'SUCCESSFUL',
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
