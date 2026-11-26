<?php

declare(strict_types=1);

namespace Centraliza\Connector\Block\Adminhtml;

use Centraliza\Connector\Backfill\BackfillService;
use Centraliza\Connector\Backfill\BackfillStore;
use Centraliza\Connector\Infra\Config\Settings;
use Centraliza\Connector\Infra\Health\ActivityStats;
use Centraliza\Connector\Infra\Health\HealthReport;
use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Centraliza\Connector\Messaging\Api\ConfigInterface as MessagingConfig;
use Centraliza\Connector\Messaging\Model\Api\QuotaReservation;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Phrase;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The Centraliza Connector dashboard: the health panel (is the module delivering, what is waiting, what came in and
 * went out, live), how the connection is set, the buttons that send every record of a stream, and how those go.
 */
class Dashboard extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Settings $settings,
        private readonly MessagingConfig $messagingConfig,
        private readonly QuotaReservation $quota,
        private readonly BackfillService $backfills,
        private readonly BackfillStore $backfillStore,
        private readonly HealthReport $healthReport,
        private readonly TrafficLog $traffic,
        private readonly ResolverInterface $localeResolver,
        private readonly LoggerInterface $logger,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getWebsiteName(): ?string
    {
        $websiteId = $this->settings->reportingWebsiteId();
        if ($websiteId === null) {
            return null;
        }

        return (string)$this->_storeManager->getWebsite($websiteId)->getName();
    }

    public function getEnvironment(): string
    {
        return $this->settings->environment();
    }

    public function isLive(): bool
    {
        return $this->settings->isLive();
    }

    public function getChannelId(): string
    {
        return $this->settings->connectionId();
    }

    /**
     * The workspace of the checked key, or null when the key of the reporting website was not checked.
     */
    public function getCheckedWorkspace(): ?string
    {
        $websiteId = $this->settings->reportingWebsiteId();
        if ($websiteId === null || !$this->messagingConfig->isConnected($websiteId)) {
            return null;
        }

        return (string)$this->messagingConfig->getWorkspaceName($websiteId);
    }

    public function getRequestLimit(): ?int
    {
        return $this->quota->getLimit();
    }

    /**
     * What the health panel starts with and how it asks for more: the first report is in the page, so the panel shows
     * at once; the next ones come from the health action.
     *
     * @return array<string, mixed>
     */
    public function getHealthConfig(): array
    {
        $range = ActivityStats::DEFAULT_RANGE;
        try {
            $initial = $this->healthReport->build($range);
        } catch (Throwable $e) {
            $this->logger->error('Centraliza Connector could not build its health report.', ['exception' => $e]);
            $initial = null;
        }

        return [
            'url' => $this->getUrl('centraliza_connector/dashboard/health'),
            'range' => $range,
            'ranges' => array_keys(ActivityStats::RANGES),
            'initial' => $initial,
            'locale' => str_replace('_', '-', (string)$this->localeResolver->getLocale()),
            'timezone' => $this->_localeDate->getConfigTimezone(),
            // A poll every few seconds for the short ranges; the long ones change slowly.
            'intervals' => ['1h' => 10, '6h' => 15, '24h' => 30, '7d' => 60, '30d' => 120],
            // Stop after this long without anyone using the page, so an open tab does not keep the session alive.
            'idleMinutes' => 30,
            'links' => [
                'pending' => $this->getPendingUrl(),
                'deliveries' => $this->getDeliveriesUrl(),
                'notifications' => $this->getUrl('centraliza_connector/ordernotification/index'),
                'config' => $this->getConfigUrl(),
            ],
            'labels' => $this->healthLabels(),
            'names' => $this->typeNames(),
        ];
    }

    /**
     * Friendly names for the "by type" table: stream, verb and message type, so the merchant sees "Orders · update"
     * and "Cart reminder" instead of orders.updated and cart.abandoned.
     *
     * @return array{streams: array<string, string>, verbs: array<string, string>, messages: array<string, string>}
     */
    private function typeNames(): array
    {
        $streams = [];
        foreach (['products', 'prices', 'stock', 'locations', 'customers', 'customer_groups', 'orders', 'carts'] as $code) {
            $streams[$code] = (string)$this->streamLabel($code);
        }

        return [
            'streams' => $streams,
            'verbs' => [
                'created' => (string)__('new'),
                'updated' => (string)__('update'),
                'deleted' => (string)__('removed'),
            ],
            'messages' => [
                'order.status_updated' => (string)__('Order notification (status)'),
                'order.created' => (string)__('Order notification (new)'),
                'cart.abandoned' => (string)__('Cart reminder'),
            ],
        ];
    }

    public function isTrafficLogOn(): bool
    {
        return $this->traffic->isOn();
    }

    public function getTrafficUrl(): string
    {
        return $this->getUrl('centraliza_connector/traffic/index');
    }

    /**
     * @return array<string, string>
     */
    private function healthLabels(): array
    {
        $labels = [
            // Verdict and live control.
            'ok' => __('Everything working'),
            'warn' => __('Needs attention'),
            'bad' => __('Not working'),
            'off' => __('Centraliza off'),
            'okDetail' => __('Working normally.'),
            'live' => __('Live view'),
            'paused' => __('Paused'),
            'idle' => __('Paused: nobody used the page for a while'),
            'retrying' => __('No answer from the store, trying again'),
            'expired' => __('The admin session expired: reload the page.'),
            'updated' => __('updated %1 ago'),
            'pause' => __('Pause'),
            'resume' => __('Resume'),
            'testMode' => __('Test mode'),
            // Durations.
            'ago' => __('%1 ago'),
            'justNow' => __('less than a minute ago'),
            'never' => __('not in the last 24 h'),
            'seconds' => __('%1 s'),
            'minutes' => __('%1 min'),
            'hours' => __('%1 h'),
            'days' => __('%1 d'),
            'max' => __('max %1'),
            'see' => __('see them'),
            // Capability cards.
            'syncOff' => __('Centraliza is off'),
            'syncUpdated' => __('Updated %1'),
            'syncNever' => __('Nothing sent yet'),
            'onTheWay' => __('%1 on the way'),
            'upToDate' => __('Up to date'),
            'notSent' => __('%1 not sent'),
            'sentN' => __('%1 sent'),
            'waitingN' => __('%1 waiting'),
            'failedN' => __('%1 failed'),
            'reminders' => __('%1 reminders sent'),
            'clicks' => __('%1 link clicks'),
            'connEnv' => __('Environment: %1'),
            'envProduction' => __('production'),
            'envStaging' => __('staging'),
            'keyOk' => __('key checked'),
            'keyNo' => __('key not checked'),
            // Period tiles.
            'successRate' => __('of success'),
            'lostSub' => __('%1 lost'),
            // Value for the business.
            'seriesRevenue' => __('Recovered revenue'),
            'ofReminded' => __('of those reminded'),
            'messagesSub' => __('messages sent'),
            'fAbandoned' => __('Abandoned carts'),
            'fReminded' => __('Reminders sent'),
            'fClicked' => __('Link clicks'),
            'fRecovered' => __('Recovered orders'),
            'convFromPrev' => __('%1 of the previous step'),
            'noData' => __('Nothing in this period.'),
            // Technical details.
            'lanes' => __('real time %1 · bulk %2'),
            'oldest' => __('oldest waiting for %1'),
            'nothingWaiting' => __('nothing waiting'),
            'rabbit' => __('See RabbitMQ'),
            'rabbitDetail' => __('the depth of RabbitMQ is shown by the broker'),
            'circuitClosed' => __('Closed (sending)'),
            'circuitHalfOpen' => __('Testing Centraliza'),
            'circuitOpen' => __('Open for %1 more'),
            'messagesWaiting' => __('notifications %1 · carts %2'),
            'lastCapture' => __('last change captured %1'),
            'lagDetail' => __('from the change to Centraliza · max %1'),
            'callbacks' => __('Delivery callbacks'),
            'cartLinks' => __('Cart link visits'),
            'sendAvg' => __('Average'),
            'sendMax' => __('Longest'),
            'event' => __('Event'),
            'message' => __('Message'),
            'notification' => __('Notification'),
            'cart' => __('Abandoned cart'),
            'cronSuccess' => __('ran fine'),
            'cronError' => __('ended with an error'),
            'cronRunning' => __('running now'),
            'cronNever' => __('never ran'),
            'cronLate' => __('late: is cron running?'),
            'noProblems' => __('No failure in the last 24 hours.'),
        ];

        return array_map(static fn (Phrase $label): string => (string)$label, $labels);
    }

    /**
     * @return list<array{code: string, label: Phrase, count: ?int, active: ?array<string, mixed>}>
     */
    public function getStreams(): array
    {
        $active = [];
        foreach ($this->backfillStore->active() as $backfill) {
            $active[(string)$backfill['stream']] = $backfill;
        }

        $streams = [];
        foreach ($this->backfills->streams() as $code) {
            try {
                $count = $this->backfills->count($code);
            } catch (Throwable) {
                $count = null;
            }
            $streams[] = [
                'code' => $code,
                'label' => $this->streamLabel($code),
                'count' => $count,
                'active' => $active[$code] ?? null,
            ];
        }

        return $streams;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentBackfills(): array
    {
        return $this->backfillStore->recent(10);
    }

    public function streamLabel(string $code): Phrase
    {
        return match ($code) {
            'products' => __('Products'),
            'prices' => __('Prices'),
            'stock' => __('Stock'),
            'locations' => __('Sources'),
            'customers' => __('Customers'),
            'customer_groups' => __('Customer groups'),
            'orders' => __('Orders'),
            'carts' => __('Carts'),
            default => __($code),
        };
    }

    public function statusLabel(string $status): Phrase
    {
        return match ($status) {
            BackfillStore::PENDING => __('Waiting'),
            BackfillStore::RUNNING => __('Putting on the queue'),
            BackfillStore::DONE => __('All on the queue'),
            BackfillStore::CANCELLED => __('Cancelled'),
            BackfillStore::FAILED => __('Failed'),
            default => __($status),
        };
    }

    public function getStartUrl(): string
    {
        return $this->getUrl('centraliza_connector/backfill/start');
    }

    public function getCancelUrl(): string
    {
        return $this->getUrl('centraliza_connector/backfill/cancel');
    }

    public function getRetryQuarantineUrl(): string
    {
        return $this->getUrl('centraliza_connector/quarantine/retry');
    }

    public function getDeliveriesUrl(): string
    {
        return $this->getUrl('centraliza_connector/delivery/index');
    }

    public function getPendingUrl(): string
    {
        return $this->getUrl('centraliza_connector/pending/index');
    }

    public function getConfigUrl(): string
    {
        return $this->getUrl('adminhtml/system_config/edit', ['section' => 'centraliza_connector']);
    }

    public function canSend(): bool
    {
        return $this->settings->reportingWebsiteId() !== null;
    }

    public function displayTime(?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return $this->formatDate($value, \IntlDateFormatter::SHORT, true);
    }
}
