<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Modules\Collections;

use Nomba\GlobalExample\Common\HttpException;

final class CollectionsController
{
    private const REQUIRED_FIELDS = ['phoneNumber', 'callbackUrl', 'amount', 'currency', 'topupVendor', 'idempotencyKey'];

    public function __construct(private readonly CollectionsService $service)
    {
    }

    public function listProviders(array $params): array
    {
        return (array) $this->service->listProviders();
    }

    public function initiateInflow(array $params): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($body)) {
            $body = [];
        }

        foreach (self::REQUIRED_FIELDS as $field) {
            if (!isset($body[$field]) || $body[$field] === '') {
                throw new HttpException(400, "Missing required field: {$field}");
            }
        }

        return (array) $this->service->initiateInflow($body);
    }

    public function getInflowTransaction(array $params): array
    {
        return (array) $this->service->getInflowTransaction($params['transaction_id']);
    }
}
