<?php

declare(strict_types=1);

namespace Centraliza\Connector\Test\Unit\Infra\Traffic;

use Centraliza\Connector\Infra\Traffic\Origin;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class OriginTest extends TestCase
{
    public function testACommandShowsItsNameButNotItsArguments(): void
    {
        $origin = $this->origin('cli', null, null, ['bin/magento', '-v', 'config:set', 'centraliza_connector/general/api_key_production', 'csk_secret']);

        self::assertSame('cli bin/magento config:set', $origin->describe());
    }

    public function testAnAdminScreenShowsItsRouteAndTheAdminUser(): void
    {
        $origin = $this->origin('fpm-fcgi', 'adminhtml', 'catalog_product_save', null, UserContextInterface::USER_TYPE_ADMIN, 7);

        self::assertSame('adminhtml catalog_product_save · admin joao', $origin->describe());
    }

    public function testARestCallShowsItsMethodAndPath(): void
    {
        $origin = $this->origin('fpm-fcgi', 'webapi_rest', '', null, UserContextInterface::USER_TYPE_GUEST, 0);

        self::assertSame('webapi_rest POST /V1/guest-carts/{cartId}/payment-information', $origin->describe(), 'the masked cart id is a key to the cart');
    }

    public function testTheStorefrontDoesNotAskForTheUser(): void
    {
        $origin = $this->origin('fpm-fcgi', 'frontend', 'checkout_cart_add', null, UserContextInterface::USER_TYPE_CUSTOMER, 5, false);

        self::assertSame('frontend checkout_cart_add', $origin->describe());
    }

    /**
     * @param string[]|null $argv
     */
    private function origin(
        string $sapi,
        ?string $area,
        ?string $action,
        ?array $argv,
        int $userType = 0,
        int $userId = 0,
        bool $userAllowed = true
    ): Origin {
        $state = $this->createMock(State::class);
        $state->method('getAreaCode')->willReturn((string)$area);
        $request = $this->createMock(HttpRequest::class);
        $request->method('getFullActionName')->willReturn((string)$action);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getPathInfo')->willReturn('/V1/guest-carts/UN3T3nW8fsVi9j4thIrLdzwBYsG4qPiz/payment-information');
        $user = $this->createMock(UserContextInterface::class);
        if ($userAllowed) {
            $user->method('getUserType')->willReturn($userType);
            $user->method('getUserId')->willReturn($userId);
        } else {
            $user->expects(self::never())->method('getUserType');
        }
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn('joao');
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new Origin($state, $request, $user, $resource, $sapi, $argv);
    }
}
