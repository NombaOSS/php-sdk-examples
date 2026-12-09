<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Modules\Payout;

use Nomba\GlobalExample\Common\Logger;

final class PayoutService
{
    public function __construct(
        private readonly \Nomba\Nomba $nomba,
        private readonly \PDO $db,
        private readonly Logger $logger,
    ) {
    }

    public function listAccounts(): ?array
    {
        return $this->nomba->globalPayout->listAccounts();
    }

    public function getAccount(string $accountId): ?array
    {
        return $this->nomba->globalPayout->getAccount($accountId);
    }

    public function listSandboxAccounts(): ?array
    {
        return $this->nomba->globalPayout->listSandboxAccounts();
    }

    public function getSandboxAccount(string $accountId): ?array
    {
        return $this->nomba->globalPayout->getSandboxAccount($accountId);
    }

    public function exchangeRates(array $params): array
    {
        return $this->nomba->globalPayout->exchangeRates($params);
    }

    public function convert(array $params): ?array
    {
        return $this->nomba->globalPayout->convert($params);
    }

    public function institutionProviders(array $params): ?array
    {
        return $this->nomba->globalPayout->institutionProviders($params);
    }

    public function paymentMethods(array $params): ?array
    {
        return $this->nomba->globalPayout->paymentMethods($params);
    }

    /**
     * authorizeTransfer/authorizeExchange can only be accepted (code "00") or rejected (any other
     * code throws \Nomba\NombaException) -- GlobalPayout's authorize() never passes pendingCodes to
     * request(), so \Nomba\UnconfirmedOutcomeException can never come out of these two calls.
     */
    public function authorizeTransfer(array $params, string $idempotencyKey): array
    {
        return $this->authorize('transfer', fn () => $this->nomba->globalPayout->authorizeTransfer($params, $idempotencyKey), $params, $idempotencyKey);
    }

    public function authorizeExchange(array $params, string $idempotencyKey): array
    {
        return $this->authorize('exchange', fn () => $this->nomba->globalPayout->authorizeExchange($params, $idempotencyKey), $params, $idempotencyKey);
    }

    public function getPayoutTransaction(string $transactionId): ?array
    {
        $result = $this->nomba->globalPayout->getTransaction($transactionId);

        $stmt = $this->db->prepare(
            'UPDATE payouts SET status = ?, transaction_id = ?, response_payload = ?, updated_at = CURRENT_TIMESTAMP
             WHERE transaction_id = ?'
        );
        $stmt->execute([$result['status'] ?? null, $transactionId, json_encode($result), $transactionId]);

        if ($stmt->rowCount() === 0 && isset($result['idempotencyKey'])) {
            $stmt = $this->db->prepare(
                'UPDATE payouts SET status = ?, transaction_id = ?, response_payload = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE reference = ?'
            );
            $stmt->execute([$result['status'] ?? null, $transactionId, json_encode($result), $result['idempotencyKey']]);
        }

        return $result;
    }

    private function authorize(string $type, callable $call, array $params, string $idempotencyKey): array
    {
        try {
            $result = $call();
            $this->upsertPayout($idempotencyKey, $type, $params, $result['wtTransactionId'] ?? null, $result['status'] ?? 'COMPLETED', json_encode($result));

            return $result;
        } catch (\Nomba\NombaException $e) {
            $this->upsertPayout($idempotencyKey, $type, $params, null, 'FAILED', json_encode(['code' => $e->nombaCode, 'message' => $e->description]));
            $this->logger->warn("Payout {$type} {$idempotencyKey} failed: [{$e->nombaCode}] {$e->description}");

            throw $e;
        }
    }

    private function upsertPayout(string $reference, string $type, array $params, ?string $transactionId, string $status, string $responsePayload): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO payouts (reference, transaction_id, type, status, amount, source_currency, destination_currency, request_payload, response_payload)
             VALUES (:reference, :transaction_id, :type, :status, :amount, :source_currency, :destination_currency, :request_payload, :response_payload)
             ON CONFLICT(reference) DO UPDATE SET
                transaction_id = excluded.transaction_id,
                status = excluded.status,
                response_payload = excluded.response_payload,
                updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            'reference' => $reference,
            'transaction_id' => $transactionId,
            'type' => $type,
            'status' => $status,
            'amount' => $params['amount'] ?? null,
            'source_currency' => $params['sourceCurrency'] ?? null,
            'destination_currency' => $params['destinationCurrency'] ?? null,
            'request_payload' => json_encode($params),
            'response_payload' => $responsePayload,
        ]);
    }
}
