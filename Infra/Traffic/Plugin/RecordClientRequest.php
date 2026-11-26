<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Traffic\Plugin;

use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Centraliza\Connector\Messaging\Api\CentralizaClientInterface;
use Centraliza\Connector\Messaging\Exception\CentralizaApiException;
use Centraliza\Connector\Messaging\Exception\CentralizaQuotaExceededException;
use Centraliza\Connector\Messaging\Model\Api\Client;
use SensitiveParameter;
use Throwable;

/**
 * Every request of the messaging client: the WhatsApp messages (order.status_updated, order.created, cart.abandoned)
 * and the key check (GET admin/workspace). Counted for the health panel; with the body sent and what came back on the
 * traffic log while that is on. The request goes on exactly as it would without this plugin: it is only watched.
 */
class RecordClientRequest
{
    private const READ_METHODS = ['GET', 'HEAD'];

    public function __construct(
        private readonly TrafficLog $traffic
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @return array<mixed>
     * @throws CentralizaApiException
     */
    public function aroundRequest(
        CentralizaClientInterface $subject,
        callable $proceed,
        string $method,
        string $path,
        array $options = [],
        ?int $websiteId = null,
        #[SensitiveParameter] ?string $apiKeyOverride = null
    ): array {
        $startedAt = hrtime(true);
        try {
            $result = $proceed($method, $path, $options, $websiteId, $apiKeyOverride);
        } catch (Throwable $e) {
            $this->record($subject, $method, $path, $options, $websiteId, $startedAt, null, $e);
            throw $e;
        }
        $this->record($subject, $method, $path, $options, $websiteId, $startedAt, $result, null);

        return $result;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<mixed>|null $result
     */
    private function record(
        CentralizaClientInterface $subject,
        string $method,
        string $path,
        array $options,
        ?int $websiteId,
        int|float $startedAt,
        ?array $result,
        ?Throwable $error
    ): void {
        try {
            $kept = $this->traffic->isOn($websiteId);
            $method = strtoupper($method);
            $path = ltrim($path, '/');
            $body = isset($options['json']) && is_array($options['json']) ? $options['json'] : null;
            $last = $subject instanceof Client ? $subject->lastResponse() : null;
            $status = $last['status'] ?? null;
            if ($status === null && $error instanceof CentralizaApiException && $error->getHttpStatus() > 0) {
                $status = $error->getHttpStatus() === CentralizaApiException::CONNECTION_ERROR_CODE
                    ? null
                    : $error->getHttpStatus();
            }

            $this->traffic->write([
                'direction' => TrafficLog::OUT,
                'kind' => in_array($method, self::READ_METHODS, true) ? TrafficLog::KIND_API : TrafficLog::KIND_MESSAGE,
                'type' => (string)($body['type'] ?? $method . ' ' . $path),
                'record_key' => $this->recordKey($body),
                'idempotency_key' => (string)($body['idempotency_key'] ?? ''),
                'website_id' => $websiteId,
                'origin' => $kept ? $this->traffic->describeOrigin() : '',
                'outcome' => $this->outcome($error, $last, $status),
                'http_status' => $status,
                'duration_ms' => (int)round((hrtime(true) - $startedAt) / 1_000_000),
                'detail' => trim($method . ' ' . $path . ($error !== null ? ': ' . $error->getMessage() : '')),
                'request_body' => !$kept ? null : ($body !== null
                    ? $this->traffic->json($body)
                    : (isset($options['query']) ? $this->traffic->json($options['query']) : null)),
                'response_body' => !$kept ? null : ($last['body'] ?? ($error === null && $last === null && $result !== null
                    ? 'Simulated: written to var/log/centraliza_connector_dry_run.jsonl'
                    : null)),
            ]);
        } catch (Throwable) {
            // Watching never breaks the message.
        }
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function recordKey(?array $body): string
    {
        $order = $body['data']['order']['number'] ?? null;
        if (is_scalar($order) && (string)$order !== '') {
            return 'order=' . $order;
        }
        $cart = $body['data']['cart']['id'] ?? null;

        return is_scalar($cart) && (string)$cart !== '' ? 'cart=' . $cart : '';
    }

    /**
     * @param array{status: int, body: string}|null $last
     */
    private function outcome(?Throwable $error, ?array $last, ?int $status): string
    {
        if ($error === null) {
            return $last === null ? 'simulated' : 'accepted';
        }
        if ($error instanceof CentralizaQuotaExceededException) {
            return 'quota_exceeded';
        }
        if ($error instanceof CentralizaApiException && $error->wasNeverSent()) {
            return 'not_sent';
        }

        return match (true) {
            $status === 400 || $status === 422 => 'rejected',
            $status === 401 => 'unauthorized',
            $status === 403 || $status === 404 => 'route_refused',
            $status === 429 => 'rate_limited',
            $status === null || $status >= 500 => 'unavailable',
            default => 'failed',
        };
    }
}
