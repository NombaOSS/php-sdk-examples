<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Modules\Transfer;

use Nomba\WebhooksExample\Common\HttpException;

final class TransferController
{
    private \Closure $readRawBody;

    /**
     * $readRawBody defaults to the real php://input (same pattern CollectionsController and
     * PayoutController use in examples/global); injectable here, same as WebhooksController's
     * readHeaders/readRawBody, so tests can supply a body without a real HTTP request.
     */
    public function __construct(private readonly TransferService $service, ?\Closure $readRawBody = null)
    {
        $this->readRawBody = $readRawBody ?? fn (): string => (string) file_get_contents('php://input');
    }

    public function listBanks(array $params): array
    {
        return (array) $this->service->listAvailableBanks();
    }

    public function lookupBankAccount(array $params): array
    {
        $body = $this->readJsonBody();
        $accountNumber = (string) ($body['accountNumber'] ?? '');
        $bankCode = (string) ($body['bankCode'] ?? '');

        if (strlen($accountNumber) !== 10) {
            throw new HttpException(400, 'accountNumber must be exactly 10 characters');
        }
        if (strlen($bankCode) < 3 || strlen($bankCode) > 6) {
            throw new HttpException(400, 'bankCode must be 3-6 characters');
        }

        return (array) $this->service->lookupBankAccount($accountNumber, $bankCode);
    }

    public function initiateTransfer(array $params): array
    {
        $body = $this->readJsonBody();

        if (!isset($body['amount']) || !is_numeric($body['amount']) || (float) $body['amount'] <= 0) {
            throw new HttpException(400, 'amount must be a positive number');
        }

        $accountNumber = (string) ($body['accountNumber'] ?? '');
        if (strlen($accountNumber) !== 10) {
            throw new HttpException(400, 'accountNumber must be exactly 10 characters');
        }

        if (!isset($body['accountName']) || $body['accountName'] === '') {
            throw new HttpException(400, 'accountName is required');
        }

        $bankCode = (string) ($body['bankCode'] ?? '');
        if (strlen($bankCode) < 3 || strlen($bankCode) > 6) {
            throw new HttpException(400, 'bankCode must be 3-6 characters');
        }

        if (!isset($body['merchantTxRef']) || $body['merchantTxRef'] === '') {
            throw new HttpException(400, 'merchantTxRef is required');
        }

        $transfer = [
            'amount' => $body['amount'],
            'accountNumber' => $accountNumber,
            'accountName' => $body['accountName'],
            'bankCode' => $bankCode,
            'merchantTxRef' => $body['merchantTxRef'],
        ];
        if (isset($body['senderName'])) {
            $transfer['senderName'] = $body['senderName'];
        }
        if (isset($body['narration'])) {
            $transfer['narration'] = $body['narration'];
        }

        return (array) $this->service->initiateTransfer($transfer);
    }

    public function getTransferDetails(array $params): array
    {
        return (array) $this->service->getTransferDetails($params['transfer_id']);
    }

    private function readJsonBody(): array
    {
        $body = json_decode(($this->readRawBody)(), true);

        return is_array($body) ? $body : [];
    }
}
