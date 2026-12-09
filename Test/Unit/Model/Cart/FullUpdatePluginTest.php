<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kss\Test\Unit\Plugin\Model\Cart;

use Klarna\Base\Test\Unit\Mock\MockFactory;
use Klarna\Base\Test\Unit\Mock\TestObjectFactory;
use Klarna\Kco\Model\Cart\FullUpdate;
use Klarna\Kss\Model\Carrier;
use Klarna\Kss\Model\ShippingMethodGateway;
use Klarna\Kss\Model\Validator;
use Klarna\Kss\Plugin\Model\Cart\FullUpdatePlugin;
use Klarna\Kss\Plugin\Model\Checkout\AddressPlugin;
use Magento\Framework\DataObject;
use Magento\Store\Model\Store;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Klarna\Kss\Plugin\Model\Cart\FullUpdatePlugin
 */
class FullUpdatePluginTest extends TestCase
{
    /**
     * @var FullUpdatePlugin
     */
    private $model;
    /**
     * @var array
     */
    private $dependencyMocks;
    /**
     * @var MockFactory
     */
    private $mockFactory;

    public function testAfterUpdateQuoteByRequestObjectReturnWithOneBillingAddress(): void
    {
        $address = $this->mockFactory->create(FullUpdate::class);
        $checkout = $this->mockFactory->create(DataObject::class, [], [
            'getBillingAddress',
            'getShippingAddress'
        ]);
        $quote = $this->mockFactory->create(Quote::class);

        $checkout
            ->method('getBillingAddress')
            ->willReturn(['one_entry']);

        $checkout
            ->method('getShippingAddress')
            ->willReturn([]);

        $this->dependencyMocks['update']
            ->expects(static::never())
            ->method('hasKssShippingStructure');

        static::assertEquals(
            $quote,
            $this->model->afterUpdateByKlarnaRequestObject(
                $address,
                $quote,
                $checkout,
                '1',
                $quote,
            )
        );
    }

    public function testAfterUpdateQuoteByRequestObjectReturnWithOneShippingAddress(): void
    {
        $address = $this->mockFactory->create(FullUpdate::class);
        $checkout = $this->mockFactory->create(DataObject::class, [], [
            'getBillingAddress',
            'getShippingAddress'
        ]);
        $quote = $this->mockFactory->create(Quote::class);

        $checkout
            ->method('getBillingAddress')
            ->willReturn([]);

        $checkout
            ->method('getShippingAddress')
            ->willReturn(['one_entry']);

        $this->dependencyMocks['update']
            ->expects(static::never())
            ->method('hasKssShippingStructure');

        static::assertEquals(
            $quote,
            $this->model->afterUpdateByKlarnaRequestObject(
                $address,
                $quote,
                $checkout,
                '1',
                $quote,
            )
        );
    }

    public function testAfterUpdateQuoteByRequestObjectHasKssShippingStructureCallUpdate(): void
    {
        $address = $this->mockFactory->create(FullUpdate::class);
        $checkout = $this->mockFactory->create(DataObject::class, [], [
            'getBillingAddress',
            'getShippingAddress'
        ]);

        $store = $this->mockFactory->create(Store::class);
        $quote = $this->mockFactory->create(Quote::class);
        $quote->method('getStore')
            ->willReturn($store);

        $checkout
            ->method('getBillingAddress')
            ->willReturn([]);

        $checkout
            ->method('getShippingAddress')
            ->willReturn([]);

        $this->dependencyMocks['update']
            ->method('hasKssShippingStructure')
            ->with($checkout)
            ->willReturn(true);

        $this->dependencyMocks['update']
            ->expects(static::once())
            ->method('updateByCallbackRequest');

        static::assertEquals(
            $quote,
            $this->model->afterUpdateByKlarnaRequestObject(
                $address,
                $quote,
                $checkout,
                '1',
                $quote,
            )
        );
    }

    public function testAfterUpdateQuoteByRequestObjectHasActiveKlarnaShippingGatewayDisableKss(): void
    {
        $address = $this->mockFactory->create(FullUpdate::class);
        $checkout = $this->mockFactory->create(DataObject::class, [], [
            'getBillingAddress',
            'getShippingAddress'
        ]);
        $quote = $this->mockFactory->create(Quote::class);

        $checkout
            ->method('getBillingAddress')
            ->willReturn([]);

        $checkout
            ->method('getShippingAddress')
            ->willReturn([]);

        $this->dependencyMocks['kcoSession']
            ->method('hasActiveKlarnaShippingGatewayInformation')
            ->willReturn(true);

        $this->dependencyMocks['update']
            ->expects(static::once())
            ->method('disableKss');

        static::assertEquals(
            $quote,
            $this->model->afterUpdateByKlarnaRequestObject(
                $address,
                $quote,
                $checkout,
                '1',
                $quote,
            )
        );
    }

    /**
     * @return array
     */
    public static function echoedGatewayOptionProvider(): array
    {
        return [
            'name is the gateway key' => [['id' => 'other-id', 'name' => Carrier::GATEWAY_KEY]],
            'id is the active row id' => [['id' => 'tms-id-1', 'name' => 'DHL Express']],
            'id and name both match' => [['id' => 'tms-id-1', 'name' => Carrier::GATEWAY_KEY]],
        ];
    }

    /**
     * KUSTOM-125: the gateway option we echo in shipping_options has no shipping_method; KSS must stay active
     *
     * @dataProvider echoedGatewayOptionProvider
     * @param array $selected
     */
    #[DataProvider('echoedGatewayOptionProvider')]
    public function testAfterUpdateQuoteByRequestObjectEchoedGatewayOptionKeepsKss(array $selected): void
    {
        [$quote, $checkout] = $this->prepareGatewayCase($selected, true);

        $this->dependencyMocks['update']->expects(static::never())->method('disableKss');
        $this->dependencyMocks['update']->expects(static::never())->method('updateByCallbackRequest');
        $this->dependencyMocks['kcoSession']->expects(static::never())->method('getKssValidator');

        static::assertSame(
            $quote,
            $this->model->afterUpdateByKlarnaRequestObject(
                $this->createMock(FullUpdate::class),
                $quote,
                $checkout,
                '1',
                $quote,
            )
        );
    }

    /**
     * @return array
     */
    public static function foreignOptionProvider(): array
    {
        return [
            'unrelated id and name' => [['id' => 'flatrate_flatrate', 'name' => 'flatrate_flatrate']],
            'no selected option' => [[]],
        ];
    }

    /**
     * Control: a selection that is not our echoed option still disables KSS
     *
     * @dataProvider foreignOptionProvider
     * @param array $selected
     */
    #[DataProvider('foreignOptionProvider')]
    public function testAfterUpdateQuoteByRequestObjectForeignOptionDisablesKss(array $selected): void
    {
        [$quote, $checkout] = $this->prepareGatewayCase($selected, true);

        $this->dependencyMocks['update']->expects(static::once())->method('disableKss');
        $this->dependencyMocks['kcoSession']->expects(static::once())->method('getKssValidator')
            ->willReturn($this->createMock(Validator::class));

        $this->model->afterUpdateByKlarnaRequestObject(
            $this->createMock(FullUpdate::class),
            $quote,
            $checkout,
            '1',
            $quote,
        );
    }

    /**
     * @param array $selected
     * @param bool $activeGateway
     * @return array
     */
    private function prepareGatewayCase(array $selected, bool $activeGateway): array
    {
        $data = ['billing_address' => [], 'shipping_address' => []];
        if ($selected !== []) {
            $data['selected_shipping_option'] = $selected;
        }
        $checkout = new DataObject($data);
        $quote = $this->createMock(Quote::class);
        $quote->method('getStore')->willReturn($this->createMock(Store::class));

        $gateway = $this->createMock(ShippingMethodGateway::class);
        $gateway->method('getShippingMethodId')->willReturn('tms-id-1');

        $this->dependencyMocks['kcoSession']->method('hasActiveKlarnaShippingGatewayInformation')
            ->willReturn($activeGateway);
        $this->dependencyMocks['kcoSession']->method('getKlarnaShippingGateway')->willReturn($gateway);

        return [$quote, $checkout];
    }

    protected function setUp(): void
    {
        $this->mockFactory           = new MockFactory($this);
        $objectFactory               = new TestObjectFactory('');
        $this->model                 = $objectFactory->create(FullUpdatePlugin::class);
        $this->dependencyMocks       = $objectFactory->getDependencyMocks();
    }
}
