<?php

declare(strict_types=1);

namespace Nomba\BillsExample\Modules\Bills;

use Nomba\BillsExample\Common\HttpException;

final class BillsController
{
    private \Closure $readRawBody;

    /**
     * $readRawBody defaults to the real php://input (same pattern TransferController and
     * WebhooksController use in webhooks); injectable here so tests can supply a body without a
     * real HTTP request.
     */
    public function __construct(private readonly BillsService $service, ?\Closure $readRawBody = null)
    {
        $this->readRawBody = $readRawBody ?? fn (): string => (string) file_get_contents('php://input');
    }

    // electricity

    public function listElectricityProviders(array $params): array
    {
        return (array) $this->service->listElectricityProviders();
    }

    public function lookupMeter(array $params): array
    {
        $body = $this->readJsonBody();
        $disco = $this->requireString($body, 'disco');
        $customerId = $this->requireString($body, 'customerId');

        return (array) $this->service->lookupMeter($disco, $customerId);
    }

    public function payElectricity(array $params): array
    {
        $body = $this->readJsonBody();
        $disco = $this->requireString($body, 'disco');
        $customerId = $this->requireString($body, 'customerId');
        $payerName = $this->requireString($body, 'payerName');
        $meterType = $this->requireString($body, 'meterType');
        $merchantTxRef = $this->requireString($body, 'merchantTxRef');
        $amount = $this->requirePositiveAmount($body);

        return (array) $this->service->payElectricityBill([
            'disco' => $disco,
            'customerId' => $customerId,
            'payerName' => $payerName,
            'meterType' => $meterType,
            'merchantTxRef' => $merchantTxRef,
            'amount' => $amount,
        ]);
    }

    // cable

    public function listCablePlans(array $params): array
    {
        $cableTvType = $this->requireString($params, 'cableTvType');

        return (array) $this->service->listCablePlans($cableTvType);
    }

    public function lookupCableCustomer(array $params): array
    {
        $body = $this->readJsonBody();
        $cableTvType = $this->requireString($body, 'cableTvType');
        $customerId = $this->requireString($body, 'customerId');

        return (array) $this->service->lookupCableCustomer($cableTvType, $customerId);
    }

    public function payCable(array $params): array
    {
        $body = $this->readJsonBody();
        $cableTvType = $this->requireString($body, 'cableTvType');
        $customerId = $this->requireString($body, 'customerId');
        $payerName = $this->requireString($body, 'payerName');
        $merchantTxRef = $this->requireString($body, 'merchantTxRef');
        $amount = $this->requirePositiveAmount($body);

        return (array) $this->service->payCableBill([
            'cableTvType' => $cableTvType,
            'customerId' => $customerId,
            'payerName' => $payerName,
            'merchantTxRef' => $merchantTxRef,
            'amount' => $amount,
        ]);
    }

    // betting

    public function listBettingProviders(array $params): array
    {
        return (array) $this->service->listBettingProviders();
    }

    public function lookupBettingCustomer(array $params): array
    {
        $body = $this->readJsonBody();
        $bettingProvider = $this->requireString($body, 'bettingProvider');
        $customerId = $this->requireString($body, 'customerId');

        return (array) $this->service->lookupBettingCustomer($bettingProvider, $customerId);
    }

    public function payBetting(array $params): array
    {
        $body = $this->readJsonBody();
        $bettingProvider = $this->requireString($body, 'bettingProvider');
        $customerId = $this->requireString($body, 'customerId');
        $phoneNumber = $this->requireString($body, 'phoneNumber');
        $payerName = $this->requireString($body, 'payerName');
        $merchantTxRef = $this->requireString($body, 'merchantTxRef');
        $amount = $this->requirePositiveAmount($body);

        return (array) $this->service->payBettingBill([
            'bettingProvider' => $bettingProvider,
            'customerId' => $customerId,
            'phoneNumber' => $phoneNumber,
            'payerName' => $payerName,
            'merchantTxRef' => $merchantTxRef,
            'amount' => $amount,
        ]);
    }

    // airtime

    public function buyAirtime(array $params): array
    {
        $body = $this->readJsonBody();
        $phoneNumber = $this->requirePhoneNumber($body);
        $network = $this->requireString($body, 'network');
        $merchantTxRef = $this->requireString($body, 'merchantTxRef');
        $amount = $this->requirePositiveAmount($body);

        $payload = [
            'phoneNumber' => $phoneNumber,
            'network' => $network,
            'merchantTxRef' => $merchantTxRef,
            'amount' => $amount,
        ];
        if (isset($body['senderName'])) {
            $payload['senderName'] = $body['senderName'];
        }

        return (array) $this->service->buyAirtime($payload);
    }

    // data

    public function listDataPlans(array $params): array
    {
        $network = $this->requireString($params, 'network');

        return (array) $this->service->listDataPlans($network);
    }

    public function buyData(array $params): array
    {
        $body = $this->readJsonBody();
        $productId = $this->requireString($body, 'productId');
        $phoneNumber = $this->requirePhoneNumber($body);
        $network = $this->requireString($body, 'network');
        $merchantTxRef = $this->requireString($body, 'merchantTxRef');

        $payload = [
            'productId' => $productId,
            'phoneNumber' => $phoneNumber,
            'network' => $network,
            'merchantTxRef' => $merchantTxRef,
        ];
        if (isset($body['senderName'])) {
            $payload['senderName'] = $body['senderName'];
        }

        return (array) $this->service->buyData($payload);
    }

    // shared

    public function getBillDetails(array $params): array
    {
        return (array) $this->service->getBillDetails($params['billId']);
    }

    public function getCustomerSubscriptionHistory(array $params): array
    {
        return $this->service->getCustomerSubscriptionHistory($params['customerId']);
    }

    private function requireString(array $source, string $field): string
    {
        $value = (string) ($source[$field] ?? '');
        if ($value === '') {
            throw new HttpException(400, "{$field} is required");
        }

        return $value;
    }

    private function requirePositiveAmount(array $body): int|float
    {
        if (!isset($body['amount']) || !is_numeric($body['amount']) || (float) $body['amount'] <= 0) {
            throw new HttpException(400, 'amount must be a positive number');
        }

        return $body['amount'];
    }

    private function requirePhoneNumber(array $body): string
    {
        $phoneNumber = (string) ($body['phoneNumber'] ?? '');
        if (strlen($phoneNumber) < 11 || strlen($phoneNumber) > 13) {
            throw new HttpException(400, 'phoneNumber must be 11-13 characters');
        }

        return $phoneNumber;
    }

    private function readJsonBody(): array
    {
        $body = json_decode(($this->readRawBody)(), true);

        return is_array($body) ? $body : [];
    }
}
