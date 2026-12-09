<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Modules\Transfer;

use Nomba\WebhooksExample\Common\Logger;

final class TransferService
{
    public function __construct(
        private readonly \Nomba\Nomba $nomba,
        private readonly \PDO $db,
        private readonly Logger $logger,
    ) {
    }

    public function listAvailableBanks(): ?array
    {
        return $this->nomba->transfers->listBanks();
    }

    public function lookupBankAccount(string $accountNumber, string $bankCode): ?array
    {
        return $this->nomba->transfers->lookupBankAccount(['accountNumber' => $accountNumber, 'bankCode' => $bankCode]);
    }

    /**
     * onSuccess/onPending are always supplied, so \Nomba\UnconfirmedOutcomeException (thrown only
     * when a "201" response comes back with no onPending handler) can never come out of this call --
     * only \Nomba\NombaException (rejected, 4xx) or \Nomba\OutcomeUnknownException (timeout/5xx/409,
     * outcome genuinely unknown) can, and both are caught here to persist a row before re-throwing.
     */
    public function initiateTransfer(array $params): mixed
    {
        $reference = $params['merchantTxRef'];

        try {
            return $this->nomba->transfers->bankTransfer($params, [
                'onSuccess' => function (array $result) use ($reference, $params) {
                    $this->upsertTransfer($reference, $params, $result['id'] ?? null, $result['meta']['sessionId'] ?? null, 'success', json_encode($result));
                    return $result;
                },
                'onPending' => function (array $data) use ($reference, $params) {
                    $this->upsertTransfer($reference, $params, $data['id'] ?? null, $data['meta']['sessionId'] ?? null, 'pending', json_encode($data));
                    return $data;
                },
            ]);
        } catch (\Nomba\NombaException $e) {
            $this->upsertTransfer($reference, $params, null, null, 'failed', json_encode(['code' => $e->nombaCode, 'message' => $e->description]));
            $this->logger->warn("Transfer {$reference} failed: [{$e->nombaCode}] {$e->description}");

            throw $e;
        } catch (\Nomba\OutcomeUnknownException $e) {
            // A timeout/network error/5xx/409 left the real outcome unknown -- it may have gone through.
            // Status 'unknown' (not 'failed') so nothing here suggests retrying under a new merchantTxRef
            // is safe; only the webhook (matched on merchantTxRef) or a requery can settle this row.
            $this->upsertTransfer($reference, $params, null, null, 'unknown', json_encode(['message' => $e->getMessage()]));
            $this->logger->warn("Transfer {$reference} outcome unknown (idempotencyKey \"{$e->idempotencyKey}\"): {$e->getMessage()}");

            throw $e;
        }
    }

    /**
     * Only refreshes a row that already exists (no insert-on-missing branch) -- mirrors Node's
     * getTransferDetails, which has nothing local to write for a session it never initiated a
     * transfer for. The caller still gets the real requery result either way.
     */
    public function getTransferDetails(string $sessionId): ?array
    {
        $result = $this->nomba->requery->requeryBySession($sessionId);

        $stmt = $this->db->prepare(
            'UPDATE transfers SET status = ?, response_payload = ?, updated_at = CURRENT_TIMESTAMP WHERE session_id = ?'
        );
        $stmt->execute([$result['status'] ?? null, json_encode($result), $sessionId]);

        return $result;
    }

    private function upsertTransfer(string $reference, array $params, ?string $transactionId, ?string $sessionId, string $status, string $responsePayload): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO transfers (reference, transaction_id, session_id, status, amount, request_payload, response_payload)
             VALUES (:reference, :transaction_id, :session_id, :status, :amount, :request_payload, :response_payload)
             ON CONFLICT(reference) DO UPDATE SET
                transaction_id = excluded.transaction_id,
                session_id = excluded.session_id,
                status = excluded.status,
                response_payload = excluded.response_payload,
                updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            'reference' => $reference,
            'transaction_id' => $transactionId,
            'session_id' => $sessionId,
            'status' => $status,
            'amount' => $params['amount'] ?? null,
            'request_payload' => json_encode($params),
            'response_payload' => $responsePayload,
        ]);
    }
}
