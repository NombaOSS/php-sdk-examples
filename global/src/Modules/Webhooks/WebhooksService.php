<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Modules\Webhooks;

use Nomba\GlobalExample\Common\Logger;
use Nomba\GlobalExample\Modules\Collections\CollectionsService;

final class WebhooksService
{
    public function __construct(
        private readonly \PDO $db,
        private readonly CollectionsService $collectionsService,
        private readonly Logger $logger,
    ) {
    }

    public function logDelivery(?array $event, string $rawBody, bool $signatureValid): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO webhook_deliveries (event_type, transaction_id, signature_valid, payload, status)
             VALUES (:event_type, :transaction_id, :signature_valid, :payload, :status)'
        );
        $stmt->execute([
            'event_type' => $event['event_type'] ?? null,
            'transaction_id' => $event['data']['transaction']['transactionId'] ?? null,
            'signature_valid' => $signatureValid ? 1 : 0,
            'payload' => $rawBody,
            'status' => $signatureValid ? 'received' : 'rejected',
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function markDeliveryProcessed(int $id): void
    {
        $stmt = $this->db->prepare('UPDATE webhook_deliveries SET status = ? WHERE id = ?');
        $stmt->execute(['processed', $id]);
    }

    public function markDeliveryFailed(int $id, string $error): void
    {
        $stmt = $this->db->prepare('UPDATE webhook_deliveries SET status = ?, error = ? WHERE id = ?');
        $stmt->execute(['failed', $error, $id]);
    }

    public function handleWebhookEvent(array $event): void
    {
        $transactionId = $event['data']['transaction']['transactionId'] ?? null;

        switch ($event['event_type'] ?? null) {
            case 'payout_success':
                $this->logger->log("Payout success for transaction {$transactionId}");
                $this->updatePayoutStatus('COMPLETED', $event, $transactionId);
                break;
            case 'payout_refund':
                $this->logger->log("Payout refund for transaction {$transactionId}");
                $this->updatePayoutStatus('REFUNDED', $event, $transactionId);
                break;
            default:
                $this->logger->log('Unhandled event_type: ' . ($event['event_type'] ?? 'null'));
        }
    }

    /**
     * No signature scheme covers this callback (unlike the Nomba webhook), so the body is never
     * trusted -- it's used only as a trigger to requery Nomba directly for the transaction's real
     * status, which is what actually gets persisted (by getInflowTransaction itself).
     */
    public function handleCollectionCallback(string $rawBody): void
    {
        $body = json_decode($rawBody, true);
        if (!is_array($body)) {
            $this->logger->warn('Collection callback body failed to decode as JSON');

            return;
        }

        $reference = $body['transactionReference'] ?? $body['transactionId'] ?? null;
        if ($reference === null) {
            $this->logger->warn('Collection callback missing transactionReference/transactionId');

            return;
        }

        $this->collectionsService->getInflowTransaction($reference);
    }

    private function updatePayoutStatus(string $status, array $event, ?string $transactionId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE payouts SET status = ?, response_payload = ?, updated_at = CURRENT_TIMESTAMP WHERE transaction_id = ?'
        );
        $stmt->execute([$status, json_encode($event), $transactionId]);
    }
}
