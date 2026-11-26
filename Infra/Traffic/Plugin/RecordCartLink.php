<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Traffic\Plugin;

use Centraliza\Connector\Controller\Cart\Redirect\Index as CartRedirect;
use Centraliza\Connector\Infra\Traffic\TrafficLog;
use Centraliza\Connector\Messaging\Api\ReplaceCartServiceInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * Each visit to the cart recovery link (/centraliza/cart_redirect?cart_id=): counted for the health panel, and on the
 * traffic log while that is on, with whether the cart opened, why it did not, and where the visitor went. The cart id opens the cart for whoever holds it, so only its
 * first characters are kept. The visit goes on exactly as it would without this plugin.
 */
class RecordCartLink
{
    private const SHOWN_ID_LENGTH = 4;

    /** False until the link asks for the cart; then null when it opened, or the reason it did not. */
    private string|null|false $replaced = false;

    public function __construct(
        private readonly TrafficLog $traffic,
        private readonly RequestInterface $request,
        private readonly StoreManagerInterface $storeManager,
        private readonly CustomerSession $customerSession
    ) {
    }

    public function aroundExecute(CartRedirect $subject, callable $proceed): ResultInterface
    {
        $this->replaced = false;
        $startedAt = hrtime(true);
        try {
            return $proceed();
        } finally {
            $this->record($startedAt);
        }
    }

    /**
     * @throws LocalizedException
     */
    public function aroundReplace(ReplaceCartServiceInterface $subject, callable $proceed, string $maskedId): void
    {
        try {
            $proceed($maskedId);
            $this->replaced = null;
        } catch (LocalizedException $e) {
            // The reason code the service logs (unknown_quote, unauthorized_quote, not_salable: ...).
            $this->replaced = $e->getLogMessage();
            throw $e;
        } catch (Throwable $e) {
            $this->replaced = 'error: ' . $e::class;
            throw $e;
        }
    }

    private function record(int|float $startedAt): void
    {
        try {
            $head = $this->request instanceof HttpRequest && $this->request->isHead();
            $cartId = $this->request->getParam('cart_id', '');
            $shown = is_string($cartId) && $cartId !== ''
                ? mb_substr($cartId, 0, self::SHOWN_ID_LENGTH) . (mb_strlen($cartId) > self::SHOWN_ID_LENGTH ? '…' : '')
                : '';
            $loggedIn = $this->customerSession->isLoggedIn();
            [$outcome, $status, $detail] = match (true) {
                $this->replaced === false && $head => ['preview', 302, 'HEAD (link preview) → cart, nothing changed'],
                $this->replaced === false => ['disabled', 404, 'Cart recovery link is off for this website'],
                $this->replaced === null => ['opened', 302, '→ ' . ($loggedIn ? 'checkout' : 'cart')],
                $this->replaced === ReplaceCartServiceInterface::REASON_UNAUTHORIZED_QUOTE && !$loggedIn
                    => ['login', 302, 'unauthorized_quote → login, back to the link after it'],
                default => ['rejected', 302, $this->replaced . ' → cart, with a message'],
            };
            $store = $this->storeManager->getStore();
            $kept = $this->traffic->isOn((int)$store->getWebsiteId());
            $this->traffic->write([
                'direction' => TrafficLog::IN,
                'kind' => TrafficLog::KIND_CART_LINK,
                'type' => 'cart_link',
                'record_key' => $shown !== '' ? 'cart_id=' . $shown : '',
                'website_id' => (int)$store->getWebsiteId(),
                'origin' => $kept ? trim($this->traffic->describeOrigin() . ($loggedIn ? ' · customer logged in' : '')) : '',
                'outcome' => $outcome,
                'http_status' => $status,
                'duration_ms' => (int)round((hrtime(true) - $startedAt) / 1_000_000),
                'detail' => $detail,
                'request_body' => $kept ? $this->traffic->json([
                    'method' => $head ? 'HEAD' : 'GET',
                    'cart_id' => $shown,
                ]) : null,
            ]);
        } catch (Throwable) {
            // Watching never breaks the visit.
        }
    }
}
