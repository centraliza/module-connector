<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Health;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The value Centraliza brought back: orders (and revenue) placed from a cart its recovery link opened, over the same
 * window as the health report. An order carries centraliza_masked_id when the customer checked out from such a cart
 * (Messaging\Observer\CopyCartOriginToOrder), so no new tracking is needed. Also the carts detected as abandoned in
 * the window, for the top of the funnel. Reading never throws: the panel shows zeros if a query fails.
 */
class RecoveryStats
{
    private const ORDER_TABLE = 'sales_order';
    private const ABANDONED_TABLE = 'centraliza_sales_abandoned_cart';
    private const MASKED_FIELD = 'centraliza_masked_id';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param int $offset seconds the store time zone is ahead of UTC, as in ActivityStats
     * @return array{
     *     currency: string,
     *     labels: list<int>,
     *     recovered: array{orders: list<int>, revenue: list<float>, total_orders: int, total_revenue: float},
     *     abandoned: int
     * }
     */
    public function window(string $range, int $now, int $offset, ?int $websiteId): array
    {
        ['span' => $span, 'step' => $step] = ActivityStats::RANGES[$range] ?? ActivityStats::RANGES[ActivityStats::DEFAULT_RANGE];
        $slots = intdiv($span, $step);
        $current = intdiv($now + $offset, $step) * $step - $offset;
        $from = $current - ($slots - 1) * $step;

        $orderRows = [];
        $abandoned = 0;
        $currency = 'BRL';
        if ($websiteId !== null) {
            try {
                $connection = $this->resource->getConnection();
                $storeIds = $connection->fetchCol(
                    $connection->select()
                        ->from($this->resource->getTableName('store'), ['store_id'])
                        ->where('website_id = ?', $websiteId)
                );
                if ($storeIds !== []) {
                    $slotExpr = sprintf('FLOOR((UNIX_TIMESTAMP(created_at) + %d) / %d) * %d - %d', $offset, $step, $step, $offset);
                    $orderRows = $connection->fetchAll(
                        $connection->select()
                            ->from($this->resource->getTableName(self::ORDER_TABLE), [
                                'slot' => new \Zend_Db_Expr($slotExpr),
                                'orders' => 'COUNT(*)',
                                'revenue' => 'SUM(base_grand_total)',
                            ])
                            ->where(self::MASKED_FIELD . ' IS NOT NULL')
                            ->where('created_at >= ?', gmdate('Y-m-d H:i:s', $from))
                            ->where('store_id IN (?)', $storeIds)
                            ->where('state <> ?', 'canceled')
                            ->group('slot')
                    );
                }
                $abandoned = (int)$connection->fetchOne(
                    $connection->select()
                        ->from($this->resource->getTableName(self::ABANDONED_TABLE), ['COUNT(*)'])
                        ->where('website_id = ?', $websiteId)
                        ->where('created_at >= ?', gmdate('Y-m-d H:i:s', $from))
                );
                $currency = $this->baseCurrency($websiteId) ?: $currency;
            } catch (Throwable $e) {
                $this->logger->warning('Centraliza Connector could not read the recovery value.', ['exception_class' => $e::class]);
            }
        }

        return $this->fold($orderRows, $abandoned, $currency, $from, $step, $slots);
    }

    /**
     * @param list<array<string, mixed>> $orderRows
     * @return array{
     *     currency: string,
     *     labels: list<int>,
     *     recovered: array{orders: list<int>, revenue: list<float>, total_orders: int, total_revenue: float},
     *     abandoned: int
     * }
     */
    public function fold(array $orderRows, int $abandoned, string $currency, int $from, int $step, int $slots): array
    {
        $labels = [];
        for ($i = 0; $i < $slots; $i++) {
            $labels[] = $from + $i * $step;
        }
        $orders = array_fill(0, $slots, 0);
        $revenue = array_fill(0, $slots, 0.0);
        $totalOrders = 0;
        $totalRevenue = 0.0;
        foreach ($orderRows as $row) {
            $index = intdiv((int)$row['slot'] - $from, $step);
            if ($index < 0 || $index >= $slots) {
                continue;
            }
            $count = (int)$row['orders'];
            $amount = (float)$row['revenue'];
            $orders[$index] += $count;
            $revenue[$index] = round($revenue[$index] + $amount, 2);
            $totalOrders += $count;
            $totalRevenue += $amount;
        }

        return [
            'currency' => $currency,
            'labels' => $labels,
            'recovered' => [
                'orders' => $orders,
                'revenue' => $revenue,
                'total_orders' => $totalOrders,
                'total_revenue' => round($totalRevenue, 2),
            ],
            'abandoned' => $abandoned,
        ];
    }

    /**
     * The base currency of the reporting website, or of Default Config.
     */
    private function baseCurrency(int $websiteId): string
    {
        $connection = $this->resource->getConnection();
        $code = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('core_config_data'), ['value'])
                ->where('path = ?', 'currency/options/base')
                ->where('scope_id IN (?)', [$websiteId, 0])
                ->order(new \Zend_Db_Expr("scope = 'websites' DESC"))
                ->limit(1)
        );

        return is_string($code) && $code !== '' ? $code : '';
    }
}
