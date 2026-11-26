<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Traffic;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Throwable;

/**
 * Who caused what the module is doing now, in one line for the traffic page:
 * "webapi_rest POST /V1/guest-carts/.../payment-information", "adminhtml catalog_product_save · admin joao",
 * "cli bin/magento cron:run".
 */
class Origin
{
    private const MAX_LENGTH = 255;

    /** Areas whose user is known from a token or the admin session, without opening a session of its own. */
    private const USER_AREAS = ['adminhtml', 'webapi_rest', 'webapi_soap', 'graphql'];

    /** @var array<int, string> */
    private array $adminNames = [];

    /**
     * @param string $sapi PHP_SAPI, apart for the tests
     * @param string[]|null $argv the command line, apart for the tests
     */
    public function __construct(
        private readonly State $state,
        private readonly RequestInterface $request,
        private readonly UserContextInterface $userContext,
        private readonly ResourceConnection $resource,
        private readonly string $sapi = PHP_SAPI,
        private readonly ?array $argv = null
    ) {
    }

    public function describe(): string
    {
        try {
            if ($this->sapi === 'cli') {
                return $this->command();
            }
            $area = $this->area();
            $parts = [trim($area . ' ' . $this->where($area))];
            if (in_array($area, self::USER_AREAS, true)) {
                $parts[] = $this->user();
            }

            return mb_substr(implode(' · ', array_filter($parts)), 0, self::MAX_LENGTH);
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * The command only: its arguments can carry values that do not belong in a log (a key given to config:set).
     */
    private function command(): string
    {
        $argv = $this->argv ?? (array)($_SERVER['argv'] ?? []);
        $command = '';
        foreach (array_slice($argv, 1) as $argument) {
            if (!str_starts_with((string)$argument, '-')) {
                $command = (string)$argument;
                break;
            }
        }
        $script = basename((string)($argv[0] ?? 'php'));
        $script = $script === 'magento' ? 'bin/magento' : $script;

        return mb_substr(trim('cli ' . $script . ' ' . $command), 0, self::MAX_LENGTH);
    }

    private function area(): string
    {
        try {
            return $this->state->getAreaCode();
        } catch (Throwable) {
            return 'web';
        }
    }

    /**
     * The route, not the URL: an admin URL carries its secret key, and a query string can carry anything.
     */
    private function where(string $area): string
    {
        if (!$this->request instanceof HttpRequest) {
            return '';
        }
        if (in_array($area, ['adminhtml', 'frontend'], true)) {
            $action = (string)$this->request->getFullActionName();
            if ($action !== '' && $action !== '__') {
                return $action;
            }
        }

        // A guest cart's masked id opens that cart for whoever holds it: it does not belong in a log.
        $path = (string)preg_replace('#/[A-Za-z0-9]{32}(?=/|$)#', '/{cartId}', (string)$this->request->getPathInfo());

        return trim((string)$this->request->getMethod() . ' ' . $path);
    }

    private function user(): string
    {
        $type = (int)$this->userContext->getUserType();
        $id = (int)$this->userContext->getUserId();
        if ($id <= 0) {
            return '';
        }

        return match ($type) {
            UserContextInterface::USER_TYPE_ADMIN => 'admin ' . $this->adminName($id),
            UserContextInterface::USER_TYPE_INTEGRATION => 'integration #' . $id,
            UserContextInterface::USER_TYPE_CUSTOMER => 'customer #' . $id,
            default => '',
        };
    }

    private function adminName(int $id): string
    {
        if (!isset($this->adminNames[$id])) {
            $connection = $this->resource->getConnection();
            $name = $connection->fetchOne(
                $connection->select()
                    ->from($this->resource->getTableName('admin_user'), ['username'])
                    ->where('user_id = ?', $id)
            );
            // fetchOne() answers false for no row, whatever its doc says.
            $this->adminNames[$id] = is_string($name) && $name !== '' ? $name : '#' . $id;
        }

        return $this->adminNames[$id];
    }
}
