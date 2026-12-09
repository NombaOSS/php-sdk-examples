<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Modules\Collections;

final class CollectionsService
{
    public function __construct(private readonly \Nomba\Nomba $nomba, private readonly \PDO $db)
    {
    }

    public function listProviders(): ?array
    {
        return $this->nomba->globalCollections->inflowProviders();
    }

    /** @param array $params must already include idempotencyKey, validated by the controller. */
    public function initiateInflow(array $params): ?array
    {
        $result = $this->nomba->globalCollections->initiateInflow($params);

        $stmt = $this->db->prepare(
            'INSERT INTO inflows (reference, status, amount, currency, phone_number, topup_vendor, request_payload, response_payload)
             VALUES (:reference, :status, :amount, :currency, :phone_number, :topup_vendor, :request_payload, :response_payload)'
        );
        $stmt->execute([
            'reference' => $result['transactionReference'],
            'status' => $result['status'],
            'amount' => $params['amount'],
            'currency' => $params['currency'],
            'phone_number' => $params['phoneNumber'],
            'topup_vendor' => $params['topupVendor'],
            'request_payload' => json_encode($params),
            'response_payload' => json_encode($result),
        ]);

        return $result;
    }

    public function getInflowTransaction(string $transactionId): ?array
    {
        $result = $this->nomba->globalCollections->getTransaction($transactionId);

        $stmt = $this->db->prepare(
            'UPDATE inflows SET status = ?, response_payload = ?, updated_at = CURRENT_TIMESTAMP WHERE reference = ?'
        );
        $stmt->execute([$result['status'], json_encode($result), $transactionId]);

        return $result;
    }
}
