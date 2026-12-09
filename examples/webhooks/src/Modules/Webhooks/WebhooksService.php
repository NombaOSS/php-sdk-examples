<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Modules\Webhooks;

use Nomba\WebhooksExample\Common\Logger;

final class WebhooksService
{
    public function __construct(
        private readonly \PDO $db,
        private readonly \Nomba\Nomba $nomba,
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
    // Nomba can repush/replay events, so this stays idempotent by keying off the transfer row
    // matched in upsertFromWebhook (reference/transaction_id), same as the Node reference app.
    public function handleWebhookEvent(array $event): void
    {
        switch ($event['event_type'] ?? null) {
            case 'payment_success':
            case 'payout_success':
                $this->upsertFromWebhook($event, 'success');
                break;
            case 'payment_failed':
            case 'payout_refund':
                $this->upsertFromWebhook($event, 'failed');
                break;
            default:
                $this->logger->log('Unhandled event_type: ' . ($event['event_type'] ?? 'null'));
        }
    }

    // hookRequestId comes from nomba.webhooks.eventLogs() -- each log entry carries the id to repush.
    public function repush(string $hookRequestId): void
    {
        $this->nomba->webhooks->repush($hookRequestId);
    }

    /**
     * Updates the matching local transfer row if initiateTransfer already inserted one, otherwise
     * inserts one (e.g. a payout event with no prior local row).
     *
     * A bank transfer that comes back PENDING from initiateTransfer has no transaction_id yet
     * (Nomba only returns `status` for that case), so the pending row is inserted with
     * transaction_id = NULL. Matching only on transaction_id here would then miss that row and
     * insert a duplicate once the real transactionId shows up. payout_success/payout_refund events
     * carry the original merchantTxRef in data.transaction, so match on that first -- it's always
     * known, since it's the row's `reference` -- and fall back to transactionId for events that
     * don't carry it (payment_success/payment_failed don't).
     */
    private function upsertFromWebhook(array $event, string $status): void
    {
        $transactionId = $event['data']['transaction']['transactionId'] ?? null;
        $merchantTxRef = $event['data']['transaction']['merchantTxRef'] ?? null;

        if ($merchantTxRef !== null) {
            $column = 'reference';
            $value = $merchantTxRef;
        } elseif ($transactionId !== null) {
            $column = 'transaction_id';
            $value = $transactionId;
        } else {
            return;
        }

        $existing = $this->db->prepare("SELECT id FROM transfers WHERE {$column} = ?");
        $existing->execute([$value]);
        $row = $existing->fetch(\PDO::FETCH_ASSOC);

        if ($row) {
            $stmt = $this->db->prepare(
                'UPDATE transfers SET status = ?, transaction_id = COALESCE(?, transaction_id),
                 response_payload = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            );
            $stmt->execute([$status, $transactionId, json_encode($event), $row['id']]);
        } elseif ($transactionId !== null) {
            $stmt = $this->db->prepare(
                'INSERT INTO transfers (reference, transaction_id, status, response_payload)
                 VALUES (:reference, :transaction_id, :status, :response_payload)'
            );
            $stmt->execute([
                'reference' => $merchantTxRef ?? $transactionId,
                'transaction_id' => $transactionId,
                'status' => $status,
                'response_payload' => json_encode($event),
            ]);
        }
    }
}
