<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Modules\Webhooks;

use Nomba\GlobalExample\Common\HttpException;
use Nomba\GlobalExample\Common\Logger;
use Nomba\Webhook;

final class WebhooksController
{
    private \Closure $readHeaders;
    private \Closure $readRawBody;

    public function __construct(
        private readonly WebhooksService $service,
        private readonly string $webhookSecret,
        private readonly Logger $logger,
        ?\Closure $readHeaders = null,
        ?\Closure $readRawBody = null,
    ) {
        $this->readHeaders = $readHeaders ?? (fn (): array => (array) getallheaders());
        $this->readRawBody = $readRawBody ?? (fn (): string => (string) file_get_contents('php://input'));
    }

    public function handleNombaWebhook(): array
    {
        $headers = $this->normalizeHeaders(($this->readHeaders)());
        $rawBody = ($this->readRawBody)();
        $this->logger->log("Received Nomba webhook payload: {$rawBody}");

        $signature = $headers['nomba-signature'] ?? null;
        $timestamp = $headers['nomba-timestamp'] ?? '';

        $valid = Webhook::verify($rawBody, $signature, $timestamp, $this->webhookSecret);
        $event = $valid ? json_decode($rawBody, true) : null;
        $event = is_array($event) ? $event : null;

        $deliveryId = $this->service->logDelivery($event, $rawBody, $valid);

        if (!$valid) {
            throw new HttpException(401, 'Invalid webhook signature');
        }

        try {
            $this->service->handleWebhookEvent($event);
            $this->service->markDeliveryProcessed($deliveryId);
        } catch (\Throwable $e) {
            $this->service->markDeliveryFailed($deliveryId, $e->getMessage());

            throw $e;
        }

        return ['received' => true];
    }

    public function handleCollectionCallback(): array
    {
        $rawBody = ($this->readRawBody)();
        $this->logger->log("Received collection callback payload: {$rawBody}");

        $deliveryId = $this->service->logDelivery(null, $rawBody, false);

        try {
            $this->service->handleCollectionCallback($rawBody);
            $this->service->markDeliveryProcessed($deliveryId);
        } catch (\Throwable $e) {
            $this->service->markDeliveryFailed($deliveryId, $e->getMessage());

            throw $e;
        }

        return ['received' => true];
    }

    /** @param array<string, string> $headers @return array<string, string> keyed by lowercase header name */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = $value;
        }

        return $normalized;
    }
}
