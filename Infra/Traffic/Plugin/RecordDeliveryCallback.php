<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Traffic\Plugin;

use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Centraliza\Connector\Messaging\Api\NotificationDeliveryManagementInterface;
use Centraliza\Connector\Messaging\Model\OrderNotification\Notification;
use Centraliza\Connector\Messaging\Model\ResourceModel\OrderNotification\Notification as NotificationResource;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Throwable;

/**
 * Each delivery callback of Centraliza (POST /V1/centraliza/notification/sent): counted for the health panel, and on
 * the traffic log while that is on, with the notification it answered for and what came of it. The callback goes on
 * exactly as it would without this plugin.
 */
class RecordDeliveryCallback
{
    public function __construct(
        private readonly TrafficLog $traffic,
        private readonly NotificationResource $notifications
    ) {
    }

    /**
     * @throws AuthorizationException
     * @throws InputException
     * @throws NoSuchEntityException
     */
    public function aroundMarkSent(
        NotificationDeliveryManagementInterface $subject,
        callable $proceed,
        string $id,
        bool $sent
    ): bool {
        $startedAt = hrtime(true);
        $before = $this->find($id);
        try {
            $result = $proceed($id, $sent);
        } catch (Throwable $e) {
            $this->record($id, $sent, $before, null, $startedAt, $e);
            throw $e;
        }
        $this->record($id, $sent, $before, $this->find($id), $startedAt, null);

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find(string $id): ?array
    {
        // The same check as the callback, before any query.
        if (!preg_match(Notification::EXTERNAL_ID_PATTERN, $id)) {
            return null;
        }
        try {
            $row = $this->notifications->findByExternalId($id);
        } catch (Throwable) {
            return null;
        }

        return $row !== null && $row['external_id'] === $id ? $row : null;
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    private function record(string $id, bool $sent, ?array $before, ?array $after, int|float $startedAt, ?Throwable $error): void
    {
        try {
            [$outcome, $status] = match (true) {
                $error instanceof AuthorizationException => ['refused_not_integration', 401],
                $error instanceof InputException => ['invalid_id', 400],
                $error instanceof NoSuchEntityException => ['unknown_id', 404],
                $error !== null => ['failed', 500],
                ($before['status'] ?? null) !== ($after['status'] ?? null) => ['recorded', 200],
                default => ['already_settled', 200],
            };
            $row = $after ?? $before;
            $kept = $this->traffic->isOn();
            $this->traffic->write([
                'direction' => TrafficLog::IN,
                'kind' => TrafficLog::KIND_CALLBACK,
                'type' => 'notification.sent',
                'record_key' => trim(
                    ($row !== null ? 'order=' . $row['increment_id'] . ' · ' : '')
                    . 'id=' . (preg_match(Notification::EXTERNAL_ID_PATTERN, $id) ? $id : '(invalid)')
                ),
                'origin' => $kept ? $this->traffic->describeOrigin() : '',
                'outcome' => $outcome,
                'http_status' => $status,
                'duration_ms' => (int)round((hrtime(true) - $startedAt) / 1_000_000),
                'detail' => trim(
                    'sent=' . ($sent ? 'true' : 'false')
                    . ($before !== null ? ' · ' . $before['status'] . ' → ' . ($after['status'] ?? $before['status']) : '')
                    . ($error !== null ? ' · ' . $error->getMessage() : '')
                ),
                'request_body' => $kept ? $this->traffic->json(['id' => $id, 'sent' => $sent]) : null,
                'response_body' => !$kept ? null
                    : ($error === null ? 'true' : $this->traffic->json(['message' => $error->getMessage()])),
            ]);
        } catch (Throwable) {
            // Watching never breaks the callback.
        }
    }
}
