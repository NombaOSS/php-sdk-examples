<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Modules\Payout;

use Nomba\GlobalExample\Common\HttpException;

final class PayoutController
{
    private const COMMON_FIELDS = ['amount', 'sourceCurrency', 'destinationCurrency', 'idempotencyKey'];
    private const TRANSFER_FIELDS = ['receiverName', 'sourceCountryIsoCode', 'destinationCountryIsoCode', 'paymentMethod', 'accountType'];
    private const EXCHANGE_FIELDS = ['senderName', 'receiverName'];

    public function __construct(private readonly PayoutService $service)
    {
    }

    public function listAccounts(array $params): array
    {
        return (array) $this->service->listAccounts();
    }

    public function getAccount(array $params): array
    {
        return (array) $this->service->getAccount($params['account_id']);
    }

    public function listSandboxAccounts(array $params): array
    {
        return (array) $this->service->listSandboxAccounts();
    }

    public function getSandboxAccount(array $params): array
    {
        return (array) $this->service->getSandboxAccount($params['account_id']);
    }

    public function exchangeRates(array $params): array
    {
        return (array) $this->service->exchangeRates($params);
    }

    public function convert(array $params): array
    {
        return (array) $this->service->convert($params);
    }

    public function institutionProviders(array $params): array
    {
        return (array) $this->service->institutionProviders($params);
    }

    public function paymentMethods(array $params): array
    {
        return (array) $this->service->paymentMethods($params);
    }

    public function authorizeTransfer(array $params): array
    {
        $body = $this->readJsonBody();
        $this->requireFields($body, [...self::COMMON_FIELDS, ...self::TRANSFER_FIELDS]);

        return $this->service->authorizeTransfer($body, $body['idempotencyKey']);
    }

    public function authorizeExchange(array $params): array
    {
        $body = $this->readJsonBody();
        $this->requireFields($body, [...self::COMMON_FIELDS, ...self::EXCHANGE_FIELDS]);

        return $this->service->authorizeExchange($body, $body['idempotencyKey']);
    }

    public function getPayoutTransaction(array $params): array
    {
        return (array) $this->service->getPayoutTransaction($params['transaction_id']);
    }

    private function readJsonBody(): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);

        return is_array($body) ? $body : [];
    }

    private function requireFields(array $body, array $fields): void
    {
        foreach ($fields as $field) {
            if (!isset($body[$field]) || $body[$field] === '') {
                throw new HttpException(400, "$field is required");
            }
        }
    }
}
