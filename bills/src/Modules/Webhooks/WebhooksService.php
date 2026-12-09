<?php

declare(strict_types=1);

namespace Nomba\BillsExample\Modules\Webhooks;

use Nomba\BillsExample\Common\Logger;

final class WebhooksService
{
    public function __construct(
        private readonly \PDO $db,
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

    // TODO: replace the logging below with more of your own business logic (notify a user, etc).
    // Nomba can repush/replay events, so this stays idempotent by keying off the bill_payments row
    // matched in upsertFromWebhook (transaction_id), same as the Node reference app.
    public function handleWebhookEvent(array $event): void
    {
        switch ($event['event_type'] ?? null) {
            case 'payment_success':
                $this->upsertFromWebhook($event, 'success');
                break;
            case 'payment_failed':
                $this->upsertFromWebhook($event, 'failed');
                break;
            default:
                $this->logger->log('Unhandled event_type: ' . ($event['event_type'] ?? 'null'));
        }
    }

    /**
     * Updates the matching local bill_payments row if the pay call already inserted one, otherwise
     * inserts one. Unlike transfers' webhook payload, bills' never carries a merchantTxRef in
     * data.transaction, so matching is on transaction_id only.
     */
    private function upsertFromWebhook(array $event, string $status): void
    {
        $transactionId = $event['data']['transaction']['transactionId'] ?? null;
        if ($transactionId === null) {
            return;
        }

        $existing = $this->db->prepare('SELECT id FROM bill_payments WHERE transaction_id = ?');
        $existing->execute([$transactionId]);
        $row = $existing->fetch(\PDO::FETCH_ASSOC);

        if ($row) {
            $stmt = $this->db->prepare(
                'UPDATE bill_payments SET status = ?, response_payload = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            );
            $stmt->execute([$status, json_encode($event), $row['id']]);
        } else {
            $stmt = $this->db->prepare(
                'INSERT INTO bill_payments (biller_type, reference, transaction_id, status, response_payload)
                 VALUES (:biller_type, :reference, :transaction_id, :status, :response_payload)'
            );
            $stmt->execute([
                'biller_type' => 'unknown',
                'reference' => $transactionId,
                'transaction_id' => $transactionId,
                'status' => $status,
                'response_payload' => json_encode($event),
            ]);
        }
    }
}
