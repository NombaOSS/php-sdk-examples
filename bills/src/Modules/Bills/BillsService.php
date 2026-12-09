<?php

declare(strict_types=1);

namespace Nomba\BillsExample\Modules\Bills;

use Nomba\BillsExample\Common\Logger;

final class BillsService
{
    private const SCAN_LIMIT = 500;

    public function __construct(
        private readonly \Nomba\Nomba $nomba,
        private readonly \PDO $db,
        private readonly Logger $logger,
    ) {
    }

    public function listElectricityProviders(): ?array
    {
        return $this->nomba->billElectricity->getElectricityProviders();
    }

    // lookupMeter lives on the v1 BillElectricity client (nomba-php-sdk's Bills/V1/BillElectricity.php),
    // not on the v2 Electricity client used for payElectricity below.
    public function lookupMeter(string $disco, string $customerId): ?string
    {
        return $this->nomba->billElectricity->lookupMeter(['disco' => $disco, 'customerId' => $customerId]);
    }

    public function payElectricityBill(array $params): mixed
    {
        return $this->executePayment('electricity', fn (array $options) => $this->nomba->electricity->payElectricity($params, $options), $params);
    }

    public function listCablePlans(string $cableTvType): ?array
    {
        return $this->nomba->billCable->getCablePlans($cableTvType);
    }

    public function lookupCableCustomer(string $cableTvType, string $customerId): ?string
    {
        return $this->nomba->billCable->lookupCustomer(['cableTvType' => $cableTvType, 'customerId' => $customerId]);
    }

    public function payCableBill(array $params): mixed
    {
        return $this->executePayment('cable', fn (array $options) => $this->nomba->cable->subscribeCableTv($params, $options), $params);
    }

    public function listBettingProviders(): ?array
    {
        return $this->nomba->billBetting->getBettingProviders();
    }

    public function lookupBettingCustomer(string $bettingProvider, string $customerId): ?string
    {
        return $this->nomba->billBetting->lookupCustomer(['providerId' => $bettingProvider, 'customerId' => $customerId]);
    }

    public function payBettingBill(array $params): mixed
    {
        return $this->executePayment('betting', fn (array $options) => $this->nomba->betting->payBetting($params, $options), $params);
    }

    public function buyAirtime(array $params): mixed
    {
        return $this->executePayment('airtime', fn (array $options) => $this->nomba->airtime->buyAirtime($params, $options), $params);
    }

    public function listDataPlans(string $network): ?array
    {
        return $this->nomba->billData->getDataPlans($network);
    }

    public function buyData(array $params): mixed
    {
        return $this->executePayment('data', fn (array $options) => $this->nomba->data->buyData($params, $options), $params);
    }

    // There's no server-side "list this customer's past bills" endpoint, so this scans recent
    // parent-account transactions client-side and matches on customerBillerId (the meter, smartcard,
    // betting account or phone number the payment went to) -- mirrors the Node reference exactly.
    // ponytail: capped scan, not indexed by customer; swap for your own DB of past payments
    // (e.g. bill_payments, keyed by customerId) if this needs to be fast or complete.
    public function getCustomerSubscriptionHistory(string $customerId, int $maxResults = 5): array
    {
        $matches = [];
        $scanned = 0;

        foreach ($this->nomba->transactions->iterateParentTransactions() as $txn) {
            $scanned++;
            if (($txn['customerBillerId'] ?? null) === $customerId) {
                $matches[] = $txn;
                if (count($matches) >= $maxResults) {
                    break;
                }
            }
            if ($scanned >= self::SCAN_LIMIT) {
                break;
            }
        }

        return $matches;
    }

    public function getBillDetails(string $billId): ?array
    {
        $result = $this->nomba->requery->fetchParentTransaction(['merchantTxRef' => $billId]);

        $stmt = $this->db->prepare(
            'UPDATE bill_payments SET response_payload = ?, updated_at = CURRENT_TIMESTAMP WHERE reference = ?'
        );
        $stmt->execute([json_encode($result), $billId]);

        return $result;
    }

    // onSuccess/onPending are always supplied, so \Nomba\UnconfirmedOutcomeException can never
    // come out of this call -- only \Nomba\NombaException (rejected, 4xx) or
    // \Nomba\OutcomeUnknownException (outcome genuinely unknown) can, and both are caught here to
    // persist a row before re-throwing. Same shape as TransferService::initiateTransfer in
    // webhooks, generalized over $billerType since every biller's pay/buy call has this
    // identical onSuccess/onPending/exception shape (see this plan's Global Constraints).
    private function executePayment(string $billerType, \Closure $sdkCall, array $params): mixed
    {
        $reference = $params['merchantTxRef'];

        try {
            return $sdkCall([
                'onSuccess' => function (array $result) use ($billerType, $reference, $params) {
                    $this->upsertBillPayment($billerType, $reference, $params, $result['id'] ?? null, 'success', $result);
                    return $result;
                },
                'onPending' => function (array $data) use ($billerType, $reference, $params) {
                    $this->upsertBillPayment($billerType, $reference, $params, $data['id'] ?? null, 'pending', $data);
                    return $data;
                },
            ]);
        } catch (\Nomba\NombaException $e) {
            $this->upsertBillPayment($billerType, $reference, $params, null, 'failed', ['code' => $e->nombaCode, 'message' => $e->description]);
            $this->logger->warn("{$billerType} bill {$reference} failed: [{$e->nombaCode}] {$e->description}");

            throw $e;
        } catch (\Nomba\OutcomeUnknownException $e) {
            $this->upsertBillPayment($billerType, $reference, $params, null, 'unknown', ['message' => $e->getMessage()]);
            $this->logger->warn("{$billerType} bill {$reference} outcome unknown (idempotencyKey \"{$e->idempotencyKey}\"): {$e->getMessage()}");

            throw $e;
        }
    }

    private function upsertBillPayment(string $billerType, string $reference, array $params, ?string $transactionId, string $status, ?array $responsePayload): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO bill_payments (biller_type, reference, transaction_id, status, amount, request_payload, response_payload)
             VALUES (:biller_type, :reference, :transaction_id, :status, :amount, :request_payload, :response_payload)
             ON CONFLICT(reference) DO UPDATE SET
                transaction_id = COALESCE(excluded.transaction_id, bill_payments.transaction_id),
                status = CASE WHEN bill_payments.status = \'success\' THEN bill_payments.status ELSE excluded.status END,
                response_payload = excluded.response_payload,
                updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            'biller_type' => $billerType,
            'reference' => $reference,
            'transaction_id' => $transactionId,
            'status' => $status,
            'amount' => $params['amount'] ?? null,
            'request_payload' => json_encode($params),
            'response_payload' => $responsePayload !== null ? json_encode($responsePayload) : null,
        ]);
    }
}
